#!/usr/bin/env python3
"""Browser audit for current and future AkamPack demo pages."""
from __future__ import annotations

import json
import re
import threading
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import unquote

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
# Automatically include every newly named demo so language and responsive
# checks cover future pages without requiring another manual allowlist update.
PAGES = tuple(
    f"/theme/{path.name}"
    for path in sorted((ROOT / "theme").glob("*-new.html"))
) + ("/theme/50.html", "/theme/b9-b12-فرم-رسیدگی-به-شکایت-و-اقدام-اصلاحی.html")
VIEWPORTS = (
    (320, 740, "small-320"),
    (360, 800, "small-360"),
    (390, 844, "mobile-portrait"),
    (844, 390, "mobile-landscape"),
    (740, 360, "compact-landscape"),
    (768, 1024, "tablet-portrait"),
    (1024, 768, "tablet-landscape"),
    (1280, 800, "desktop"),
    (1440, 1000, "desktop-wide"),
    (1920, 1080, "desktop-fullhd"),
    (2560, 1440, "desktop-ultrawide"),
)
EXPECTED_EMAIL = "info@akampack.com"
PRODUCT_FAMILIES = {
    "environment": {"2.webp", "3.webp", "4.webp", "5.webp"},
    "gray": {"2-2.webp", "3-2.webp", "4-2.webp", "5-2.webp"},
}


class QuietHandler(SimpleHTTPRequestHandler):
    def log_message(self, *_args):
        pass


def audit_static(page_path: str) -> dict:
    source = (ROOT / page_path.lstrip("/")).read_text(encoding="utf-8")
    ids = re.findall(r"\bid=['\"]([^'\"]+)['\"]", source)
    hrefs = re.findall(r"\bhref=['\"]([^'\"]+)['\"]", source)
    image_srcs = re.findall(r"<img\b[^>]*?\bsrc=['\"]([^'\"]+)['\"]", source, re.I)
    image_tags = re.findall(r"<img\b([^>]*)>", source, re.I)
    duplicate_ids = sorted({item for item in ids if ids.count(item) > 1})
    broken_anchors = sorted({
        href for href in hrefs
        if href.startswith("#") and (not href[1:] or href[1:] not in ids)
    })
    invalid_mailto = sorted({
        href for href in hrefs
        if href.lower().startswith("mailto:")
        and unquote(href[7:].split("?", 1)[0]).lower() != EXPECTED_EMAIL
    })
    missing_alt = [
        tag for tag in image_tags
        if not re.search(r"\balt=['\"][^'\"]*['\"]", tag, re.I)
    ]
    outside_assets = [
        src for src in image_srcs
        if not src.startswith("img/") or src.startswith(("http:", "https:", "//", "data:"))
    ]
    missing_assets = [
        src for src in image_srcs
        if not (ROOT / "theme" / unquote(src)).is_file()
    ]
    map_markers = re.findall(r"<(?:span|button|a)\b([^>]*\bclass=['\"][^'\"]*\bmappin\b[^'\"]*['\"][^>]*)>", source, re.I)
    map_section_present = bool(re.search(r'<section\b[^>]*\bclass=[\'"][^\'"]*\bmapbox\b', source, re.I))
    map_country_keys = [
        match.group(1).lower()
        for tag in map_markers
        if (match := re.search(r"\bdata-country=['\"]([^'\"]+)['\"]", tag, re.I))
    ]
    map_accessible_labels = [
        match.group(1).strip()
        for tag in map_markers
        if (match := re.search(r"\baria-label=['\"]([^'\"]+)['\"]", tag, re.I))
    ]
    map_markers_accessible = (
        (not map_section_present and not map_markers)
        or (
            map_section_present
            and len(map_markers) == 7
            and len(map_country_keys) == 7
            and set(map_country_keys) == {
                "turkey", "iraq", "georgia", "armenia",
                "turkmenistan", "afghanistan", "russia",
            }
            and len(map_accessible_labels) == 7
            and len(set(map_accessible_labels)) == 7
            and all(
                re.search(r"\brole=['\"]img['\"]", tag, re.I)
                for tag in map_markers
            )
        )
    )
    used_families = [
        name for name, files in PRODUCT_FAMILIES.items()
        if any(src.removeprefix("img/") in files for src in image_srcs)
    ]
    invalid_motion_attributes = re.findall(
        r"<[a-z][^<>]*?\s(?:bottom-t-top|top-t-bottom|left-t-right|right-t-left|fade-in)(?=\s|>)",
        source,
        re.I,
    )
    visible_text = re.sub(r"<!--.*?-->", " ", source, flags=re.S)
    visible_text = re.sub(r"<(?:script|style)\b[\s\S]*?</(?:script|style)\s*>", " ", visible_text, flags=re.I)
    ui_attribute_text = " ".join(
        match.group(2)
        for match in re.finditer(
            r"\b(?:aria-label|title|alt|placeholder|value)\s*=\s*(['\"])(.*?)\1",
            visible_text,
            flags=re.I | re.S,
        )
    )
    visible_text = f"{visible_text} {ui_attribute_text}"
    visible_text = re.sub(r"<[^>]+>", " ", visible_text)
    visible_text = re.sub(r"&(?:[a-z]+|#\d+|#x[0-9a-f]+);", " ", visible_text, flags=re.I)
    latin_visible_words = sorted(set(re.findall(r"\b[A-Za-z]{2,}\b", visible_text)))
    return {
        "page": page_path,
        "idsUnique": not duplicate_ids,
        "duplicateIds": duplicate_ids,
        "internalAnchorsValid": not broken_anchors,
        "brokenAnchors": broken_anchors,
        "contactEmailValid": any(
            unquote(href[7:].split("?", 1)[0]).lower() == EXPECTED_EMAIL
            for href in hrefs if href.lower().startswith("mailto:")
        ) and not invalid_mailto,
        "invalidMailto": invalid_mailto,
        "imageAltPresent": not missing_alt,
        "missingAltCount": len(missing_alt),
        "assetsInsideApprovedDirectory": not outside_assets,
        "outsideAssets": outside_assets,
        "allAssetsExist": not missing_assets,
        "missingAssets": missing_assets,
        "productImageFamily": used_families,
        "singleProductImageFamily": len(used_families) <= 1,
        "animationDirectionsUseClassAttribute": not invalid_motion_attributes,
        "mapMarkersAccessible": map_markers_accessible,
        "mapMarkerCount": len(map_markers),
        "mapCountryKeyCount": len(map_country_keys),
        "mapAccessibleLabelCount": len(map_accessible_labels),
        "invalidAnimationAttributes": invalid_motion_attributes,
        "visibleTextUsesPersianScript": not latin_visible_words,
        "latinVisibleWords": latin_visible_words,
    }



def audit_legacy_markup() -> dict:
    """Check language, direction and in-page targets across all 40 reference demos."""
    pages = []
    for number in range(1, 41):
        page_path = ROOT / "theme" / f"{number}.html"
        source = page_path.read_text(encoding="utf-8")
        root = re.search(r"<html\b[^>]*>", source, re.I)
        root_tag = root.group(0) if root else ""
        id_list = re.findall(r"\bid=['\"]([^'\"]+)['\"]", source)
        ids = set(id_list)
        duplicate_ids = sorted({item for item in id_list if id_list.count(item) > 1})
        anchors = re.findall(r"\bhref=['\"]#([^'\"]*)['\"]", source, re.I)
        broken = sorted({target for target in anchors if not target or target not in ids})
        pages.append({
            "page": number,
            "languageFa": bool(re.search(r"\blang=['\"]fa['\"]", root_tag, re.I)),
            "directionRtl": bool(re.search(r"\bdir=['\"]rtl['\"]", root_tag, re.I)),
            "brokenAnchors": broken,
            "duplicateIds": duplicate_ids,
            "passed": bool(re.search(r"\blang=['\"]fa['\"]", root_tag, re.I))
                and bool(re.search(r"\bdir=['\"]rtl['\"]", root_tag, re.I))
                and not broken and not duplicate_ids,
        })
    groups = []
    for label, first, last in (("group-3", 1, 14), ("group-4", 15, 27), ("group-5", 28, 40)):
        subset = [item for item in pages if first <= item["page"] <= last]
        groups.append({
            "group": label,
            "range": f"{first}-{last}",
            "pages": len(subset),
            "passed": all(item["passed"] for item in subset),
        })
    return {
        "pagesChecked": len(pages),
        "groups": groups,
        "brokenPages": [item for item in pages if not item["passed"]],
        "passed": len(pages) == 40 and all(item["passed"] for item in pages),
    }



def audit_component_naming() -> dict:
    pages = []
    for filename, expected in (("1-new.html", "header1"), ("2-new.html", "header2"), ("3-new.html", "header3"), ("50.html", "header50")):
        page_path = ROOT / "theme" / filename
        source = page_path.read_text(encoding="utf-8")
        hero_named = f'id="{expected}"' in source and re.search(
            r'<section[^>]*class="[^"]*' + expected + r'[^"]*"',
            source,
            re.I,
        ) is not None
        slider_markers = re.findall(r'(?:id|class)="([^"]*slider[^"]*)"', source, re.I)
        slider_names_valid = all(
            token.lower() == f"slider{index}"
            for value in slider_markers
            for token in value.split()
            for index in [int(re.search(r"[0-9]+$", token).group()) if re.search(r"[0-9]+$", token) else -1]
        )
        pages.append({
            "page": page_path.name,
            "heroName": expected,
            "heroNamed": bool(hero_named),
            "sliderNames": slider_markers,
            "slidersNamed": slider_names_valid,
            "passed": bool(hero_named) and slider_names_valid,
        })
    return {"pages": pages, "passed": all(item["passed"] for item in pages)}


def audit_motion_navigation() -> dict:
    css = (ROOT / "theme" / "css" / "mother.css").read_text(encoding="utf-8")
    js = (ROOT / "theme" / "js" / "mother.js").read_text(encoding="utf-8")
    pages = []
    for filename in ("1-new.html", "2-new.html", "3-new.html", "50.html"):
        source = (ROOT / "theme" / filename).read_text(encoding="utf-8")
        pages.append({
            "page": filename,
            "sharedMotionScript": 'src="js/mother.js"' in source,
            "shortAnimations": "anim_visible" in source and "animate_when_almost_visible" not in source,
            "oneAnimationPerSection": source.count("<section") == source.count("anim_visible"),
            "noBodyThemeDependency": '<body class="theme"' not in source,
            "passed": ('src="js/mother.js"' in source
                and "anim_visible" in source
                and "animate_when_almost_visible" not in source
                and "start_animation" not in source
                and source.count("<section") == source.count("anim_visible")
                and '<body class="theme"' not in source),
        })
    portable_selectors = ".theme " not in css and not any(line.lstrip().startswith("main ") for line in css.splitlines())
    repeatable_motion = 'item.classList.toggle("anim_on", entry.isIntersecting)' in js
    smooth = "scroll-behavior: smooth" in css and "html {" in css
    reduced = "prefers-reduced-motion: reduce" in css and "scroll-behavior: auto" in css
    return {
        "pages": pages,
        "portableSelectors": portable_selectors,
        "repeatableMotion": repeatable_motion,
        "smoothScroll": bool(smooth),
        "reducedMotion": bool(reduced),
        "passed": all(item["passed"] for item in pages) and portable_selectors and repeatable_motion and bool(smooth) and bool(reduced),
    }


def main() -> int:
    output = ROOT / "artifacts" / "demo-audit"
    output.mkdir(parents=True, exist_ok=True)
    server = ThreadingHTTPServer(("127.0.0.1", 0), partial(QuietHandler, directory=str(ROOT)))
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    base_url = f"http://127.0.0.1:{server.server_port}"
    report = {"pages": [], "screenshots": [], "legacyMarkup": audit_legacy_markup(), "componentNaming": audit_component_naming(), "motionNavigation": audit_motion_navigation(), "passed": False}

    try:
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch()
            for path in PAGES:
                page_report = {
                    "static": audit_static(path),
                    "renders": [],
                    "pageErrors": [],
                    "failedResponses": [],
                }
                page = browser.new_page()
                page.on("pageerror", lambda error, target=page_report: target["pageErrors"].append(str(error)))
                page.on(
                    "response",
                    lambda response, target=page_report: target["failedResponses"].append(
                        {"url": response.url, "status": response.status}
                    ) if response.status >= 400 else None,
                )
                response = page.goto(base_url + path, wait_until="networkidle", timeout=30000)
                page_report["httpStatus"] = response.status if response else None
                page_report["document"] = page.evaluate("""() => ({
                    lang: document.documentElement.lang,
                    dir: document.documentElement.dir,
                    title: document.title,
                    description: document.querySelector('meta[name="description"]')?.content ?? "",
                    h1Count: document.querySelectorAll('h1').length,
                    mainCount: document.querySelectorAll('main').length,
                    scrollBehavior: getComputedStyle(document.documentElement).scrollBehavior
                })""")
                page.evaluate("""async () => {
                    const images = [...document.images];
                    images.forEach(image => { image.loading = 'eager'; });
                    await Promise.all(images.map(image => new Promise(resolve => {
                        if (image.complete) return resolve();
                        image.addEventListener('load', resolve, {once:true});
                        image.addEventListener('error', resolve, {once:true});
                        setTimeout(resolve, 8000);
                    })));
                }""")
                page_report["images"] = page.locator("img").evaluate_all("""images => images.map(image => ({
                    src: image.getAttribute('src'),
                    loaded: image.complete && image.naturalWidth > 0,
                    alt: image.getAttribute('alt')
                }))""")
                page_report["seo"] = {
                    "titlePresent": 20 <= len(page_report["document"]["title"]) <= 60,
                    "descriptionLength": len(page_report["document"]["description"]),
                    "descriptionValid": 70 <= len(page_report["document"]["description"]) <= 160,
                }
                if path.endswith("2-new.html"):
                    body_text = page.locator("body").inner_text()
                    page_report["stretchClaims"] = {
                        "fiveLayer": bool(re.search(r"(?:۵|پنج)[‌\s-]*لایه", body_text)),
                        "elongationAbove250": bool(re.search(r"۲۵۰\s*(?:درصد|٪|%)", body_text)),
                        "coverage5_5m": bool(re.search(r"۵٫۵\s*متر", body_text)),
                        "visitorFacingProductCopy": (
                            "فیلم استرچ آکام‌پک" in body_text
                            and "در واحد تحقیق‌وتوسعه آکام‌پک، فرمولاسیون فیلم استرچ متناسب با سفارش بررسی می‌شود" in body_text
                            and "در معرفی فنی آکام‌پک" not in body_text
                            and "در معرفی شرکت" not in body_text
                        ),
                    }
                reveal_items = page.locator(".anim_visible")
                page_report["revealElements"] = reveal_items.count()
                for reveal_index in range(reveal_items.count()):
                    reveal_item = reveal_items.nth(reveal_index)
                    reveal_item.scroll_into_view_if_needed(timeout=5000)
                    page.wait_for_function(
                        """index => document.querySelectorAll(".anim_visible")[index]?.classList.contains("anim_on") === true""",
                        arg=reveal_index,
                        timeout=5000,
                    )
                page.evaluate("window.scrollTo(0, 0)")
                page.wait_for_timeout(200)
                for width, height, label in VIEWPORTS:
                    page.set_viewport_size({"width": width, "height": height})
                    page.wait_for_timeout(180)
                    layout = page.evaluate("""() => {
                        const hero = document.querySelector('.hero');
                        const heroContent = hero?.querySelector('.content');
                        const toggle = document.querySelector('.menutoggle');
                        const nav = document.querySelector('.header .nav');
                        const heroRect = heroContent?.getBoundingClientRect();
                        const menuToggleVisible = !!toggle && getComputedStyle(toggle).display !== 'none';
                        const navVisible = !!nav && getComputedStyle(nav).display !== 'none';
                        return {
                            width: innerWidth,
                            height: innerHeight,
                            documentWidth: document.documentElement.scrollWidth,
                            horizontalOverflow: document.documentElement.scrollWidth > innerWidth + 1,
                            heroWidth: hero?.getBoundingClientRect().width ?? null,
                            heroContentInsideViewport: !heroRect || (heroRect.left >= -1 && heroRect.right <= innerWidth + 1),
                            mainVisible: !!document.querySelector('main')?.getClientRects().length,
                            menuToggleVisible,
                            navVisible,
                            menuModeValid: innerWidth <= 767.98
                                ? menuToggleVisible && !navVisible
                                : !menuToggleVisible && navVisible
                        };
                    }""")
                    page_report["renders"].append({"viewport": label, **layout})
                    shot = output / f"{Path(path).stem}-{label}.png"
                    page.screenshot(path=str(shot), full_page=True, animations="disabled")
                    report["screenshots"].append(str(shot.relative_to(ROOT)).replace("\\", "/"))
                page.set_viewport_size({"width": 390, "height": 844})
                menu_button = page.locator("[data-ui-menu-toggle]")
                menu_button.click()
                page.wait_for_function("document.querySelector('[data-ui-menu-toggle]')?.getAttribute('aria-expanded') === 'true'")
                menu_panel_id = menu_button.get_attribute("aria-controls")
                menu_panel = page.locator(f"#{menu_panel_id}")
                menu_open = menu_panel.get_attribute("data-ui-open") == "true"
                first_anchor = menu_panel.locator("a[href^='#']").first
                first_href = first_anchor.get_attribute("href")
                first_anchor.click()
                page.wait_for_function("document.querySelector('[data-ui-menu-toggle]')?.getAttribute('aria-expanded') === 'false'")
                page.wait_for_function("window.scrollY > 0", timeout=3000)
                page_report["navigation"] = {
                    "menuOpened": menu_open,
                    "menuClosedAfterSelection": menu_button.get_attribute("aria-expanded") == "false",
                    "selectedAnchor": first_href,
                    "scrolledToSection": page.evaluate("window.scrollY > 0"),
                    "smoothScroll": page.evaluate("getComputedStyle(document.documentElement).scrollBehavior === 'smooth'"),
                }
                report["pages"].append(page_report)
                page.close()
            browser.close()
    finally:
        server.shutdown()
        server.server_close()
        thread.join(timeout=2)

    passed = bool(report["legacyMarkup"]["passed"] and report["componentNaming"]["passed"] and report["motionNavigation"]["passed"])
    for item in report["pages"]:
        static = item["static"]
        doc = item["document"]
        passed = passed and all(static[key] for key in (
            "idsUnique", "internalAnchorsValid", "contactEmailValid", "imageAltPresent",
            "assetsInsideApprovedDirectory", "allAssetsExist", "singleProductImageFamily",
            "animationDirectionsUseClassAttribute", "mapMarkersAccessible",
            "visibleTextUsesPersianScript"
        ))
        passed = passed and item["httpStatus"] == 200
        passed = passed and doc["lang"] == "fa" and doc["dir"] == "rtl"
        passed = passed and doc["h1Count"] == 1 and doc["mainCount"] == 1
        passed = passed and all(item["seo"].values())
        passed = passed and item["navigation"]["menuOpened"]
        passed = passed and item["navigation"]["menuClosedAfterSelection"]
        passed = passed and item["navigation"]["scrolledToSection"]
        passed = passed and item["navigation"]["smoothScroll"]
        passed = passed and all(image["loaded"] for image in item["images"])
        passed = passed and item.get("revealElements", 0) > 0
        passed = passed and all(
            not render["horizontalOverflow"]
            and render["heroContentInsideViewport"]
            and render["menuModeValid"]
            for render in item["renders"]
        )
        passed = passed and not item["pageErrors"] and not item["failedResponses"]
        if "stretchClaims" in item:
            passed = passed and all(item["stretchClaims"].values())
    report["passed"] = bool(passed)
    (output / "report.json").write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 0 if passed else 1


if __name__ == "__main__":
    raise SystemExit(main())
