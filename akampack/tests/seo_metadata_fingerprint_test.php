<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/seo/order-chatgpt.php';

$source = [
    'title' => 'عنوان فارسی',
    'slug' => 'persian-title',
    'excerpt' => 'خلاصه فارسی',
    'seo_title' => '',
    'seo_description' => '',
    'seo_keyword' => '',
];
$baseline = cms_seo_source_metadata_hash($source);
if (cms_seo_order_remote_presence(['order_id' => 'seo-local-only']) !== false
    || cms_seo_order_remote_presence(['github_commit' => str_repeat('a', 40)]) !== true
    || cms_seo_order_remote_presence(['github_commit' => 'not-a-commit']) !== false) {
    throw new RuntimeException('SEO order publication must require a verified GitHub commit or exact remote record.');
}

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
$unsentPageOrder = [
    'content_id' => 'page-001',
    'automation_key' => 'seo:page-001:fingerprint',
    'status' => 'queued',
    'local_outbox' => true,
];
$sentPageOrder = $unsentPageOrder;
$sentPageOrder['status'] = 'pending';
$processingPageOrder = $unsentPageOrder;
$processingPageOrder['status'] = 'processing';
$withoutOutboxPageOrder = $unsentPageOrder;
$withoutOutboxPageOrder['local_outbox'] = false;
if (!cms_seo_page_order_is_superseded_candidate($unsentPageOrder, 'page-001')
    || cms_seo_page_order_is_superseded_candidate($unsentPageOrder, 'page-002')
    || cms_seo_page_order_is_superseded_candidate($sentPageOrder, 'page-001')
    || cms_seo_page_order_is_superseded_candidate($processingPageOrder, 'page-001')
    || cms_seo_page_order_is_superseded_candidate($withoutOutboxPageOrder, 'page-001')) {
    throw new RuntimeException('Only matching, unsent automatic page SEO orders may be superseded after metadata completion.');
}
$assertPageOrder = static function (array $content, bool $expected, string $label): void {
    $actual = cms_seo_page_needs_auto_order($content);
    if ($actual !== $expected) {
        throw new RuntimeException('Automatic page SEO order eligibility failed: ' . $label);
    }
};
$completePage = ['seo_title' => 'عنوان', 'seo_description' => 'توضیحات', 'seo_keyword' => 'کلیدواژه'];
$assertPageOrder($completePage, false, 'a page with all three SEO fields must not create an order');
$assertPageOrder(['seo_title' => '', 'seo_description' => 'توضیح', 'seo_keyword' => 'کلیدواژه'], true, 'missing SEO title requires an order');
$assertPageOrder(['seo_title' => 'عنوان', 'seo_description' => '', 'seo_keyword' => 'کلیدواژه'], true, 'missing SEO description requires an order');
$assertPageOrder(['seo_title' => 'عنوان', 'seo_description' => 'توضیح', 'seo_keyword' => ''], true, 'missing SEO keyword requires an order');
$assertPageOrder(['seo_title' => "  ", 'seo_description' => 'توضیح', 'seo_keyword' => 'کلیدواژه'], true, 'whitespace-only metadata is missing');
if (cms_seo_metadata_value_is_present("\u{00A0}") || cms_seo_metadata_value_is_present("\u{2003}")) {
    throw new RuntimeException('Unicode whitespace-only SEO metadata must be treated as missing.');
}
if (!cms_seo_page_needs_auto_order(['seo_title' => "\u{00A0}", 'seo_description' => 'توضیح', 'seo_keyword' => 'کلیدواژه'])) {
    throw new RuntimeException('Unicode whitespace-only page SEO metadata must create an automatic order.');
}
$completePageForCategory = ['content_type' => 'page', 'seo_title' => 'عنوان', 'seo_description' => 'توضیح', 'seo_keyword' => 'کلیدواژه'];
$goodPageAudit = [
    'status' => 'clear',
    'score' => 100,
    'findings' => [],
    'metrics' => ['featured_image' => true, 'missing_alt_count' => 0],
];
$missingAltPageAudit = [
    'status' => 'pending',
    'score' => 90,
    'findings' => [['code' => 'featured_image_alt_missing']],
    'metrics' => ['featured_image' => true, 'missing_alt_count' => 1],
];
$missingFeaturedPageAudit = [
    'status' => 'pending',
    'score' => 90,
    'findings' => [['code' => 'featured_image_missing']],
    'metrics' => ['featured_image' => false, 'missing_alt_count' => 0],
];
$inconsistentAltPageAudit = $goodPageAudit;
$inconsistentAltPageAudit['metrics']['missing_alt_count'] = 1;
if (cms_seo_content_category($completePageForCategory, null, false) !== 'unchecked'
    || cms_seo_content_category($completePageForCategory, ['status' => 'pending', 'score' => 0, 'findings' => []], false) !== 'unchecked'
    || cms_seo_content_category($completePageForCategory, ['status' => 'clear', 'score' => 100, 'findings' => []], true) !== 'unchecked'
    || cms_seo_content_category($completePageForCategory, $goodPageAudit, true) !== 'good'
    || cms_seo_content_category($completePageForCategory, $missingAltPageAudit, true) !== 'correction'
    || cms_seo_content_category($completePageForCategory, $missingFeaturedPageAudit, true) !== 'correction'
    || cms_seo_content_category($completePageForCategory, $inconsistentAltPageAudit, true) !== 'correction') {
    throw new RuntimeException('A page is good only after current metadata, featured-image and alt evidence is verified; missing evidence is unchecked.');
}
$incompletePageForCategory = $completePageForCategory;
$incompletePageForCategory['seo_description'] = '';
if (cms_seo_content_category($incompletePageForCategory, null, false) !== 'weak') {
    throw new RuntimeException('A page with missing SEO metadata must remain in the SEO issue list.');
}
$completeArticle = ['content_type' => 'article', 'seo_title' => 'عنوان', 'seo_description' => 'توضیح', 'seo_keyword' => 'کلیدواژه'];
if (cms_seo_content_category($completeArticle, null, false) !== 'correction') {
    throw new RuntimeException('An article without a current full SEO audit must not be classified as good.');
}
$currentArticleAudit = ['status' => 'clear', 'score' => 90, 'findings' => []];
if (cms_seo_content_category($completeArticle, $currentArticleAudit, true) !== 'good') {
    throw new RuntimeException('A fully audited article with no findings and a strong score may be classified as good.');
}
$adminSource = (string) file_get_contents(dirname(__DIR__) . '/admin/seo.php');
if (!str_contains($adminSource, "$" . "seoPendingPageCount < 1 ? ' disabled' : ''")
    || !str_contains($adminSource, "'unchecked' => 0")
    || !str_contains($adminSource, "$" . "seoCounts['unchecked']")) {
    throw new RuntimeException('The page SEO dashboard must keep unchecked audits separate from good pages and disable empty order actions.');
}

$nullValue = $source;
$nullValue['seo_keyword'] = null;
$emptyValue = $source;
$emptyValue['seo_keyword'] = '';
if (!hash_equals(cms_seo_source_metadata_hash($nullValue), cms_seo_source_metadata_hash($emptyValue))) {
    throw new RuntimeException('Null and empty SEO metadata must have the same normalized fingerprint.');
}

echo "SEO metadata fingerprint tests passed.\\n";
