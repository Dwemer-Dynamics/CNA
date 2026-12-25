<?php
declare(strict_types=1);

namespace CNA\Data;

use RuntimeException;
use SplPriorityQueue;

/**
 * Complete hex-map graph across sheets A-E (seamlessly joined via seams.json)
 * plus Malta inset M. Implements exact pointy-top doubled/cube-coordinate hex
 * distances, directional adjacency, hexside features, places, regions, and A* pathfinding.
 */
final class MapGraph
{
    public const MAIN_SHEETS = ['A', 'B', 'C', 'D', 'E'];
    public const ALL_SIDES = ['E', 'SE', 'SW', 'W', 'NW', 'NE'];
    public const DISCONNECTED_DISTANCE = 9999;

    /** @var array<string, array<string, mixed>> */
    private array $sheets = [];

    /** @var array<string, int> Column offsets across A-E for unified global_col */
    private array $sheetColOffsets = [];

    /** @var array<string, array<string, mixed>> */
    private array $hexes = [];

    /** @var array<string, array<string, array{hex: string, features: string[], up: ?string}>> */
    private array $adjacency = [];

    /** @var array<string, array{features: string[], up: ?string}> */
    private array $edgeLookup = [];

    /** @var array<string, array<string, mixed>> */
    private array $places = [];

    /** @var array<string, mixed> */
    private array $regions = [];

    /** @var array<int, array<string, mixed>> */
    private array $rawHexsides = [];

    /** @var array<int, array<string, mixed>> */
    private array $rawSeams = [];

    public function __construct(string $mapDir)
    {
        $dir = rtrim($mapDir, '/\\');
        $sheetsDoc = self::readJson($dir . '/sheets.json');
        $hexesDoc = self::readJson($dir . '/hexes.json');
        $hexsidesDoc = self::readJson($dir . '/hexsides.json');
        $seamsDoc = self::readJson($dir . '/seams.json');
        $placesDoc = self::readJson($dir . '/places.json');
        $regionsDoc = self::readJson($dir . '/regions.json');

        $this->sheets = is_array($sheetsDoc['sheets'] ?? null) ? $sheetsDoc['sheets'] : [];
        $this->regions = $regionsDoc;
        $this->rawHexsides = is_array($hexsidesDoc['hexsides'] ?? null) ? $hexsidesDoc['hexsides'] : [];
        $this->rawSeams = is_array($seamsDoc['seams'] ?? null) ? $seamsDoc['seams'] : [];

        // Compute global column offsets across sheets A-E (matching tools/map_geom.py)
        $offset = 0;
        foreach (self::MAIN_SHEETS as $letter) {
            if (isset($this->sheets[$letter])) {
                $this->sheetColOffsets[$letter] = $offset;
                $offset += (int) $this->sheets[$letter]['cols'][1];
            }
        }

        // Index places and map hex -> place_ids
        $hexToPlaces = [];
        foreach (($placesDoc['places'] ?? []) as $p) {
            $pid = (string) $p['id'];
            $primaryHex = (string) $p['hex'];
            $allPlaceHexes = isset($p['hexes']) && is_array($p['hexes']) && $p['hexes'] !== []
                ? array_values($p['hexes'])
                : [$primaryHex];

            $placeRecord = [
                'id' => $pid,
                'name' => (string) $p['name'],
                'kind' => (string) $p['kind'],
                'port' => (bool) ($p['port'] ?? false),
                'hex' => $primaryHex,
                'hexes' => $allPlaceHexes,
            ];
            $this->places[$pid] = $placeRecord;

            foreach ($allPlaceHexes as $h) {
                $hexToPlaces[$h][] = $pid;
            }
        }

        // Index all hexes
        foreach (($hexesDoc['hexes'] ?? []) as $h) {
            $id = (string) $h['id'];
            [$sheet, $row, $col] = self::parseHexId($id);
            $globalCol = isset($this->sheetColOffsets[$sheet])
                ? $col + $this->sheetColOffsets[$sheet]
                : $col;

            $this->hexes[$id] = [
                'id' => $id,
                'sheet' => $sheet,
                'row' => $row,
                'col' => $col,
                'global_col' => $globalCol,
                'terrain' => (string) $h['terrain'],
                'settlement' => $h['settlement'] ?? null,
                'coastal' => (bool) ($h['coastal'] ?? false),
                'country' => $this->resolveCountry($sheet, $row, $col),
                'place_ids' => $hexToPlaces[$id] ?? [],
            ];
            $this->adjacency[$id] = [];
        }

        // Index intra-sheet hexsides
        foreach ($this->rawHexsides as $hs) {
            if (($hs['b'] ?? null) === null) {
                continue;
            }
            $a = (string) $hs['a'];
            $b = (string) $hs['b'];
            $pairKey = self::pairKey($a, $b);
            $this->edgeLookup[$pairKey] = [
                'features' => is_array($hs['features'] ?? null) ? array_values($hs['features']) : [],
                'up' => isset($hs['up']) && is_string($hs['up']) ? $hs['up'] : null,
            ];
        }

        // Build intra-sheet directional neighbors for every hex
        foreach ($this->hexes as $id => $h) {
            $sheet = $h['sheet'];
            $row = $h['row'];
            $col = $h['col'];
            $sheetDef = $this->sheets[$sheet] ?? null;
            if ($sheetDef === null) {
                continue;
            }
            $shiftedEast = self::rowShiftedEast($row, $sheetDef);
            $lo = $shiftedEast ? $col : $col - 1;
            $hi = $shiftedEast ? $col + 1 : $col;

            $candidates = [
                'E'  => [$row,     $col + 1],
                'SE' => [$row - 1, $hi],
                'SW' => [$row - 1, $lo],
                'W'  => [$row,     $col - 1],
                'NW' => [$row + 1, $lo],
                'NE' => [$row + 1, $hi],
            ];

            foreach ($candidates as $dir => [$nr, $nc]) {
                if ($nr < 0 || $nr >= 100 || $nc < 0 || $nc >= 100) {
                    continue;
                }
                $neighborId = sprintf('%s%02d%02d', $sheet, $nr, $nc);
                if (!isset($this->hexes[$neighborId])) {
                    continue;
                }
                $edge = $this->edgeLookup[self::pairKey($id, $neighborId)] ?? ['features' => [], 'up' => null];
                $this->adjacency[$id][$dir] = [
                    'hex' => $neighborId,
                    'features' => $edge['features'],
                    'up' => $edge['up'],
                ];
            }
        }

        // Stitch cross-sheet seams (A<->B<->C<->D<->E) from seams.json
        foreach ($this->rawSeams as $seam) {
            foreach (($seam['pairs'] ?? []) as $pair) {
                $west = (string) $pair['west'];
                $westSide = (string) $pair['west_side'];
                $east = (string) $pair['east'];
                $eastSide = (string) $pair['east_side'];
                if (!isset($this->hexes[$west]) || !isset($this->hexes[$east])) {
                    continue;
                }
                $features = is_array($pair['features'] ?? null) ? array_values($pair['features']) : [];
                $up = isset($pair['up']) && is_string($pair['up']) ? $pair['up'] : null;

                $this->edgeLookup[self::pairKey($west, $east)] = [
                    'features' => $features,
                    'up' => $up,
                ];

                $this->adjacency[$west][$westSide] = [
                    'hex' => $east,
                    'features' => $features,
                    'up' => $up,
                ];
                $this->adjacency[$east][$eastSide] = [
                    'hex' => $west,
                    'features' => $features,
                    'up' => $up,
                ];
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function hex(string $hexId): ?array
    {
        return $this->hexes[$hexId] ?? null;
    }

    public function hasHex(string $hexId): bool
    {
        return isset($this->hexes[$hexId]);
    }

    /**
     * Returns neighbors keyed by compass direction ('E','SE','SW','W','NW','NE'),
     * seamlessly crossing A-E sheet seams.
     *
     * @return array<string, array{hex: string, features: string[], up: ?string}>
     */
    public function neighbors(string $hexId): array
    {
        return $this->adjacency[$hexId] ?? [];
    }

    /**
     * Returns hexside features between two adjacent hexes (intra-sheet or across seams).
     *
     * @return array{features: string[], up: ?string}
     */
    public function hexsideFeatures(string $fromHex, string $toHex): array
    {
        return $this->edgeLookup[self::pairKey($fromHex, $toHex)] ?? ['features' => [], 'up' => null];
    }

    /**
     * Exact hex distance across sheets A-E (or within Malta M) using unified
     * doubled-width / cube coordinates (matching tools/map_geom.py).
     * Returns 9999 if comparing Malta with A-E or if a hex does not exist.
     */
    public function distance(string $a, string $b): int
    {
        if ($a === $b) {
            return isset($this->hexes[$a]) ? 0 : self::DISCONNECTED_DISTANCE;
        }
        $ha = $this->hexes[$a] ?? null;
        $hb = $this->hexes[$b] ?? null;
        if ($ha === null || $hb === null) {
            return self::DISCONNECTED_DISTANCE;
        }

        $aMalta = $ha['sheet'] === 'M';
        $bMalta = $hb['sheet'] === 'M';
        if ($aMalta !== $bMalta) {
            return self::DISCONNECTED_DISTANCE;
        }

        [$xa, $ra] = $this->doubledCoords($ha);
        [$xb, $rb] = $this->doubledCoords($hb);
        $dx = abs($xa - $xb);
        $dy = abs($ra - $rb);
        return $dy + max(0, intdiv($dx - $dy, 2));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function place(string $placeId): ?array
    {
        return $this->places[$placeId] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function places(): array
    {
        return $this->places;
    }

    /**
     * @return string[]
     */
    public function hexesInRegion(string $region): array
    {
        $out = [];
        foreach ($this->hexes as $id => $h) {
            if ($h['country'] === $region) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * @return string[]
     */
    public function hexesOnSheets(array $sheets): array
    {
        $set = array_flip($sheets);
        $out = [];
        foreach ($this->hexes as $id => $h) {
            if (isset($set[$h['sheet']])) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * @return string[]
     */
    public function hexesWithin(string $centerHex, int $radius): array
    {
        if (!isset($this->hexes[$centerHex]) || $radius < 0) {
            return [];
        }
        if ($radius === 0) {
            return [$centerHex];
        }
        // BFS up to $radius steps is exact and fast on the stitched hex graph
        $visited = [$centerHex => 0];
        $queue = [$centerHex];
        $head = 0;
        while ($head < count($queue)) {
            $cur = $queue[$head++];
            $d = $visited[$cur];
            if ($d >= $radius) {
                continue;
            }
            foreach ($this->adjacency[$cur] as $edge) {
                $nxt = $edge['hex'];
                if (!isset($visited[$nxt])) {
                    $visited[$nxt] = $d + 1;
                    $queue[] = $nxt;
                }
            }
        }
        $keys = array_keys($visited);
        sort($keys, SORT_STRING);
        return $keys;
    }

    /**
     * Hexes strictly west of $hexId across sheets A-E (earlier sheet, or same sheet with lower col).
     *
     * @return string[]
     */
    public function hexesWestOf(string $hexId): array
    {
        $ref = $this->hexes[$hexId] ?? null;
        if ($ref === null || $ref['sheet'] === 'M') {
            return [];
        }
        $refGlobal = $ref['global_col'];
        $out = [];
        foreach ($this->hexes as $id => $h) {
            if ($h['sheet'] !== 'M' && $h['global_col'] < $refGlobal) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * A* shortest path search from $from to $to.
     *
     * $stepCostFn receives ($currentHex, $nextHex, $edge, $nextHexData) and must return
     * a positive float/int cost, or null/INF if impassable.
     * $heuristicWeight defaults to 0.0 (admissible for any custom step cost, with tiny
     * distance tie-breaker); pass e.g. 0.5 when road min-cost is 0.5 CP for pure A*.
     *
     * @param callable(string, string, array{hex: string, features: string[], up: ?string}, array<string, mixed>): (int|float|null) $stepCostFn
     * @return array{path: string[], cost: float}|null
     */
    public function shortestPath(
        string $from,
        string $to,
        callable $stepCostFn,
        int|float $maxCost = 999,
        float $heuristicWeight = 0.0
    ): ?array {
        if (!isset($this->hexes[$from]) || !isset($this->hexes[$to])) {
            return null;
        }
        if ($from === $to) {
            return ['path' => [$from], 'cost' => 0.0];
        }
        if ($this->distance($from, $to) >= self::DISCONNECTED_DISTANCE) {
            return null;
        }

        $maxF = (float) $maxCost;
        $gScore = [$from => 0.0];
        $cameFrom = [];
        $closed = [];

        $open = new SplPriorityQueue();
        $open->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $h0 = $this->heuristic($from, $to, $heuristicWeight);
        // SplPriorityQueue is a max-heap, so negate f-score
        $open->insert($from, -$h0);

        while (!$open->isEmpty()) {
            /** @var string $current */
            $current = $open->extract();
            if (isset($closed[$current])) {
                continue;
            }
            $currentG = $gScore[$current];
            if ($current === $to) {
                return [
                    'path' => self::reconstructPath($cameFrom, $to),
                    'cost' => round($currentG, 4),
                ];
            }
            if ($currentG > $maxF) {
                continue;
            }
            $closed[$current] = true;

            foreach ($this->adjacency[$current] as $edge) {
                $next = $edge['hex'];
                if (isset($closed[$next])) {
                    continue;
                }
                $step = $stepCostFn($current, $next, $edge, $this->hexes[$next]);
                if ($step === null) {
                    continue;
                }
                $stepF = (float) $step;
                if (!is_finite($stepF) || $stepF < 0.0) {
                    continue;
                }

                $tentativeG = $currentG + $stepF;
                if ($tentativeG > $maxF) {
                    continue;
                }

                if (!isset($gScore[$next]) || $tentativeG < $gScore[$next]) {
                    $gScore[$next] = $tentativeG;
                    $cameFrom[$next] = $current;
                    $f = $tentativeG + $this->heuristic($next, $to, $heuristicWeight);
                    $open->insert($next, -$f);
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function allHexes(): array
    {
        return $this->hexes;
    }

    public function hexCount(): int
    {
        return count($this->hexes);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function sheets(): array
    {
        return $this->sheets;
    }

    /**
     * @return array<string, mixed>
     */
    public function regions(): array
    {
        return $this->regions;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function seams(): array
    {
        return $this->rawSeams;
    }

    /**
     * Exports static geometry for GET /api.php?action=map_static.
     *
     * @return array<string, mixed>
     */
    public function exportStaticPayload(): array
    {
        return [
            'meta' => [
                'hex_count' => count($this->hexes),
                'hexside_count' => count($this->rawHexsides),
                'place_count' => count($this->places),
                'sheet_count' => count($this->sheets),
            ],
            'sheets' => $this->sheets,
            'sheet_col_offsets' => $this->sheetColOffsets,
            'hexes' => array_values($this->hexes),
            'hexsides' => $this->rawHexsides,
            'seams' => $this->rawSeams,
            'places' => array_values($this->places),
            'regions' => $this->regions,
        ];
    }

    /**
     * @return array{0: string, 1: int, 2: int}
     */
    public static function parseHexId(string $hexId): array
    {
        if (preg_match('/^([A-Z])(\d{2})(\d{2})$/', $hexId, $m) !== 1) {
            throw new RuntimeException("Invalid hex ID: '{$hexId}'.");
        }
        return [$m[1], (int) $m[2], (int) $m[3]];
    }

    /**
     * @param array<string, mixed> $sheetDef
     */
    private static function rowShiftedEast(int $row, array $sheetDef): bool
    {
        $oddEast = ($sheetDef['odd_rows_shift'] ?? 'west') === 'east';
        return (($row % 2) === 1) === $oddEast;
    }

    /**
     * @param array<string, mixed> $hexData
     * @return array{0: int, 1: int}
     */
    private function doubledCoords(array $hexData): array
    {
        $sheet = (string) $hexData['sheet'];
        $row = (int) $hexData['row'];
        $gCol = (int) $hexData['global_col'];
        $shift = self::rowShiftedEast($row, $this->sheets[$sheet]) ? 1 : 0;
        return [2 * $gCol + $shift, $row];
    }

    private function resolveCountry(string $sheet, int $row, int $col): ?string
    {
        $whole = $this->regions['whole_sheets'] ?? [];
        if (isset($whole[$sheet])) {
            return (string) $whole[$sheet];
        }
        $split = $this->regions['split_sheet'] ?? null;
        if (!is_array($split) || ($split['sheet'] ?? '') !== $sheet) {
            return null;
        }
        $firstEast = $split['first_east_col'][(string) $row] ?? null;
        if ($firstEast === null) {
            return null;
        }
        return $col >= (int) $firstEast ? (string) $split['east'] : (string) $split['west'];
    }

    private function heuristic(string $from, string $to, float $weight): float
    {
        $d = $this->distance($from, $to);
        if ($weight > 0.0) {
            return $d * $weight;
        }
        // Admissible tie-breaker toward goal when stepCostFn minimum is unknown
        return $d * 1e-6;
    }

    /**
     * @param array<string, string> $cameFrom
     * @return string[]
     */
    private static function reconstructPath(array $cameFrom, string $goal): array
    {
        $path = [$goal];
        $cur = $goal;
        while (isset($cameFrom[$cur])) {
            $cur = $cameFrom[$cur];
            $path[] = $cur;
        }
        return array_reverse($path);
    }

    private static function pairKey(string $a, string $b): string
    {
        return strcmp($a, $b) <= 0 ? "{$a}|{$b}" : "{$b}|{$a}";
    }

    /**
     * @return array<mixed>
     */
    private static function readJson(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("Map data file not found: {$path}");
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new RuntimeException("Invalid JSON in {$path}: " . json_last_error_msg());
        }
        return $decoded;
    }
}
