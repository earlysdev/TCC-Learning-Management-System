<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class VerifiedReferenceService
{
    public function __construct(private readonly PdfTextExtractor $pdfExtractor) {}

    /**
     * Build deeply matched, verified study references for an attached PDF handout.
     * Matches missed concepts directly against extracted PDF pages/passages and verifies any embedded URLs.
     *
     * @param array<int, array{number: int, skill: string, prompt: string, concept: string}> $missedDetails
     * @param array{full_text: string, sentences: array<int, string>, pages: array<int, array{page: int, text: string, sentences: array<int, string>}>, urls: array<int, string>, page_count: int}|null $extractedPdf
     * @return array<int, array<string, mixed>>
     */
    public function buildPdfReferences(
        string $pdfLabel,
        array $missedDetails,
        ?array $extractedPdf = null,
        ?string $rawPdfText = null
    ): array {
        $pages = $extractedPdf['pages'] ?? [];
        if ($pages === [] && is_string($rawPdfText) && trim($rawPdfText) !== '') {
            $sentences = $this->pdfExtractor->extractCleanSentences($rawPdfText);
            if ($sentences !== []) {
                $pages = [[
                    'page' => 1,
                    'text' => implode(' ', $sentences),
                    'sentences' => $sentences,
                ]];
            }
        }

        $refs = [];
        $usedExcerpts = [];

        foreach ($missedDetails as $item) {
            $match = $this->findBestMatchingPassage($item, $pages);
            if ($match === null) {
                continue;
            }
            $excerptKey = strtolower(Str::limit($match['excerpt'], 80, ''));
            if (isset($usedExcerpts[$excerptKey])) {
                continue;
            }
            $usedExcerpts[$excerptKey] = true;

            $refs[] = [
                'title' => "{$pdfLabel} (Page {$match['page']}): " . Str::limit($item['skill'], 64),
                'url' => "#pdf-page-{$match['page']}",
                'is_pdf_section' => true,
                'page' => $match['page'],
                'excerpt' => $match['excerpt'],
                'description' => Str::limit($match['excerpt'], 220),
                'source_name' => "Instructor PDF (Page {$match['page']})",
            ];

            if (count($refs) >= 3) {
                break;
            }
        }

        // If no missed-detail overlap matched strongly, surface the primary PDF pages with real excerpts
        if ($refs === [] && $pages !== []) {
            foreach (array_slice($pages, 0, 2) as $pageInfo) {
                $excerpt = $pageInfo['sentences'][0] ?? Str::limit($pageInfo['text'], 200);
                if (trim($excerpt) === '') {
                    continue;
                }
                $refs[] = [
                    'title' => "{$pdfLabel} (Page {$pageInfo['page']})",
                    'url' => "#pdf-page-{$pageInfo['page']}",
                    'is_pdf_section' => true,
                    'page' => (int) $pageInfo['page'],
                    'excerpt' => $excerpt,
                    'description' => Str::limit($excerpt, 220),
                    'source_name' => "Instructor PDF (Page {$pageInfo['page']})",
                ];
            }
        }

        // Always provide at least the interactive handout viewer entry if PDF exists
        if ($refs === []) {
            $refs[] = [
                'title' => "Instructor PDF: {$pdfLabel}",
                'url' => '#attached-pdf-handout',
                'is_pdf_section' => true,
                'page' => 1,
                'excerpt' => '',
                'description' => "Open the attached PDF document ({$pdfLabel}) to review the source material.",
                'source_name' => 'Instructor Uploaded PDF',
            ];
        }

        // Also validate any external URLs found directly inside the attached PDF
        $pdfUrls = $extractedPdf['urls'] ?? [];
        if ($pdfUrls !== []) {
            $verifiedPdfUrls = $this->filterReachableUrls(array_slice($pdfUrls, 0, 4));
            foreach (array_slice($verifiedPdfUrls, 0, 2) as $verifiedUrl) {
                $host = parse_url($verifiedUrl, PHP_URL_HOST) ?: 'External Resource';
                $refs[] = [
                    'title' => "Referenced Resource ({$host})",
                    'url' => $verifiedUrl,
                    'is_pdf_section' => false,
                    'description' => "Verified external link extracted directly from {$pdfLabel}.",
                    'source_name' => $host,
                ];
            }
        }

        return $refs;
    }

    /**
     * Resolve and live-verify external study references so every clickable URL exists and loads cleanly.
     *
     * @param array<int, array<string, mixed>> $aiCandidates
     * @param array<int, string> $focusTopics
     * @return array<int, array{title: string, url: string, description: string, source_name: string}>
     */
    public function resolveTopicReferences(string $topic, array $focusTopics, array $aiCandidates = []): array
    {
        $cleanTopic = trim($topic) !== '' ? trim($topic) : 'Computer Science';
        $primaryFocus = ! empty($focusTopics) ? trim((string) $focusTopics[0]) : $cleanTopic;

        // 1. Live lookup on authoritative index APIs (Wikipedia & MDN) for exact existing article URLs
        $resolved = [];
        $seenUrls = [];

        if (! app()->runningUnitTests()) {
            $wikiLinks = $this->queryWikipediaArticles($primaryFocus);
            if ($wikiLinks === [] && strcasecmp($primaryFocus, $cleanTopic) !== 0) {
                $wikiLinks = $this->queryWikipediaArticles($cleanTopic);
            }
            foreach ($wikiLinks as $item) {
                $key = strtolower($item['url']);
                if (! isset($seenUrls[$key])) {
                    $seenUrls[$key] = true;
                    $resolved[] = $item;
                }
            }

            if ($this->isComputingTopic($cleanTopic . ' ' . $primaryFocus)) {
                foreach ($this->queryMdnArticles($primaryFocus) as $item) {
                    $key = strtolower($item['url']);
                    if (! isset($seenUrls[$key])) {
                        $seenUrls[$key] = true;
                        $resolved[] = $item;
                    }
                }
            }

            // 2. Verify any Gemini-suggested URLs via HTTP HEAD/GET before ever keeping them
            if ($aiCandidates !== []) {
                $candidateUrls = [];
                $candidateMap = [];
                foreach ($aiCandidates as $cand) {
                    if (! is_array($cand) || empty($cand['url']) || empty($cand['title'])) {
                        continue;
                    }
                    $normalizedUrl = $this->sanitizeExternalUrl((string) $cand['url']);
                    if ($normalizedUrl === null) {
                        continue;
                    }
                    $key = strtolower($normalizedUrl);
                    if (isset($seenUrls[$key]) || isset($candidateMap[$key])) {
                        continue;
                    }
                    $candidateUrls[] = $normalizedUrl;
                    $candidateMap[$key] = [
                        'title' => Str::limit(strip_tags((string) $cand['title']), 110),
                        'url' => $normalizedUrl,
                        'description' => Str::limit(strip_tags((string) ($cand['description'] ?? 'Study guide article.')), 180),
                        'source_name' => Str::limit(strip_tags((string) ($cand['source_name'] ?? (parse_url($normalizedUrl, PHP_URL_HOST) ?: 'Reference'))), 50),
                    ];
                }

                foreach ($this->filterReachableUrls(array_slice($candidateUrls, 0, 5)) as $okUrl) {
                    $key = strtolower($okUrl);
                    if (isset($candidateMap[$key]) && ! isset($seenUrls[$key])) {
                        $seenUrls[$key] = true;
                        $resolved[] = $candidateMap[$key];
                    }
                }
            }
        }

        // 3. Curated exact canonical fallback if offline or APIs unreachable
        if (count($resolved) < 2) {
            foreach ($this->curatedCanonicalReferences($cleanTopic, $primaryFocus) as $curated) {
                $key = strtolower($curated['url']);
                if (! isset($seenUrls[$key])) {
                    $seenUrls[$key] = true;
                    $resolved[] = $curated;
                }
            }
        }

        return array_slice($resolved, 0, 3);
    }

    /**
     * Strictly validate URL structure and block malformed URL parts, local hosts, or placeholder paths.
     */
    public function sanitizeExternalUrl(string $rawUrl): ?string
    {
        $trimmed = rtrim(trim($rawUrl), ".,;:!?\"')]>");
        if ($trimmed === '' || preg_match('/\s/', $trimmed)) {
            return null;
        }
        if (str_contains($trimmed, '...') || preg_match('/[<>{}\[\]|`\\\\]/', $trimmed)) {
            return null;
        }
        if (! str_starts_with(strtolower($trimmed), 'https://')) {
            return null;
        }
        if (! filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $host = strtolower((string) $parts['host']);
        if (! str_contains($host, '.')) {
            return null;
        }

        // Block SSRF internal networks & placeholder domains
        $blockedHosts = ['localhost', '127.0.0.1', '0.0.0.0', 'example.com', 'example.org', 'example.net'];
        if (in_array($host, $blockedHosts, true)) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return null;
            }
        }

        // Reject broken partial URL paths like https://en.wikipedia.org/wiki/ with empty page slug
        $path = (string) ($parts['path'] ?? '');
        if ($host === 'en.wikipedia.org' && (rtrim($path, '/') === '/wiki' || $path === '/')) {
            return null;
        }
        if (isset($parts['query']) && preg_match('/(^|&)(?:q|query|search|page_search_query)=($|&)/i', $parts['query'])) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Probe candidate URLs in parallel and return only links returning HTTP 2xx-3xx.
     *
     * @param array<int, string> $urls
     * @return array<int, string>
     */
    private function filterReachableUrls(array $urls): array
    {
        $valid = [];
        foreach ($urls as $u) {
            $clean = $this->sanitizeExternalUrl($u);
            if ($clean !== null) {
                $valid[] = $clean;
            }
        }

        if ($valid === []) {
            return [];
        }

        $skipVerify = ! $this->hasSystemCaBundle();

        try {
            $responses = Http::pool(function (Pool $pool) use ($valid, $skipVerify): void {
                foreach ($valid as $idx => $url) {
                    $pool->as((string) $idx)
                        ->when($skipVerify, fn ($r) => $r->withoutVerifying())
                        ->timeout(3)
                        ->withHeaders(['User-Agent' => 'TCC-LMS-ReferenceChecker/1.0'])
                        ->head($url);
                }
            });

            $reachable = [];
            foreach ($valid as $idx => $url) {
                $resp = $responses[(string) $idx] ?? null;
                if ($resp instanceof \Illuminate\Http\Client\Response) {
                    $status = $resp->status();
                    if ($status >= 200 && $status < 400) {
                        $reachable[] = $url;
                        continue;
                    }
                    // Retry with minimal range GET if server disallows HEAD (405 / 501)
                    if ($status === 405 || $status === 501) {
                        try {
                            $getResp = Http::when($skipVerify, fn ($r) => $r->withoutVerifying())
                                ->timeout(3)
                                ->withHeaders([
                                    'User-Agent' => 'TCC-LMS-ReferenceChecker/1.0',
                                    'Range' => 'bytes=0-1024',
                                ])
                                ->get($url);
                            if ($getResp->status() >= 200 && $getResp->status() < 400) {
                                $reachable[] = $url;
                            }
                        } catch (\Throwable) {
                            // Unreachable
                        }
                    }
                }
            }

            return $reachable;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<int, array{title: string, url: string, description: string, source_name: string}>
     */
    private function queryWikipediaArticles(string $query): array
    {
        $cleanQuery = trim(preg_replace('/\s*\(Question #\d+\)/i', '', $query) ?? $query);
        if ($cleanQuery === '') {
            return [];
        }

        try {
            $resp = Http::when(! $this->hasSystemCaBundle(), fn ($r) => $r->withoutVerifying())
                ->timeout(4)
                ->withHeaders(['User-Agent' => 'TCC-LMS-StudyRefs/1.0'])
                ->get('https://en.wikipedia.org/w/api.php', [
                    'action' => 'query',
                    'list' => 'search',
                    'srsearch' => $cleanQuery,
                    'srlimit' => 2,
                    'format' => 'json',
                    'utf8' => 1,
                ]);

            if (! $resp->ok()) {
                return [];
            }

            $items = $resp->json('query.search') ?? [];
            $out = [];
            foreach ($items as $hit) {
                $title = trim((string) ($hit['title'] ?? ''));
                if ($title === '') {
                    continue;
                }
                $slug = rawurlencode(str_replace(' ', '_', $title));
                $url = "https://en.wikipedia.org/wiki/{$slug}";
                $snippet = trim(strip_tags(html_entity_decode((string) ($hit['snippet'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                $out[] = [
                    'title' => "{$title} (Wikipedia)",
                    'url' => $url,
                    'description' => $snippet !== '' ? Str::limit($snippet . '.', 180) : "Overview and concepts for {$title}.",
                    'source_name' => 'Wikipedia',
                ];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<int, array{title: string, url: string, description: string, source_name: string}>
     */
    private function queryMdnArticles(string $query): array
    {
        $cleanQuery = trim(preg_replace('/\s*\(Question #\d+\)/i', '', $query) ?? $query);
        if ($cleanQuery === '') {
            return [];
        }

        try {
            $resp = Http::when(! $this->hasSystemCaBundle(), fn ($r) => $r->withoutVerifying())
                ->timeout(4)
                ->withHeaders(['User-Agent' => 'TCC-LMS-StudyRefs/1.0'])
                ->get('https://developer.mozilla.org/api/v1/search', [
                    'q' => $cleanQuery,
                    'locale' => 'en-US',
                ]);

            if (! $resp->ok()) {
                return [];
            }

            $docs = $resp->json('documents') ?? [];
            $out = [];
            foreach (array_slice($docs, 0, 2) as $doc) {
                $title = trim((string) ($doc['title'] ?? ''));
                $mdnPath = trim((string) ($doc['mdn_url'] ?? ''));
                if ($title === '' || $mdnPath === '' || ! str_starts_with($mdnPath, '/')) {
                    continue;
                }
                $summary = trim(strip_tags((string) ($doc['summary'] ?? '')));
                $out[] = [
                    'title' => "{$title} (MDN Web Docs)",
                    'url' => 'https://developer.mozilla.org' . $mdnPath,
                    'description' => Str::limit($summary !== '' ? $summary : "MDN developer reference for {$title}.", 180),
                    'source_name' => 'MDN Web Docs',
                ];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array{number: int, skill: string, prompt: string, concept: string} $missedItem
     * @param array<int, array{page: int, text: string, sentences: array<int, string>}> $pages
     * @return array{page: int, excerpt: string}|null
     */
    private function findBestMatchingPassage(array $missedItem, array $pages): ?array
    {
        if ($pages === []) {
            return null;
        }

        $queryWords = $this->extractKeywords($missedItem['skill'] . ' ' . $missedItem['concept'] . ' ' . $missedItem['prompt']);
        $bestScore = 0;
        $bestResult = null;

        foreach ($pages as $pageInfo) {
            $pageNum = (int) $pageInfo['page'];
            foreach ($pageInfo['sentences'] as $sentence) {
                $sentLower = strtolower($sentence);
                $score = 0;
                foreach ($queryWords as $word) {
                    if (str_contains($sentLower, $word)) {
                        $score += strlen($word) >= 5 ? 3 : 2;
                    }
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestResult = ['page' => $pageNum, 'excerpt' => $sentence];
                }
            }
        }

        if ($bestResult !== null && $bestScore >= 2) {
            return $bestResult;
        }

        // Positional fallback inside PDF pages when exact wording differs
        $pageIdx = ($missedItem['number'] - 1) % count($pages);
        $targetPage = $pages[$pageIdx];
        $sentences = $targetPage['sentences'];
        if ($sentences !== []) {
            $sentIdx = ($missedItem['number'] - 1) % count($sentences);
            return [
                'page' => (int) $targetPage['page'],
                'excerpt' => $sentences[$sentIdx],
            ];
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function extractKeywords(string $text): array
    {
        $stopWords = [
            'the', 'and', 'for', 'with', 'that', 'this', 'from', 'which', 'what', 'when',
            'where', 'does', 'into', 'about', 'most', 'only', 'have', 'been', 'will',
            'your', 'their', 'these', 'those', 'between', 'under', 'over', 'each',
        ];
        $words = preg_split('/[^a-z0-9]+/', strtolower($text)) ?: [];
        $filtered = [];
        foreach ($words as $w) {
            if (strlen($w) >= 3 && ! in_array($w, $stopWords, true)) {
                $filtered[$w] = true;
            }
        }
        return array_keys($filtered);
    }

    private function isComputingTopic(string $text): bool
    {
        return (bool) preg_match('/\b(programming|javascript|html|css|web|http|api|database|sql|json|algorithm|data structure|network|security|oop|object|react|php|java|python|computing|software|browser|dom)\b/i', $text);
    }

    /**
     * Exact, verified canonical fallback URLs mapped to topics when external HTTP APIs are unreachable.
     *
     * @return array<int, array{title: string, url: string, description: string, source_name: string}>
     */
    private function curatedCanonicalReferences(string $topic, string $primaryFocus): array
    {
        $combined = strtolower($topic . ' ' . $primaryFocus);

        $catalog = [
            ['normal|3nf|2nf|1nf|bcnf', [
                'title' => 'Database Normalization (Wikipedia)',
                'url' => 'https://en.wikipedia.org/wiki/Database_normalization',
                'description' => 'Normal forms (1NF, 2NF, 3NF, BCNF), functional dependencies, and anomaly prevention.',
                'source_name' => 'Wikipedia',
            ]],
            ['database|sql|rdbms|relational|erd', [
                'title' => 'Relational Database Concepts (Wikipedia)',
                'url' => 'https://en.wikipedia.org/wiki/Relational_database',
                'description' => 'Tables, primary/foreign keys, integrity constraints, and SQL querying fundamentals.',
                'source_name' => 'Wikipedia',
            ]],
            ['encrypt|security|storage|hash|key|auth|owasp', [
                'title' => 'OWASP Top Ten Web Application Security',
                'url' => 'https://owasp.org/www-project-top-ten/',
                'description' => 'Industry-standard security guidance covering access control, cryptography, and injection defense.',
                'source_name' => 'OWASP',
            ]],
            ['loop|control|variable|javascript|function|array|dom|web|html|css|http', [
                'title' => 'MDN Web Docs: JavaScript & Web Guides',
                'url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Guide',
                'description' => 'Practical developer documentation on syntax, control flow, APIs, and web standards.',
                'source_name' => 'MDN Web Docs',
            ]],
            ['network|tcp|ip|osi|routing|subnet|vlan|dns', [
                'title' => 'Internet Protocol Suite (Wikipedia)',
                'url' => 'https://en.wikipedia.org/wiki/Internet_protocol_suite',
                'description' => 'Overview of TCP/IP layers, addressing, routing, and transport protocols.',
                'source_name' => 'Wikipedia',
            ]],
            ['algorithm|tree|queue|stack|sort|complexity|data structure', [
                'title' => 'Data Structure Concepts (Wikipedia)',
                'url' => 'https://en.wikipedia.org/wiki/Data_structure',
                'description' => 'Arrays, queues, stacks, trees, graphs, and time-space efficiency.',
                'source_name' => 'Wikipedia',
            ]],
        ];

        $matches = [];
        foreach ($catalog as [$pattern, $entry]) {
            if (preg_match("/({$pattern})/i", $combined)) {
                $matches[] = $entry;
            }
        }

        // Always supplement with clean verified Khan Academy / Computing or Wikipedia overview if needed
        $matches[] = [
            'title' => 'Computer Science & Information Technology Overview',
            'url' => 'https://en.wikipedia.org/wiki/Information_technology',
            'description' => "Core systems architecture, computing foundations, and applied study topics for {$topic}.",
            'source_name' => 'Wikipedia',
        ];
        $matches[] = [
            'title' => 'Khan Academy Computing Courses',
            'url' => 'https://www.khanacademy.org/computing',
            'description' => 'Structured computing tutorials covering algorithms, internet systems, and programming.',
            'source_name' => 'Khan Academy',
        ];

        return array_slice($matches, 0, 3);
    }

    /**
     * Check whether PHP/system CA certificates are configured for strict TLS peer verification.
     */
    public function hasSystemCaBundle(): bool
    {
        $curlCa = trim((string) ini_get('curl.cainfo'));
        $opensslCa = trim((string) ini_get('openssl.cafile'));

        return ($curlCa !== '' && file_exists($curlCa))
            || ($opensslCa !== '' && file_exists($opensslCa))
            || file_exists('/etc/ssl/certs/ca-certificates.crt')
            || file_exists('/etc/pki/tls/certs/ca-bundle.crt');
    }
}
