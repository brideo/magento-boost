<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Docs;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\Project;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Laravel Boost posts the installed package versions to boost.laravel.com. Magento has no
 * hosted docs index, so this tool searches in tiers:
 *
 *  1. Installed code (exact version, offline): README.md, *.xsd, Api/ service-contract docblocks,
 *     schema.graphqls and webapi.xml under vendor/{magento,mage-os,hyva-themes,...} and app/code.
 *     Uses ripgrep when a real `rg` binary is on PATH, otherwise a PHP scan bounded by time.
 *  2. Context7 (https://context7.com/api/v2/context), with library ids chosen from the detected
 *     edition and frontend. Only the library id and the query text are sent: no project name,
 *     versions, paths or hostnames. A short timeout, failing soft.
 *
 * Settings in boost.json: "search_docs": {"context7": false} turns tier 2 off,
 * "search_docs": {"libraries": ["/org/project"]} adds library ids. CONTEXT7_API_KEY (env) is
 * sent as a Bearer token when set (higher rate limits).
 */
class SearchDocs extends Tool
{
    private const CONTEXT7_URL = 'https://context7.com/api/v2/context';
    private const CONTEXT7_TIMEOUT = 8;
    private const SCAN_SECONDS = 4.0;
    private const MAX_FILE_BYTES = 400000;

    /** Package filter keyword => Context7 library ids. */
    private const LIBRARIES = [
        'magento' => ['/websites/developer_adobe_commerce'],
        'webapi' => ['/adobedocs/commerce-webapi'],
        'mage-os' => ['/mage-os/devdocs'],
        'adobe-commerce' => ['/websites/experienceleague_adobe_en_commerce', '/websites/developer_adobe_commerce_extensibility'],
        'extensibility' => ['/websites/developer_adobe_commerce_extensibility'],
        'cloud' => ['/adobedocs/commerce-cloud-tools', '/adobedocs/commerce-operations.en'],
        'operations' => ['/adobedocs/commerce-operations.en'],
        'services' => ['/adobedocs/commerce-services'],
        'hyva' => ['/websites/hyva_io'],
    ];

    /** Text that marks a snippet as Adobe Commerce only / SaaS only. */
    private const ADOBE_ONLY_MARKERS = ['commerce-only', 'adobe commerce only', 'only available in adobe commerce', '/b2b/', '(b2b)', 'content staging', 'live search', 'catalog service', 'adobe-commerce-cloud', 'commerce-on-cloud'];
    private const SAAS_MARKERS = ['as a cloud service', 'api.commerce.adobe.com', 'saas only', 'commerce optimizer'];

    public function name(): string
    {
        return 'search-docs';
    }

    public function description(): string
    {
        return 'Search up-to-date documentation for this Magento project: first the installed code itself (module READMEs, XSD schemas, @api service-contract docblocks, GraphQL schemas, webapi.xml, so it matches the exact installed version), then hosted docs via Context7 (Adobe Commerce developer docs, Web APIs, '
            . 'Mage-OS devdocs, Hyvä docs, Cloud/ece-tools, Commerce Services), chosen from this project\'s edition and frontend and filtered to it. Use this before other approaches for Magento, Mage-OS, Adobe Commerce, Hyvä and Commerce Cloud questions. '
            . 'Pass several short queries (e.g. "declarative schema foreign key" and "db_schema.xml constraint"). Results are for this project\'s edition; Adobe-only content is dropped on Open Source/Mage-OS.';
    }

    public function properties(): array
    {
        return [
            'queries' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'description' => 'Search query'],
                'description' => 'List of queries to perform. Pass multiple if you are unsure of the wording, e.g. "plugin around method" and "interceptor".',
            ],
            'packages' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'Limit the search. Doc sets: magento, webapi, mage-os, adobe-commerce, extensibility, cloud, operations, services, hyva, code (installed code only). '
                    . 'Or composer package names (e.g. magento/module-catalog, hyva-themes/magento2-theme-module) to limit the code search to those packages.',
            ],
            'token_limit' => [
                'type' => 'integer',
                'description' => 'Maximum tokens to return (default 3000, max 20000). Increase if results are truncated.',
            ],
        ];
    }

    public function required(): array
    {
        return ['queries'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $queries = array_values(array_filter(
            $this->stringList($arguments, 'queries'),
            static fn (string $q) => $q !== '*' && mb_strlen($q) >= 2
        ));
        if ($queries === []) {
            throw new ToolException('Pass at least one query in "queries".');
        }
        $queries = array_slice($queries, 0, 5);
        $tokenLimit = $this->int($arguments, 'token_limit', 3000, 500, 20000);
        $charBudget = $tokenLimit * 4;
        $filters = array_map('strtolower', $this->stringList($arguments, 'packages'));

        $project = $context->project;
        $docSets = array_values(array_intersect($filters, array_merge(array_keys(self::LIBRARIES), ['code'])));
        $packageFilters = array_values(array_filter($filters, static fn ($f) => str_contains($f, '/')));
        $codeOnly = $docSets === ['code'];
        $wantCode = $docSets === [] || in_array('code', $docSets, true) || $packageFilters !== [];

        $sections = [];
        $notes = [];

        // Tier 1: installed code.
        $codeBudget = $codeOnly ? $charBudget : (int) ($charBudget * 0.4);
        if ($wantCode) {
            $hits = $this->searchCode($project, $queries, $packageFilters, $notes);
            $sections[] = $this->formatCodeHits($hits, $codeBudget);
        }

        // Tier 2: Context7.
        if (!$codeOnly && $this->context7Enabled($context)) {
            $libraries = $this->libraries($project, $docSets, $context);
            $remaining = $charBudget - strlen(implode("\n", $sections));
            $sections[] = $this->searchContext7($project, $libraries, $queries, max(1500, $remaining), $notes);
        } elseif (!$codeOnly) {
            $notes[] = 'Hosted docs are disabled (boost.json search_docs.context7 = false).';
        }

        $header = '# Docs for ' . $project->editionLabel() . ' ' . ($project->magentoVersion() ?? '2.4.x')
            . ($project->isMageOs() ? ' (Mage-OS ' . $project->mageOsVersion() . ')' : '') . "\n"
            . 'Queries: ' . implode(' | ', $queries) . "\n";
        $body = $header . "\n" . implode("\n\n", array_filter($sections));
        if ($notes !== []) {
            $body .= "\n\n---\nNotes: " . implode(' ', array_unique($notes));
        }
        if (strlen($body) > $charBudget + 400) {
            $body = substr($body, 0, $charBudget) . "\n\n[truncated: raise token_limit for more]";
        }
        return $body;
    }

    // ---------------------------------------------------------------------------------------
    // Tier 1: installed code
    // ---------------------------------------------------------------------------------------

    /**
     * @return array<int, array{file: string, score: float, line: int, snippet: string}>
     */
    private function searchCode(Project $project, array $queries, array $packageFilters, array &$notes): array
    {
        $roots = $this->codeRoots($project, $packageFilters);
        if ($roots === []) {
            $notes[] = 'No installed code matched the package filter.';
            return [];
        }
        $terms = $this->terms($queries);
        if ($terms === []) {
            return [];
        }

        $candidates = $this->ripgrepCandidates($roots, $terms);
        $deadline = microtime(true) + self::SCAN_SECONDS;
        $timedOut = false;
        if ($candidates === null) {
            $candidates = $this->scanCandidates($roots, $terms, $deadline, $timedOut);
        }
        if ($timedOut) {
            $notes[] = 'The code scan stopped at its time limit; pass "packages" (e.g. magento/module-catalog) to narrow it.';
        }

        $contents = [];
        $docFreq = array_fill_keys($terms, 0);
        foreach (array_slice($candidates, 0, 600) as $file) {
            $content = @file_get_contents($file, false, null, 0, self::MAX_FILE_BYTES);
            if ($content === false || $content === '') {
                continue;
            }
            $contents[$file] = $content;
            $lower = strtolower($content);
            foreach ($terms as $term) {
                if (str_contains($lower, $term)) {
                    $docFreq[$term]++;
                }
            }
        }
        // Rare terms matter more than common ones ("foreign" beats "key").
        $total = max(1, count($contents));
        $weights = [];
        foreach ($docFreq as $term => $df) {
            $weights[$term] = log(1 + $total / max(1, $df));
        }
        $hits = [];
        $phrases = array_map('strtolower', $queries);
        foreach ($contents as $file => $content) {
            $hit = $this->scoreFile($project, $file, $content, $weights, $phrases);
            if ($hit !== null) {
                $hits[] = $hit;
            }
        }
        usort($hits, static fn ($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($hits, 0, 8);
    }

    /** @return string[] */
    private function codeRoots(Project $project, array $packageFilters): array
    {
        if ($packageFilters !== []) {
            $roots = [];
            foreach ($packageFilters as $name) {
                $package = $project->package($name);
                if ($package !== null && $package['path'] !== null) {
                    $roots[] = $package['path'];
                    continue;
                }
                // Mage-OS replaces magento/*: magento/module-catalog -> mage-os/module-catalog.
                if (str_starts_with($name, 'magento/')) {
                    $alt = $project->package('mage-os/' . substr($name, 8));
                    if ($alt !== null && $alt['path'] !== null) {
                        $roots[] = $alt['path'];
                    }
                }
            }
            return $roots;
        }
        $vendor = $project->vendorDir();
        $roots = [];
        foreach (['magento', 'mage-os', 'hyva-themes', 'swissup'] as $dir) {
            if (is_dir($vendor . '/' . $dir)) {
                $roots[] = $vendor . '/' . $dir;
            }
        }
        if (is_dir($project->path('app/code'))) {
            $roots[] = $project->path('app/code');
        }
        return $roots;
    }

    /** Distinct lower-case words of 3+ chars, without stop words. @return string[] */
    private function terms(array $queries): array
    {
        static $stop = ['the', 'and', 'for', 'how', 'with', 'what', 'use', 'using', 'from', 'into', 'magento', 'does', 'can', 'add', 'get', 'set', 'php', 'file'];
        $terms = [];
        foreach ($queries as $query) {
            foreach (preg_split('/[^\p{L}\p{N}_:\\\\.-]+/u', strtolower($query)) ?: [] as $word) {
                $word = trim($word, '.-:');
                if (mb_strlen($word) >= 3 && !in_array($word, $stop, true)) {
                    $terms[$word] = true;
                }
            }
        }
        return array_slice(array_keys($terms), 0, 8);
    }

    /** Files containing any term, via a real ripgrep binary. Null when rg is unavailable. */
    private function ripgrepCandidates(array $roots, array $terms): ?array
    {
        $rg = $this->ripgrepBinary();
        if ($rg === null) {
            return null;
        }
        $args = [$rg, '-l', '-i', '-F', '--no-messages', '--max-filesize', '400K'];
        foreach (['README.md', '*.xsd', 'schema.graphqls', 'webapi.xml', '**/Api/**/*.php'] as $glob) {
            $args[] = '-g';
            $args[] = $glob;
        }
        foreach ($terms as $term) {
            $args[] = '-e';
            $args[] = $term;
        }
        foreach ($roots as $root) {
            $args[] = $root;
        }
        $command = implode(' ', array_map('escapeshellarg', $args));
        $output = [];
        $code = 0;
        @exec($command . ' 2>/dev/null', $output, $code);
        return array_values(array_filter($output, 'is_file'));
    }

    private function ripgrepBinary(): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $candidate = rtrim($dir, '/') . '/rg';
            if ($dir !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /** PHP fallback: walk the roots for doc-like files containing any term, until the deadline. */
    private function scanCandidates(array $roots, array $terms, float $deadline, bool &$timedOut): array
    {
        $found = [];
        foreach ($roots as $root) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS),
                    static function (\SplFileInfo $file): bool {
                        if ($file->isDir()) {
                            return !in_array($file->getFilename(), ['Test', 'tests', 'node_modules', '.git', 'web', 'i18n', 'Fixtures', 'dev'], true);
                        }
                        return true;
                    }
                ),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iterator as $file) {
                if (microtime(true) > $deadline) {
                    $timedOut = true;
                    return $found;
                }
                $path = $file->getPathname();
                $name = $file->getFilename();
                $isDoc = $name === 'README.md' || str_ends_with($name, '.xsd') || $name === 'schema.graphqls' || $name === 'webapi.xml'
                    || (str_ends_with($name, 'Interface.php') && str_contains($path, '/Api/'));
                if (!$isDoc || $file->getSize() > self::MAX_FILE_BYTES) {
                    continue;
                }
                $content = @file_get_contents($path);
                if ($content === false) {
                    continue;
                }
                $lower = strtolower($content);
                foreach ($terms as $term) {
                    if (str_contains($lower, $term)) {
                        $found[] = $path;
                        break;
                    }
                }
            }
        }
        return $found;
    }

    /** @param array<string, float> $weights term => idf weight */
    private function scoreFile(Project $project, string $file, string $content, array $weights, array $phrases): ?array
    {
        $terms = array_keys($weights);
        $lower = strtolower($content);
        $score = 0.0;
        $matched = 0;
        foreach ($weights as $term => $weight) {
            $count = substr_count($lower, $term);
            if ($count > 0) {
                $matched++;
                $score += $weight * (3 + log(1 + min($count, 20)));
            }
        }
        if ($matched === 0) {
            return null;
        }
        $relative = self::relativePath($project, $file);
        $relLower = strtolower($relative);
        $score *= $matched / count($terms);
        foreach ($weights as $term => $weight) {
            if (str_contains($relLower, $term)) {
                $score += 2 * $weight;
            }
        }
        foreach ($phrases as $phrase) {
            if (mb_strlen($phrase) > 6 && str_contains($lower, $phrase)) {
                $score += 6;
            }
        }
        $score += match (true) {
            str_contains($relative, '/Api/') => 2,
            str_ends_with($relative, '.xsd') => 1.5,
            str_ends_with($relative, 'README.md') => 1,
            default => 0,
        };

        // Snippet: the window of lines with the most term hits.
        $lines = explode("\n", $content);
        $bestLine = 0;
        $bestHits = -1;
        foreach ($lines as $i => $line) {
            $l = strtolower($line);
            $h = 0;
            foreach ($terms as $term) {
                if (str_contains($l, $term)) {
                    $h++;
                }
            }
            if ($h > $bestHits) {
                [$bestHits, $bestLine] = [$h, $i];
            }
        }
        $start = max(0, $bestLine - 6);
        $snippet = implode("\n", array_slice($lines, $start, 24));
        return ['file' => $relative, 'score' => round($score, 2), 'line' => $start + 1, 'snippet' => rtrim($snippet)];
    }

    private static function relativePath(Project $project, string $file): string
    {
        $root = rtrim((string) (realpath($project->root()) ?: $project->root()), '/');
        $real = (string) (realpath($file) ?: $file);
        if (str_starts_with($real, $root . '/')) {
            return substr($real, strlen($root) + 1);
        }
        return preg_replace('#^\./#', '', $file) ?? $file;
    }

    private function formatCodeHits(array $hits, int $budget): string
    {
        if ($hits === []) {
            return "## Installed code\nNo matches in installed module docs, XSDs or service contracts.";
        }
        $out = "## Installed code (exact installed version)\n";
        foreach ($hits as $hit) {
            $ext = pathinfo($hit['file'], PATHINFO_EXTENSION);
            $lang = match ($ext) { 'php' => 'php', 'xsd', 'xml' => 'xml', 'graphqls' => 'graphql', default => '' };
            $block = "\n### {$hit['file']}:{$hit['line']}\n" . ($ext === 'md' ? $hit['snippet'] : "```{$lang}\n{$hit['snippet']}\n```") . "\n";
            if (strlen($out) + strlen($block) > $budget) {
                break;
            }
            $out .= $block;
        }
        return rtrim($out);
    }

    // ---------------------------------------------------------------------------------------
    // Tier 2: Context7
    // ---------------------------------------------------------------------------------------

    private function context7Enabled(ToolContext $context): bool
    {
        $setting = $context->config->get('search_docs');
        return !(is_array($setting) && array_key_exists('context7', $setting) && $setting['context7'] === false);
    }

    /** @return string[] */
    private function libraries(Project $project, array $docSets, ToolContext $context): array
    {
        $docSets = array_values(array_diff($docSets, ['code']));
        if ($docSets === []) {
            $docSets = ['magento'];
            if ($project->isMageOs()) {
                array_unshift($docSets, 'mage-os');
            }
            if ($project->isAdobeCommerce()) {
                $docSets[] = 'adobe-commerce';
            }
            if ($project->isCloud()) {
                $docSets[] = 'cloud';
            }
            if ($project->hasPackage('magento/services-connector') || $project->moduleEnabled('Magento_ServicesConnector')) {
                $docSets[] = 'services';
            }
            if ($project->usesHyva()) {
                array_unshift($docSets, 'hyva');
            }
            $docSets[] = 'webapi';
        }
        $ids = [];
        foreach ($docSets as $set) {
            foreach (self::LIBRARIES[$set] ?? [] as $id) {
                $ids[$id] = true;
            }
        }
        $setting = $context->config->get('search_docs');
        foreach ((array) (is_array($setting) ? ($setting['libraries'] ?? []) : []) as $extra) {
            if (is_string($extra) && preg_match('#^/[\w.-]+/[\w.-]+(/[\w.-]+)?$#', $extra)) {
                $ids[$extra] = true;
            }
        }
        return array_slice(array_keys($ids), 0, 5);
    }

    private function searchContext7(Project $project, array $libraries, array $queries, int $budget, array &$notes): string
    {
        if ($libraries === []) {
            return '';
        }
        $query = implode('; ', $queries);
        $perLibrary = max(800, intdiv($budget, count($libraries)));
        $dropAdobe = !$project->isAdobeCommerce();
        $out = '';
        $failures = 0;
        $deadline = microtime(true) + 20;
        foreach ($libraries as $library) {
            if (microtime(true) > $deadline) {
                $notes[] = 'Stopped querying hosted docs after 20s.';
                break;
            }
            // Only the library id and the agent's query text leave the machine.
            $url = self::CONTEXT7_URL . '?' . http_build_query([
                'libraryId' => $library,
                'query' => $query,
                'type' => 'txt',
                'tokens' => (int) ($perLibrary / 4) + 500,
            ]);
            [$status, $text] = $this->httpGet($url);
            if ($status !== 200 || $text === '') {
                $failures++;
                $notes[] = "Context7 {$library} unavailable" . ($status > 0 ? " (HTTP {$status})" : ' (network/timeout)') . '.';
                continue;
            }
            $text = $this->filterSnippets($text, $dropAdobe, $library);
            if ($text === '') {
                continue;
            }
            if (strlen($text) > $perLibrary) {
                $text = substr($text, 0, $perLibrary) . "\n[...]";
            }
            $out .= "\n\n## {$library} (Context7)\n" . trim($text);
            if (strlen($out) > $budget) {
                break;
            }
        }
        if ($out === '' && $failures === count($libraries)) {
            return "## Hosted docs\nContext7 could not be reached. Use the installed-code results above, or ask the user for internet access.";
        }
        if ($dropAdobe) {
            $notes[] = 'Hosted results marked Adobe Commerce-only or SaaS-only were removed because this is ' . $project->editionLabel() . '.';
        }
        return ltrim($out);
    }

    /**
     * Context7 txt output separates snippets with lines of dashes/equals. Drop SaaS-only snippets
     * always (Boost never runs on Adobe Commerce as a Cloud Service) and Adobe-only snippets on
     * Open Source / Mage-OS - except from Adobe-specific libraries the agent asked for.
     */
    private function filterSnippets(string $text, bool $dropAdobe, string $library): string
    {
        $chunks = preg_split('/\n-{20,}\n/', $text) ?: [$text];
        $adobeLibrary = in_array($library, array_merge(self::LIBRARIES['adobe-commerce'], self::LIBRARIES['cloud'], self::LIBRARIES['services']), true);
        $kept = [];
        foreach ($chunks as $chunk) {
            $lower = strtolower($chunk);
            if (trim($chunk) === '') {
                continue;
            }
            if ($this->containsAny($lower, self::SAAS_MARKERS)) {
                continue;
            }
            if ($dropAdobe && !$adobeLibrary && $this->containsAny($lower, self::ADOBE_ONLY_MARKERS)) {
                continue;
            }
            $kept[] = trim($chunk);
        }
        return implode("\n\n---\n\n", $kept);
    }

    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }
        return false;
    }

    /** @return array{0: int, 1: string} */
    private function httpGet(string $url): array
    {
        $headers = ['Accept: text/plain', 'User-Agent: magento-boost-search-docs'];
        $key = getenv('CONTEXT7_API_KEY');
        if (is_string($key) && $key !== '') {
            $headers[] = 'Authorization: Bearer ' . $key;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => self::CONTEXT7_TIMEOUT,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 2,
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return [$body === false ? 0 : $status, is_string($body) ? $body : ''];
        }
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => self::CONTEXT7_TIMEOUT,
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        return [$status, is_string($body) ? $body : ''];
    }
}
