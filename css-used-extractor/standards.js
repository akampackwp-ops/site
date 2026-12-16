/* Canonical AkamPack coding profile. Keep shared CSS and RTL overrides as separate outputs. */
window.AKAMPACK_STANDARDS = Object.freeze({
  id: "akampack-web",
  version: "1.1.0",
  label: "استاندارد اصلی توسعه وب آکام‌پک",
  sourceFiles: [
    "theme/style.css",
    "theme/rtl.css",
    "theme/script.js",
    "documents/website-development/DEVELOPMENT_STANDARDS.md",
    "documents/user-preferences/WEB_DEVELOPMENT_PREFERENCES.md",
    "documents/akam/website-development/AKAM_SITE_DESIGN_RULES.md",
    "documents/akam/website-development/DESIGN_SYSTEM_MULTILINGUAL.md",
    "documents/akam/website-development/SECTION_LIBRARY_AND_FUTURE_PAGE_BUILDER_PLAN.md"
  ],
  referenceSnapshot: {
    "theme/style.css": "cf2c4e04bbf3272057b71482034e2b94705bbd36",
    "theme/rtl.css": "8144bb348cbfecad1a4f2fdfade46287378abc89",
    "theme/script.js": "395d574bc33126f41d7e906a6873a3bb957b82b2"
  },
  outputFiles: {
    html: "صفحه HTML",
    sharedCss: "theme/style.css",
    rtlCss: "theme/rtl.css",
    javascript: "theme/script.js"
  },
  cssArchitecture: {
    shared: "تمام قواعد عمومی، پایه، کامپوننت‌ها، رنگ، تایپوگرافی و responsive مشترک فقط در style.css قرار می‌گیرند.",
    rtl: "فقط تفاوت واقعی زبان فارسی/عربی، جهت، ترتیب، موقعیت کنترل‌ها و اصلاحات مختص RTL در rtl.css قرار می‌گیرند.",
    neverMergeRtlIntoShared: true,
    rtlMustRemainSeparate: true,
    loadOrder: ["style.css", "rtl.css"],
    sharedReference: "theme/style.css",
    rtlReference: "theme/rtl.css"
  },
  fontPolicy: {
    primaryPersianFont: "Dana",
    preserveExistingDanaWeights: [100, 200, 250, 300, 400, 500, 600, 700, 800, 900],
    currentReferenceLocation: "theme/style.css",
    doNotDuplicateFontFacesInRtlCss: true
  },
  accessibility: [
    "برای دکمه داخل فرم type صریح تعیین کن.",
    "برای target=_blank از rel=noopener noreferrer استفاده کن.",
    "تصویر محتوایی alt معنادار و تصویر تزئینی alt خالی داشته باشد.",
    "فیلدهای فرم باید label واقعی یا نام دسترس‌پذیر معتبر داشته باشند.",
    "tabindex مثبت استفاده نکن؛ ترتیب طبیعی DOM را حفظ کن.",
    "ارجاع‌های aria-labelledby، aria-describedby و aria-controls باید به ID یکتا و موجود برسند.",
    "ویژگی‌های aria-label، aria-hidden، aria-modal و role فقط وقتی نگه داشته شوند که نام دسترس‌پذیر، پنهان‌سازی تزئینی، مودال واقعی یا نقش سفارشی را تأمین کنند.",
    "aria-label تکراری با متن قابل مشاهده، aria-hidden=false، aria-modal=false و role تکراری با semantics بومی تگ، در صورت نبود ارجاع CSS/JS پیشنهاد حذف شوند.",
    "aria-hidden=true روی SVG/آیکون تزئینی و aria-label ضروری کنترل بدون متن نباید حذف شوند.",
    "role=button روی div یا role=dialog روی عنصر سفارشی ممکن است ضروری باشد؛ بدون جایگزین native حذف نشود.",
    "aria-hidden نباید کنترل فوکوس‌پذیر فعال در خود داشته باشد.",
    "فوکوس صفحه‌کلید باید واضح و با focus-visible قابل مشاهده باشد.",
    "کنتراست متن معمولی با پس‌زمینه حداقل 4.5:1 باشد.",
    "حرکت با prefers-reduced-motion کاهش یابد؛ autoplay اجباری در این حالت اجرا نشود.",
    "زوم کاربر را با maximum-scale یا user-scalable=no محدود نکن."
  ],
  performance: [
    "CSS عمومی و JavaScript مشترک فقط در فایل‌های مرکزی تعریف شوند؛ asset صفحه‌محور یا وابستگی غیرضروری اضافه نشود.",
    "تصاویر width/height یا aspect-ratio رزرو‌شده داشته باشند؛ lazy loading فقط برای رسانه غیرحیاتی باشد.",
    "گریدها از minmax(0,1fr) یا auto-fit/minmax استفاده کنند و فرزندان امکان کوچک‌شدن داشته باشند.",
    "جدول عریض در wrapper مستقل اسکرول شود؛ viewport افقی سرریز نکند.",
    "هسته JS سبک، idempotent و مقاوم به markup ناقص باشد.",
    "آزمون ایستا، ساختاری، مرورگر واقعی و عملکرد جداگانه گزارش شوند."
  ],
  javascriptArchitecture: {
    singleSharedFile: "theme/script.js",
    behaviorOnly: true,
    noLayoutOnlyScripts: true,
    idempotentInitialization: true,
    guardMissingMarkup: true,
    avoidDuplicateListeners: true
  },
  html: [
    "از تگ معنایی مناسب استفاده کن؛ کلاس هم‌نام تگ مانند section.section را بی‌دلیل تکرار نکن.",
    "کلاس فقط وقتی بماند که نقش، رفتار یا تفاوت واقعی مستقلی داشته باشد.",
    "کلاس یکسان روی فرزندان هم‌نوع و هم‌رفتار را در صورت امکان به selector والد منتقل کن؛ مانند tr.test td به‌جای td.row.",
    "نام کلاس باید عمومی، کوتاه، معنادار و مستقل از برند، شخص، صفحه، عکس و متن محتوا باشد.",
    "نوع کامپوننت را از کارکرد بگیر؛ variant/modifier و داده محتوا را از نوع پایه جدا نگه دار.",
    "برای تفاوت جزئی از کلاس پایه و modifier استفاده کن؛ کامپوننت مشابه را با کلاس و CSS تکراری نساز.",
    "body و main کلاس نام صفحه مانند home-page یا product-page نگیرند.",
    "برای section به‌صورت پیش‌فرض id نساز؛ فقط برای لینک مستقیم، اسکرول هدفمند یا اتصال واقعی JavaScript.",
    "استایل inline نساز؛ استایل را در CSS مرکزی و کلاس مناسب قرار بده.",
    "iframe نساز مگر استثنای صریح و مستند وجود داشته باشد.",
    "ساختار HTML فشرده اما خوانا، دارای تورفتگی و بدون خط‌های خالی غیرضروری باشد.",
    "محتوا، تصاویر، alt، لینک‌ها، ترتیب و رفتار موجود هنگام پاک‌سازی حفظ شوند."
  ],
  css: [
    "تمام CSS عمومی و مشترک در یک فایل theme/style.css نگهداری شود.",
    "قواعد RTL هرگز با CSS عمومی ادغام یا در style.css کپی نشوند؛ خروجی RTL فقط در theme/rtl.css باشد.",
    "پیش از ساخت کلاس یا rule جدید، کلاس‌ها، توکن‌ها و کامپوننت‌های موجود در style.css بررسی شوند.",
    "قواعد تکراری در یک context، selector، specificity و media condition یکسان ادغام شوند؛ تفاوت cascade یا breakpoint حذف نشود.",
    "Declarationهای مشترک در selectorهای متوالی و هم‌specificity به یک selector group تبدیل شوند و declarationهای متفاوت جدا بمانند.",
    "برای کامپوننت‌های هم‌ساختار با کلاس پایه مشترک، تفاوت مقادیر با modifierهای معنادار مانند with100 و with150 تعریف شود؛ HTML و CSS باید هم‌زمان پیشنهاد شوند.",
    "تبدیل کلاس‌های مستقل به کلاس پایه و modifier فقط وقتی پیشنهاد شود که عناصر HTML تگ یکسان و کلاس پایه مشترک داشته باشند؛ نام و نقش کامپوننت حدس زده نشود.",
    "از :scope و @scope استفاده نشود.",
    "letter-spacing در پروژه استفاده نشود.",
    "ویژگی‌های منطقی مانند margin-inline، padding-inline، inset-inline و text-align:start بر left/right و جهت فیزیکی ترجیح دارند.",
    "از متغیرهای CSS موجود و توکن‌های مشترک استفاده کن؛ رنگ و فاصله نزدیک را بی‌دلیل دوباره تعریف نکن.",
    "از نام برند یا شخص در class، selector، id، custom property و data attribute استفاده نکن.",
    "از کلاس‌های شماره‌دار/موقت و پیشوندهایی مانند c1-، p70-، b19-، s31-، temp- و test- در کد تولیدی استفاده نکن.",
    "کلاس عمومی را با تگ یا wrapper غیرضروری دوباره محدود نکن؛ specificity را بی‌دلیل افزایش نده.",
    "از !important فقط در ضرورت اثبات‌شده استفاده کن.",
    "از inline style، gradient سیاه سنگین، رنگ زرد/طلایی و letter-spacing استفاده نکن.",
    "فونت پروژه Dana است؛ فونت یا وزن جدید بدون دلیل و دارایی تأییدشده اضافه نکن.",
    "تیترها و متن‌ها فشرده و خوانا باشند؛ H1 در حدود 29px به‌عنوان راهنمای پایه، نه مقدار اجباری تمام صفحات.",
    "عرض محتوای معمول در حدود 1240px و پس‌زمینه‌های سکشن می‌توانند تمام‌عرض باشند.",
    "هر سکشن به‌صورت پیش‌فرض روشن است؛ حالت تیره با modifier عمومی dark فعال می‌شود و در کلاس اختصاصی سکشن پنهان نمی‌شود.",
    "گریدها از minmax(0,1fr) یا auto-fit/minmax استفاده کنند و فرزندان grid/flex امکان کوچک‌شدن داشته باشند.",
    "جدول عریض فقط در wrapper خودش اسکرول افقی بگیرد؛ نه کل صفحه.",
    "کنترل لمسی حدود 44px هدف داشته باشد؛ responsive واقعی از 320px تا 4K بررسی شود.",
    "prefers-reduced-motion، focus-visible، کنتراست، زوم و safe-area رعایت شوند.",
    "از قواعد، selectorها و media queryهای تکراری یا CSS بدون مصرف پرهیز کن."
  ],
  rtl: [
    "HTML فارسی باید lang=fa و dir=rtl داشته باشد؛ جهت را در محدوده زبان تعیین کن، نه با تحمیل به تمام سایت.",
    "rtl.css فقط برای تفاوت‌های واقعی RTL است؛ قواعد عمومی و پایه باید در style.css بمانند.",
    "rtl.css بعد از style.css بارگذاری شود.",
    "قواعد ضروری RTL حتی اگر از نظر selector به style.css شباهت دارند حذف نشوند، اگر تفاوت جهت، ترتیب، موقعیت، حرکت یا safe-area دارند.",
    "فونت Dana و تنظیمات فارسی فقط در محدوده زبان فارسی اعمال شوند؛ وزن‌ها و فایل‌های فونت مرجع بدون بررسی حذف نشوند.",
    "منوی موبایل، کنترل‌های ویدئو/لایت‌باکس، ترتیب انیمیشن و اجزای جهت‌دار باید جداگانه در RTL بررسی شوند.",
    "قواعد RTL را به style.css منتقل نکن و rtl.css را با style.css ادغام نکن."
  ],
  javascript: [
    "JavaScript مشترک فقط در theme/script.js نگهداری شود.",
    "JS فقط رفتار واقعی و تعاملی را مدیریت کند؛ برای چیدمان صرف یا محتوای ثابت JS نساز.",
    "راه‌اندازی باید idempotent باشد و اجرای دوباره listener یا رفتار را تکثیر نکند.",
    "نبودن یک جزء در صفحه نباید باعث خطای سراسری شود؛ پیش از دسترسی، وجود markup بررسی شود.",
    "از queryهای DOM و listenerهای تکراری، متغیرها و توابع بلااستفاده پرهیز کن.",
    "کلاس‌هایی که JS تولید یا تغییر می‌دهد باید در HTML/CSS قابل ردیابی باشند؛ نام‌های موقت و وابسته به صفحه نساز.",
    "Escape، بازگشت فوکوس، صفحه‌کلید، تغییر اندازه و prefers-reduced-motion متناسب با رفتار کنترل رعایت شوند."
  ],
  checks: {
    forbidScope: true,
    forbidLetterSpacing: true,
    forbidInlineStyles: true,
    forbidIframes: true,
    forbidBrandNamesInCodeIdentifiers: true,
    forbidNumberedOrTemporaryClasses: true,
    flagPageClassesOnBodyMain: true,
    flagRedundantTagClasses: true,
    flagRepeatedChildClasses: true,
    flagUnusedSectionIds: true,
    flagPhysicalDirectionalProperties: true,
    requireSeparateRtlCss: true,
    forbidRtlRulesInSharedCss: true,
    flagCommonRulesInRtlCss: true,
    flagRedundantAriaAttributes: true,
    flagNativeRedundantRoles: true,
    factorSharedCssDeclarations: true,
    suggestValueModifiers: true
  },
  responsiveWidths: [320, 360, 390, 430, 768, 1024, 1280, 1440, 1920, 2560, 3840],
  referenceTokens: {
    colors: ["#174d75", "#2d2d2d", "#0d3765", "#081b2d", "#ebf2fb", "#ffffff", "#dce8f1"],
    fonts: ["Dana", "system-ui", "-apple-system", "Segoe UI", "Arial", "sans-serif"],
    customPropertyValues: {
      "--story-line": "#294257", "--story-blue": "#28749b", "--story-paper": "#eef0ef",
      "--profile-blue": "#28749b", "--profile-line": "#294257", "--p9-pale": "#eff6fa",
      "--blue": "#174d75", "--ink": "#2d2d2d", "--section-dark-bg": "#0d3765",
      "--section-dark-bg2": "#081b2d", "--section-light-bg": "#ebf2fb",
      "--section-dark-text": "#ffffff", "--section-dark-muted": "#dce8f1",
      "--section-dark-surface": "#1d4b7d", "--n23-ink": "#142b47",
      "--contact-tiles-blue": "#28749b", "--contact-tiles-line": "#cbd8df"
    },
    customProperties: [
      "--story-line", "--story-blue", "--story-paper", "--profile-blue", "--profile-line",
      "--p9-pale", "--blue", "--ink", "--section-dark-bg", "--section-dark-bg2",
      "--section-light-bg", "--section-dark-text", "--section-dark-muted", "--section-dark-surface",
      "--n23-ink", "--contact-tiles-blue", "--contact-tiles-line"
    ]
  },
  safety: {
    noAutomaticDeletion: true,
    ariaDeletionRequiresVerifiedRedundancy: true,
    noAutomaticSelectorRewrite: true,
    specificityMustBeReviewed: true,
    runtimeAndVisualTestsMustBeReportedSeparately: true
  }
});
