<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../seo/editor_audit.php');
$editorJs = file_get_contents(__DIR__ . '/../admin/assets/seo-audit.js');
$saveEndpoint = file_get_contents(__DIR__ . '/../admin/seo-audit-save.php');
$seoPage = file_get_contents(__DIR__ . '/../admin/seo.php');
if (!is_string($editorJs)) throw new RuntimeException('SEO editor JavaScript could not be read.');
if (!is_string($saveEndpoint)) throw new RuntimeException('SEO editor audit endpoint could not be read.');
if (!is_string($source)) {
    throw new RuntimeException('SEO editor audit source could not be read.');
}
$checks = [
    'UTF-8 keyword validation' => "preg_match('//u', \$keyword) !== 1",
    'Unicode character splitting' => "preg_split('//u', \$keyword, -1, PREG_SPLIT_NO_EMPTY)",
    'character-safe truncation' => "array_slice(\$keywordCharacters, 0, 255)",
    'normalized keyword persistence' => "'keyword' => \$keyword,",
    'audit endpoint loads metadata fingerprint dependency' => str_contains($saveEndpoint, "'/seo/package_service.php'"),
    'page audit accepts every page-only finding emitted by the editor' => str_contains($source, "'slug_alignment'") && str_contains($source, "'keyword_page_title_alignment'") && str_contains($source, "'keyword_seo_title_alignment'") && str_contains($source, "'keyword_meta_alignment'") && str_contains($source, "'featured_image_alt_alignment'") && str_contains($source, "'featured_image_alt_quality'") && str_contains($source, "'featured_image_alt_generic'") && str_contains($source, "'featured_image_alt_redundant'") && str_contains($source, "'featured_image_alt_stuffing'") && str_contains($source, "'page_image_alt_missing'") && !str_contains($source, "'image_alt_missing'") ,
    'legacy byte truncation removed' => !str_contains($source, "substr((string) \$report['keyword'], 0, 255)"),
    'editor internal links compare normalized origin including scheme and effective port' => str_contains($editorJs, 'return linkUrl.origin===baseUrl.origin;') && !str_contains($editorJs, 'linkHost===siteHost'),
    'audit save binds metadata snapshot to the current database revision' => str_contains($source, "$" . "metadataSnapshot") && str_contains($source, "$" . "metadataSnapshot[$" . "field] !== $" . "value"),
    'page editor audits image alt for all page-builder images without scoring page-builder text' => str_contains($editorJs, 'collectPageImages(pageData)') && str_contains($editorJs, "typeof node==='string'") && str_contains($editorJs, 'parseHtml(node,bag)') && str_contains($editorJs, 'nonFeaturedMissingAlt') && str_contains($editorJs, "'page_image_alt_missing'") && str_contains($editorJs, 'source_metadata:') && str_contains($editorJs, "add(!!featuredImage,'medium','featured_image_missing'"),
    'audit editor sends exact SEO metadata snapshot and tracks slug/excerpt edits' => str_contains($editorJs, 'source_metadata:{title:titleInput?.value||\'\',slug:slugInput?.value||\'\',excerpt:excerptInput?.value||\'\'') && str_contains($editorJs, 'initialState.slug') && str_contains($editorJs, 'initialState.excerpt'),
    'featured image is collected exactly once from the page document tree' => str_contains($editorJs, 'collectPageImages(pageData);') && !str_contains($editorJs, "if(pageMode&&data&&typeof data==='object'&&data.featured_image"),
    'page preview keeps the separately stored featured image while refreshing builder images' => str_contains($editorJs, 'const featuredImages=bag.images.filter(img=>img.featured);') && str_contains($editorJs, 'bag.images=featuredImages.concat(previewImages.filter('),
    'SEO dashboard explicitly includes unchecked pages in the table explanation' => is_string($seoPage) && str_contains($seoPage, 'تکمیل، اصلاح یا بررسی') && str_contains($seoPage, "number_format(\$seoCounts['unchecked'])"),
    'audit editor refreshes its saved baseline and public id after AJAX content save before persisting a score-100 audit' => str_contains($editorJs, "document.addEventListener('cms:content-saved'") && str_contains($editorJs, "publicId=detail.publicId") && str_contains($editorJs, "source.value=detail.sourceJson") && str_contains($editorJs, "initialState.source=source?.value||''") && str_contains($editorJs, "lastSavedFingerprint='';") && str_contains($editorJs, 'run();'),
];
foreach ($checks as $label => $needle) {
    $passed = is_bool($needle) ? $needle : str_contains($source, $needle);
    if (!$passed) {
        throw new RuntimeException('SEO editor audit regression: ' . $label);
    }
}
echo "SEO editor audit UTF-8 keyword checks passed.\n";
