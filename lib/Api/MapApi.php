<?php
declare(strict_types=1);

namespace CNA\Api;

use CNA\Data\DataLoader;
use CNA\Engine\SequenceOfPlay;

/**
 * Stateless map, scenario catalog, and SPI rules/rulings/errata lookup API.
 */
final class MapApi
{
    public function __construct(private readonly DataLoader $data)
    {
    }

    /**
     * Returns metadata for all 9 scenarios, enriched with calendar dates and UI-friendly fields.
     *
     * @return array<int, array<string, mixed>>
     */
    public function scenarios(): array
    {
        $calendar = $this->data->table('calendar');
        $rawList = $this->data->listScenarios();
        $out = [];

        foreach ($rawList as $sc) {
            $startTurn = (int) ($sc['start']['game_turn'] ?? 1);
            $startOp = (int) ($sc['start']['opstage'] ?? 1);
            $endTurn = (int) ($sc['end']['game_turn'] ?? $startTurn);
            $endOp = (int) ($sc['end']['opstage'] ?? 3);

            $startCal = SequenceOfPlay::calendarForTurn($calendar, $startTurn);
            $endCal = SequenceOfPlay::calendarForTurn($calendar, $endTurn);

            $notes = is_array($sc['notes'] ?? null) ? $sc['notes'] : [];
            $description = $notes !== []
                ? implode(' ', array_slice(array_map('strval', $notes), 0, 2))
                : sprintf(
                    'GT %d/%d (%s) through GT %d/%d (%s).',
                    $startTurn,
                    $startOp,
                    $startCal['label'],
                    $endTurn,
                    $endOp,
                    $endCal['label']
                );

            $out[] = [
                'id' => (string) $sc['id'],
                'slug' => (string) $sc['slug'],
                'name' => (string) $sc['name'],
                'group' => isset($sc['group']) ? (int) $sc['group'] : null,
                'extends' => $sc['extends'] ?? null,
                'start' => [
                    'turn' => $startTurn,
                    'game_turn' => $startTurn,
                    'opstage' => $startOp,
                    'date' => $startCal['label'],
                ],
                'end' => [
                    'turn' => $endTurn,
                    'game_turn' => $endTurn,
                    'opstage' => $endOp,
                    'date' => $endCal['label'],
                ],
                'turn_count' => max(1, $endTurn - $startTurn + 1),
                'victory_kind' => $sc['victory_kind'] ?? null,
                'description' => $description,
                'notes' => $notes,
                'sources' => is_array($sc['sources'] ?? null) ? $sc['sources'] : [],
            ];
        }

        return $out;
    }

    /**
     * Exports full static map geometry (7,073 hexes, 4,365 hexsides, A-E seams,
     * 51 places, regions, and 6 sheets) for browser rendering and caching.
     *
     * @return array<string, mixed>
     */
    public function mapStatic(): array
    {
        return $this->data->mapGraph()->exportStaticPayload();
    }

    /**
     * Fast deterministic ETag derived from the canonical map JSON files' mtimes & sizes.
     */
    public function mapStaticEtag(): string
    {
        $mapDir = $this->data->dataDir() . '/map';
        $files = ['sheets.json', 'hexes.json', 'hexsides.json', 'seams.json', 'places.json', 'regions.json'];
        $parts = ['cna-map-v1'];
        foreach ($files as $f) {
            $path = $mapDir . '/' . $f;
            if (is_file($path)) {
                $parts[] = $f . ':' . (int) filesize($path) . ':' . (int) filemtime($path);
            }
        }
        return 'cna-map-' . substr(sha1(implode('|', $parts)), 0, 16);
    }

    /**
     * Searches rules/, rulings/ (R-nnn and V-nnn), data/errata/E-*.json, and data/errata/INDEX.md
     * by SPI case number (e.g. '52.6', '15.79'), ruling ID ('R-027'), errata ID ('E-025'), or keyword.
     *
     * @return array{query: string, count: int, results: array<int, array<string, mixed>>}
     */
    public function rulesLookup(string $ref, int $limit = 10): array
    {
        $query = trim($ref);
        $limit = max(1, min($limit, 50));
        if ($query === '') {
            return ['query' => '', 'count' => 0, 'results' => []];
        }

        $results = [];
        $seenKeys = [];

        // 1. Direct Variant ruling lookup (e.g. V-001)
        if (preg_match('/^V-(\d{3})$/i', $query, $m) === 1) {
            $vid = 'V-' . $m[1];
            $vPath = $this->data->projectRoot() . '/rulings/' . $vid . '.md';
            if (is_file($vPath)) {
                $content = trim((string) file_get_contents($vPath));
                $title = self::extractHeading($content, $vid);
                $body = self::trimBody($content, 2000);
                $results[] = self::formatEntry($vid, $title, $body, 'rulings/' . $vid . '.md', 'ruling', 100);
                $seenKeys['rulings/' . $vid . '.md'] = true;
            }
        }

        // 2. Delegate primary lookup to DataLoader (covers R-nnn, E-nnn, SPI case numbers, and keyword corpus)
        foreach ($this->data->lookupRule($query, $limit) as $item) {
            $id = (string) ($item['id'] ?? $item['file'] ?? $query);
            $source = (string) ($item['file'] ?? '');
            $dedupeKey = $source !== '' ? $source : $id;
            if (isset($seenKeys[$dedupeKey])) {
                continue;
            }
            $seenKeys[$dedupeKey] = true;

            $entry = self::formatEntry(
                $id,
                (string) ($item['title'] ?? $id),
                (string) ($item['excerpt'] ?? ''),
                $source !== '' ? $source : null,
                (string) ($item['source_type'] ?? 'rule'),
                (int) ($item['score'] ?? 50)
            );
            if (isset($item['affects'])) {
                $entry['affects'] = $item['affects'];
            }
            if (isset($item['table'])) {
                $entry['table'] = $item['table'];
            }
            $results[] = $entry;
        }

        // 3. Search data/errata/INDEX.md for errata IDs, SPI case numbers, or keywords
        foreach ($this->searchErrataIndex($query) as $errEntry) {
            $id = (string) $errEntry['id'];
            // Avoid duplicating an E-nnn item already returned from data/errata/E-nnn.json
            if (isset($seenKeys['data/errata/' . $id . '.json']) || isset($seenKeys['errata:' . $id])) {
                continue;
            }
            $seenKeys['errata:' . $id] = true;
            $results[] = $errEntry;
        }

        usort($results, static function (array $a, array $b): int {
            $cmp = ((int) $b['score']) <=> ((int) $a['score']);
            return $cmp !== 0 ? $cmp : strcmp((string) $a['ref'], (string) $b['ref']);
        });

        $sliced = array_slice($results, 0, $limit);
        return [
            'query' => $query,
            'count' => count($sliced),
            'results' => $sliced,
        ];
    }

    /**
     * Parses and searches data/errata/INDEX.md table rows.
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchErrataIndex(string $query): array
    {
        $indexPath = $this->data->dataDir() . '/errata/INDEX.md';
        if (!is_file($indexPath) || !is_readable($indexPath)) {
            return [];
        }

        $cleanCase = preg_replace('/^(?:CNA1979:|SPI\s*|§|case\s+)/i', '', $query) ?? $query;
        $isErrataId = preg_match('/^E-(\d{3})$/i', $query) === 1;
        $isCase = preg_match('/^\d{1,2}(?:\.\d{1,3})?$/', $cleanCase) === 1;
        $qLower = mb_strtolower($query);

        $lines = file($indexPath, FILE_IGNORE_NEW_LINES) ?: [];
        $matches = [];

        foreach ($lines as $line) {
            if (!str_starts_with($line, '| E-')) {
                continue;
            }
            $cols = array_map('trim', explode('|', trim($line, "| \t")));
            if (count($cols) < 5) {
                continue;
            }
            [$eid, $spiItem, $kind, $where, $paraphrase] = $cols;

            $score = 0;
            if ($isErrataId && strcasecmp($eid, $query) === 0) {
                $score = 98;
            } elseif ($isCase && preg_match('/(?:^|[^0-9])' . preg_quote($cleanCase, '/') . '(?:[^0-9]|$)/', $spiItem) === 1) {
                $score = 88;
            } elseif (!$isErrataId && !$isCase) {
                $hay = mb_strtolower("{$eid} {$spiItem} {$kind} {$where} {$paraphrase}");
                if (str_contains($hay, $qLower)) {
                    $score = 72;
                }
            }

            if ($score > 0) {
                $title = "{$eid} (SPI §{$spiItem}, {$kind})";
                $body = "{$paraphrase}\n\nApplied in: {$where}";
                $matches[] = self::formatEntry($eid, $title, $body, 'data/errata/INDEX.md', 'errata', $score) + [
                    'spi_case' => $spiItem,
                    'kind' => $kind,
                    'where_applied' => $where,
                ];
            }
        }

        return $matches;
    }

    /**
     * Formats an entry compatible with both ui-src/src/types.ts RuleEntry and DataLoader output.
     *
     * @return array<string, mixed>
     */
    private static function formatEntry(
        string $id,
        string $title,
        string $body,
        ?string $source,
        string $sourceType,
        int $score
    ): array {
        return [
            'ref' => $id,
            'id' => $id,
            'title' => $title,
            'body' => $body,
            'excerpt' => $body,
            'source' => $source,
            'file' => $source,
            'source_type' => $sourceType,
            'score' => $score,
        ];
    }

    private static function extractHeading(string $markdown, string $fallback): string
    {
        if (preg_match('/^#\s+(.+)$/m', $markdown, $m) === 1) {
            return trim($m[1]);
        }
        return $fallback;
    }

    /**
     * Lists all 78 CC0 reference tables grouped by VASSAL-style chart category.
     *
     * @return array<string, mixed>
     */
    public function tablesList(): array
    {
        $names = $this->data->tableNames();
        $groups = [
            'land_crt' => ['label' => 'Land War & CRTs', 'tables' => []],
            'movement_terrain' => ['label' => 'Movement, Terrain & Weather', 'tables' => []],
            'logistics' => ['label' => 'Logistics, Supply & Production', 'tables' => []],
            'air_malta' => ['label' => 'Air War & Malta', 'tables' => []],
            'organisation_special' => ['label' => 'Organisation, Fleet & Special', 'tables' => []],
        ];

        foreach ($names as $slug) {
            $group = match (true) {
                str_contains($slug, 'assault') || str_contains($slug, 'barrage') || str_contains($slug, 'anti-armour') || str_contains($slug, 'morale') || str_contains($slug, 'prisoner') || str_contains($slug, 'patrol') => 'land_crt',
                str_contains($slug, 'terrain') || str_contains($slug, 'cp-') || str_contains($slug, 'weather') || str_contains($slug, 'season') || str_contains($slug, 'calendar') || str_contains($slug, 'breakdown') || str_contains($slug, 'stacking') || str_contains($slug, 'distance') => 'movement_terrain',
                str_contains($slug, 'air') || str_contains($slug, 'malta') || str_contains($slug, 'pilot') || str_contains($slug, 'flak') || str_contains($slug, 'scramble') || str_contains($slug, 'straf') || str_contains($slug, 'tacair') || str_contains($slug, 'maneuver') => 'air_malta',
                str_contains($slug, 'fuel') || str_contains($slug, 'water') || str_contains($slug, 'ammo') || str_contains($slug, 'ammunition') || str_contains($slug, 'supply') || str_contains($slug, 'truck') || str_contains($slug, 'port') || str_contains($slug, 'convoy') || str_contains($slug, 'production') || str_contains($slug, 'replacement') || str_contains($slug, 'logistics') || str_contains($slug, 'weight') || str_contains($slug, 'motorisation') || str_contains($slug, 'well') || str_contains($slug, 'harbour') => 'logistics',
                default => 'organisation_special',
            };
            $groups[$group]['tables'][] = [
                'id' => $slug,
                'name' => ucwords(str_replace('-', ' ', $slug)),
            ];
        }

        return [
            'count' => count($names),
            'groups' => $groups,
        ];
    }

    /**
     * Returns a single errata-patched CC0 reference table plus any applied errata metadata.
     *
     * @return array<string, mixed>
     */
    public function tableData(string $name, bool $applyErrata = true): array
    {
        $slug = trim(strtolower($name));
        if (str_starts_with($slug, 'table:')) {
            $slug = substr($slug, 6);
        }
        $table = $this->data->table($slug, $applyErrata);
        return [
            'id' => $slug,
            'name' => ucwords(str_replace('-', ' ', $slug)),
            'errata_applied' => $applyErrata,
            'table' => $table,
        ];
    }

    private static function trimBody(string $text, int $maxLen): string
    {
        if (mb_strlen($text, 'UTF-8') <= $maxLen) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, max(1, $maxLen - 1), 'UTF-8')) . '…';
    }
}
