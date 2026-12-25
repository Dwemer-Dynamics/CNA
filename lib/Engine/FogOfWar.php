<?php

declare(strict_types=1);

namespace CNA\Engine;

use CNA\Data\MapGraph;
use InvalidArgumentException;

/**
 * Fog-of-War perspective filter and spotting updater (SPI 3.61-3.62, 16.5, 27.3).
 *
 * Perspectives:
 * - 'spectator': omniscient full state
 * - 'axis' / 'cw': strictly hides unspotted enemy units, hidden strengths/TOE,
 *   unrevealed dumps, convoys, air missions, production pools, hidden raiders,
 *   unrevealed enemy minefields, and PRNG state.
 */
final class FogOfWar
{
    /**
     * Updates `spotted_by` flags for all on-map units based on proximity to opposing units.
     *
     * Rules:
     * - Own side always spots its own units.
     * - Adjacent enemy combat unit spots all enemy units in that hex (except hidden raiders).
     * - Recce units spot up to 2 hexes away in normal/hot weather (not sandstorm/rainstorm).
     * - Previously patrol-revealed or combat-revealed units retain their revealed flag until they move.
     */
    public static function refreshSpotting(GameState $state, MapGraph $map): void
    {
        $weather = $state->weather();
        $condition = (string) ($weather['condition'] ?? 'normal');
        $affectedSheets = $weather['affected_sheets'] ?? [];

        $units = $state->units();
        $spottersBySide = ['axis' => [], 'cw' => []];

        foreach ($units as $u) {
            if (in_array($u['status'] ?? 'active', ['eliminated', 'surrendered', 'withdrawn', 'reinforcement', 'broken_down'], true)) {
                continue;
            }
            $hex = $u['hex'] ?? null;
            if (!is_string($hex) || $hex === '') {
                continue;
            }
            $side = (string) ($u['side'] ?? 'axis');
            $isStormHex = in_array($condition, ['sandstorm', 'rainstorm'], true)
                && in_array(substr($hex, 0, 1), $affectedSheets, true);
            $range = 1;
            if (($u['unit_type'] ?? '') === 'recce' && !$isStormHex) {
                $range = 2;
            }
            $spottersBySide[$side][$hex] = max($spottersBySide[$side][$hex] ?? 0, $range);
        }

        // Expand spotter ranges via O(1) adjacency lookup (exact match to distance <= 1 / <= 2)
        $spottedHexesBySide = ['axis' => [], 'cw' => []];
        foreach (['axis', 'cw'] as $sSide) {
            foreach ($spottersBySide[$sSide] as $spotHex => $range) {
                $spottedHexesBySide[$sSide][$spotHex] = true;
                foreach ($map->neighbors($spotHex) as $nb1) {
                    $h1 = (string) ($nb1['hex'] ?? '');
                    if ($h1 === '') {
                        continue;
                    }
                    $spottedHexesBySide[$sSide][$h1] = true;
                    if ($range >= 2) {
                        foreach ($map->neighbors($h1) as $nb2) {
                            $h2 = (string) ($nb2['hex'] ?? '');
                            if ($h2 !== '') {
                                $spottedHexesBySide[$sSide][$h2] = true;
                            }
                        }
                    }
                }
            }
        }

        foreach ($units as $id => $u) {
            $side = (string) ($u['side'] ?? 'axis');
            $enemy = GameState::enemySide($side);
            $hex = $u['hex'] ?? null;

            $spottedByEnemy = !empty($u['patrol_revealed']) || !empty($u['combat_revealed']);

            // Hidden raiders are not passively spotted by proximity (SPI 27.4)
            if (($u['unit_type'] ?? '') === 'raider' && empty($u['raider_exposed'])) {
                $spottedByEnemy = false;
            } elseif (is_string($hex) && $hex !== '' && !$spottedByEnemy) {
                $spottedByEnemy = isset($spottedHexesBySide[$enemy][$hex]);
            }

            $newSpotted = [
                $side => true,
                $enemy => $spottedByEnemy,
            ];
            if (($u['spotted_by'] ?? null) !== $newSpotted) {
                $u['spotted_by'] = $newSpotted;
                $state->setUnit($id, $u);
            }
        }
    }

    /**
     * Returns a strictly filtered GameState array for the requested perspective.
     *
     * @return array<string, mixed>
     */
    public function filter(GameState $state, string $perspective, ?MapGraph $map = null): array
    {
        if (!in_array($perspective, ['spectator', 'axis', 'cw'], true)) {
            throw new InvalidArgumentException("Invalid FogOfWar perspective: {$perspective}");
        }

        $raw = $state->toArray();
        if ($perspective === 'spectator') {
            return $raw;
        }

        $enemy = GameState::enemySide($perspective);

        // Redact PRNG internals so players cannot predict rolls
        $raw['rng'] = [
            's0' => 'REDACTED',
            's1' => 'REDACTED',
            'calls' => (int) ($raw['rng']['calls'] ?? 0),
        ];

        // Build set of hexes where friendly units can observe enemy activity (distance <= 1)
        $friendlyHexes = [];
        $observedHexes = [];
        foreach ($raw['units'] as $u) {
            if (($u['side'] ?? '') === $perspective && !empty($u['hex'])) {
                $fHex = (string) $u['hex'];
                $friendlyHexes[$fHex] = true;
                $observedHexes[$fHex] = true;
                if ($map !== null) {
                    foreach ($map->neighbors($fHex) as $nb) {
                        $nh = (string) ($nb['hex'] ?? '');
                        if ($nh !== '') {
                            $observedHexes[$nh] = true;
                        }
                    }
                }
            }
        }

        // Filter units
        $filteredUnits = [];
        foreach ($raw['units'] as $id => $u) {
            if (($u['side'] ?? '') === $perspective) {
                $filteredUnits[$id] = $u;
                continue;
            }

            // Enemy unit: only visible if spotted
            $spotted = !empty($u['spotted_by'][$perspective]);
            if (!$spotted && $map !== null && !empty($u['hex']) && ($u['unit_type'] ?? '') !== 'raider') {
                $spotted = isset($observedHexes[(string) $u['hex']]);
            }

            if (!$spotted) {
                continue;
            }

            $detailed = !empty($u['patrol_revealed']) || !empty($u['combat_revealed']);
            $filteredUnits[$id] = $this->redactEnemyUnit($u, $detailed);
        }
        $raw['units'] = $filteredUnits;

        // Filter logistics dumps: hide unspotted enemy dumps; hide real vs dummy until revealed
        $filteredDumps = [];
        foreach (($raw['logistics']['dumps'] ?? []) as $dId => $dump) {
            if (($dump['side'] ?? '') === $perspective) {
                $filteredDumps[$dId] = $dump;
                continue;
            }
            $dHex = (string) ($dump['hex'] ?? '');
            $nearFriendly = $this->isHexObserved($dHex, $friendlyHexes, $map);
            if ($nearFriendly || !empty($dump['revealed'])) {
                $filteredDumps[$dId] = [
                    'id' => $dump['id'],
                    'side' => $dump['side'],
                    'hex' => $dHex,
                    'type' => !empty($dump['revealed']) ? $dump['type'] : 'unknown',
                    'constructed' => (bool) ($dump['constructed'] ?? true),
                    'fuel' => null,
                    'water' => null,
                    'ammo' => null,
                    'stores' => null,
                    'max_capacity' => null,
                    'created_turn' => null,
                    'revealed' => !empty($dump['revealed']),
                ];
            }
        }
        $raw['logistics']['dumps'] = $filteredDumps;

        // Filter enemy convoys: only visible if adjacent/same hex as friendly unit
        $filteredConvoys = [];
        foreach (($raw['logistics']['convoys'] ?? []) as $cId => $convoy) {
            if (($convoy['side'] ?? '') === $perspective) {
                $filteredConvoys[$cId] = $convoy;
                continue;
            }
            if ($this->isHexObserved((string) ($convoy['hex'] ?? ''), $friendlyHexes, $map)) {
                $filteredConvoys[$cId] = [
                    'id' => $convoy['id'],
                    'side' => $convoy['side'],
                    'nation' => $convoy['nation'],
                    'hex' => $convoy['hex'],
                    'trucks' => null,
                    'cargo' => null,
                    'route' => [],
                ];
            }
        }
        $raw['logistics']['convoys'] = $filteredConvoys;

        // Hide enemy production plans & shipping plans
        if (isset($raw['logistics']['production'][$enemy])) {
            $raw['logistics']['production'][$enemy] = [
                'pools' => [],
                'in_transit' => [],
                'lifetime_used' => [],
                'redacted' => true,
            ];
        }
        if ($perspective === 'cw' && isset($raw['logistics']['shipping'])) {
            $raw['logistics']['shipping']['axis_planned_tons'] = null;
            $raw['logistics']['shipping']['axis_convoy_level'] = null;
        }

        // Filter enemy air squadrons & active missions
        $filteredSquadrons = [];
        foreach (($raw['air']['squadrons'] ?? []) as $sId => $sq) {
            if (($sq['side'] ?? '') === $perspective) {
                $filteredSquadrons[$sId] = $sq;
            }
        }
        $raw['air']['squadrons'] = $filteredSquadrons;
        $raw['air']['active_missions'] = array_values(array_filter(
            $raw['air']['active_missions'] ?? [],
            static fn (array $m): bool => ($m['side'] ?? '') === $perspective || !empty($m['spotted'])
        ));

        // Filter enemy minefields (hidden until entered/revealed, SPI 26.1)
        $filteredMines = [];
        foreach (($raw['markers']['minefields'] ?? []) as $mHex => $mf) {
            if (($mf['side'] ?? '') === $perspective) {
                $filteredMines[$mHex] = $mf;
                continue;
            }
            if (!empty($mf['revealed'])) {
                $filteredMines[$mHex] = $mf;
            }
        }
        $raw['markers']['minefields'] = $filteredMines;

        // Filter enemy hidden raiders (SPI 27.31)
        $raw['markers']['raiders'] = array_values(array_filter(
            $raw['markers']['raiders'] ?? [],
            static fn (array $r): bool => ($r['side'] ?? '') === $perspective || !empty($r['spotted'])
        ));

        return $raw;
    }

    /**
     * Convenience wrapper returning a filtered GameState instance.
     */
    public function filterState(GameState $state, string $perspective, ?MapGraph $map = null): GameState
    {
        return GameState::fromArray($this->filter($state, $perspective, $map));
    }

    /**
     * Redacts hidden internal ratings/strengths of a spotted enemy unit (SPI 3.61, 16.5).
     *
     * @param array<string, mixed> $u
     * @return array<string, mixed>
     */
    private function redactEnemyUnit(array $u, bool $detailed): array
    {
        return [
            'id' => $u['id'],
            'name' => $detailed ? $u['name'] : ('Unidentified ' . ucfirst((string) ($u['unit_class'] ?? 'unit'))),
            'abbreviation' => $detailed ? $u['abbreviation'] : '?',
            'side' => $u['side'],
            'nation' => $u['nation'],
            'formation_id' => $detailed ? ($u['formation_id'] ?? null) : null,
            'parent_id' => null,
            'echelon' => $u['echelon'],
            'unit_type' => $detailed ? $u['unit_type'] : 'unknown',
            'unit_class' => $u['unit_class'],
            'motorized' => $detailed ? (bool) $u['motorized'] : null,
            'hex' => $u['hex'],
            'off_map_box' => null,
            'status' => $u['status'],
            'arrives' => null,
            'toe' => [],
            'strength_points' => $detailed ? (int) ($u['reported_strength'] ?? $u['strength_points']) : null,
            'cpa_base' => null,
            'cpa_used' => null,
            'cpa_excess' => null,
            'cohesion' => null,
            'basic_morale' => null,
            'bar' => null,
            'supplies' => null,
            'supply_caps' => null,
            'trucks_assigned' => null,
            'water_shortage_stages' => null,
            'pasta_fed' => null,
            'entrenchment' => (int) ($u['entrenchment'] ?? 0),
            'moved_this_stage' => null,
            'fought_this_stage' => null,
            'spotted_by' => $u['spotted_by'],
            'intel_level' => $detailed ? 'revealed' : 'spotted',
        ];
    }

    /**
     * @param array<string, bool> $friendlyHexes
     */
    private function isHexObserved(string $hex, array $friendlyHexes, ?MapGraph $map): bool
    {
        if ($hex === '') {
            return false;
        }
        if (isset($friendlyHexes[$hex])) {
            return true;
        }
        if ($map === null) {
            return false;
        }
        foreach (array_keys($friendlyHexes) as $fHex) {
            if ($map->distance($fHex, $hex) <= 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Filters event log entries so hidden enemy logistics, rear movements, air orders,
     * and AI staff reasoning are never leaked to a player in 'axis' or 'cw' perspective.
     *
     * @param array<int, array<string, mixed>> $events
     * @return array<int, array<string, mixed>>
     */
    public function filterEvents(array $events, GameState $state, string $perspective): array
    {
        if ($perspective === 'spectator' || !in_array($perspective, ['axis', 'cw'], true)) {
            return $events;
        }

        $enemy = GameState::enemySide($perspective);
        $ownNations = $perspective === 'cw' ? ['cw'] : ['de', 'it'];
        $enemyNations = $enemy === 'cw' ? ['cw'] : ['de', 'it'];

        $spottedEnemyUnits = [];
        $spottedEnemyHexes = [];
        foreach ($state->units() as $uid => $u) {
            if (($u['side'] ?? '') === $enemy && !empty($u['spotted_by'][$perspective])) {
                $spottedEnemyUnits[(string) $uid] = true;
                if (!empty($u['hex'])) {
                    $spottedEnemyHexes[(string) $u['hex']] = true;
                }
            }
        }

        $out = [];
        foreach ($events as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $cat = strtolower((string) ($ev['category'] ?? 'system'));
            $actor = strtolower((string) ($ev['actor'] ?? 'engine'));
            $cause = strtolower((string) ($ev['cause'] ?? ''));

            // Public system events (weather, phase advance, initiative, victory) are always visible
            if ($cat === 'system') {
                $out[] = $ev;
                continue;
            }

            $actorSide = self::inferEventSide($actor, $ev, $ownNations, $enemyNations);

            // Friendly actions are always fully visible
            if ($actorSide === $perspective) {
                $out[] = $ev;
                continue;
            }

            // Neutral/shared engine events (e.g., global weather/evaporation summary) stay visible if not enemy-private
            if ($actorSide === null) {
                $out[] = $ev;
                continue;
            }

            // Enemy events:
            // - AI directives/staff reasoning & internal logistics/production/convoys/dumps are strictly secret
            if ($cat === 'ai') {
                continue;
            }
            if ($cat === 'logistics' && !in_array($cause, ['convoy_bombing', 'port_bombing', 'dump_captured', 'dump_destroyed'], true)) {
                continue;
            }

            // - Combat involving friendly units or spotted hexes is visible (without leaking enemy hidden payloads)
            $payloadJson = (string) json_encode($ev['payload'] ?? ($ev['next_value'] ?? []));
            $mentionsSpotted = false;
            foreach (array_keys($spottedEnemyUnits) as $suid) {
                if (str_contains($payloadJson, $suid) || str_contains((string) ($ev['summary'] ?? ''), $suid)) {
                    $mentionsSpotted = true;
                    break;
                }
            }
            if (!$mentionsSpotted) {
                foreach (array_keys($spottedEnemyHexes) as $shex) {
                    if (str_contains($payloadJson, $shex) || str_contains((string) ($ev['summary'] ?? ''), $shex)) {
                        $mentionsSpotted = true;
                        break;
                    }
                }
            }

            if ($cat === 'combat' || $mentionsSpotted) {
                $redacted = $ev;
                $redacted['prev_value'] = null;
                $redacted['next_value'] = null;
                if (isset($redacted['payload']) && is_array($redacted['payload'])) {
                    unset($redacted['payload']['cargo'], $redacted['payload']['fuel'], $redacted['payload']['water'], $redacted['payload']['ammo'], $redacted['payload']['stores']);
                }
                $out[] = $redacted;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $ev
     * @param string[] $ownNations
     * @param string[] $enemyNations
     */
    private static function inferEventSide(string $actor, array $ev, array $ownNations, array $enemyNations): ?string
    {
        if ($actor === 'axis' || str_starts_with($actor, 'axis:') || str_starts_with($actor, 'convoy:axis:') || str_starts_with($actor, 'dump:axis:')) {
            return 'axis';
        }
        if ($actor === 'cw' || str_starts_with($actor, 'cw:') || str_starts_with($actor, 'convoy:cw:') || str_starts_with($actor, 'dump:cw:')) {
            return 'cw';
        }
        foreach ($ownNations as $n) {
            if (str_starts_with($actor, "unit:{$n}:") || str_starts_with($actor, "sq:{$n}:")) {
                return $n === 'cw' ? 'cw' : 'axis';
            }
        }
        foreach ($enemyNations as $n) {
            if (str_starts_with($actor, "unit:{$n}:") || str_starts_with($actor, "sq:{$n}:")) {
                return $n === 'cw' ? 'cw' : 'axis';
            }
        }
        $payload = is_array($ev['payload'] ?? null) ? $ev['payload'] : [];
        if (isset($payload['side']) && in_array($payload['side'], ['axis', 'cw'], true)) {
            return (string) $payload['side'];
        }
        return null;
    }
}
