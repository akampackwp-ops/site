#!/usr/bin/env python3
"""Exercise shared mother.js menu lifecycle in Chromium, Firefox and WebKit."""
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
    def log_message(self, *_args: object) -> None:
        pass


def main() -> int:
    server = ThreadingHTTPServer(("127.0.0.1", 0), partial(QuietHandler, directory=str(ROOT)))
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    base = f"http://127.0.0.1:{server.server_port}"
    report = []
    try:
        with sync_playwright() as playwright:
            for engine_name in ENGINES:
                browser = getattr(playwright, engine_name).launch(headless=True)
                try:
                    for path in PAGES:
                        page = browser.new_page(viewport={"width": 390, "height": 844})
                        errors = []
                        page.on("pageerror", lambda error: errors.append(str(error)))
                        response = page.goto(base + path, wait_until="networkidle", timeout=30000)
                        toggle = page.locator("[data-ui-menu-toggle]")
                        panel = page.locator("[data-ui-menu-panel]")
                        valid = response is not None and response.status == 200 and toggle.count() == 1 and panel.count() == 1
                        escape = outside = resize = False
                        if valid:
                            toggle.click()
                            page.keyboard.press("Escape")
                            escape = (
                                toggle.get_attribute("aria-expanded") == "false"
                                and page.evaluate("document.activeElement === document.querySelector('[data-ui-menu-toggle]')")
                                and panel.get_attribute("data-ui-open") == "false"
                            )
                            toggle.click()
                            page.locator("body").click(position={"x": 4, "y": 4}, force=True)
                            outside = toggle.get_attribute("aria-expanded") == "false"
                            toggle.click()
                            page.set_viewport_size({"width": 1024, "height": 768})
                            page.wait_for_timeout(80)
                            resize = toggle.get_attribute("aria-expanded") == "false"
                        checks = {
                            "http200": bool(response and response.status == 200),
                            "uniqueMenuPair": valid,
                            "escapeClosesAndRestoresFocus": escape,
                            "outsideClickCloses": outside,
                            "desktopBreakpointResetsMenu": resize,
                            "noPageErrors": not errors,
                        }
                        report.append({"engine": engine_name, "page": path, "checks": checks,
                                       "pageErrors": errors, "passed": all(checks.values())})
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
