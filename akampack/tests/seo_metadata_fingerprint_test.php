<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/modules/seo/package_service.php';

$source = [
    'title' => 'عنوان فارسی',
    'slug' => 'persian-title',
    'excerpt' => 'خلاصه فارسی',
    'seo_title' => '',
    'seo_description' => '',
    'seo_keyword' => '',
];
$baseline = cms_seo_source_metadata_hash($source);
if (preg_match('/\\A[a-f0-9]{64}\\z/D', $baseline) !== 1) {
    throw new RuntimeException('SEO source metadata fingerprint must be a SHA-256 digest.');
}
foreach (array_keys($source) as $field) {
    $changed = $source;
    $changed[$field] .= '-changed';
    if (hash_equals($baseline, cms_seo_source_metadata_hash($changed))) {
        throw new RuntimeException('Changing ' . $field . ' must invalidate the outstanding SEO package.');
    }
}
$nullValue = $source;
$nullValue['seo_keyword'] = null;
$emptyValue = $source;
$emptyValue['seo_keyword'] = '';
if (!hash_equals(cms_seo_source_metadata_hash($nullValue), cms_seo_source_metadata_hash($emptyValue))) {
    throw new RuntimeException('Null and empty SEO metadata must have the same normalized fingerprint.');
}

echo "SEO metadata fingerprint tests passed.\\n";
