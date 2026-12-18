<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/dashboard/services/AIProviderFactory.php';

final class TaxonomyAssigner
{
    private string $siteUrl;
    private string $username;
    private string $applicationPassword;
    private int $timeout;
    private int $userId;
    private $aiRouter;

    public function __construct(array $config = [])
    {
        $wordpressConfig = require dirname(__DIR__, 2) . '/wordpress/config.php';
        $this->userId = max(0, (int) ($config['user_id'] ?? 0));

        $this->siteUrl = rtrim(
            (string) ($config['site_url'] ?? $wordpressConfig['site_url']),
            '/'
        );

        $this->username = (string) (
            $config['username'] ?? $wordpressConfig['username']
        );

        $this->applicationPassword = preg_replace(
            '/\s+/',
            '',
            (string) (
                $config['application_password']
                ?? $wordpressConfig['application_password']
            )
        );

        $this->timeout = max(
            10,
            min((int) ($config['timeout'] ?? 30), 120)
        );

        if (
            $this->siteUrl === '' ||
            $this->username === '' ||
            $this->applicationPassword === ''
        ) {
            throw new RuntimeException(
                'WordPress connection configuration is incomplete.'
            );
        }

        $this->validateWordPressOrigin();

        $this->aiRouter = AIProviderFactory::createRouter([
            'timeout' => $this->timeout,
        ]);
    }

    /**
     * Select categories and tags using AI.
     *
     * If post_id is provided, assign the selected terms to that post.
     *
     * @return array
     */
     
     
     
public function preview(string $title, string $content): array
{
    $title = trim($title);
    $content = trim($content);

    if ($title === '' || $content === '') {
        throw new InvalidArgumentException(
            'Article title and content are required.'
        );
    }

    $categories = $this->getAllTerms('categories');
    $tags = $this->getAllTerms('tags');
    $keywordBank = $this->getUserKeywordBank();

    $selection = $this->selectWithAI(
        $title,
        $content,
        $categories,
        $keywordBank
    );

    $mapTerms = function (
        array $suggestions,
        array $existingTerms
    ): array {
        $result = [];

        foreach ($suggestions as $suggestion) {
            if (!is_array($suggestion)) {
                continue;
            }

            $name = trim((string) ($suggestion['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $matched = null;

            foreach ($existingTerms as $term) {
                $existingName = html_entity_decode(
                    (string) ($term['name'] ?? ''),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                );

                if (
                    $this->normalizeName($existingName) ===
                    $this->normalizeName($name)
                ) {
                    $matched = $term;
                    break;
                }
            }

            $result[] = [
                'name' => $name,
                'existing' => $matched !== null,
                'id' => $matched !== null
                    ? (int) $matched['id']
                    : null,
                'action' => $matched !== null
                    ? 'reuse'
                    : 'proposed_new',
            ];
        }

        return $result;
    };

    return [
        'success' => true,
        'categories' => $mapTerms(
            $selection['categories'],
            $categories
        ),
        'tags' => $mapTerms(
            $selection['tags'],
            $tags
        ),
        'created' => false,
        'assigned' => false,
    ];
}

     
     
     
    

public function assignApproved(
    array $preview,
    bool $approved,
    ?int $postId = null
): array {
    if (!$approved) {
        throw new RuntimeException(
            'Assignment cancelled: explicit approval is required.'
        );
    }

    if (
        empty($preview['success']) ||
        !isset($preview['categories'], $preview['tags']) ||
        !is_array($preview['categories']) ||
        !is_array($preview['tags'])
    ) {
        throw new InvalidArgumentException(
            'Invalid taxonomy preview.'
        );
    }

    if (count($preview['categories']) > 1 ||
        count($preview['tags']) > 3) {
        throw new InvalidArgumentException(
            'Taxonomy limits exceeded.'
        );
    }

    $categoryIds = $this->applyApprovedTerms(
        $preview['categories'],
        'categories'
    );

    $tagIds = $this->applyApprovedTerms(
        $preview['tags'],
        'tags'
    );

    if ($postId !== null) {
        if ($postId < 1) {
            throw new InvalidArgumentException('Invalid post ID.');
        }

        $this->request(
            'POST',
            '/wp/v2/posts/' . $postId,
            [
                'categories' => $categoryIds,
                'tags' => $tagIds,
            ]
        );
    }

    return [
        'success' => true,
        'post_id' => $postId,
        'categories' => $categoryIds,
        'tags' => $tagIds,
        'created_categories' => $this->createdCategories,
        'created_tags' => $this->createdTags,
        'created' => !empty($this->createdCategories)
            || !empty($this->createdTags),
        'assigned' => $postId !== null,
    ];
}




 
     
     
     
    public function assign(
        string $title,
        string $content,
        ?int $postId = null
    ): array {
        $title = trim($title);
        $content = trim($content);

        if ($title === '' || $content === '') {
            throw new InvalidArgumentException(
                'Article title and content are required.'
            );
        }

        if ($postId !== null && $postId < 1) {
            throw new InvalidArgumentException('Invalid post ID.');
        }

        // 1. Read the existing WordPress taxonomies.
        $categories = $this->getAllTerms('categories');
        $tags = $this->getAllTerms('tags');
        $keywordBank = $this->getUserKeywordBank();

        // 2. Ask AI to classify the article using only the user's keyword bank for tags.
        $selection = $this->selectWithAI(
            $title,
            $content,
            $categories,
            $keywordBank
        );

        // 3. Resolve selected categories to real WordPress IDs.
        $categoryIds = $this->resolveTerms(
            $selection['categories'],
            $categories,
            'categories'
        );

        // 4. Resolve selected tags to real WordPress IDs.
        $tagIds = $this->resolveTerms(
            $selection['tags'],
            $tags,
            'tags'
        );

        $categoryIds = array_slice(
            array_values(array_unique($categoryIds)),
            0,
            1
        );

        $tagIds = array_slice(
            array_values(array_unique($tagIds)),
            0,
            3
        );

        $result = [
            'success' => true,
            'post_id' => $postId,
            'categories' => $categoryIds,
            'tags' => $tagIds,
            'created_categories' => $this->createdCategories,
            'created_tags' => $this->createdTags,
            'assigned' => false,
        ];

        // 5. Assign the IDs to the article when a post ID is supplied.
        if ($postId !== null) {
            $this->request(
                'POST',
                '/wp/v2/posts/' . $postId,
                [
                    'categories' => $categoryIds,
                    'tags' => $tagIds,
                ]
            );

            $result['assigned'] = true;
        }

        return $result;
    }

    private array $createdCategories = [];
    private array $createdTags = [];

    /**
     * Retrieve all existing terms, including terms on later pages.
     */
    private function getAllTerms(string $taxonomy): array
    {
        $items = [];
        $page = 1;

        do {
            $response = $this->request(
                'GET',
                '/wp/v2/' . $taxonomy,
                [
                    'per_page' => 100,
                    'page' => $page,
                    'hide_empty' => false,
                    'orderby' => 'id',
                    'order' => 'asc',
                ]
            );

            if (!is_array($response)) {
                throw new RuntimeException(
                    'Invalid response while retrieving ' . $taxonomy
                );
            }

            $items = array_merge($items, $response);
            $page++;

            if ($page > 100) {
                throw new RuntimeException(
                    'Too many taxonomy pages; stopping for safety.'
                );
            }
        } while (count($response) === 100);

        return $items;
    }

    /**
     * Ask AI to choose existing terms or propose new terms.
     */
    private function selectWithAI(
        string $title,
        string $content,
        array $categories,
        array $keywordBank
    ): array {
        $categoryList = array_map(
            static function (array $item): array {
                return [
                    'id' => (int) $item['id'],
                    'name' => html_entity_decode(
                        (string) $item['name'],
                        ENT_QUOTES | ENT_HTML5,
                        'UTF-8'
                    ),
                ];
            },
            $categories
        );

        $tagList = array_values(array_map(
            static fn(string $keyword): string => html_entity_decode($keyword, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $keywordBank
        ));

        $articleText = mb_substr($content, 0, 12000);

        $messages = [
            [
                'role' => 'system',
                'content' =>
                    'You are a strict, article-specific WordPress taxonomy editor. '
. 'Return only valid JSON. '
. 'Choose EXACTLY 1 category and 2 or 3 tags for THIS article only. '
. 'Do not reuse the same terms across articles by default. '
. 'First judge the exact subject, search intent, and key concepts of this article. '
. 'Reuse an existing category ONLY when it is clearly and directly relevant to this exact article. '
. 'For tags, select only exact keyword phrases from the supplied user keyword bank. '
. 'Never invent, rewrite, expand, or select a tag outside that bank; it is the exclusive source of allowed tags. '
. 'Choose 2 or 3 bank keywords that are genuinely and specifically relevant; do not force unrelated keywords. '
. 'Categories should describe the article topic accurately; tags should capture its specific subjects, entities, methods, problems, or use cases. '
. 'For categories, return the exact name and ID from the supplied category list; for tags, return the exact keyword phrase from the user bank. '
. 'Return EXACTLY 1 category and 2-3 tags, all genuinely relevant; do not return empty arrays. '
. 'Return this JSON schema: '
. '{"categories":[{"name":"term name","existing_id":123}],'
. '"tags":[{"name":"exact keyword bank phrase"}]}.'
            ],
            [
                'role' => 'user',
                'content' => json_encode(
                    [
                        'article_title' => $title,
                        'article_content' => $articleText,
                        'existing_categories' => $categoryList,
                        'user_keyword_bank_allowed_tags' => $tagList,
                        'limits' => [
                            'categories' => 1,
                            'tags' => 3,
                        ],
                    ],
                    JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES
                    | JSON_THROW_ON_ERROR
                ),
            ],
        ];

        $response = $this->aiRouter->generate(
            $messages,
            [
    'temperature' => 1,
    'max_completion_tokens' => 1200,
]
        );

        $text = trim((string) ($response['content'] ?? ''));

        // Support models that wrap JSON in a Markdown code block.
        $text = preg_replace(
            '/^\s*```(?:json)?\s*|\s*```\s*$/i',
            '',
            $text
        );

        $data = json_decode($text, true);

        if (!is_array($data)) {
            throw new RuntimeException(
                'AI returned invalid taxonomy JSON.'
            );
        }

        $selectedCategories = array_slice(
            is_array($data['categories'] ?? null) ? $data['categories'] : [],
            0,
            1
        );
        $allowedTags = [];
        foreach ($keywordBank as $keyword) {
            $allowedTags[$this->normalizeName($keyword)] = $keyword;
        }
        $selectedTags = [];
        foreach (is_array($data['tags'] ?? null) ? $data['tags'] : [] as $tag) {
            if (!is_array($tag)) continue;
            $name = trim((string) ($tag['name'] ?? ''));
            $normalized = $this->normalizeName($name);
            if ($normalized === '' || !isset($allowedTags[$normalized])) continue;
            $selectedTags[] = ['name' => $allowedTags[$normalized], 'existing_id' => null];
            if (count($selectedTags) >= 3) break;
        }

        if (!$selectedCategories || !$selectedTags) {
            throw new RuntimeException(
                'هوش مصنوعی دسته‌بندی یا برچسب مرتبط برنگرداند؛ برای جلوگیری از انتشار ناقص، مقاله منتشر نشد.'
            );
        }

        return [
            'categories' => $selectedCategories,
            'tags' => $selectedTags,
        ];
    }

    /**
     * Match AI suggestions to existing terms or create new terms.
     */
     
     
private function applyApprovedTerms(
    array $approvedTerms,
    string $taxonomy
): array {
    if (!in_array($taxonomy, ['categories', 'tags'], true)) {
        throw new InvalidArgumentException('Invalid taxonomy type.');
    }

    $existingTerms = $this->getAllTerms($taxonomy);
    $ids = [];

    foreach ($approvedTerms as $item) {
        if (!is_array($item)) {
            throw new InvalidArgumentException('Invalid approved term.');
        }

        $name = trim((string) ($item['name'] ?? ''));

        if ($name === '') {
            throw new InvalidArgumentException('Term name is required.');
        }

        $matched = null;

        foreach ($existingTerms as $term) {
            if (
                $this->normalizeName(
                    html_entity_decode(
                        (string) ($term['name'] ?? ''),
                        ENT_QUOTES | ENT_HTML5,
                        'UTF-8'
                    )
                ) === $this->normalizeName($name)
            ) {
                $matched = $term;
                break;
            }
        }

        if ($matched !== null) {
            $ids[] = (int) $matched['id'];
            continue;
        }

        // Only create a term if the approved preview explicitly proposed it.
        if (($item['action'] ?? '') !== 'proposed_new') {
            throw new RuntimeException(
                'Approved term no longer exists: ' . $name
            );
        }

        $endpoint = '/wp/v2/' . $taxonomy;

        $created = $this->request(
            'POST',
            $endpoint,
            ['name' => $name]
        );

        if (empty($created['id'])) {
            throw new RuntimeException(
                'WordPress did not return the new term ID.'
            );
        }

        $newTerm = [
            'id' => (int) $created['id'],
            'name' => (string) ($created['name'] ?? $name),
        ];

        $existingTerms[] = $newTerm;
        $ids[] = $newTerm['id'];

        if ($taxonomy === 'categories') {
            $this->createdCategories[] = $newTerm;
        } else {
            $this->createdTags[] = $newTerm;
        }
    }

    return array_values(array_unique($ids));
}


     
     
     
    private function resolveTerms(
        array $suggestions,
        array $existingTerms,
        string $taxonomy
    ): array {
        $ids = [];
        $isCategory = ($taxonomy === 'categories');

        foreach ($suggestions as $suggestion) {
            if (!is_array($suggestion)) {
                continue;
            }

            $name = trim(
                html_entity_decode(
                    (string) ($suggestion['name'] ?? ''),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                )
            );

            if ($name === '') {
                continue;
            }

            // Prefer an existing term with an exact normalized name.
            $matched = null;

            foreach ($existingTerms as $term) {
                $existingName = html_entity_decode(
                    (string) ($term['name'] ?? ''),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                );

                if ($this->normalizeName($existingName) ===
                    $this->normalizeName($name)) {
                    $matched = $term;
                    break;
                }
            }

            // Accept the AI's existing ID only if it belongs to the
            // correct taxonomy and its name matches the suggestion.
            if ($matched === null && !empty($suggestion['existing_id'])) {
                $requestedId = (int) $suggestion['existing_id'];

                foreach ($existingTerms as $term) {
                    if (
                        (int) $term['id'] === $requestedId &&
                        $this->normalizeName(
                            html_entity_decode(
                                (string) $term['name'],
                                ENT_QUOTES | ENT_HTML5,
                                'UTF-8'
                            )
                        ) === $this->normalizeName($name)
                    ) {
                        $matched = $term;
                        break;
                    }
                }
            }

            if ($matched !== null) {
                $ids[] = (int) $matched['id'];
                continue;
            }

            // Create a term only when no exact existing match exists.
            $endpoint = $isCategory ? 'categories' : 'tags';

            try {
                $created = $this->request(
                    'POST',
                    '/wp/v2/' . $endpoint,
                    ['name' => $name]
                );
            } catch (Throwable $e) {
                // WordPress can report that a term already exists.
                // Refresh terms once and reuse it if an exact match appears.
                $refreshedTerms = $this->getAllTerms($endpoint);
                $found = null;

                foreach ($refreshedTerms as $term) {
                    if (
                        $this->normalizeName(
                            html_entity_decode(
                                (string) $term['name'],
                                ENT_QUOTES | ENT_HTML5,
                                'UTF-8'
                            )
                        ) === $this->normalizeName($name)
                    ) {
                        $found = $term;
                        break;
                    }
                }

                if ($found === null) {
                    throw $e;
                }

                $ids[] = (int) $found['id'];
                $existingTerms = $refreshedTerms;
                continue;
            }

            if (empty($created['id'])) {
                throw new RuntimeException(
                    'WordPress did not return the created term ID.'
                );
            }

            $newTerm = [
                'id' => (int) $created['id'],
                'name' => (string) ($created['name'] ?? $name),
            ];

            $existingTerms[] = $newTerm;
            $ids[] = $newTerm['id'];

            if ($isCategory) {
                $this->createdCategories[] = $newTerm;
            } else {
                $this->createdTags[] = $newTerm;
            }
        }

        return array_values(array_unique($ids));
    }

    private function getUserKeywordBank(): array
    {
        global $pdo;
        if (!$pdo instanceof PDO || $this->userId < 1) {
            throw new RuntimeException('شناسه کاربر برای خواندن بانک کلمات کلیدی مشخص نیست.');
        }
        $stmt = $pdo->prepare('SELECT keyword FROM user_keyword_bank WHERE user_id = :uid ORDER BY id ASC');
        $stmt->execute(['uid' => $this->userId]);
        $keywords = array_values(array_unique(array_filter(array_map(
            static fn($value): string => trim((string) $value),
            $stmt->fetchAll(PDO::FETCH_COLUMN)
        ), static fn(string $value): bool => $value !== '')));
        if (!$keywords) {
            throw new RuntimeException('بانک کلمات کلیدی این کاربر خالی است؛ ابتدا کلمات را در بخش بانک کلمات کلیدی ثبت کنید.');
        }
        return $keywords;
    }

    private function normalizeName(string $name): string
    {
        $name = trim($name);
        $name = preg_replace('/\s+/u', ' ', $name);

        return mb_strtolower($name, 'UTF-8');
    }

    private function validateWordPressOrigin(): void
    {
        $parts = parse_url($this->siteUrl);
        if (!is_array($parts)) throw new RuntimeException('آدرس اتصال وردپرس معتبر نیست.');
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $rawHost = strtolower((string)($parts['host'] ?? ''));
        if ($rawHost !== rtrim($rawHost, '.')) throw new RuntimeException('نام دامنه وردپرس با نقطه پایانی مجاز نیست.');
        $host = $rawHost;
        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('آدرس اتصال وردپرس باید HTTP/HTTPS معتبر و بدون اطلاعات ورود داخل URL باشد.');
        }
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($isLocal && getenv('KAVEH_ALLOW_LOCAL_WORDPRESS') !== '1') {
            throw new RuntimeException('اتصال به WordPress محلی فقط با فعال‌سازی صریح KAVEH_ALLOW_LOCAL_WORDPRESS در محیط توسعه مجاز است.');
        }
        if (!$isLocal && ($scheme !== 'https' || (int)($parts['port'] ?? 443) !== 443)) {
            throw new RuntimeException('برای اتصال وردپرس در محیط عملیاتی، HTTPS روی پورت استاندارد الزامی است.');
        }
    }

    private function isPublicWordPressIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false || (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff")) return false;
        $flags = (strlen($packed) === 16 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4) | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
    }

    private function resolveWordPressOrigin(string $url): array
    {
        $base = parse_url($this->siteUrl);
        $target = parse_url($url);
        if (!is_array($base) || !is_array($target)) throw new RuntimeException('آدرس درخواست وردپرس معتبر نیست.');
        $rawHost = strtolower((string)($target['host'] ?? ''));
        $rawBaseHost = strtolower((string)($base['host'] ?? ''));
        if ($rawHost !== rtrim($rawHost, '.') || $rawBaseHost !== rtrim($rawBaseHost, '.')) throw new RuntimeException('نام دامنه وردپرس با نقطه پایانی مجاز نیست.');
        $host = $rawHost;
        $baseHost = $rawBaseHost;
        $scheme = strtolower((string)($target['scheme'] ?? ''));
        $baseScheme = strtolower((string)($base['scheme'] ?? ''));
        $port = (int)($target['port'] ?? ($scheme === 'https' ? 443 : 80));
        $basePort = (int)($base['port'] ?? ($baseScheme === 'https' ? 443 : 80));
        if ($host === '' || $host !== $baseHost || $scheme !== $baseScheme || $port !== $basePort
            || isset($target['user']) || isset($target['pass'])) {
            throw new RuntimeException('مقصد درخواست با مبدأ اتصال وردپرس یکسان نیست.');
        }
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($isLocal) {
            if (getenv('KAVEH_ALLOW_LOCAL_WORDPRESS') !== '1') {
                throw new RuntimeException('اتصال به WordPress محلی فقط با فعال‌سازی صریح KAVEH_ALLOW_LOCAL_WORDPRESS در محیط توسعه مجاز است.');
            }
            if ($host === 'localhost') {
                return [
                    'localhost:' . $port . ':127.0.0.1',
                    'localhost:' . $port . ':[::1]',
                ];
            }
            return [];
        }
        if ($scheme !== 'https' || $port !== 443) throw new RuntimeException('اتصال غیرامن به وردپرس مجاز نیست.');
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!$this->isPublicWordPressIp($host)) throw new RuntimeException('IP خصوصی یا رزروشده برای اتصال وردپرس مجاز نیست.');
            return [];
        }
        if (preg_match('/[^a-z0-9.-]/', $host) || strpos($host, '.') === false) throw new RuntimeException('نام دامنه وردپرس معتبر نیست.');
        $entries = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            $records = @dns_get_record($host, $type);
            foreach (is_array($records) ? $records : [] as $record) {
                $ip = (string)($record[$field] ?? '');
                if ($ip === '') continue;
                $ipFlags = (str_contains($ip, ':') ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4) | $flags;
                if (!$this->isPublicWordPressIp($ip)) throw new RuntimeException('دامنه وردپرس به IP خصوصی یا رزروشده متصل است.');
                $entries[] = $host . ':443:' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);
            }
        }
        $entries = array_values(array_unique($entries));
        if (!$entries) throw new RuntimeException('IP عمومی دامنه وردپرس قابل تأیید نیست.');
        return $entries;
    }

    /**
     * Send an authenticated request to the WordPress REST API.
     */
    private function request(
        string $method,
        string $endpoint,
        array $params = []
    ): array {
        if (!function_exists('curl_init')) {
            throw new RuntimeException(
                'PHP cURL extension is not enabled.'
            );
        }

        $url = $this->siteUrl . '/?rest_route=' . rawurlencode($endpoint);

        if ($method === 'GET' && !empty($params)) {
            $url .= '&' . http_build_query($params);
        }

        $curl = curl_init($url);

        $resolve = $this->resolveWordPressOrigin($url);
        $responseBody = '';
        $maxResponseBytes = 8 * 1024 * 1024;
        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXFILESIZE => $maxResponseBytes,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, $maxResponseBytes): int {
                $length = strlen($chunk);
                if (strlen($responseBody) + $length > $maxResponseBytes) return 0;
                $responseBody .= $chunk;
                return $length;
            },
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $this->username . ':' .
                $this->applicationPassword,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
            ],
        ];

        if ($method !== 'GET') {
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode(
                $params,
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_THROW_ON_ERROR
            );
        }

        if ($resolve) $options[CURLOPT_RESOLVE] = $resolve;
        curl_setopt_array($curl, $options);

        $ok = curl_exec($curl);
        $curlError = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

        curl_close($curl);

        if ($ok !== true) {
            throw new RuntimeException(
                'WordPress connection failed or response exceeded 8 MB: ' . $curlError
            );
        }

        $data = json_decode($responseBody, true);

        if (!is_array($data)) {
            throw new RuntimeException(
                'WordPress returned invalid JSON.'
            );
        }

        if ($status < 200 || $status >= 300) {
            $message = (string) (
                $data['message'] ?? 'Unknown WordPress API error'
            );

            throw new RuntimeException(
                'WordPress API error (' . $status . '): ' . $message
            );
        }

        return $data;
    }
}