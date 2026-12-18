<?php
declare(strict_types=1);

/**
 * Extracts readable text from supported knowledge-base files.
 * Uses PHP ZipArchive for Office Open XML formats; PDF extraction is best-effort
 * and intentionally avoids requiring an additional Composer package.
 */
final class KnowledgeDocumentReader
{
    private static function readSourceFile(string $path, int $maxBytes): string
    {
        if (is_link($path) || !is_file($path)) throw new RuntimeException('فایل مرجع معتبر نیست.');
        $handle = @fopen($path, 'rb');
        if (!$handle) throw new RuntimeException('خواندن فایل مرجع ناموفق بود.');
        try {
            $pathStat = @lstat($path);
            $handleStat = @fstat($handle);
            if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
                || (($pathStat['mode'] & 0170000) !== 0100000)
                || (int)$pathStat['dev'] !== (int)$handleStat['dev']
                || (int)$pathStat['ino'] !== (int)$handleStat['ino']
                || (int)$handleStat['size'] < 1 || (int)$handleStat['size'] > $maxBytes) {
                throw new RuntimeException('حجم یا نوع فایل مرجع خارج از محدوده مجاز است.');
            }
            $raw = stream_get_contents($handle, $maxBytes + 1);
            $afterStat = @fstat($handle);
            $pathAfterStat = @lstat($path);
            if (!is_string($raw) || strlen($raw) !== (int)$handleStat['size'] || strlen($raw) > $maxBytes
                || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
                || is_link($path) || !is_array($pathAfterStat)
                || (int)$pathAfterStat['dev'] !== (int)$handleStat['dev']
                || (int)$pathAfterStat['ino'] !== (int)$handleStat['ino']) {
                throw new RuntimeException('فایل مرجع هنگام خواندن تغییر کرد.');
            }
            return $raw;
        } finally {
            fclose($handle);
        }
    }

    public static function extract(string $path, string $type = ''): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('فایل مرجع پیدا نشد یا قابل خواندن نیست.');
        }

        $fileSize = filesize($path);
        if (!is_int($fileSize) || $fileSize < 1 || $fileSize > 10 * 1024 * 1024) {
            throw new RuntimeException('حجم فایل مرجع خارج از محدوده مجاز است.');
        }

        $ext = strtolower($type !== '' ? ltrim($type, '.') : pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['txt', 'md', 'csv', 'json', 'xml', 'html', 'htm'], true)) {
            $text = self::readSourceFile($path, 10 * 1024 * 1024);
            if (strpos($text, "\0") !== false) throw new RuntimeException('فایل متنی شامل داده باینری نامعتبر است.');
            if (in_array($ext, ['html', 'htm', 'xml'], true)) {
                $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            return trim(preg_replace('/[ \t]+/u', ' ', $text) ?? $text);
        }

        if (in_array($ext, ['docx', 'xlsx', 'pptx'], true)) {
            if (!class_exists('ZipArchive')) throw new RuntimeException('برای خواندن فایل‌های Office، افزونه Zip در PHP باید فعال باشد.');
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) throw new RuntimeException('باز کردن فایل Office ناموفق بود.');
            $parts = [];
            $totalUncompressed = 0;
            $requiredParts = ['[Content_Types].xml'];
            if ($ext === 'docx') $requiredParts[] = 'word/document.xml';
            if ($ext === 'xlsx') $requiredParts[] = 'xl/workbook.xml';
            if ($ext === 'pptx') $requiredParts[] = 'ppt/presentation.xml';
            $availableParts = [];
            $seenZipEntries = [];
            if ($zip->numFiles > 250) {
                $zip->close();
                throw new RuntimeException('تعداد اجزای فایل Office بیش از حد مجاز است.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                if ($name === '' || isset($seenZipEntries[$name])) {
                    $zip->close();
                    throw new RuntimeException('نام اجزای فایل Office خالی یا تکراری است.');
                }
                $seenZipEntries[$name] = true;
                if (in_array($name, $requiredParts, true)) $availableParts[$name] = true;
                $wanted = ($ext === 'docx' && preg_match('~^word/document\.xml$~', $name))
                    || ($ext === 'xlsx' && preg_match('~^xl/(sharedStrings\.xml|worksheets/sheet[0-9]+\.xml)$~', $name))
                    || ($ext === 'pptx' && preg_match('~^ppt/slides/slide[0-9]+\.xml$~', $name));
                if (!$wanted) continue;
                $stat = $zip->statIndex($i);
                $entrySize = is_array($stat) ? (int)($stat['size'] ?? -1) : -1;
                if ($entrySize < 0 || $entrySize > 2 * 1024 * 1024 || $totalUncompressed + $entrySize > 8 * 1024 * 1024) {
                    $zip->close();
                    throw new RuntimeException('حجم محتوای استخراجی فایل Office بیش از حد مجاز است.');
                }
                $totalUncompressed += $entrySize;
                $xmlStream = $zip->getStream($name);
                if (!is_resource($xmlStream)) {
                    $zip->close();
                    throw new RuntimeException('خواندن بخش XML فایل Office ناموفق بود.');
                }
                $xml = stream_get_contents($xmlStream, 2 * 1024 * 1024 + 1);
                fclose($xmlStream);
                if (!is_string($xml) || strlen($xml) > 2 * 1024 * 1024) {
                    $zip->close();
                    throw new RuntimeException('حجم واقعی XML استخراج‌شده از سقف ۲ مگابایت بیشتر است.');
                }
                $totalUncompressed += strlen($xml) - $entrySize;
                if ($totalUncompressed > 8 * 1024 * 1024) {
                    $zip->close();
                    throw new RuntimeException('حجم واقعی محتوای استخراجی فایل Office بیش از حد مجاز است.');
                }
                if ($xml !== '') {
                    $xml = preg_replace('~</(?:w:p|a:p|row|si|c)>~i', "\n", $xml) ?? $xml;
                    $parts[] = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
            }
            $missingParts = array_values(array_filter($requiredParts, static fn($name) => !isset($availableParts[$name])));
            $zip->close();
            if ($missingParts) throw new RuntimeException('ساختار داخلی فایل Office با پسوند اعلام‌شده مطابقت ندارد.');
            return trim(implode("\n", $parts));
        }

        if ($ext === 'pdf') {
            $binary = self::readSourceFile($path, 10 * 1024 * 1024);
            if (substr($binary, 0, 5) !== '%PDF-') throw new RuntimeException('ساختار فایل PDF معتبر نیست.');
            // Basic extraction for PDFs containing uncompressed or Flate-compressed text streams.
            $streams = [];
            $totalPdfStreamBytes = 0;
            if (preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $binary, $matches)) {
                foreach ($matches[1] as $stream) {
                    $decoded = @gzuncompress($stream, 2 * 1024 * 1024);
                    if (is_string($decoded)) $stream = $decoded;
                    $streamBytes = strlen($stream);
                    if ($streamBytes > 2 * 1024 * 1024) continue;
                    $totalPdfStreamBytes += $streamBytes;
                    if ($totalPdfStreamBytes > 8 * 1024 * 1024) {
                        throw new RuntimeException('حجم مجموع جریان‌های PDF برای استخراج از سقف ۸ مگابایت بیشتر است.');
                    }
                    if (preg_match_all('~\((.*?)(?<!\\\\)\)\s*Tj|\[(.*?)\]\s*TJ~s', $stream, $texts, PREG_SET_ORDER)) {
                        foreach ($texts as $match) {
                            $value = $match[1] !== '' ? $match[1] : $match[2];
                            $value = preg_replace('~\\\\([nrt()\\\\])~', '$1', $value) ?? $value;
                            $streams[] = $value;
                        }
                    }
                }
            }
            $text = trim(preg_replace('/\s+/u', ' ', implode(' ', $streams)) ?? implode(' ', $streams));
            if ($text === '') throw new RuntimeException('متن قابل استخراجی از PDF پیدا نشد؛ ممکن است فایل اسکن‌شده باشد.');
            return $text;
        }

        throw new RuntimeException('قالب فایل مرجع پشتیبانی نمی‌شود: ' . $ext);
    }
}
