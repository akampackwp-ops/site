#!/usr/bin/env python3
"""Cross-engine RTL/LTR, navigation and local asset smoke audit for AkamPack demos."""
from __future__ import annotations

import json
import threading
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
PAGES = ("/theme/1-new.html", "/theme/2-new.html", "/theme/50.html")
ENGINES = ("chromium", "firefox", "webkit")


class QuietHandler(SimpleHTTPRequestHandler):
    def log_message(self, _format: str, *_args: object) -> None:
        pass


def main() -> int:
    server = ThreadingHTTPServer(("127.0.0.1", 0), partial(QuietHandler, directory=str(ROOT)))
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    base = f"http://127.0.0.1:{server.server_port}"
    report: list[dict[str, object]] = []
    try:
        with sync_playwright() as playwright:
            for engine_name in ENGINES:
                engine = getattr(playwright, engine_name)
                browser = engine.launch(headless=True)
                try:
                    for path in PAGES:
                        page = browser.new_page(viewport={"width": 390, "height": 844})
                        errors: list[str] = []
                        failed: list[str] = []
                        page.on("pageerror", lambda error: errors.append(str(error)))
                        page.on("response", lambda response: failed.append(
                            f"{response.status} {response.url}"
                        ) if response.status >= 400 else None)
                        response = page.goto(base + path, wait_until="networkidle", timeout=30000)
                        page.evaluate("""async () => {
                            await document.fonts.ready;
                            const images = [...document.images];
                            images.forEach(image => { image.loading = 'eager'; });
                            await Promise.all(images.map(image => image.decode().catch(() => null)));
                        }""")
                        initial = page.evaluate("""() => {
                            const images = [...document.images];
                            const fonts = [...document.styleSheets].map(sheet => sheet.href).filter(Boolean);
                            const hero = document.querySelector('main .hero');
                            return {
                                lang: document.documentElement.lang,
                                dir: document.documentElement.dir,
                                bodyDirection: getComputedStyle(document.body).direction,
                                headingCount: document.querySelectorAll('main h1').length,
                                heroVisible: !!hero && hero.getBoundingClientRect().width > 0,
                                images: images.map(img => ({
                                    src: img.getAttribute('src'),
                                    complete: img.complete,
                                    naturalWidth: img.naturalWidth,
                                    alt: img.hasAttribute('alt')
                                })),
                                stylesheetUrls: fonts,
                                loadedFontFaces: [...document.fonts].map(font => ({
                                    family: font.family,
                                    status: font.status
                                })),
                                danaFontReady: document.fonts.check('400 16px "Dana"'),
                                yekanFontReady: document.fonts.check('400 16px "Yekan Bakh"'),
                                headingFont: getComputedStyle(document.querySelector("main h1")).fontFamily
                            };
                        }""")
                        rtl_passed = (
                            initial["lang"] == "fa" and initial["dir"] == "rtl"
                            and initial["bodyDirection"] == "rtl"
                        )
                        asset_passed = (
                            bool(initial["images"])
                            and all(img["complete"] and img["naturalWidth"] > 0 and img["alt"]
                                    for img in initial["images"])
                            and any(url.endswith("/mother.css") for url in initial["stylesheetUrls"])
                            and any(url.endswith("/rtl.css") for url in initial["stylesheetUrls"])
                            and initial["danaFontReady"] and initial["yekanFontReady"]
                            and "yekan bakh" in initial["headingFont"].lower()
                            and not failed
                        )

                        menu = page.locator("[data-ui-menu-toggle]").first
                        nav = page.locator("[data-ui-menu-panel]").first
                        menu_passed = False
                        menu_details: dict[str, object] = {"toggleCount": page.locator("[data-ui-menu-toggle]").count()}
                        if menu.count() == 1 and nav.count() == 1:
                            menu.click()
                            opened = menu.get_attribute("aria-expanded") == "true"
                            menu_passed = opened and nav.get_attribute("data-ui-open") == "true"
                            nav_link = nav.locator("a[href^='#']").first
                            if nav_link.count():
                                href = nav_link.get_attribute("href") or ""
                                target_exists = bool(href) and page.locator(href).count() == 1
                                nav_link.click()
                                page.wait_for_timeout(50)
                                closed = menu.get_attribute("aria-expanded") == "false"
                                menu_passed = menu_passed and target_exists and closed
                                menu_details.update({"target": href, "targetExists": target_exists, "closedAfterNavigation": closed})
                            else:
                                menu_passed = False
                            menu_details["opened"] = opened

                        # Verify both direction modes with the actual shared RTL layer.
                        direction_page = browser.new_page()
                        direction_page.goto(base + "/theme/1-new.html", wait_until="load")
                        direction_page.evaluate("""() => {
                            document.documentElement.setAttribute('dir', 'ltr');
                            document.documentElement.setAttribute('lang', 'en');
                        }""")
                        ltr_direction = direction_page.evaluate("""() => ({
                            direction: getComputedStyle(document.body).direction,
                            headerDirection: getComputedStyle(document.querySelector('.header .container')).direction
                        })""")
                        direction_page.evaluate("""() => {
                            document.documentElement.setAttribute('dir', 'rtl');
                            document.documentElement.setAttribute('lang', 'fa');
                        }""")
                        rtl_direction = direction_page.evaluate("getComputedStyle(document.body).direction")
                        direction_passed = (
                            ltr_direction["direction"] == "ltr"
                            and ltr_direction["headerDirection"] == "ltr"
                            and rtl_direction == "rtl"
                        )
                        direction_page.close()

                        # Accessibility smoke checks: landmarks, accessible names, headings and keyboard focus.
                        accessibility = page.evaluate("""() => {
                            const nameOf = element => (
                                element.getAttribute('aria-label') ||
                                (element.getAttribute('aria-labelledby') || '').split(/\s+/)
                                    .filter(Boolean).map(id => document.getElementById(id)?.textContent || '').join(' ') ||
                                element.innerText || element.textContent || ''
                            ).trim();
                            const unnamedLinks = [...document.querySelectorAll('a[href]')]
                                .filter(element => !nameOf(element)).map(element => element.outerHTML.slice(0, 180));
                            const unnamedButtons = [...document.querySelectorAll('button')]
                                .filter(element => !nameOf(element)).map(element => element.outerHTML.slice(0, 180));
                            const unnamedFields = [...document.querySelectorAll('input,select,textarea')]
                                .filter(element => {
                                    const id = element.id;
                                    return !element.getAttribute('aria-label') &&
                                        !element.getAttribute('aria-labelledby') &&
                                        !(id && document.querySelector('label[for="' + CSS.escape(id) + '"]')) &&
                                        !element.closest('label');
                                }).map(element => element.outerHTML.slice(0, 180));
                            const imagesWithoutAlt = [...document.images]
                                .filter(image => !image.hasAttribute('alt')).map(image => image.src);
                            const headingLevels = [...document.querySelectorAll('main h1,main h2,main h3,main h4')]
                                .map(element => Number(element.tagName.slice(1)));
                            const skippedHeadingLevels = headingLevels.some((level, index) =>
                                index > 0 && level > headingLevels[index - 1] + 1);
                            return {
                                header: !!document.querySelector('body > header, body header.header'),
                                main: document.querySelectorAll('main').length === 1,
                                footer: !!document.querySelector('body > footer, body footer.footer'),
                                unnamedLinks, unnamedButtons, unnamedFields, imagesWithoutAlt,
                                skippedHeadingLevels, headingLevels
                            };
                        }""")
                        page.keyboard.press("Tab")
                        keyboard_focus = page.evaluate("""() => {
                            const element = document.activeElement;
                            const style = element ? getComputedStyle(element) : null;
                            return {
                                target: element?.tagName || '',
                                visible: !!style && style.outlineStyle !== 'none' &&
                                    parseFloat(style.outlineWidth) >= 2
                            };
                        }""")
                        accessibility_passed = (
                            accessibility["header"] and accessibility["main"] and accessibility["footer"]
                            and not accessibility["unnamedLinks"] and not accessibility["unnamedButtons"]
                            and not accessibility["unnamedFields"] and not accessibility["imagesWithoutAlt"]
                            and not accessibility["skippedHeadingLevels"] and keyboard_focus["visible"]
                        )

                        # Reduced-motion preference must reveal content and disable smooth movement.
                        reduced_page = browser.new_page(
                            viewport={"width": 390, "height": 844}, reduced_motion="reduce"
                        )
                        reduced_page.goto(base + path, wait_until="networkidle", timeout=30000)
                        reduced_motion = reduced_page.evaluate("""() => {
                            const rootStyle = getComputedStyle(document.documentElement);
                            const reveal = document.querySelector('.start_animation, [data-reveal]');
                            const revealStyle = reveal ? getComputedStyle(reveal) : null;
                            return {
                                preference: matchMedia('(prefers-reduced-motion: reduce)').matches,
                                scrollBehavior: rootStyle.scrollBehavior,
                                revealOpacity: revealStyle?.opacity ?? '1',
                                revealTransform: revealStyle?.transform ?? 'none',
                                revealPending: !!document.querySelector('[data-reveal-pending], [data-animation-pending]')
                            };
                        }""")
                        reduced_page.close()
                        reduced_motion_passed = (
                            reduced_motion["preference"]
                            and reduced_motion["scrollBehavior"] == "auto"
                            and reduced_motion["revealOpacity"] == "1"
                            and reduced_motion["revealTransform"] == "none"
                            and not reduced_motion["revealPending"]
                        )

                        checks = {
                            "http200": bool(response and response.status == 200),
                            "rtlDocument": rtl_passed,
                            "ltrRtlDirectionSwitch": direction_passed,
                            "menuNavigationInteraction": menu_passed,
                            "imagesAndStylesheets": asset_passed,
                            "singleMainHeading": initial["headingCount"] == 1,
                            "noPageErrors": not errors,
                            "noFailedRequests": not failed,
                            "accessibilityLandmarksNamesAndKeyboard": accessibility_passed,
                            "reducedMotionPreference": reduced_motion_passed,
                        }
                        report.append({
                            "engine": engine_name,
                            "page": path,
                            "checks": checks,
                            "passed": all(checks.values()),
                            "details": {
                                "initial": initial,
                                "menu": menu_details,
                                "ltrDirection": ltr_direction,
                                "rtlDirectionAfterSwitch": rtl_direction,
                                "pageErrors": errors,
                                "failedResponses": failed,
                                "accessibility": accessibility,
                                "keyboardFocus": keyboard_focus,
                                "reducedMotion": reduced_motion,
                            },
                        })
                        page.close()
                finally:
                    browser.close()
    finally:
        server.shutdown()
        server.server_close()
        thread.join(timeout=2)

    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 0 if report and all(item["passed"] for item in report) else 1


if __name__ == "__main__":
    raise SystemExit(main())
