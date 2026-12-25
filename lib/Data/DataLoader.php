<?php
declare(strict_types=1);

namespace CNA\Data;

use RuntimeException;

/**
 * Canonical static data loader for Campaign for North Africa (1979).
 * Loads and caches all 78 tables with RFC-6902 errata overlays applied,
 * exposes MapGraph, OARegistry, ScenarioLoader, and rules/rulings search.
 */
final class DataLoader
{
    private readonly string $dataDir;
    private readonly string $projectRoot;

    /** @var array<string, array<mixed>> */
    private array $rawTableCache = [];

    /** @var array<string, array<mixed>> */
    private array $patchedTableCache = [];

    /** @var array<int, array<string, mixed>>|null */
    private ?array $errataCache = null;

    /** @var array<string, array<int, array<string, mixed>>>|null */
    private ?array $errataByTable = null;

    private ?MapGraph $mapGraph = null;
    private ?OARegistry $oaRegistry = null;
    private ?ScenarioLoader $scenarioLoader = null;

    /** @var array<int, array{file: string, rel: string, type: string, title: string, content: string}>|null */
    private ?array $rulesCorpus = null;

    public function __construct(?string $dataDir = null, ?string $projectRoot = null)
    {
        $resolvedData = $dataDir ?? (dirname(__DIR__, 2) . '/data');
        $this->dataDir = rtrim($resolvedData, '/\\');
        $this->projectRoot = rtrim($projectRoot ?? dirname($this->dataDir), '/\\');
    }

    public function dataDir(): string
    {
        return $this->dataDir;
    }

    public function projectRoot(): string
    {
        return $this->projectRoot;
    }

    /**
     * Lists all canonical table names in data/tables/*.json (sorted).
     *
     * @return string[]
     */
    public function tableNames(): array
    {
        $files = glob($this->dataDir . '/tables/*.json') ?: [];
        $names = array_map(static fn(string $f): string => basename($f, '.json'), $files);
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * Loads a canonical table by name, optionally applying all matching RFC-6902 errata overlays.
     *
     * @return array<mixed>
     */
    public function table(string $name, bool $applyErrata = true): array
    {
        $cleanName = str_starts_with($name, 'table:') ? substr($name, 6) : $name;
        if (preg_match('/^[a-z0-9-]+$/', $cleanName) !== 1) {
            throw new RuntimeException("Invalid table name: '{$name}'.");
        }

        if (!$applyErrata && isset($this->rawTableCache[$cleanName])) {
            return $this->rawTableCache[$cleanName];
        }
        if ($applyErrata && isset($this->patchedTableCache[$cleanName])) {
            return $this->patchedTableCache[$cleanName];
        }

        if (!isset($this->rawTableCache[$cleanName])) {
            $path = $this->dataDir . '/tables/' . $cleanName . '.json';
            $this->rawTableCache[$cleanName] = $this->readJsonFile($path);
        }

        if (!$applyErrata) {
            return $this->rawTableCache[$cleanName];
        }

        $data = $this->rawTableCache[$cleanName];
        $overlays = $this->errataForTable($cleanName);
        foreach ($overlays as $overlay) {
            $patches = $overlay['patches'] ?? [];
            if (is_array($patches) && $patches !== []) {
                $data = ErrataPatcher::apply($data, $patches);
            }
        }

        $this->patchedTableCache[$cleanName] = $data;
        return $data;
    }

    /**
     * Returns all loaded errata overlay definitions from data/errata/E-*.json, sorted by id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function errataIndex(): array
    {
        $this->loadErrata();
        return $this->errataCache ?? [];
    }

    /**
     * Returns errata overlays targeting a specific table name.
     *
     * @return array<int, array<string, mixed>>
     */
    public function errataForTable(string $tableName): array
    {
        $this->loadErrata();
        $clean = str_starts_with($tableName, 'table:') ? substr($tableName, 6) : $tableName;
        return $this->errataByTable[$clean] ?? [];
    }

    public function mapGraph(): MapGraph
    {
        if ($this->mapGraph === null) {
            $this->mapGraph = new MapGraph($this->dataDir . '/map');
        }
        return $this->mapGraph;
    }

    public function oa(): OARegistry
    {
        if ($this->oaRegistry === null) {
            $this->oaRegistry = new OARegistry($this);
        }
        return $this->oaRegistry;
    }

    public function scenarioLoader(): ScenarioLoader
    {
        if ($this->scenarioLoader === null) {
            $this->scenarioLoader = new ScenarioLoader($this);
        }
        return $this->scenarioLoader;
    }

    /**
     * Loads a scenario by id ('scenario:campaign-game') or slug ('campaign-game'),
     * recursively resolving 'extends' and resolving initial setup placements.
     *
     * @return array<string, mixed>
     */
    public function scenario(string $idOrSlug, bool $resolveSetup = true): array
    {
        return $this->scenarioLoader()->load($idOrSlug, $resolveSetup);
    }

    /**
     * Lists metadata summaries for all 9 scenarios.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listScenarios(): array
    {
        return $this->scenarioLoader()->listAll();
    }

    /**
     * Looks up rules and rulings by SPI case number (e.g. '8.37', '52.6', '§15.79'),
     * ruling ID ('R-027'), errata ID ('E-008'), or free-text topic ('pasta', 'malta', 'barrage').
     *
     * @return array<int, array<string, mixed>>
     */
    public function lookupRule(string $query, int $limit = 10): array
    {
        $q = trim($query);
        if ($q === '') {
            return [];
        }
        $limit = max(1, min($limit, 50));

        // 1. Direct Ruling lookup (e.g. R-027)
        if (preg_match('/^R-(\d{3})$/i', $q, $m) === 1) {
            $rid = 'R-' . $m[1];
            $path = $this->projectRoot . '/rulings/' . $rid . '.md';
            if (is_file($path)) {
                $content = (string) file_get_contents($path);
                return [[
                    'source_type' => 'ruling',
                    'id' => $rid,
                    'file' => 'rulings/' . $rid . '.md',
                    'title' => self::extractTitle($content, $rid),
                    'excerpt' => self::trimExcerpt($content, 2000),
                    'score' => 100,
                ]];
            }
        }

        // 2. Direct Errata lookup (e.g. E-008)
        if (preg_match('/^E-(\d{3})$/i', $q, $m) === 1) {
            $eid = 'E-' . $m[1];
            foreach ($this->errataIndex() as $err) {
                if (($err['id'] ?? '') === $eid) {
                    return [[
                        'source_type' => 'errata',
                        'id' => $eid,
                        'file' => 'data/errata/' . $eid . '.json',
                        'title' => "{$eid} — table:{$err['table']}",
                        'excerpt' => (string) ($err['summary'] ?? ''),
                        'affects' => $err['affects'] ?? [],
                        'table' => $err['table'] ?? null,
                        'score' => 100,
                    ]];
                }
            }
            $indexPath = $this->dataDir . '/errata/INDEX.md';
            if (is_file($indexPath)) {
                $lines = file($indexPath, FILE_IGNORE_NEW_LINES) ?: [];
                foreach ($lines as $line) {
                    if (str_contains($line, "| {$eid} |")) {
                        return [[
                            'source_type' => 'errata',
                            'id' => $eid,
                            'file' => 'data/errata/INDEX.md',
                            'title' => $eid,
                            'excerpt' => trim($line),
                            'score' => 95,
                        ]];
                    }
                }
            }
        }

        $corpus = $this->loadRulesCorpus();
        $results = [];

        // 3. SPI Case number lookup (e.g. '52.6', '§8.37', '15.79', 'CNA1979:52.6')
        $caseClean = preg_replace('/^(?:CNA1979:|§|case\s+)/i', '', $q) ?? $q;
        $isCase = preg_match('/^\d{1,2}(?:\.\d{1,3})?$/', $caseClean) === 1;

        if ($isCase) {
            $casePattern = '/(?:^|[^0-9])' . preg_quote($caseClean, '/') . '(?:[^0-9]|$)/';
            $spiBlockPattern = '/^:::\s*spi\b[^\n]*\b' . preg_quote($caseClean, '/') . '\b/m';

            foreach ($corpus as $doc) {
                $score = 0;
                $excerpt = '';

                if ($doc['type'] === 'rule' && preg_match($spiBlockPattern, $doc['content'], $m, PREG_OFFSET_CAPTURE) === 1) {
                    $score = 90;
                    $excerpt = self::extractSectionAround($doc['content'], (int) $m[0][1], 1400);
                } elseif ($doc['type'] === 'ruling' && preg_match('/^affects:\s*\[[^\]]*\b' . preg_quote($caseClean, '/') . '\b/m', $doc['content']) === 1) {
                    $score = 80;
                    $excerpt = self::trimExcerpt($doc['content'], 1200);
                } elseif (preg_match($casePattern, $doc['content'], $m, PREG_OFFSET_CAPTURE) === 1) {
                    $score = 40;
                    $excerpt = self::extractSectionAround($doc['content'], (int) $m[0][1], 900);
                }

                if ($score > 0) {
                    $results[] = [
                        'source_type' => $doc['type'],
                        'id' => $doc['type'] === 'ruling' ? basename($doc['rel'], '.md') : $doc['rel'],
                        'file' => $doc['rel'],
                        'title' => $doc['title'],
                        'excerpt' => $excerpt,
                        'score' => $score,
                    ];
                }
            }
        } else {
            // 4. Keyword / phrase search
            $qLower = mb_strtolower($q);
            $terms = array_values(array_filter(
                preg_split('/\s+/', $qLower) ?: [],
                static fn(string $t): bool => mb_strlen($t) >= 2
            ));
            if ($terms === []) {
                $terms = [$qLower];
            }

            foreach ($corpus as $doc) {
                $titleLower = mb_strtolower($doc['title']);
                $contentLower = mb_strtolower($doc['content']);
                $score = 0;
                $firstPos = null;

                if (str_contains($titleLower, $qLower)) {
                    $score += 60;
                }
                $phrasePos = mb_strpos($contentLower, $qLower);
                if ($phrasePos !== false) {
                    $score += 35;
                    $firstPos = strpos(strtolower($doc['content']), strtolower($q));
                }

                $matchedTerms = 0;
                foreach ($terms as $term) {
                    if (str_contains($titleLower, $term)) {
                        $score += 18;
                        $matchedTerms++;
                    } elseif (str_contains($contentLower, $term)) {
                        $count = substr_count($contentLower, $term);
                        $score += min(15, 5 + $count);
                        $matchedTerms++;
                        if ($firstPos === null) {
                            $p = stripos($doc['content'], $term);
                            if ($p !== false) {
                                $firstPos = $p;
                            }
                        }
                    }
                }

                if ($score > 0 && $matchedTerms === count($terms)) {
                    $score += 15;
                }
                if ($score > 0) {
                    $excerpt = $firstPos !== null
                        ? self::extractSectionAround($doc['content'], $firstPos, 1000)
                        : self::trimExcerpt($doc['content'], 1000);
                    $results[] = [
                        'source_type' => $doc['type'],
                        'id' => $doc['type'] === 'ruling' ? basename($doc['rel'], '.md') : $doc['rel'],
                        'file' => $doc['rel'],
                        'title' => $doc['title'],
                        'excerpt' => $excerpt,
                        'score' => $score,
                    ];
                }
            }
        }

        usort($results, static function (array $a, array $b): int {
            $cmp = $b['score'] <=> $a['score'];
            return $cmp !== 0 ? $cmp : strcmp((string) $a['file'], (string) $b['file']);
        });

        return array_slice($results, 0, $limit);
    }

    /**
     * Reads and decodes a JSON file from disk.
     *
     * @return array<mixed>
     */
    public function readJsonFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("JSON data file not found: {$path}");
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Unable to read JSON file: {$path}");
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException("Invalid JSON in {$path}: " . json_last_error_msg());
        }
        return $decoded;
    }

    private function loadErrata(): void
    {
        if ($this->errataCache !== null) {
            return;
        }
        $files = glob($this->dataDir . '/errata/E-*.json') ?: [];
        sort($files, SORT_STRING);

        $list = [];
        $byTable = [];
        foreach ($files as $file) {
            $item = $this->readJsonFile($file);
            $table = (string) ($item['table'] ?? '');
            $entry = [
                'id' => (string) ($item['id'] ?? basename($file, '.json')),
                'table' => $table,
                'affects' => is_array($item['affects'] ?? null) ? $item['affects'] : [],
                'sources' => is_array($item['sources'] ?? null) ? $item['sources'] : [],
                'summary' => (string) ($item['summary'] ?? ''),
                'patches' => is_array($item['patches'] ?? null) ? $item['patches'] : [],
                'patch_count' => is_array($item['patches'] ?? null) ? count($item['patches']) : 0,
            ];
            $list[] = $entry;
            if ($table !== '') {
                $byTable[$table][] = $entry;
            }
        }

        $this->errataCache = $list;
        $this->errataByTable = $byTable;
    }

    /**
     * @return array<int, array{file: string, rel: string, type: string, title: string, content: string}>
     */
    private function loadRulesCorpus(): array
    {
        if ($this->rulesCorpus !== null) {
            return $this->rulesCorpus;
        }

        $docs = [];
        $rulesDir = $this->projectRoot . '/rules';
        if (is_dir($rulesDir)) {
            $iter = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($rulesDir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iter as $fileInfo) {
                if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'md') {
                    continue;
                }
                $full = $fileInfo->getPathname();
                $rel = str_replace('\\', '/', ltrim(substr($full, strlen($this->projectRoot)), '/\\'));
                $content = (string) @file_get_contents($full);
                $docs[] = [
                    'file' => $full,
                    'rel' => $rel,
                    'type' => 'rule',
                    'title' => self::extractTitle($content, basename($rel, '.md')),
                    'content' => $content,
                ];
            }
        }

        $rulingsDir = $this->projectRoot . '/rulings';
        if (is_dir($rulingsDir)) {
            $files = glob($rulingsDir . '/R-*.md') ?: [];
            sort($files, SORT_STRING);
            foreach ($files as $full) {
                $rel = 'rulings/' . basename($full);
                $content = (string) @file_get_contents($full);
                $docs[] = [
                    'file' => $full,
                    'rel' => $rel,
                    'type' => 'ruling',
                    'title' => self::extractTitle($content, basename($full, '.md')),
                    'content' => $content,
                ];
            }
        }

        $this->rulesCorpus = $docs;
        return $docs;
    }

    private static function extractTitle(string $markdown, string $fallback): string
    {
        if (preg_match('/^#\s+(.+)$/m', $markdown, $m) === 1) {
            return trim($m[1]);
        }
        if (preg_match('/^title:\s*(.+)$/m', $markdown, $m) === 1) {
            return trim($m[1], " \t\"'");
        }
        return $fallback;
    }

    private static function extractSectionAround(string $text, int $offset, int $maxLen): string
    {
        // Walk back to the nearest heading or paragraph break (UTF-8 safe)
        $before = substr($text, 0, $offset);
        $headingPos = strrpos($before, "\n#");
        $byteStart = $headingPos !== false && ($offset - $headingPos) < 400
            ? $headingPos + 1
            : max(0, $offset - 160);

        // Advance past any UTF-8 continuation bytes (10xxxxxx) so we never split a multibyte char
        $len = strlen($text);
        while ($byteStart < $len && (ord($text[$byteStart]) & 0xC0) === 0x80) {
            $byteStart++;
        }

        $slice = substr($text, $byteStart);
        return self::trimExcerpt($slice, $maxLen);
    }

    private static function trimExcerpt(string $text, int $maxLen): string
    {
        $clean = trim($text);
        if (mb_strlen($clean, 'UTF-8') <= $maxLen) {
            return $clean;
        }
        return rtrim(mb_substr($clean, 0, max(1, $maxLen - 1), 'UTF-8')) . '…';
    }
}
