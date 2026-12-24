# استانداردهای تولید محتوای Kaveh AI

این سند قواعد مشترک تولید محتوا در Kaveh AI را مشخص می‌کند. برای درک هدف محصول و مسیر کامل کاربر، ابتدا سند `00-PRODUCT-GOALS-AND-END-TO-END-WORKFLOW.md` را بخوانید؛ این سند بر جزئیات کیفیت متن، تصویر و محتوای شبکه‌های اجتماعی تمرکز دارد.

## منبع حقیقت و پیوستگی محتوا

اطلاعات تأییدشده پروفایل کسب‌وکار، دانش و اسناد همان کاربر منبع اصلی شناخت برند و محصولات هستند. موضوع و عنوان انتخاب‌شده، محدوده مقاله را تعیین می‌کنند. مقاله نهایی منبع اصلی کپشن‌ها و نسخه‌های شبکه اجتماعی است. هیچ مرحله‌ای نباید اطلاعات تأییدنشده یا ادعای تازه‌ای را بدون منبع وارد خروجی کند.

## Source of truth
- Finish the complete WordPress article first.
- Generate every social caption from that exact article title and final article text.
- Social posts are short teasers of the same article, never independently invented posts.
- Keep facts, subject, and advice consistent across channels.

## Writing quality
- Write naturally in the configured language, like a skilled human educator.
- Teach something useful, use specific examples and practical advice, and make the reader want to continue learning.
- Avoid robotic phrasing, repeated filler introductions, generic AI-sounding conclusions, keyword stuffing, exaggerated promises, and unsupported claims.
- Vary article titles, angles, examples, hooks, sentence structures, and captions. Check existing content to avoid duplicate topics and search intent.

## One generated image, multiple formats
- Generate one master image per article; do not generate a second image just for Instagram.
- Compose the image with the full subject and important details inside a central safe area, with generous margins.
- Derive channel-specific formats from the same master image using local resizing/cropping:
  - Instagram portrait: 4:5.
  - WordPress featured image: square 1:1.
  - Image inside the WordPress article: landscape 16:9.
- Prefer preserving the whole subject. For landscape format, extend the background when necessary rather than cutting off meaningful parts.
- Resizing and format conversion should not call an image-generation API.

## Social captions and links
- Aim for approximately 35–55 words before hashtags, normally 1–3 short sentences.
- Open with a compelling, specific hook and a useful insight from the article.
- Add one short call to action, then place the exact public article URL immediately below it. Avoid extra explanatory lines around the link.
- Use 3–6 unique, relevant hashtags per post. Vary both the number and selection, mixing article-specific tags with the website's subject area.
- Never publish a local-only article URL such as localhost to social platforms.

## Current implementation scope
- The shared-image workflow currently covers WordPress and Instagram.
- Any future social-channel integration should reuse the same article text and master image, then create only channel-specific text/format variants.
