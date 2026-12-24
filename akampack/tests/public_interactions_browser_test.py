from __future__ import annotations

import asyncio
import os

from playwright.async_api import async_playwright

BASE_URL = os.environ.get("PUBLIC_UI_BASE_URL", "http://127.0.0.1:8765").rstrip("/")


async def expect_closed(page, selector: str) -> None:
    await page.wait_for_function(
        """selector => {
            const node = document.querySelector(selector);
            return node && !node.classList.contains('is-open');
        }""",
        arg=selector,
        timeout=3000,
    )


async def main() -> None:
    async with async_playwright() as playwright:
        launch_options = {"headless": True}
        executable_path = os.environ.get("CHROMIUM_EXECUTABLE")
        if executable_path:
            launch_options["executable_path"] = executable_path
        browser_name = os.environ.get("PLAYWRIGHT_BROWSER", "chromium").strip().lower()
        if browser_name not in {"chromium", "firefox", "webkit"}:
            raise ValueError(f"Unsupported Playwright browser: {browser_name}")
        browser_type = getattr(playwright, browser_name)
        browser = await browser_type.launch(**launch_options)
        context = await browser.new_context(viewport={"width": 1365, "height": 900})
        page = await context.new_page()
        page_errors: list[str] = []
        page_console_errors: list[str] = []
        page.on("pageerror", lambda error: page_errors.append(str(error)))
        # The static fixture intentionally omits some production media; keep resource 404s separate from JavaScript console errors.\n        page.on("console", lambda message: page_console_errors.append(message.text) if message.type == "error" and not message.text.startswith("Failed to load resource:") else None)

        response = await page.goto(f"{BASE_URL}/theme/home.html", wait_until="domcontentloaded")
        assert response is not None and response.status == 200, "Homepage template did not load"
        await page.wait_for_function(
            "document.documentElement.dataset.pageInteractionsReady === '1'",
            timeout=10000,
        )

        # Existing theme lightboxes: certificates, about video and exhibition video.
        certificate_trigger = page.locator(".cert-grid figure > button").first
        await certificate_trigger.click()
        await page.locator(".certificate-lightbox.is-open").wait_for()
        assert await page.locator("html").evaluate("(node) => node.classList.contains('lightbox-open')")
        await page.keyboard.press("Escape")
        await expect_closed(page, ".certificate-lightbox")
        assert await certificate_trigger.evaluate("(node) => document.activeElement === node")
        assert not await page.locator("html").evaluate("(node) => node.classList.contains('lightbox-open')")

        await page.locator(".video-play").first.click()
        await page.locator(".video-popup:not(.events-video).is-open").wait_for()
        await page.locator(".video-popup:not(.events-video) > button:first-child").click()
        await expect_closed(page, ".video-popup:not(.events-video)")

        event_trigger = page.locator(".events-list article [data-video-src]").first
        await event_trigger.click()
        await page.locator(".events-video.is-open").wait_for()
        assert await page.locator("html").evaluate("(node) => node.classList.contains('lightbox-open')")
        assert await page.locator(".events-video .video-list video.is-active").count() == 1
        await page.locator(".events-video .video-next").click()
        active_source = await page.locator(
            ".events-video .video-list video.is-active source"
        ).get_attribute("src")
        assert active_source == "/eraee/img/dey-1403.mp4", (
            f"Exhibition next button selected the wrong video: {active_source}"
        )
        await page.keyboard.press("Escape")
        await expect_closed(page, ".events-video")
        assert await event_trigger.evaluate("(node) => document.activeElement === node")
        assert not await page.locator("html").evaluate("(node) => node.classList.contains('lightbox-open')")

        # Missing modal shells: page.js must build all three viewers from page metadata.
        fallback = await context.new_page()
        fallback_errors: list[str] = []
        fallback.on("pageerror", lambda error: fallback_errors.append(str(error)))
        fallback_html = f"""<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <base href="{BASE_URL}/theme/">
  <link rel="stylesheet" href="{BASE_URL}/akampack/assets/page.css">
</head>
<body>
  <div class="cert-grid"><figure><button type="button"><img src="/theme/img/t1.webp" alt="گواهی"></button></figure></div>
  <div style="position:relative;width:320px;height:180px"><button class="video-play" type="button" data-video-src="/eraee/img/final.mp4"><span></span></button></div>
  <div class="events-list">
    <article><button type="button" data-video-index="0" data-video-src="/eraee/img/shahrivar-1403.mp4"><small>شهریور ۱۴۰۳</small></button></article>
    <article><button type="button" data-video-index="1" data-video-src="/eraee/img/dey-1403.mp4"><small>دی ۱۴۰۳</small></button></article>
  </div>
  <div class="lightbox video-popup events-video">
    <button type="button">بستن</button><button class="video-prev" type="button">قبلی</button>
    <div class="video-list"><video class="is-active"><source src="/eraee/img/old-stale.mp4"></video><span class="video-date">قدیمی</span></div>
    <button class="video-next" type="button">بعدی</button>
  </div>
  <button type="button" data-open=".custom-lightbox">پنجره عمومی</button>
  <div class="lightbox custom-lightbox"><button class="lightbox-close" type="button">بستن</button></div>
</body>
</html>"""
        await fallback.set_content(fallback_html, wait_until="domcontentloaded")
        await fallback.add_script_tag(url=f"{BASE_URL}/akampack/assets/page.js?v=page-isolated-16")
        await fallback.wait_for_function(
            "document.documentElement.dataset.pageInteractionsReady === '1'",
            timeout=10000,
        )
        await fallback.wait_for_function(
            "getComputedStyle(document.querySelector('.custom-lightbox')).visibility === 'hidden'",
            timeout=10000,
        )
        recovered_sources = await fallback.locator(
            ".events-video .video-list video source"
        ).evaluate_all("(nodes) => nodes.map(node => node.getAttribute('src'))")
        assert recovered_sources == [
            "/eraee/img/shahrivar-1403.mp4",
            "/eraee/img/dey-1403.mp4",
        ], f"Stale exhibition sources were not repaired: {recovered_sources}"

        await fallback.locator(".cert-grid figure button").click()
        await fallback.locator(".certificate-lightbox.is-open").wait_for()
        await fallback.keyboard.press("Escape")
        await expect_closed(fallback, ".certificate-lightbox")

        await fallback.locator(".video-play").click()
        await fallback.locator(".video-popup:not(.events-video).is-open").wait_for()
        await fallback.locator(".video-popup:not(.events-video) > button:first-child").click()

        await fallback.locator(".events-list article [data-video-src]").nth(1).click()
        await fallback.locator(".events-video.is-open").wait_for()
        assert await fallback.locator(".events-video .video-list video").count() == 2
        await fallback.keyboard.press("Escape")
        await expect_closed(fallback, ".events-video")

        await fallback.locator("[data-open='.custom-lightbox']").click()
        await fallback.locator(".custom-lightbox.is-open").wait_for()
        await fallback.keyboard.press("Escape")
        await expect_closed(fallback, ".custom-lightbox")
        assert not fallback_errors, f"Fallback page JavaScript errors: {fallback_errors}"

        # Chatbot: verify the launcher, open/close state, responsive styles and focus.
        chatbot = await context.new_page()
        chatbot_errors: list[str] = []
        chatbot.on("pageerror", lambda error: chatbot_errors.append(str(error)))
        await chatbot.set_content("""<!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"></head><body>
<div id="kaveh-chat-root" data-endpoint="/akampack/modules/chatbot/public.php">
  <button type="button" id="kaveh-chat-launcher" aria-label="گفتگو با پشتیبانی" aria-controls="kaveh-chat" aria-expanded="false">چت</button>
  <section id="kaveh-chat" class="closed" role="dialog" aria-modal="false" aria-label="پشتیبانی آنلاین">
    <header id="kaveh-chat-header"><strong>پشتیبانی آنلاین</strong><button type="button" id="kaveh-chat-close" aria-label="بستن">×</button></header>
    <div id="kaveh-chat-body" aria-live="polite"></div>
    <form id="kaveh-chat-user"><input name="name" required><input name="phone" required></form>
    <form id="kaveh-chat-form"><input name="question" required><button type="submit">ارسال</button></form>
  </section>
</div>
</body></html>""")
        css_path = os.path.join(os.path.dirname(__file__), "..", "modules", "chatbot", "style.css")
        with open(css_path, encoding="utf-8") as css_file:
            await chatbot.add_style_tag(content=css_file.read())
        await chatbot.add_script_tag(url=f"{BASE_URL}/akampack/modules/chatbot/script.js")
        await chatbot.wait_for_function(
            "document.getElementById('kaveh-chat-root')?.dataset.chatInitialized === '1'",
            timeout=10000,
        )
        assert await chatbot.locator("#kaveh-chat-root").evaluate(
            "(root) => getComputedStyle(root).getPropertyValue('--chat-blue').trim()"
        ) == "#2f66fd"
        await chatbot.set_viewport_size({"width": 390, "height": 844})
        await chatbot.locator("#kaveh-chat-launcher").click()
        await chatbot.wait_for_function(
            "document.querySelector('#kaveh-chat')?.getAttribute('aria-hidden') === 'false'"
        )
        assert await chatbot.locator("#kaveh-chat-launcher").evaluate("(node) => node.hidden")
        await chatbot.wait_for_function(
            "document.activeElement === document.querySelector('#kaveh-chat-form [name=question]')",
            timeout=2000,
        )
        await chatbot.wait_for_function(
            "getComputedStyle(document.getElementById('kaveh-chat')).transform === 'none'",
            timeout=2000,
        )
        panel_box = await chatbot.locator("#kaveh-chat").bounding_box()
        assert panel_box is not None
        assert panel_box["x"] >= 0 and panel_box["x"] + panel_box["width"] <= 390
        assert panel_box["y"] >= 0 and panel_box["y"] + panel_box["height"] <= 844
        await chatbot.keyboard.press("Escape")
        await chatbot.wait_for_function(
            "document.querySelector('#kaveh-chat')?.getAttribute('aria-hidden') === 'true'"
        )
        await chatbot.locator("#kaveh-chat-launcher").click()
        await chatbot.locator("#kaveh-chat-close").click()
        await chatbot.wait_for_function(
            "document.querySelector('#kaveh-chat')?.getAttribute('aria-hidden') === 'true'"
        )
        assert not await chatbot.locator("#kaveh-chat-launcher").evaluate("(node) => node.hidden")
        assert not chatbot_errors, f"Chatbot JavaScript errors: {chatbot_errors}"

        assert not page_errors, f"Homepage JavaScript errors: {page_errors}"
        assert not page_console_errors, f"Homepage interaction errors: {page_console_errors}"
        await browser.close()


if __name__ == "__main__":
    asyncio.run(main())
