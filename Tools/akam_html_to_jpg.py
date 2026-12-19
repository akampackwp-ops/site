"""
AkamPack HTML -> JPG batch exporter
Run this script from the repository root (the folder that contains theme/).
Exports every theme/*.html page as a full-page JPG at 1440px width.
"""

import asyncio
import re
from pathlib import Path
from playwright.async_api import async_playwright

ROOT = Path.cwd()
THEME_DIR = ROOT / "theme"
OUTPUT_DIR = ROOT / "theme-jpg"
VIEWPORT_WIDTH = 1440
VIEWPORT_HEIGHT = 1000
JPEG_QUALITY = 90

def sort_key(path: Path):
    match = re.match(r"^(\d+)", path.stem)
    return (0, int(match.group(1)), path.name.lower()) if match else (1, 0, path.name.lower())

async def main():
    if not THEME_DIR.is_dir():
        print("خطا: پوشه theme پیدا نشد.")
        print("این فایل را در ریشه مخزن اجرا کنید؛ همان پوشه‌ای که theme داخل آن است.")
        return

    pages = sorted(THEME_DIR.glob("*.html"), key=sort_key)
    if not pages:
        print("هیچ فایل HTML در پوشه theme پیدا نشد.")
        return

    OUTPUT_DIR.mkdir(exist_ok=True)

    async with async_playwright() as p:
        # Use the already-installed Google Chrome; avoids downloading Playwright's bundled Chromium.
        browser = await p.chromium.launch(channel="chrome")
        page = await browser.new_page(
            viewport={"width": VIEWPORT_WIDTH, "height": VIEWPORT_HEIGHT},
            device_scale_factor=1,
        )

        total = len(pages)
        for index, html_file in enumerate(pages, 1):
            output_file = OUTPUT_DIR / f"{html_file.stem}.jpg"
            try:
                await page.goto(html_file.resolve().as_uri(),
                                wait_until="domcontentloaded",
                                timeout=45000)

                # Make native lazy-loaded images load before capturing the full page.
                await page.evaluate("""
                    () => {
                      document.querySelectorAll('img[loading="lazy"]').forEach(img => {
                        img.loading = 'eager';
                      });
                    }
                """)

                # Scroll through the page to trigger lazy images and scroll-based sections.
                height = await page.evaluate(
                    "() => Math.max(document.body.scrollHeight, document.documentElement.scrollHeight)"
                )
                for y in range(0, max(height, 1), 850):
                    await page.evaluate("(y) => window.scrollTo(0, y)", y)
                    await page.wait_for_timeout(100)

                await page.evaluate("() => window.scrollTo(0, 0)")
                await page.wait_for_timeout(700)

                # Wait for available web fonts and image decoding (failed external assets won't stop export).
                await page.evaluate("""
                    async () => {
                      if (document.fonts && document.fonts.ready) {
                        await Promise.race([
                          document.fonts.ready,
                          new Promise(resolve => setTimeout(resolve, 2500))
                        ]);
                      }
                      const imgs = Array.from(document.images);
                      await Promise.all(imgs.map(img => {
                        if (img.complete) return Promise.resolve();
                        return new Promise(resolve => {
                          img.addEventListener('load', resolve, {once:true});
                          img.addEventListener('error', resolve, {once:true});
                          setTimeout(resolve, 4000);
                        });
                      }));
                    }
                """)

                await page.screenshot(
                    path=str(output_file),
                    type="jpeg",
                    quality=JPEG_QUALITY,
                    full_page=True,
                    animations="disabled",
                )
                print(f"[{index}/{total}] OK  {html_file.name} -> {output_file.name}")
            except Exception as exc:
                print(f"[{index}/{total}] ERROR {html_file.name}: {exc}")

        await browser.close()

    print(f"تمام شد. خروجی‌ها در این پوشه هستند:\n{OUTPUT_DIR}")

if __name__ == "__main__":
    asyncio.run(main())
