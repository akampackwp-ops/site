<?php
declare(strict_types=1);

function cms_multilingual_locale_is_valid_target(string $locale): bool
{
    return $locale !== 'fa'
        && preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) === 1;
}

function cms_multilingual_locale_direction(string $locale): string
{
    $language = strtolower(explode('-', $locale, 2)[0]);
    return in_array($language, ['ar', 'fa', 'he', 'ur', 'ps', 'sd', 'ug', 'yi'], true) ? 'rtl' : 'ltr';
}

/**
 * Reconcile section records without touching files or persistence.
 *
 * A translated section is reusable only when its approved source fingerprint
 * exactly matches the current Persian section. Any changed/new section is
 * returned as Persian source HTML and marked pending. Removed source sections
 * are omitted. Callers must validate the final HTML and publish atomically.
 *
 * @param list<array{id:string,html:string,source_hash:string}> $sourceSections
 * @param list<array{id:string,html:string}> $targetSections
 * @param array<string,string> $approvedSourceHashes section ID => approved source SHA-256
 * @return array{sections:list<array{id:string,html:string,status:string}>,pending_section_ids:list<string>,preserved_section_ids:list<string>}
 */
function cms_multilingual_reconcile_section_records(
    array $sourceSections,
    array $targetSections,
    array $approvedSourceHashes
): array {
    $sourceById = [];
    foreach ($sourceSections as $section) {
        if (!is_array($section)
            || !is_string($section['id'] ?? null)
            || preg_match('/\\A[A-Za-z0-9][A-Za-z0-9_-]{0,79}\\z/D', $section['id']) !== 1
            || !is_string($section['html'] ?? null) || $section['html'] === ''
            || !is_string($section['source_hash'] ?? null)
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $section['source_hash']) !== 1
            || isset($sourceById[$section['id']])) {
            throw new InvalidArgumentException('شناسه، HTML یا fingerprint سکشن مبدأ معتبر یا یکتا نیست.');
        }
        $sourceById[$section['id']] = $section;
    }

    $targetById = [];
    foreach ($targetSections as $section) {
        if (!is_array($section)
            || !is_string($section['id'] ?? null)
            || preg_match('/\\A[A-Za-z0-9][A-Za-z0-9_-]{0,79}\\z/D', $section['id']) !== 1
            || !is_string($section['html'] ?? null) || $section['html'] === ''
            || isset($targetById[$section['id']])) {
            throw new InvalidArgumentException('شناسه یا HTML سکشن مقصد معتبر یا یکتا نیست.');
        }
        $targetById[$section['id']] = $section['html'];
    }

    foreach ($approvedSourceHashes as $sectionId => $sourceHash) {
        if (!is_string($sectionId)
            || preg_match('/\\A[A-Za-z0-9][A-Za-z0-9_-]{0,79}\\z/D', $sectionId) !== 1
            || !is_string($sourceHash)
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $sourceHash) !== 1) {
            throw new InvalidArgumentException('حافظه تأییدشده سکشن معتبر نیست.');
        }
    }

    $merged = [];
    $pending = [];
    $preserved = [];
    foreach ($sourceById as $sectionId => $source) {
        $approvedHash = $approvedSourceHashes[$sectionId] ?? null;
        if (is_string($approvedHash)
            && hash_equals($source['source_hash'], $approvedHash)
            && isset($targetById[$sectionId])) {
            $merged[] = ['id' => $sectionId, 'html' => $targetById[$sectionId], 'status' => 'approved'];
            $preserved[] = $sectionId;
            continue;
        }
        $merged[] = ['id' => $sectionId, 'html' => $source['html'], 'status' => 'pending'];
        $pending[] = $sectionId;
    }

    return [
        'sections' => $merged,
        'pending_section_ids' => $pending,
        'preserved_section_ids' => $preserved,
    ];
}

/** Verify a fragment contains exactly one section identity and no nested section IDs. */
function cms_multilingual_section_html_has_identity(string $html, string $sectionId): bool
{
    if (!class_exists(DOMDocument::class) || preg_match('//u', $html) !== 1) return false;
    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument('1.0', 'UTF-8');
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8">' . $html,
            LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        if (!$loaded) return false;
        $matches = 0;
        foreach ($document->getElementsByTagName('*') as $element) {
            if (!$element->hasAttribute('data-page-section-id')) continue;
            if ($element->getAttribute('data-page-section-id') !== $sectionId) return false;
            $matches++;
        }
        return $matches === 1;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/**
 * Record a source revision as pending without overwriting an existing approved revision.
 * Hashes are calculated from the exact serialized section HTML supplied by the extractor.
 */
function cms_multilingual_section_memory_record_source_sections(
    PDO $pdo,
    string $sourceContentId,
    string $locale,
    array $sourceSections
): int {
    if (!function_exists('cms_content_json_id_is_valid')
        || !cms_content_json_id_is_valid($sourceContentId)
        || preg_match('/\\A[a-z]{2}(?:-[A-Z]{2})?\\z/D', $locale) !== 1
        || $locale === 'fa') {
        throw new InvalidArgumentException('شناسه محتوا یا زبان حافظه سکشن معتبر نیست.');
    }
    $insert = $pdo->prepare(
        "INSERT IGNORE INTO mod_multilingual_section_memory
            (source_content_id, locale, section_id, source_hash, source_html, status)
         VALUES (:source_id, :locale, :section_id, :source_hash, :source_html, 'pending')"
    );
    $count = 0;
    $currentHashes = [];
    foreach ($sourceSections as $section) {
        if (!is_array($section)
            || !is_string($section['id'] ?? null)
            || preg_match('/\\A[A-Za-z0-9][A-Za-z0-9_-]{0,79}\\z/D', $section['id']) !== 1
            || !is_string($section['html'] ?? null) || $section['html'] === ''
            || strlen($section['html']) > 4194304
            || !hash_equals(hash('sha256', $section['html']), (string) ($section['source_hash'] ?? ''))
            || !cms_multilingual_section_html_has_identity($section['html'], $section['id'])) {
            throw new InvalidArgumentException('HTML یا fingerprint یکی از سکشن‌های منبع معتبر نیست.');
        }
        $insert->execute([
            'source_id' => $sourceContentId,
            'locale' => $locale,
            'section_id' => $section['id'],
            'source_hash' => $section['source_hash'],
            'source_html' => $section['html'],
        ]);
        $count += $insert->rowCount();
        $currentHashes[$section['id']] = $section['source_hash'];
    }
    // A changed or removed source revision must no longer appear as current pending work.
    $pendingRows = $pdo->prepare(
        "SELECT id, section_id, source_hash FROM mod_multilingual_section_memory
         WHERE source_content_id = :source_id AND locale = :locale AND status = 'pending'"
    );
    $pendingRows->execute(['source_id' => $sourceContentId, 'locale' => $locale]);
    $supersede = $pdo->prepare(
        "UPDATE mod_multilingual_section_memory SET status = 'superseded'
         WHERE id = :id AND status = 'pending'"
    );
    foreach ($pendingRows->fetchAll(PDO::FETCH_ASSOC) as $pendingRow) {
        $sectionId = (string) ($pendingRow['section_id'] ?? '');
        $currentHash = $currentHashes[$sectionId] ?? null;
        if (!is_string($currentHash) || !hash_equals($currentHash, (string) ($pendingRow['source_hash'] ?? ''))) {
            $supersede->execute(['id' => (int) $pendingRow['id']]);
        }
    }
    return $count;
}

/**
 * Return only exact-fingerprint approved translations for the supplied current sections.
 * The caller can pass these maps to cms_multilingual_reconcile_section_records().
 *
 * @return array{approved_source_hashes:array<string,string>,target_sections:list<array{id:string,html:string}>}
 */
function cms_multilingual_section_memory_load_approved(
    PDO $pdo,
    string $sourceContentId,
    string $locale,
    array $sourceSections
): array {
    if (!function_exists('cms_content_json_id_is_valid')
        || !cms_content_json_id_is_valid($sourceContentId)
        || preg_match('/\\A[a-z]{2}(?:-[A-Z]{2})?\\z/D', $locale) !== 1
        || $locale === 'fa') {
        throw new InvalidArgumentException('شناسه محتوا یا زبان حافظه سکشن معتبر نیست.');
    }
    $lookup = $pdo->prepare(
        "SELECT source_hash, source_html, translation_html, translation_hash
         FROM mod_multilingual_section_memory
         WHERE source_content_id = :source_id AND locale = :locale
           AND section_id = :section_id AND source_hash = :source_hash
           AND status = 'approved' LIMIT 1"
    );
    $approvedHashes = [];
    $targetSections = [];
    foreach ($sourceSections as $section) {
        if (!is_array($section) || !is_string($section['id'] ?? null)
            || !is_string($section['source_hash'] ?? null)) {
            throw new InvalidArgumentException('فهرست سکشن جاری معتبر نیست.');
        }
        $lookup->execute([
            'source_id' => $sourceContentId,
            'locale' => $locale,
            'section_id' => $section['id'],
            'source_hash' => $section['source_hash'],
        ]);
        $row = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['source_html'] ?? null)
            || !is_string($row['translation_html'] ?? null)
            || !is_string($row['translation_hash'] ?? null)
            || !hash_equals($section['source_hash'], (string) $row['source_hash'])
            || !hash_equals(hash('sha256', $row['source_html']), $section['source_hash'])
            || !hash_equals(hash('sha256', $row['translation_html']), $row['translation_hash'])
            || !cms_multilingual_section_html_has_identity($row['translation_html'], $section['id'])
            || !cms_multilingual_translation_preserves_protected_tokens($row['source_html'], $row['translation_html'], $locale)
            || cms_multilingual_translation_is_source_copy($row['source_html'], $row['translation_html'], $locale)) {
            continue;
        }
        $approvedHashes[$section['id']] = $section['source_hash'];
        $targetSections[] = ['id' => $section['id'], 'html' => $row['translation_html']];
    }
    return ['approved_source_hashes' => $approvedHashes, 'target_sections' => $targetSections];
}

/** Approve one translated section only after locale, identity, token and hash checks. */
function cms_multilingual_section_memory_approve(
    PDO $pdo,
    string $sourceContentId,
    string $locale,
    string $sectionId,
    string $sourceHash,
    string $sourceHtml,
    string $translationHtml,
    ?int $approvedBy = null
): void {
    if (!function_exists('cms_content_json_id_is_valid')
        || !cms_content_json_id_is_valid($sourceContentId)
        || !cms_multilingual_locale_is_valid_target($locale)
        || preg_match('/\\A[A-Za-z0-9][A-Za-z0-9_-]{0,79}\\z/D', $sectionId) !== 1
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $sourceHash) !== 1
        || $sourceHtml === '' || $translationHtml === ''
        || strlen($sourceHtml) > 4194304 || strlen($translationHtml) > 4194304
        || !hash_equals(hash('sha256', $sourceHtml), $sourceHash)
        || !cms_multilingual_section_html_has_identity($sourceHtml, $sectionId)
        || !cms_multilingual_section_html_has_identity($translationHtml, $sectionId)
        || !cms_multilingual_translation_preserves_protected_tokens($sourceHtml, $translationHtml, $locale)
        || cms_multilingual_translation_is_source_copy($sourceHtml, $translationHtml, $locale)) {
        throw new DomainException('ترجمه سکشن از نظر شناسه، fingerprint، زبان یا توکن‌های محافظت‌شده قابل تأیید نیست.');
    }
    $enabled = $pdo->prepare(
        "SELECT 1 FROM mod_multilingual_languages
         WHERE locale = :locale AND is_source = 0 AND is_enabled = 1 LIMIT 1"
    );
    $enabled->execute(['locale' => $locale]);
    if ($enabled->fetchColumn() === false) {
        throw new DomainException('زبان مقصد برای تأیید حافظه سکشن فعال نیست.');
    }
    $statement = $pdo->prepare(
        "INSERT INTO mod_multilingual_section_memory
            (source_content_id, locale, section_id, source_hash, source_html,
             translation_html, status, translation_hash, approved_by, approved_at)
         VALUES
            (:source_id, :locale, :section_id, :source_hash, :source_html,
             :translation_html, 'approved', :translation_hash, :approved_by, CURRENT_TIMESTAMP)
         ON DUPLICATE KEY UPDATE
            source_html = VALUES(source_html),
            translation_html = VALUES(translation_html),
            status = 'approved',
            translation_hash = VALUES(translation_hash),
            approved_by = VALUES(approved_by),
            approved_at = CURRENT_TIMESTAMP"
    );
    $statement->execute([
        'source_id' => $sourceContentId,
        'locale' => $locale,
        'section_id' => $sectionId,
        'source_hash' => $sourceHash,
        'source_html' => $sourceHtml,
        'translation_html' => $translationHtml,
        'translation_hash' => hash('sha256', $translationHtml),
        'approved_by' => $approvedBy,
    ]);
}

/** Select the page-builder content wrapper while preserving legacy direct-main fixtures. */
function cms_multilingual_section_container(DOMElement $main): DOMElement
{
    $containers = [];
    foreach ($main->childNodes as $child) {
        if (!$child instanceof DOMElement || strtolower($child->tagName) !== 'article') continue;
        $classes = preg_split('/\\s+/', trim($child->getAttribute('class'))) ?: [];
        if (in_array('public-content', $classes, true)) $containers[] = $child;
    }
    if (count($containers) > 1) {
        throw new DomainException('صفحه بیش از یک پوسته محتوای public-content دارد.');
    }
    return $containers[0] ?? $main;
}

/**
 * Extract canonical top-level page sections from a rendered Persian HTML document.
 * Pages without complete, unique section identities are rejected rather than guessed.
 *
 * @return list<array{id:string,html:string,source_hash:string}>
 */
function cms_multilingual_extract_section_records(string $html): array
{
    if ($html === '' || strlen($html) > 33554432 || preg_match('//u', $html) !== 1
        || !class_exists(DOMDocument::class)) {
        throw new InvalidArgumentException('HTML منبع برای استخراج سکشن معتبر نیست.');
    }
    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument('1.0', 'UTF-8');
        if (!$document->loadHTML(
            '<?xml encoding="UTF-8">' . $html,
            LIBXML_NONET | LIBXML_HTML_NODEFDTD
        )) {
            throw new InvalidArgumentException('ساختار HTML منبع قابل‌خواندن نیست.');
        }
        $mainNodes = $document->getElementsByTagName('main');
        if ($mainNodes->length !== 1) {
            throw new InvalidArgumentException('صفحه باید دقیقاً یک عنصر main داشته باشد.');
        }
        $main = $mainNodes->item(0);
        if (!$main instanceof DOMElement) {
            throw new InvalidArgumentException('عنصر main صفحه معتبر نیست.');
        }
        $sectionContainer = cms_multilingual_section_container($main);
        $records = [];
        $seen = [];
        foreach ($sectionContainer->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            $sectionId = $child->getAttribute('data-page-section-id');
            if (preg_match('/\\A[A-Za-z0-9][A-Za-z0-9_-]{0,79}\\z/D', $sectionId) !== 1
                || isset($seen[$sectionId])) {
                throw new DomainException('هر سکشن مستقیم پوسته محتوای صفحه باید شناسه پایدار و یکتای معتبر داشته باشد.');
            }
            $sectionHtml = $document->saveHTML($child);
            if (!is_string($sectionHtml) || $sectionHtml === '') {
                throw new RuntimeException('سریال‌سازی HTML سکشن منبع ناموفق بود.');
            }
            $seen[$sectionId] = true;
            $records[] = [
                'id' => $sectionId,
                'html' => $sectionHtml,
                'source_hash' => hash('sha256', $sectionHtml),
            ];
        }
        if ($records === []) {
            throw new DomainException('هیچ سکشن دارای شناسه‌ای برای ترجمه پیدا نشد.');
        }
        return $records;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/**
 * Record current source revisions, load only exact approved memories, then reconcile.
 * This is a draft-only data operation; callers must not publish the returned HTML
 * until every pending section has been translated and reviewed.
 */
function cms_multilingual_section_memory_reconcile(
    PDO $pdo,
    string $sourceContentId,
    string $locale,
    array $sourceSections
): array {
    cms_multilingual_section_memory_record_source_sections($pdo, $sourceContentId, $locale, $sourceSections);
    $memory = cms_multilingual_section_memory_load_approved($pdo, $sourceContentId, $locale, $sourceSections);
    return cms_multilingual_reconcile_section_records(
        $sourceSections,
        $memory['target_sections'],
        $memory['approved_source_hashes']
    );
}

/**
 * Capture a fully validated page translation into section memory atomically.
 * Legacy pages without stable IDs are intentionally skipped, not rewritten.
 */
function cms_multilingual_section_memory_capture_validated_page(
    PDO $pdo,
    string $sourceContentId,
    string $locale,
    string $sourceHtml,
    string $translationHtml
): int {
    if (!cms_multilingual_locale_is_valid_target($locale) || $pdo->inTransaction()) return 0;
    try {
        $sourceSections = cms_multilingual_extract_section_records($sourceHtml);
        $targetSections = cms_multilingual_extract_section_records($translationHtml);
        $targetById = [];
        foreach ($targetSections as $section) $targetById[$section['id']] = $section;
        if (count($sourceSections) !== count($targetSections)
            || count($targetById) !== count($targetSections)) {
            return 0;
        }
        foreach ($sourceSections as $section) {
            if (!isset($targetById[$section['id']])) return 0;
        }

        $pdo->beginTransaction();
        try {
            cms_multilingual_section_memory_record_source_sections($pdo, $sourceContentId, $locale, $sourceSections);
            $approved = 0;
            foreach ($sourceSections as $section) {
                $target = $targetById[$section['id']];
                cms_multilingual_section_memory_approve(
                    $pdo,
                    $sourceContentId,
                    $locale,
                    $section['id'],
                    $section['source_hash'],
                    $section['html'],
                    $target['html']
                );
                $approved++;
            }
            $pdo->commit();
            return $approved;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    } catch (Throwable $exception) {
        error_log('Multilingual section-memory capture skipped for ' . $sourceContentId . '/' . $locale . ': ' . $exception->getMessage());
        return 0;
    }
}

/**
 * Replace only the main content of a private draft shell with reconciled sections.
 * The shell is never a published artifact; callers must keep it in private storage.
 */
function cms_multilingual_replace_main_sections_for_draft(
    string $shellHtml,
    array $sections,
    string $locale
): string {
    if (!cms_multilingual_locale_is_valid_target($locale) || $shellHtml === '' || !class_exists(DOMDocument::class)
        || $sections === []) {
        throw new InvalidArgumentException('پوسته یا سکشن‌های پیش‌نویس ترجمه معتبر نیستند.');
    }
    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument('1.0', 'UTF-8');
        if (!$document->loadHTML(
            '<?xml encoding="UTF-8">' . $shellHtml,
            LIBXML_NONET | LIBXML_HTML_NODEFDTD
        )) {
            throw new InvalidArgumentException('پوسته HTML پیش‌نویس قابل‌خواندن نیست.');
        }
        $mainNodes = $document->getElementsByTagName('main');
        if ($mainNodes->length !== 1 || !($mainNodes->item(0) instanceof DOMElement)) {
            throw new InvalidArgumentException('پوسته پیش‌نویس باید دقیقاً یک main داشته باشد.');
        }
        $main = $mainNodes->item(0);
        $sectionContainer = cms_multilingual_section_container($main);
        foreach (iterator_to_array($sectionContainer->childNodes) as $child) {
            $sectionContainer->removeChild($child);
        }

        $seen = [];
        foreach ($sections as $section) {
            if (!is_array($section)
                || !is_string($section['id'] ?? null)
                || !is_string($section['html'] ?? null)
                || !in_array($section['status'] ?? '', ['approved', 'pending'], true)
                || isset($seen[$section['id']])
                || !cms_multilingual_section_html_has_identity($section['html'], $section['id'])) {
                throw new InvalidArgumentException('یکی از سکشن‌های پیش‌نویس شناسه یا HTML معتبر ندارد.');
            }
            $seen[$section['id']] = true;
            $fragment = new DOMDocument('1.0', 'UTF-8');
            if (!$fragment->loadHTML(
                '<?xml encoding="UTF-8"><div id="cms-section-draft-root">' . $section['html'] . '</div>',
                LIBXML_NONET | LIBXML_HTML_NODEFDTD
            )) {
                throw new InvalidArgumentException('HTML یکی از سکشن‌های پیش‌نویس قابل‌خواندن نیست.');
            }
            $wrapper = null;
            foreach ($fragment->getElementsByTagName('div') as $element) {
                if ($element->getAttribute('id') === 'cms-section-draft-root') {
                    $wrapper = $element;
                    break;
                }
            }
            if (!$wrapper instanceof DOMElement) {
                throw new InvalidArgumentException('ریشه سکشن پیش‌نویس پیدا نشد.');
            }
            foreach ($wrapper->childNodes as $fragmentChild) {
                $sectionContainer->appendChild($document->importNode($fragmentChild, true));
            }
        }

        $htmlNodes = $document->getElementsByTagName('html');
        if ($htmlNodes->length === 1 && $htmlNodes->item(0) instanceof DOMElement) {
            $htmlRoot = $htmlNodes->item(0);
            $htmlRoot->setAttribute('lang', $locale);
            $htmlRoot->setAttribute('dir', cms_multilingual_locale_direction($locale));
        }
        $output = $document->saveHTML();
        if (!is_string($output) || $output === '') {
            throw new RuntimeException('ساخت HTML پیش‌نویس ترجمه ناموفق بود.');
        }
        $output = preg_replace('/\\A<\\?xml[^>]*>\\s*/i', '', $output) ?? $output;
        return $output;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}
