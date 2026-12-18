<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/dashboard/services/AIProviderFactory.php';

/**
 * Persistent topic backlog for one WordPress site.
 * Existing publishing remains responsible for the article, image, taxonomy and SEO.
 */
final class TopicPlanner
{
    private PDO $pdo;
    private string $siteKey;
    private int $userId;
    private string $profileHash;
    private $ai;

    public function __construct(PDO $pdo, string $siteUrl, int $userId)
    {
        $siteUrl = rtrim(trim($siteUrl), '/');
        if ($siteUrl === '') {
            throw new InvalidArgumentException('آدرس سایت وردپرس تنظیم نشده است.');
        }
        if ($userId < 1) throw new InvalidArgumentException('شناسه کاربر معتبر نیست.');
        $this->pdo = $pdo;
        $this->userId = $userId;
        $this->siteKey = hash('sha256', $siteUrl);
        $this->ai = AIProviderFactory::createRouter(['timeout' => 120]);
        $this->ensureSchema();
    }

    public function reserveNext(string $businessTopic, string $description, array $keywords, string $language = 'Persian'): string
    {
        $businessTopic = trim($businessTopic);
        $description = trim($description);
        $keywords = array_values(array_unique(array_filter(array_map('trim', $keywords))));
        if ($businessTopic === '' || $description === '') {
            throw new InvalidArgumentException('موضوع کسب‌وکار و توضیحات سایت الزامی است.');
        }
        if (mb_strlen($businessTopic, 'UTF-8') > 180 || mb_strlen($description, 'UTF-8') > 2500 || count($keywords) > 30) {
            throw new InvalidArgumentException('حجم اطلاعات کسب‌وکار یا تعداد کلمات کلیدی بیش از حد مجاز است.');
        }
        $profile = [
            'topic' => $businessTopic,
            'description' => trim($description),
            'keywords' => array_values(array_unique(array_filter(array_map('trim', $keywords)))),
            'language' => $language,
        ];
        $this->profileHash = hash('sha256', json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        // Release reservations abandoned by a crashed PHP request.
        $recover = $this->pdo->prepare("UPDATE content_topic_queue SET status = 'pending', updated_at = NOW() WHERE user_id = :user_id AND site_key = :site AND profile_hash = :profile AND status = 'processing' AND updated_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)");
        $recover->execute(['user_id' => $this->userId, 'site' => $this->siteKey, 'profile' => $this->profileHash]);

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM content_topic_queue WHERE user_id = :user_id AND site_key = :site AND profile_hash = :profile AND status = 'pending'");
        $stmt->execute(['user_id' => $this->userId, 'site' => $this->siteKey, 'profile' => $this->profileHash]);
        if ((int)$stmt->fetchColumn() < 5) {
            $this->generateBatch($profile);
        }

        // Conditional update makes reservation safe when two requests run together.
        for ($i = 0; $i < 5; $i++) {
            $stmt = $this->pdo->prepare("SELECT id, article_title FROM content_topic_queue WHERE user_id = :user_id AND site_key = :site AND profile_hash = :profile AND status = 'pending' ORDER BY id ASC LIMIT 1");
            $stmt->execute(['user_id' => $this->userId, 'site' => $this->siteKey, 'profile' => $this->profileHash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $this->generateBatch($profile);
                continue;
            }
            $claim = $this->pdo->prepare("UPDATE content_topic_queue SET status = 'processing', updated_at = NOW() WHERE id = :id AND user_id = :user_id AND site_key = :site AND profile_hash = :profile AND status = 'pending'");
            $claim->execute(['id' => $row['id'], 'user_id' => $this->userId, 'site' => $this->siteKey, 'profile' => $this->profileHash]);
            if ($claim->rowCount() === 1) {
                return (string)$row['article_title'];
            }
        }
        throw new RuntimeException('موضوع تازه‌ای در صف پیدا نشد؛ دوباره تلاش کنید.');
    }

    public function skipDuplicate(string $title, string $reason): void
    {
        if (empty($this->profileHash)) {
            return;
        }
        $stmt = $this->pdo->prepare("
            UPDATE content_topic_queue
            SET status = 'skipped', last_error = :error, updated_at = NOW()
            WHERE user_id = :user_id AND site_key = :site AND profile_hash = :profile
              AND title_hash = :title_hash AND status = 'processing'
        ");
        $stmt->execute([
            'error' => mb_substr($reason, 0, 2000, 'UTF-8'),
            'user_id' => $this->userId,
            'site' => $this->siteKey,
            'profile' => $this->profileHash,
            'title_hash' => hash('sha256', mb_strtolower(trim($title), 'UTF-8')),
        ]);
    }

    public function finish(string $title, bool $success, ?int $postId = null, ?string $error = null): void
    {
        if (empty($this->profileHash)) {
            return;
        }
        $stmt = $this->pdo->prepare("
            UPDATE content_topic_queue
            SET status = :status, post_id = :post_id, last_error = :error, updated_at = NOW(),
                published_at = CASE WHEN :published = 1 THEN NOW() ELSE published_at END
            WHERE user_id = :user_id AND site_key = :site AND profile_hash = :profile AND title_hash = :title_hash AND status = 'processing'
        ");
        $stmt->execute([
            'status' => $success ? 'published' : 'pending',
            'post_id' => $success ? $postId : null,
            'error' => $success ? null : mb_substr((string)$error, 0, 2000),
            'published' => $success ? 1 : 0,
            'user_id' => $this->userId,
            'site' => $this->siteKey,
            'profile' => $this->profileHash,
            'title_hash' => hash('sha256', mb_strtolower(trim($title), 'UTF-8')),
        ]);
    }

    private function generateBatch(array $profile): void
    {
        $existingTitleStmt = $this->pdo->prepare("SELECT article_title FROM content_topic_queue WHERE user_id = :user_id AND site_key = :site ORDER BY id DESC LIMIT 200");
        $existingTitleStmt->execute(['user_id' => $this->userId, 'site' => $this->siteKey]);
        $existingTitles = array_values(array_filter(array_map('strval', $existingTitleStmt->fetchAll(PDO::FETCH_COLUMN))));

        $messages = [
            ['role' => 'system', 'content' => 'You are a senior content strategist building a varied, long-term SEO library for this specific business. Write titles in ' . $profile['language'] . '. The topic and description define the BUSINESS and its real products/services, not the article title. Generate exactly 30 useful titles spanning at least 8 meaningfully different subtopic groups and search intents. Deliberately diversify angles: explainers, use/care, troubleshooting, comparisons, buying decisions, materials/specifications, safety, storage, cleaning, common mistakes, industry applications, buyer personas, and commercial questions only when supported by the business profile. HEADLINE QUALITY IS CRITICAL: titles must create a truthful curiosity gap and give readers a concrete reason to open the article, not merely name the subject. Mix editorial approaches naturally across the 30 titles: compelling questions, timely/news-style updates, newly introduced products or technologies, discoveries and solutions, surprising but verified facts, useful warnings, comparisons and rankings, and practical problem-solving hooks. Use specific details, stakes, contrasts, or an unanswered but genuinely answerable question. A reader should feel that the useful explanation or missing detail is inside the article. Avoid flat catalogue-like titles, generic labels, empty teasers, fake urgency, sensationalism, misleading clickbait, and vague phrases that could fit any business. Never use claims such as “for the first time”, “finally discovered”, “the latest”, “officially announced”, “the problem is solved”, record-breaking, rankings, statistics, or breaking-news framing unless directly supported by supplied facts or reliable source material. The article must actually answer the question or deliver the promised information. Do not reveal the whole answer in every title, but never hide essential context so much that the title becomes misleading. Vary the opening structures; do not turn every title into a question or reuse the same hook formula. Use the supplied company description, product/service details, website profile, and keywords as the source of truth. Keywords are hints, not a checklist: do not make every title about the same keyword/product. Every title must solve a different user question or decision problem; do not create paraphrases, near-duplicates, or repetitive templates. Avoid repeating the same lead phrase or article format more than twice. Do not invent products, services, specifications, certifications, or company claims. Existing titles supplied by the user must not be reused or closely paraphrased. Return ONLY valid JSON: {\"topics\":[{\"title\":\"...\",\"category\":\"a specific topic group\",\"intent\":\"informational|commercial|transactional\"}]}. Titles must be concise, specific, natural, and no longer than 55 characters. No article body.'],
            ['role' => 'user', 'content' => json_encode(['business_topic' => $profile['topic'], 'business_description' => $profile['description'], 'keyword_guidance' => $profile['keywords'], 'existing_and_reserved_titles_to_avoid' => $existingTitles, 'language' => $profile['language'], 'diversity_requirement' => 'Each title must address a distinct subtopic, audience need, or search intent; avoid close variants.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)],
        ];
        $response = $this->ai->generate($messages, ['max_completion_tokens' => 3000]);
        $raw = trim((string)($response['content'] ?? ''));
        $raw = preg_replace('/^\x60\x60\x60(?:json)?\s*|\s*\x60\x60\x60$/u', '', $raw);
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['topics']) || !is_array($data['topics'])) {
            throw new RuntimeException('هوش مصنوعی نتوانست فهرست موضوعات مقاله را بسازد.');
        }

        $insert = $this->pdo->prepare("
            INSERT IGNORE INTO content_topic_queue
                (user_id, site_key, profile_hash, business_topic, article_title, title_hash, category, search_intent, status, created_at, updated_at)
            VALUES (:user_id, :site, :profile, :business_topic, :title, :title_hash, :category, :intent, 'pending', NOW(), NOW())
        ");
        $added = 0;
        foreach ($data['topics'] as $item) {
            if (!is_array($item) || !isset($item['title']) || !is_string($item['title'])) {
                continue;
            }
            $title = trim(preg_replace('/\s+/u', ' ', strip_tags($item['title'])));
            if (mb_strlen($title, 'UTF-8') < 8 || mb_strlen($title, 'UTF-8') > 55) {
                continue;
            }
            $tooSimilar = false;
            foreach ($existingTitles as $existingTitle) {
                if ($this->titleSimilarity($title, $existingTitle) >= 0.68) {
                    $tooSimilar = true;
                    break;
                }
            }
            if ($tooSimilar) {
                continue;
            }
            $existingTitles[] = $title;
            $titleHash = hash('sha256', mb_strtolower($title, 'UTF-8'));
            $insert->execute([
                'user_id' => $this->userId,
            'site' => $this->siteKey,
                'profile' => $this->profileHash,
                'business_topic' => $profile['topic'],
                'title' => $title,
                'title_hash' => $titleHash,
                'category' => mb_substr(trim((string)($item['category'] ?? 'عمومی')), 0, 100, 'UTF-8'),
                'intent' => mb_substr(trim((string)($item['intent'] ?? 'informational')), 0, 30, 'UTF-8'),
            ]);
            $added += $insert->rowCount();
        }
        if ($added === 0) {
            $pending = $this->pdo->prepare("SELECT COUNT(*) FROM content_topic_queue WHERE user_id = :user_id AND site_key = :site AND profile_hash = :profile AND status = 'pending'");
            $pending->execute(['user_id' => $this->userId, 'site' => $this->siteKey, 'profile' => $this->profileHash]);
            if ((int)$pending->fetchColumn() === 0) {
                throw new RuntimeException('موضوع تازه‌ای باقی نمانده است؛ برای جلوگیری از تکرار، صف انتشار متوقف شد.');
            }
        }
    }

    private function titleSimilarity(string $left, string $right): float
    {
        $normalize = static function (string $value): array {
            $value = html_entity_decode(mb_strtolower(strip_tags($value), 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $value = str_replace(['ي', 'ك', 'ۀ', 'ة', 'أ', 'إ'], ['ی', 'ک', 'ه', 'ه', 'ا', 'ا'], $value);
            $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value);
            $stopWords = ['برای', 'از', 'با', 'در', 'به', 'و', 'یا', 'را', 'یک', 'این', 'آن', 'چگونه', 'چیست', 'راهنمای', 'بهترین', 'مناسب'];
            $tokens = preg_split('/\s+/u', trim((string)$value), -1, PREG_SPLIT_NO_EMPTY);
            return array_values(array_unique(array_filter($tokens, static fn(string $token): bool => mb_strlen($token, 'UTF-8') > 2 && !in_array($token, $stopWords, true))));
        };
        $a = $normalize($left);
        $b = $normalize($right);
        if (!$a || !$b) return 0.0;
        $intersection = count(array_intersect($a, $b));
        if ($intersection < 2) return 0.0;
        return $intersection / max(1, count(array_unique(array_merge($a, $b))));
    }

    private function ensureSchema(): void
    {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS content_topic_queue (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                site_key CHAR(64) NOT NULL,
                profile_hash CHAR(64) NOT NULL,
                business_topic VARCHAR(180) NOT NULL,
                article_title VARCHAR(180) NOT NULL,
                title_hash CHAR(64) NOT NULL,
                category VARCHAR(100) NOT NULL DEFAULT 'عمومی',
                search_intent VARCHAR(30) NOT NULL DEFAULT 'informational',
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                post_id BIGINT UNSIGNED NULL,
                last_error TEXT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                published_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_site_title (user_id, site_key, title_hash),
                KEY idx_profile_status (user_id, site_key, profile_hash, status, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $column = $this->pdo->query("SHOW COLUMNS FROM content_topic_queue LIKE 'user_id'")->fetch(PDO::FETCH_ASSOC);
        if (!$column) {
            $this->pdo->exec("ALTER TABLE content_topic_queue ADD COLUMN user_id BIGINT UNSIGNED NOT NULL DEFAULT 0 FIRST");
            $this->pdo->exec("ALTER TABLE content_topic_queue DROP INDEX uq_site_title, ADD UNIQUE KEY uq_site_title (user_id, site_key, title_hash)");
            $this->pdo->exec("ALTER TABLE content_topic_queue DROP INDEX idx_profile_status, ADD KEY idx_profile_status (user_id, site_key, profile_hash, status, id)");
        }
    }
}
