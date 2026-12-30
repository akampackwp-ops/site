<?php
declare(strict_types=1);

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
