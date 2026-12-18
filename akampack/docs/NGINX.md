# راهنمای محافظت Nginx برای نصب CMS

این فایل یک الگوی استقرار است، نه پیکربندی آماده برای کپی بدون بازبینی. مسیرهای واقعی هر سرور، نسخه PHP-FPM، socket، دامنه و محل public root باید توسط مدیر سرور تعیین شوند.

## اصل‌های لازم

- فقط پوشه عمومی برنامه در `root` قرار بگیرد؛ private storage و فایل تنظیمات خارج از document root بمانند.
- فایل‌های مخفی، کد داخلی، مستندات، فایل‌های پشتیبان، خروجی دیتابیس و تنظیمات از HTTP قابل دسترسی نباشند.
- اجرای PHP فقط برای فایل‌های PHP موردنیاز و با مسیر واقعی معتبر انجام شود.
- `cgi.fix_pathinfo=0` در PHP-FPM تنظیم شود.
- HTTPS در production اجباری باشد و هدرهای پراکسی فقط از پراکسی‌های مورداعتماد پذیرفته شوند.
- این الگو جایگزین آزمون روی نسخه واقعی Nginx/PHP-FPM نیست.

## قطعه پیشنهادی داخل server

مقادیر `root`، `server_name` و `fastcgi_pass` را با مقادیر واقعی سرور جایگزین کنید. اگر بسته در ریشه دامنه نیست، locationها را با پیشوند نصب تطبیق دهید.

```nginx
server {
    listen 443 ssl;
    server_name example.com;

    root /var/www/example/public;
    index index.php;

    autoindex off;
    server_tokens off;

    # Hidden files are denied; ACME challenge path is the only exception.
    location ~* (^|/)\.(?!well-known/acme-challenge/) {
        deny all;
    }

    # Never serve configuration, source maps, manifests, dumps or backups.
    location ~* \.(?:env|ini|log|sql|sqlite|db|ya?ml|toml|dist|bak|backup|old|orig|swp|tmp)$ {
        deny all;
    }

    location ~* /(app|storage|private|tests|vendor|docs|database|migrations|\.git|\.github)(/|$) {
        deny all;
    }

    location = /config.php { deny all; }
    location = /installed.lock { deny all; }
    location ~* ^/(?:composer\.(?:json|lock)|phpunit\.xml|Dockerfile|Makefile)$ {
        deny all;
    }

    # Do not execute arbitrary PHP files uploaded or placed in public folders.
    # Extend this allowlist only when a reviewed public PHP endpoint is added.
    location ~ ^/(?:index|search|static|robots|sitemap|admin/index|admin/login|admin/logout|admin/connections|admin/seo|admin/seo-export|admin/seo-import)\.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }

    location ~ \.php(?:$|/) {
        return 404;
    }

    # Generated files are never directly exposed; static.php checks the activation marker and serves them safely.
    location ^~ /published/ { deny all; }

    location / {
        rewrite ^/robots\.txt$ /robots.php last;
        rewrite ^/sitemap\.xml$ /sitemap.php last;
        rewrite ^/blog/?$ /static.php?locale=fa-IR&type=archive last;
        rewrite ^/$ /static.php?locale=fa-IR&type=home last;
        rewrite ^/page/([a-z0-9]+(?:-[a-z0-9]+)*)/?$ /static.php?locale=fa-IR&type=page&slug=$1 last;
        rewrite ^/article/([a-z0-9]+(?:-[a-z0-9]+)*)/?$ /static.php?locale=fa-IR&type=article&slug=$1 last;
        rewrite ^/(?!api(?:/|$))([a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?)/(page|article)/([a-z0-9]+(?:-[a-z0-9]+)*)/?$ /static.php?locale=$1&type=$2&slug=$3 last;
        rewrite ^/(?!api(?:/|$))([a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?)/articles/?$ /static.php?locale=$1&type=archive last;
        rewrite ^/(?!api(?:/|$))([a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?)/?$ /static.php?locale=$1&type=home last;
        try_files $uri $uri/ =404;
    }
}
```

## نکات تطبیق

1. مسیر socket نمونه است؛ آن را از تنظیمات واقعی PHP-FPM بخوانید.
2. مسیرهای فارسی و زبانی از طریق `static.php` به فایل HTML ازپیش‌ساخته می‌رسند؛ این dispatcher بدون bootstrap ماژول نشانگر فعال‌بودن را بررسی می‌کند. نصب در زیرمسیر باید با `base_path` تنظیم‌شده در config و همین پیشوند در Nginx آزموده شود.
3. اگر مسیرهای admin در آینده endpointهای PHP دیگری پیدا کردند، فقط همان endpointهای بررسی‌شده به allowlist افزوده شوند؛ بازکردن عمومی تمام فایل‌های `.php` توصیه نمی‌شود.
4. مسیر `/.well-known/acme-challenge/` فقط برای اعتبارسنجی گواهی است و نباید به‌عنوان مسیر عمومی فایل‌های دیگر استفاده شود.
5. محدودیت‌های Nginx با `.htaccess` اعمال نمی‌شوند. نصب روی Nginx باید این قواعد را در سطح virtual host داشته باشد.
6. بعد از هر تغییر، `nginx -t` و آزمون HTTP برای فایل‌های مجاز و غیرمجاز اجرا شود.

## آزمون‌های ضروری قبل از انتشار

- درخواست مستقیم به `/config.php`، `/installed.lock`، `/app/auth.php` و فایل‌های داخل `/docs/` باید رد شود.
- فایل‌های dotfile، dump دیتابیس، log و backup نباید پاسخ محتوایی بدهند.
- `/robots.txt` و `/sitemap.xml` باید از endpointهای مشخص‌شده پاسخ معتبر بگیرند؛ هیچ PHP دیگری نباید به‌صورت عمومی اجرا شود.
- مسیرهای login، admin و logout باید فقط از endpointهای مشخص‌شده عبور کنند.
- فایل PHP دلخواه در پوشه عمومی نباید اجرا شود.
- نصب در ریشه دامنه و زیرمسیر، پس از تنظیم دقیق locationها، جداگانه آزموده شود.
- HTTPS، کوکی Secure، خطاهای PHP-FPM و لاگ‌های Nginx بررسی شوند.

**وضعیت:** این سند الگوی سخت‌سازی است. تا زمانی که روی سرور واقعی اجرا و آزمون نشده، پشتیبانی عملیاتی Nginx تأییدشده محسوب نمی‌شود.


## خروجی HTML ماژول چندزبانه

ماژول چندزبانه فایل‌های HTML منتشرشده را در پوشه عمومی `published/<locale>/...` می‌سازد. اگر ماژول فعال است، قواعد زیر باید در مسیر عمومی اعمال شوند و درخواست‌های PHP دلخواه همچنان بسته بمانند:

- مسیرهای فارسی `/page/<slug>/` و `/article/<slug>/` و مسیرهای زبانی `/<locale>/page/<slug>/` و `/<locale>/article/<slug>/` از طریق `static.php` به HTML ازپیش‌ساخته می‌رسند؛ در نبود خروجی فارسی، renderer فعلی fallback می‌شود.
- `/<locale>/articles/` و `/<locale>/` به آرشیو HTML همان زبان می‌رسند؛ جست‌وجو، فیلتر دسته‌بندی و صفحه‌بندی SQL از endpoint محدود `/search.php` انجام می‌شود.
- مسیر `published/` مستقیماً از HTTP مسدود است؛ dispatcher فایل را از دیسک می‌خواند و ارسال می‌کند. اجرای PHP در آن مجاز نیست.
- پس از تغییر ترجمه مشترک منو/فوتر، صف بازسازی باید توسط worker CLI پردازش شود؛ برای نمونه `php bin/multilingual.php --limit=20`.
