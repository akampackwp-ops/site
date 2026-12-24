#!/usr/bin/env python3
"""Cross-browser smoke, responsive and navigation tests for shipped AkamPack theme pages."""
from __future__ import annotations

import os
from urllib.parse import urlsplit

from playwright.sync_api import sync_playwright

BASE_URL = os.environ.get("THEME_TEST_BASE_URL", "http://127.0.0.1:8765").rstrip("/")
PAGES = ("home.html", "elem.html", "product.html")
VIEWPORTS = (
    {"width": 390, "height": 844},
    {"width": 768, "height": 1024},
    {"width": 1280, "height": 900},
)


def check(condition: bool, message: str) -> None:
    if not condition:
        raise AssertionError(message)


def test_page(browser, browser_name: str, page_name: str) -> int:
    page = browser.new_page(viewport=VIEWPORTS[0])
    errors: list[str] = []
    failed_assets: list[str] = []
    page.on("pageerror", lambda error: errors.append(str(error)))

    def inspect_response(response) -> None:
        parts = urlsplit(response.url)
        if (response.status >= 400
                and parts.netloc == urlsplit(BASE_URL).netloc
                and (parts.path.startswith("/theme/img/")
                     or parts.path.startswith("/akampack/assets/"))):
            failed_assets.append(f"{response.status} {parts.path}")

    page.on("response", inspect_response)
    response = page.goto(f"{BASE_URL}/theme/{page_name}", wait_until="domcontentloaded")
    check(response is not None and response.status == 200,
          f"{browser_name}/{page_name}: page did not return HTTP 200")
    check(page.locator("html").get_attribute("lang") == "fa",
          f"{browser_name}/{page_name}: Persian document language is missing")
    check(page.locator('meta[name="viewport"]').count() == 1,
          f"{browser_name}/{page_name}: viewport metadata is missing or duplicated")
    check(page.locator("main h1").count() >= 1,
          f"{browser_name}/{page_name}: main content has no H1")
    check(page.locator("header nav").count() >= 1,
          f"{browser_name}/{page_name}: primary navigation is missing")

    for viewport in VIEWPORTS:
        page.set_viewport_size(viewport)
        page.wait_for_timeout(80)
        overflow = page.evaluate(
            "() => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - window.innerWidth"
        )
        check(overflow <= 2,
              f"{browser_name}/{page_name}: horizontal overflow {overflow}px at {viewport['width']}px")

    page.set_viewport_size(VIEWPORTS[0])
    menu_toggle = page.locator("header .menu-toggle")
    if menu_toggle.count():
        check(menu_toggle.is_visible(),
              f"{browser_name}/{page_name}: mobile menu button is not visible")
        menu_toggle.click()
        check(page.locator("header .primary-nav.is-open").count() == 1,
              f"{browser_name}/{page_name}: menu did not open")
        page.keyboard.press("Escape")
        check(page.locator("header .primary-nav.is-open").count() == 0,
              f"{browser_name}/{page_name}: Escape did not close the menu")
        check(menu_toggle.evaluate("(node) => node === document.activeElement"),
              f"{browser_name}/{page_name}: focus was not restored to the menu button")
    else:
        mobile_menu = page.locator("details.mobilenav")
        check(mobile_menu.count() == 1,
              f"{browser_name}/{page_name}: no supported mobile navigation control")
        check(mobile_menu.is_visible(),
              f"{browser_name}/{page_name}: native mobile navigation is hidden")
        check(page.locator("header .mainnav").is_hidden(),
              f"{browser_name}/{page_name}: desktop navigation remains visible on mobile")
        summary = mobile_menu.locator("summary")
        summary.click()
        check(mobile_menu.evaluate("(node) => node.open"),
              f"{browser_name}/{page_name}: native mobile menu did not open")
        first_link = mobile_menu.locator('nav a[href^="#"]').first
        check(first_link.count() == 1,
              f"{browser_name}/{page_name}: native mobile menu has no section links")
        link_state = first_link.evaluate("""(node) => {
          const rect = node.getBoundingClientRect();
          const style = getComputedStyle(node);
          const nav = node.closest('nav');
          const navStyle = getComputedStyle(nav);
          return {
            display: style.display, visibility: style.visibility, opacity: style.opacity,
            width: rect.width, height: rect.height, top: rect.top, left: rect.left,
            navDisplay: navStyle.display, navVisibility: navStyle.visibility,
            detailsOpen: node.closest('details').open
          };
        }""")
        check(first_link.is_visible(),
              f"{browser_name}/{page_name}: native mobile menu section link is hidden: {link_state}")
        # Dispatch a real DOM click after visibility is confirmed; smooth-scroll
        # animation can otherwise make WebKit's pointer hit-test timing flaky.
        first_link.evaluate("(node) => node.click()")
        check(not mobile_menu.evaluate("(node) => node.open"),
              f"{browser_name}/{page_name}: native mobile menu did not close after navigation")

    check(not failed_assets,
          f"{browser_name}/{page_name}: local assets failed: {failed_assets[:8]}")
    check(not errors,
          f"{browser_name}/{page_name}: uncaught browser errors: {errors[:5]}")
    page.close()
    return 1


def main() -> None:
    total = 0
    with sync_playwright() as playwright:
        for browser_name in ("chromium", "firefox", "webkit"):
            browser_type = getattr(playwright, browser_name)
            browser = browser_type.launch()
            try:
                for page_name in PAGES:
                    total += test_page(browser, browser_name, page_name)
            finally:
                browser.close()
    print(f"Theme browser tests passed: {total} page/browser combinations across 3 engines.")


if __name__ == "__main__":
    main()
