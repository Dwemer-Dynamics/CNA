<?php

declare(strict_types=1);

namespace CNA\Engine;

use CNA\Data\DataLoader;
use CNA\Data\MapGraph;

/**
 * Full 1979 Air Game & Commonwealth Mediterranean Fleet Engine (§§33-47, §30).
 *
 * Implements aircraft, squadrons, §35.28 nationality composition, pilots & SGSUs,
 * fixed & built air facilities (§36), flight/maintenance/refit (§§37-38, R-112),
 * all strategic & land-support missions (§§39-42), Malta raids & construction (§§43-44),
 * air-to-air combat (§45), flak & printed flak (§46, R-111, R-113), and CW Fleet (§30, E-030, R-019).
 */
final class AirEngine
{
    private const array GERMAN_MED_BOMBERS = ['aircraft:de:he-111', 'aircraft:de:ju-88d', 'aircraft:de:fw-200'];

    // =========================================================================
    // §§34-36 FACILITIES, SQUADRONS & NATIONALITY COMPOSITION
    // =========================================================================

    /**
     * Initializes fixed Malta, Mediterranean, off-map Axis & CW air facilities from `fixed-air-facilities.json`
     * and `air-off-map-distances.json` (`commonwealth_bases`).
     */
    public function initFixedAirFacilities(GameState $state, DataLoader $data): void
    {
        $arr = LogisticsEngine::readState($state);
        $fixed = $data->table('fixed-air-facilities');

        foreach (($fixed['rows'] ?? []) as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id === '' || isset($arr['air']['facilities'][$id])) {
                continue;
            }
            $kind = str_replace('-', '_', (string) ($row['kind'] ?? 'airfield'));
            $area = (string) ($row['area'] ?? 'off_map');
            if ($area === 'off-map' || $area === 'mediterranean') {
                $area = 'off_map';
            }
            $arr['air']['facilities'][$id] = [
                'id' => $id,
                'name' => (string) ($row['name'] ?? $id),
                'side' => (string) ($row['side'] ?? 'cw'),
                'hex' => $row['hex'] ?? null,
                'box' => $row['box'] ?? null,
                'area' => $area,
                'kind' => $kind,
                'max_capacity' => $row['max_capacity'] ?? null,
                'damage' => 0,
                'sgsus' => 0,
            ];
        }

        $offMap = $data->table('air-off-map-distances');
        foreach (($offMap['commonwealth_bases'] ?? []) as $base) {
            $id = (string) ($base['id'] ?? '');
            if ($id === '' || isset($arr['air']['facilities'][$id])) {
                continue;
            }
            $arr['air']['facilities'][$id] = [
                'id' => $id,
                'name' => (string) ($base['name'] ?? $id),
                'side' => 'cw',
                'hex' => (string) ($base['entry_hex'] ?? 'E4033'),
                'entry_distance' => (int) ($base['hexes'] ?? 0),
                'area' => 'off_map',
                'kind' => !empty($base['flying_boat_basin']) ? 'flying_boat_basin' : 'airfield',
                'max_capacity' => $base['max_squadrons'] ?? null,
                'damage' => 0,
                'sgsus' => 0,
            ];
        }

        LogisticsEngine::writeState($state, $arr);
    }

    /**
     * Enforces §35.28 squadron nationality composition rules:
     * - German and Italian aircraft NEVER share a squadron.
     * - An Italian squadron may consist entirely of German aircraft, NEVER the reverse.
     *
     * @param string[] $existingAircraftNations Nations of aircraft currently in squadron
     */
    public function validateSquadronComposition(string $squadronNation, string $newAircraftNation, array $existingAircraftNations = []): bool
    {
        $sqNat = strtolower($squadronNation);
        $acNat = strtolower($newAircraftNation);

        // German squadron cannot hold Italian aircraft (§35.28)
        if ($sqNat === 'de' && $acNat === 'it') {
            return false;
        }
        // German and Italian aircraft never mix in the same squadron (§35.28)
        foreach ($existingAircraftNations as $existing) {
            $ex = strtolower($existing);
            if (($ex === 'de' && $acNat === 'it') || ($ex === 'it' && $acNat === 'de')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Squadron ready / reserve / total capacity (§35.23, R-116).
     *
     * @return array{ready: int, reserve: int, total: int}
     */
    public function getSquadronCapacity(string $nation, int $turn): array
    {
        return match (strtolower($nation)) {
            'it' => ['ready' => 9, 'reserve' => 3, 'total' => 12],
            'de' => ['ready' => 12, 'reserve' => 4, 'total' => 16],
            default => ($turn < 39) // July 1941 = GT 39 (R-116)
                ? ['ready' => 15, 'reserve' => 5, 'total' => 20]
                : ['ready' => 18, 'reserve' => 6, 'total' => 24],
        };
    }

    /**
     * Calculates air distance between any facility/hex/box and target hex/box/lane (§37.4, R-168).
     */
    public function calculateAirDistance(DataLoader $data, MapGraph $map, array $facility, string $targetHexOrBox): int
    {
        $area = (string) ($facility['area'] ?? 'on_map');
        $facHex = (string) ($facility['hex'] ?? '');
        $facId = strtolower((string) ($facility['box'] ?? $facility['id'] ?? ''));

        // On-map to on-map
        if ($area === 'on_map' && $facHex !== '' && $map->hasHex($facHex) && $map->hasHex($targetHexOrBox)) {
            return $map->distance($facHex, $targetHexOrBox);
        }

        // CW off-map base beyond Map E (§36.5)
        if ($area === 'off_map' && isset($facility['entry_distance']) && $facHex !== '' && $map->hasHex($targetHexOrBox)) {
            return (int) $facility['entry_distance'] + $map->distance($facHex, $targetHexOrBox);
        }

        // Off-map box or Malta using air-off-map-distances.json (R-168)
        $offMapTable = $data->table('air-off-map-distances');
        $originKey = ($area === 'malta') ? 'malta' : $facId;
        $targetLow = strtolower($targetHexOrBox);

        // Direct table lookup between two named off-map/charted places
        $best = 9999;
        $chartedPlaces = [];
        foreach (($offMapTable['rows'] ?? []) as $row) {
            $a = strtolower((string) ($row['a'] ?? ''));
            $b = strtolower((string) ($row['b'] ?? ''));
            $hexes = $row['hexes'] ?? null;
            if ($hexes === 'P' || $hexes === null) {
                continue;
            }
            $h = (int) $hexes;
            if (($a === $originKey && $b === $targetLow) || ($b === $originKey && $a === $targetLow)) {
                return $h;
            }
            if ($a === $originKey) {
                $chartedPlaces[$b] = $h;
            } elseif ($b === $originKey) {
                $chartedPlaces[$a] = $h;
            }
        }

        // Shortest path through a charted town to an on-map hex (R-168)
        if ($map->hasHex($targetHexOrBox)) {
            foreach ($chartedPlaces as $placeSlug => $boxDist) {
                $place = $map->place($placeSlug);
                if ($place === null) {
                    continue;
                }
                $pHex = (string) ($place['hex'] ?? ($place['hexes'][0] ?? ''));
                if ($pHex !== '' && $map->hasHex($pHex)) {
                    $total = $boxDist + $map->distance($pHex, $targetHexOrBox);
                    if ($total < $best) {
                        $best = $total;
                    }
                }
            }
        }

        return $best;
    }

    // =========================================================================
    // §34.8 AIR REINFORCEMENTS, WITHDRAWALS & PILOT ARRIVAL
    // =========================================================================

    /**
     * Processes scheduled air reinforcements, CW withdrawals, and monthly pilot arrivals (§34.8).
     *
     * @return array<int, array<string, mixed>>
     */
    public function processAirReinforcements(GameState $state, DataLoader $data): array
    {
        $this->initFixedAirFacilities($state, $data);
        $arr = LogisticsEngine::readState($state);
        if (!($arr['rules_options']['full_air'] ?? true)) {
            return [];
        }

        $turn = (int) ($arr['turn'] ?? 1);
        $events = [];

        // 1. Commonwealth Air Reinforcements & Withdrawals
        $cwSched = $data->table('air-reinforcement-schedule');
        foreach (($cwSched['rows'] ?? []) as $row) {
            $from = (int) ($row['game_turns']['from'] ?? 0);
            $to = (int) ($row['game_turns']['to'] ?? $from);
            if ($turn < $from || $turn > $to) {
                continue;
            }
            $span = max(1, $to - $from + 1);
            $offset = $turn - $from;

            foreach (($row['arrivals'] ?? []) as $arrival) {
                $totalCount = (int) ($arrival['count'] ?? 0);
                if ($totalCount <= 0) {
                    continue;
                }
                // Spread month's aircraft evenly across its turns (§34.84)
                $thisTurnCount = (int) floor($totalCount / $span) + ($offset < ($totalCount % $span) ? 1 : 0);
                if ($thisTurnCount <= 0) {
                    continue;
                }
                $acId = (string) ($arrival['aircraft_id'] ?? $arrival['aircraft'] ?? 'aircraft:cw:hurricane-mk-i');
                $sqId = $this->addAircraftToSidePool($arr, 'cw', 'cw', $acId, $thisTurnCount, 'abu-seier');
                $events[] = LogisticsEngine::makeEvent(
                    $arr,
                    'air',
                    'cw',
                    '34.84',
                    "CW air reinforcement: {$thisTurnCount}x {$arrival['aircraft']} arrived at {$sqId}.",
                    'air_reinforcement',
                    null,
                    ['squadron' => $sqId, 'aircraft_id' => $acId, 'count' => $thisTurnCount]
                );
            }

            // Withdrawals on first turn of period (§34.85)
            if ($turn === $from && !empty($row['withdrawals'])) {
                foreach ($row['withdrawals'] as $wd) {
                    $events[] = LogisticsEngine::makeEvent(
                        $arr,
                        'air',
                        'cw',
                        '34.85',
                        'CW scheduled air withdrawal due: ' . json_encode($wd),
                        'air_withdrawal'
                    );
                }
            }
        }

        // 2. Axis Air Reinforcements
        $axisSched = $data->table('axis-air-reinforcement-schedule');
        foreach (($axisSched['rows'] ?? []) as $row) {
            $from = (int) ($row['game_turns']['from'] ?? 0);
            $to = (int) ($row['game_turns']['to'] ?? $from);
            if ($turn < $from || $turn > $to) {
                continue;
            }
            $span = max(1, $to - $from + 1);
            $offset = $turn - $from;

            foreach (($row['arrivals'] ?? []) as $arrival) {
                if (!isset($arrival['count']) || $arrival['count'] === null) {
                    continue;
                }
                $totalCount = (int) $arrival['count'];
                $thisTurnCount = (int) floor($totalCount / $span) + ($offset < ($totalCount % $span) ? 1 : 0);
                if ($thisTurnCount <= 0) {
                    continue;
                }
                $nat = strtolower((string) ($arrival['nation'] ?? 'italian')) === 'german' ? 'de' : 'it';
                $acId = (string) ($arrival['aircraft_id'] ?? $arrival['aircraft'] ?? 'aircraft:it:cr-42');
                $fac = in_array($acId, self::GERMAN_MED_BOMBERS, true)
                    ? ($turn >= 35 ? 'crete' : 'sicily')
                    : 'tripoli';
                $sqId = $this->addAircraftToSidePool($arr, 'axis', $nat, $acId, $thisTurnCount, $fac);
                $events[] = LogisticsEngine::makeEvent(
                    $arr,
                    'air',
                    'axis',
                    '34.87',
                    strtoupper($nat) . " air reinforcement: {$thisTurnCount}x {$arrival['aircraft']} arrived at {$sqId}.",
                    'air_reinforcement',
                    null,
                    ['squadron' => $sqId, 'aircraft_id' => $acId, 'count' => $thisTurnCount]
                );
            }
        }

        // 3. Monthly Pilot Arrivals (§34.83 / pilot-arrival.json + Marseille GT 29)
        $cal = $this->calendarForTurn($turn, $data);
        if ($turn === 29) {
            $arr['air']['pilot_pool']['de'][] = ['name' => 'Hans-Joachim Marseille', 'rating' => 6];
            $events[] = LogisticsEngine::makeEvent($arr, 'air', 'axis', '34.83', 'Ace Hans-Joachim Marseille (rating 6) arrived for Luftwaffe!', 'pilot_arrival');
        }
        if ((int) ($cal['week'] ?? 0) === 1) {
            $ym = sprintf('%04d-%02d', (int) $cal['year'], (int) $cal['month']);
            $pilotTable = $data->table('pilot-arrival');
            $ratings = $pilotTable['ratings'] ?? [1, 2, 3, 4];
            foreach (($pilotTable['nations'] ?? []) as $natRow) {
                $nat = (string) ($natRow['nation'] ?? '');
                $fromYm = (string) ($natRow['from'] ?? '9999-99');
                $toYm = (string) ($natRow['to'] ?? '0000-00');
                if ($ym < $fromYm || $ym > $toYm) {
                    continue;
                }
                $roll = LogisticsEngine::roll2D6($arr);
                foreach (($natRow['rows'] ?? []) as $r) {
                    if ((int) ($r['dice'] ?? 0) === $roll) {
                        $counts = $r['pilots'] ?? [0, 0, 0, 0];
                        $added = 0;
                        foreach ($counts as $idx => $num) {
                            $rating = (int) ($ratings[$idx] ?? ($idx + 1));
                            for ($i = 0; $i < (int) $num; $i++) {
                                $arr['air']['pilot_pool'][$nat][] = ['rating' => $rating];
                                $added++;
                            }
                        }
                        if ($added > 0) {
                            $events[] = LogisticsEngine::makeEvent(
                                $arr,
                                'air',
                                $nat === 'cw' ? 'cw' : 'axis',
                                '34.83',
                                strtoupper($nat) . " received {$added} rated pilots (2d6={$roll}).",
                                'pilot_arrival',
                                null,
                                ['nation' => $nat, 'roll' => $roll, 'counts' => $counts]
                            );
                        }
                        break;
                    }
                }
            }
        }

        LogisticsEngine::writeState($state, $arr);
        return $events;
    }

    // =========================================================================
    // §§37-38 FLIGHT, MAINTENANCE, REFIT, FUEL & ARMING
    // =========================================================================

    /**
     * Refits, refuels, and rearms squadrons at air facilities (§38, `aircraft-refit.json`, R-112).
     *
     * @return array<int, array<string, mixed>>
     */
    public function refitAndServiceSquadrons(GameState $state, DataLoader $data, ?string $sideFilter = null): array
    {
        $arr = LogisticsEngine::readState($state);
        if (!($arr['rules_options']['full_air'] ?? true)) {
            return [];
        }

        $refitTable = $data->table('aircraft-refit');
        $events = [];
        $weather = $arr['weather'] ?? [];
        $sandstormSheets = (($weather['condition'] ?? '') === 'sandstorm') ? ($weather['affected_sheets'] ?? []) : [];

        // Track facility capacity used this stage
        $facUsed = [];

        if (!isset($arr['air']['squadrons']) || !is_array($arr['air']['squadrons'])) {
            $arr['air']['squadrons'] = [];
        }
        foreach ($arr['air']['squadrons'] as $sqId => &$sq) {
            $side = (string) ($sq['side'] ?? 'cw');
            if ($sideFilter !== null && $side !== $sideFilter) {
                continue;
            }
            $facId = (string) ($sq['facility_id'] ?? '');
            $fac = $arr['air']['facilities'][$facId] ?? null;
            if ($fac === null) {
                continue;
            }

            $effCap = ($fac['max_capacity'] === null)
                ? 999
                : max(0, (int) $fac['max_capacity'] - (int) ($fac['damage'] ?? 0));
            $used = $facUsed[$facId] ?? 0;
            if ($effCap <= 0 || $used >= $effCap) {
                continue; // Facility at capacity (§37.24)
            }

            // Sandstorm penalty on grounded refitted planes (§38.37: 1/5 rounded up lose refit)
            $facHex = (string) ($fac['hex'] ?? '');
            $sheet = $facHex !== '' ? substr($facHex, 0, 1) : '';
            if ($sheet !== '' && in_array($sheet, $sandstormSheets, true) && (int) ($sq['ready'] ?? 0) > 0) {
                $lostRefit = (int) ceil((int) $sq['ready'] / 5.0);
                $sq['ready'] = max(0, (int) $sq['ready'] - $lostRefit);
                $sq['not_ready'] = (int) ($sq['not_ready'] ?? 0) + $lostRefit;
                $events[] = LogisticsEngine::makeEvent($arr, 'air', $sqId, '38.37', "Sandstorm un-refitted {$lostRefit} aircraft in {$sqId}.", 'sandstorm_refit_loss');
            }

            $needRefit = (int) ($sq['not_ready'] ?? 0) + (int) ($sq['refitting'] ?? 0);
            if ($needRefit <= 0) {
                continue;
            }

            $isFreeBase = in_array((string) ($fac['area'] ?? ''), ['off_map', 'malta'], true);
            $fullLogistics = (bool) ($arr['rules_options']['full_logistics'] ?? true);

            // Spend 1 store per refitting squadron (§38.35) + fuel/ammo if on-map full logistics
            if (!$isFreeBase && $fullLogistics && $facHex !== '') {
                $storeAvail = $this->hexDumpAmount($arr, $facHex, 'stores');
                if ($storeAvail < 1.0) {
                    continue; // Cannot refit without 1 store point
                }
                $this->deductHexDump($arr, $facHex, 'stores', 1.0);
            }

            $facUsed[$facId] = $used + 1;
            $nation = strtolower((string) ($sq['nation'] ?? ($side === 'cw' ? 'cw' : 'it')));
            $die = LogisticsEngine::rollD6($arr);
            // R-112: National addition follows aircraft's nation (+1 DE, +2 IT, +1 other SGSU)
            $mod = match ($nation) {
                'de' => 1,
                'it' => 2,
                default => 0,
            };
            if (!empty($sq['other_sgsu'])) {
                $mod += 1;
            }
            $finalDie = $die + $mod;
            $pct = $this->lookupRefitPercent($refitTable, $finalDie);
            $refitted = min($needRefit, (int) ceil($needRefit * ($pct / 100.0)));

            // Check fuel for refitted planes (§38.2)
            $acSpec = $this->findAircraftSpec($data, (string) ($sq['aircraft_type'] ?? ''));
            $fuelPerPlane = (float) ($acSpec['fuel'] ?? 2.0);
            if (!$isFreeBase && $fullLogistics && $facHex !== '' && $fuelPerPlane > 0.0) {
                $fuelAvail = $this->hexDumpAmount($arr, $facHex, 'fuel');
                $affordable = (int) floor($fuelAvail / $fuelPerPlane);
                $refitted = min($refitted, $affordable);
                if ($refitted > 0) {
                    $this->deductHexDump($arr, $facHex, 'fuel', $refitted * $fuelPerPlane);
                }
            }

            $cap = $this->getSquadronCapacity($nation, (int) ($arr['turn'] ?? 1));
            $prevReady = (int) ($sq['ready'] ?? 0);
            $newReady = min($cap['total'], $prevReady + $refitted);
            $actualAdded = max(0, $newReady - $prevReady);
            $sq['ready'] = $newReady;
            $sq['not_ready'] = max(0, $needRefit - $actualAdded);
            $sq['refitting'] = 0;
            $sq['fuel_needed'] = $newReady * $fuelPerPlane;

            // Arm guns (1 ammo) + bombs (1 ammo per bomber) if on-map
            $isBomber = (($acSpec['bomb'] ?? null) !== null);
            $ammoNeeded = 1.0 + ($isBomber ? (float) $newReady : 0.0);
            $sq['ammo_needed'] = $ammoNeeded;
            $sq['armed'] = true;
            if (!$isFreeBase && $fullLogistics && $facHex !== '') {
                $ammoAvail = $this->hexDumpAmount($arr, $facHex, 'ammo');
                if ($ammoAvail >= $ammoNeeded) {
                    $this->deductHexDump($arr, $facHex, 'ammo', $ammoNeeded);
                } else {
                    $sq['armed'] = ($ammoAvail >= 1.0);
                    if ($ammoAvail >= 1.0) {
                        $this->deductHexDump($arr, $facHex, 'ammo', 1.0);
                    }
                }
            }

            $events[] = LogisticsEngine::makeEvent(
                $arr,
                'air',
                $sqId,
                '38.34/R-112',
                "Squadron {$sqId} refit roll {$die}+{$mod}={$finalDie} ({$pct}%): +{$actualAdded} ready (now {$sq['ready']} ready, {$sq['not_ready']} not ready).",
                'aircraft_refit',
                ['ready' => $prevReady],
                ['ready' => $sq['ready']]
            );
        }
        unset($sq);

        LogisticsEngine::writeState($state, $arr);
        return $events;
    }

    // =========================================================================
    // §§39-42 AIR MISSIONS: ASSIGN & EXECUTE
    // =========================================================================

    /**
     * Validates and queues an air mission (§§39-42, `air-missions.json`, `aircraft-characteristics.json`).
     *
     * @param array<string, mixed> $missionData ['squadron_id', 'mission_id', 'target_hex', 'planes'?, 'night'?, 'target_kind'?, 'cap_mode'?, 'lane'?]
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function assignAirMission(GameState $state, DataLoader $data, MapGraph $map, array $missionData): array
    {
        $arr = LogisticsEngine::readState($state);
        if (!($arr['rules_options']['full_air'] ?? true)) {
            return ['ok' => false, 'events' => [], 'error' => 'Full Air Game is disabled.'];
        }

        $sqId = (string) ($missionData['squadron_id'] ?? '');
        $missionId = (string) ($missionData['mission_id'] ?? '');
        $targetHex = (string) ($missionData['target_hex'] ?? '');
        $night = !empty($missionData['night']);

        if (!isset($arr['air']['squadrons'][$sqId])) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown squadron: {$sqId}"];
        }
        $sq = $arr['air']['squadrons'][$sqId];
        $side = (string) ($sq['side'] ?? 'cw');
        $ready = (int) ($sq['ready'] ?? 0);
        $planes = (int) ($missionData['planes'] ?? $ready);
        if ($planes <= 0 || $planes > $ready) {
            return ['ok' => false, 'events' => [], 'error' => "Squadron {$sqId} has {$ready} ready aircraft (requested {$planes})."];
        }

        // Lookup mission definition in air-missions.json
        $missionSpec = $this->findMissionSpec($data, $missionId);
        if ($missionSpec === null) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown air mission: {$missionId}"];
        }
        if (($missionSpec['side'] ?? 'both') !== 'both' && ($missionSpec['side'] ?? '') !== $side) {
            return ['ok' => false, 'events' => [], 'error' => "Mission {$missionId} is restricted to side {$missionSpec['side']}."];
        }
        if ($night && empty($missionSpec['night'])) {
            return ['ok' => false, 'events' => [], 'error' => "Mission {$missionId} cannot be flown at night (§39.4)."];
        }

        // Validate aircraft capability from aircraft-characteristics.json (§39.15)
        $acSpec = $this->findAircraftSpec($data, (string) ($sq['aircraft_type'] ?? ''));
        if ($acSpec === null) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown aircraft characteristics: {$sq['aircraft_type']}"];
        }
        if ($missionId === 'strafe-tanks' && stripos((string) ($acSpec['id'] ?? ''), 'hurricane-iid') === false) {
            return ['ok' => false, 'events' => [], 'error' => 'Only Commonwealth Hurricane IIDs may strafe tanks (§40.65).'];
        }
        if (!$this->aircraftCanFlyMission($acSpec, $missionSpec, $night)) {
            return ['ok' => false, 'events' => [], 'error' => "Aircraft {$acSpec['aircraft']} lacks capability for {$missionId}" . ($night ? ' at night' : '') . ' (§39.15).'];
        }

        // Weather & adjacent enemy ground unit check (§37.22, §39.12)
        $facId = (string) ($sq['facility_id'] ?? '');
        $fac = $arr['air']['facilities'][$facId] ?? ['area' => 'on_map', 'hex' => $targetHex];
        $weather = $arr['weather'] ?? [];
        $cond = strtolower((string) ($weather['condition'] ?? 'normal'));
        $stormSheets = $weather['affected_sheets'] ?? [];
        if (in_array($cond, ['sandstorm', 'rainstorm'], true)) {
            $origSheet = substr((string) ($fac['hex'] ?? ''), 0, 1);
            $tgtSheet = substr($targetHex, 0, 1);
            if (($origSheet !== '' && in_array($origSheet, $stormSheets, true)) || ($tgtSheet !== '' && in_array($tgtSheet, $stormSheets, true))) {
                return ['ok' => false, 'events' => [], 'error' => "Cannot fly into or out of {$cond} hex (§37.22)."];
            }
        }

        // Range check (§34.11: transfer gets 2x range)
        $baseRange = (int) ($acSpec['range'] ?? 30);
        $maxRange = ($missionId === 'transfer') ? ($baseRange * 2) : $baseRange;
        if ($missionId !== 'scramble' && $targetHex !== '' && !str_starts_with($missionId, 'cw-convoy-') && $missionId !== 'axis-convoy-offensive-cap') {
            $dist = $this->calculateAirDistance($data, $map, $fac, $targetHex);
            if ($dist > $maxRange && $dist < 9999) {
                return ['ok' => false, 'events' => [], 'error' => "Target {$targetHex} is out of range ({$dist} > {$maxRange} hexes, §37.21)."];
            }
        }

        // Queue mission
        $entry = [
            'id' => 'mission:' . (count($arr['air']['active_missions'] ?? []) + 1),
            'squadron_id' => $sqId,
            'side' => $side,
            'nation' => (string) ($sq['nation'] ?? ($side === 'cw' ? 'cw' : 'it')),
            'aircraft_type' => (string) ($sq['aircraft_type'] ?? ''),
            'mission_id' => $missionId,
            'kind' => (string) ($missionSpec['kind'] ?? 'land_support'),
            'role' => (string) ($missionSpec['role'] ?? 'non-combat'),
            'cap_mode' => (string) ($missionData['cap_mode'] ?? ($missionId === 'axis-convoy-offensive-cap' ? 'O' : 'D')),
            'target_hex' => $targetHex,
            'target_kind' => (string) ($missionData['target_kind'] ?? $this->defaultTargetKind($missionId)),
            'lane' => isset($missionData['lane']) ? (int) $missionData['lane'] : null,
            'planes' => $planes,
            'night' => $night,
            'pilot_rating' => (int) ($missionData['pilot_rating'] ?? 1),
            'torpedo' => !empty($missionData['torpedo']),
            'resolved' => false,
        ];

        $arr['air']['active_missions'][] = $entry;
        $arr['air']['squadrons'][$sqId]['mission'] = $missionId;
        $arr['air']['squadrons'][$sqId]['target_hex'] = $targetHex;

        $events = [
            LogisticsEngine::makeEvent(
                $arr,
                'air',
                $sqId,
                '39.11',
                "Assigned {$planes}x {$acSpec['aircraft']} ({$sqId}) to {$missionId} at {$targetHex}" . ($night ? ' [NIGHT]' : '') . '.',
                'assign_air_mission',
                null,
                $entry
            ),
        ];

        LogisticsEngine::writeState($state, $arr);
        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    /**
     * Executes all pending air missions in strict §39.0 sequence:
     * 1. Transfers -> 2. Scrambles -> 3. Air-to-Air Combat (§45) -> 4. Flak Suppression (§40.7) ->
     * 5. Anti-Aircraft Flak (§46) -> 6. Mission Effects (Recon/Bombardment/Strafing/Transport) -> 7. RTB.
     *
     * @return array<int, array<string, mixed>>
     */
    public function executeAirMissions(GameState $state, DataLoader $data, MapGraph $map, ?string $kindFilter = null): array
    {
        $arr = LogisticsEngine::readState($state);
        $missions = $arr['air']['active_missions'] ?? [];
        if ($missions === []) {
            return [];
        }

        $events = [];
        $byHex = [];
        $remaining = [];

        foreach ($missions as $m) {
            if (!empty($m['resolved'])) {
                continue;
            }
            if ($kindFilter !== null && ($m['kind'] ?? 'land_support') !== $kindFilter) {
                $remaining[] = $m;
                continue;
            }

            // Step 1: Transfers (§42.1)
            if (($m['mission_id'] ?? '') === 'transfer') {
                $sqId = (string) $m['squadron_id'];
                $destFac = (string) ($m['target_hex'] ?? '');
                if (isset($arr['air']['squadrons'][$sqId])) {
                    $arr['air']['squadrons'][$sqId]['facility_id'] = $destFac;
                    $arr['air']['squadrons'][$sqId]['not_ready'] = (int) ($arr['air']['squadrons'][$sqId]['not_ready'] ?? 0) + (int) $m['planes'];
                    $arr['air']['squadrons'][$sqId]['ready'] = max(0, (int) ($arr['air']['squadrons'][$sqId]['ready'] ?? 0) - (int) $m['planes']);
                }
                $events[] = LogisticsEngine::makeEvent($arr, 'air', $sqId, '42.11', "Transferred {$m['planes']} aircraft of {$sqId} to {$destFac}.", 'air_transfer');
                continue;
            }

            $hexKey = (string) ($m['target_hex'] ?? 'lane:' . ($m['lane'] ?? 2));
            $byHex[$hexKey][] = $m;
        }

        // Process each target hex in exact §39.0 order
        foreach ($byHex as $hex => $hexMissions) {
            // Separate day and night missions (§41.44: day resolved before night)
            foreach ([false, true] as $isNight) {
                $group = array_values(array_filter($hexMissions, static fn (array $m): bool => (bool) ($m['night'] ?? false) === $isNight));
                if ($group === []) {
                    continue;
                }

                // Step 2: Scramble resolution (§40.3 / scramble.json)
                $group = $this->resolveScramblesInternal($arr, $data, $map, $hex, $group, $isNight, $events);

                // Step 3: Air-to-Air Combat (§45 / maneuver-adjustment.json + tacair-kill.json + pilot-plane-recovery.json)
                $group = $this->resolveAirToAirInternal($arr, $data, $hex, $group, $isNight, $events);

                // Step 4 & 5: Flak Suppression (§40.7) + Anti-Aircraft Fire (§46 / anti-aircraft-results.json + printed-flak.json)
                $group = $this->resolveFlakInternal($arr, $data, $hex, $group, $isNight, $events);

                // Step 6: Complete Missions (Recon, Bombardment, Strafing, Transport)
                foreach ($group as $m) {
                    if ((int) ($m['planes'] ?? 0) <= 0) {
                        continue;
                    }
                    $mid = (string) ($m['mission_id'] ?? '');
                    if ($mid === 'land-recon') {
                        $this->resolveLandReconInternal($arr, $data, $hex, $m, $events);
                    } elseif ($mid === 'cw-convoy-recon') {
                        $this->resolveConvoyReconInternal($arr, $data, $m, $events);
                    } elseif (str_starts_with($mid, 'strafe-') && $mid !== 'strafe-flak-suppression') {
                        $this->resolveStrafingInternal($arr, $data, $hex, $m, $events);
                    } elseif (str_starts_with($mid, 'bomb-') || $mid === 'cw-convoy-bombing' || $mid === 'axis-malta-bombing') {
                        $this->resolveBombingInternal($arr, $data, $hex, $m, $isNight, $events);
                    } elseif ($mid === 'transport' || $mid === 'airdrop') {
                        $events[] = LogisticsEngine::makeEvent($arr, 'air', (string) $m['squadron_id'], $mid === 'airdrop' ? '42.4' : '42.3', "Completed {$mid} mission at {$hex} ({$m['planes']} transports).", 'air_' . $mid);
                    }

                    // Step 7: Return to Base (§37.23): surviving planes move from ready -> not_ready
                    $sqId = (string) ($m['squadron_id'] ?? '');
                    if (isset($arr['air']['squadrons'][$sqId])) {
                        $flown = (int) ($m['planes'] ?? 0);
                        $arr['air']['squadrons'][$sqId]['ready'] = max(0, (int) ($arr['air']['squadrons'][$sqId]['ready'] ?? 0) - $flown);
                        $arr['air']['squadrons'][$sqId]['not_ready'] = (int) ($arr['air']['squadrons'][$sqId]['not_ready'] ?? 0) + $flown;
                        $arr['air']['squadrons'][$sqId]['mission'] = null;
                        $arr['air']['squadrons'][$sqId]['target_hex'] = null;
                    }
                }
            }
        }

        $arr['air']['active_missions'] = $remaining;
        LogisticsEngine::writeState($state, $arr);
        return $events;
    }

    /**
     * Direct public air-to-air dogfight helper (§45) for tests and tactical callers.
     *
     * @param array<string, mixed> $attacker ['aircraft_type', 'planes', 'pilot_rating', 'is_fighter'?, 'is_dive_bomber'?, 'night'?]
     * @param array<string, mixed> $defender ['aircraft_type', 'planes', 'pilot_rating', 'is_fighter'?, 'is_dive_bomber'?, 'night'?]
     * @return array{attacker_losses: int, defender_losses: int, events: array<int, array<string, mixed>>}
     */
    public function resolveAirToAirCombat(GameState $state, DataLoader $data, array $attacker, array $defender): array
    {
        $arr = LogisticsEngine::readState($state);
        $atkSpec = $this->findAircraftSpec($data, (string) ($attacker['aircraft_type'] ?? ''));
        $defSpec = $this->findAircraftSpec($data, (string) ($defender['aircraft_type'] ?? ''));
        if ($atkSpec === null || $defSpec === null) {
            return ['attacker_losses' => 0, 'defender_losses' => 0, 'events' => []];
        }

        $maneuverTable = $data->table('maneuver-adjustment');
        $killTable = $data->table('tacair-kill');
        $recoveryTable = $data->table('pilot-plane-recovery');

        $atkCount = max(0, (int) ($attacker['planes'] ?? 1));
        $defCount = max(0, (int) ($defender['planes'] ?? 1));
        $pairs = min($atkCount, $defCount);

        $atkTac = $this->parseTacAir($atkSpec['tac_air'] ?? 0);
        $defTac = $this->parseTacAir($defSpec['tac_air'] ?? 0);
        $atkPilot = (int) ($attacker['pilot_rating'] ?? 0);
        $defPilot = (int) ($defender['pilot_rating'] ?? 0);

        $atkIsFighter = (bool) ($attacker['is_fighter'] ?? (($atkSpec['table'] ?? '') === 'fighter'));
        $defIsFighter = (bool) ($defender['is_fighter'] ?? (($defSpec['table'] ?? '') === 'fighter'));
        $isNight = !empty($attacker['night']) || !empty($defender['night']);

        // §45.36 Formation bonus for bombers (6-17: +1, 18+: +2; none for dive bombers or night)
        $atkBonus = $atkIsFighter ? $atkPilot : ((!$isNight && empty($attacker['is_dive_bomber'])) ? ($atkCount >= 18 ? 2 : ($atkCount >= 6 ? 1 : 0)) : 0);
        $defBonus = $defIsFighter ? $defPilot : ((!$isNight && empty($defender['is_dive_bomber'])) ? ($defCount >= 18 ? 2 : ($defCount >= 6 ? 1 : 0)) : 0);

        $atkMan = (int) ($atkSpec['maneuver'] ?? 20);
        $defMan = (int) ($defSpec['maneuver'] ?? 20);
        $manDiff = abs($atkMan - $defMan);
        $manAdj = $this->lookupManeuverAdjustment($maneuverTable, $manDiff);
        $atkManShift = ($atkMan > $defMan) ? $manAdj : (($atkMan < $defMan) ? -$manAdj : 0);

        $atkDiff = ($atkTac + $atkBonus) - ($defTac + $defBonus) + $atkManShift;
        $defDiff = -$atkDiff;

        // §45.0 Who fires first: non-fighter always fires before fighter; between fighters, minus differential fires first
        $defFiresFirst = (!$defIsFighter && $atkIsFighter)
            || ($defIsFighter && $atkIsFighter && ($defDiff < $atkDiff || ($defDiff === $atkDiff && $defPilot > $atkPilot)));

        $atkLosses = 0;
        $defLosses = 0;
        $recoveredPilots = 0;

        for ($i = 0; $i < $pairs; $i++) {
            if ($defFiresFirst) {
                $r1 = LogisticsEngine::rollD66($arr);
                $defKillMax = $this->lookupTacAirKillMax($killTable, $defDiff);
                if ($defKillMax !== null && $r1 <= $defKillMax) {
                    $atkLosses++;
                    if ($atkIsFighter && $this->checkRecoveryPilotSurvives($arr, $recoveryTable)) {
                        $recoveredPilots++;
                    }
                    continue; // Shot down before returning fire
                }
                $r2 = LogisticsEngine::rollD66($arr);
                $atkKillMax = $this->lookupTacAirKillMax($killTable, $atkDiff);
                if ($atkKillMax !== null && $r2 <= $atkKillMax) {
                    $defLosses++;
                    if ($defIsFighter && $this->checkRecoveryPilotSurvives($arr, $recoveryTable)) {
                        $recoveredPilots++;
                    }
                }
            } else {
                $r1 = LogisticsEngine::rollD66($arr);
                $atkKillMax = $this->lookupTacAirKillMax($killTable, $atkDiff);
                if ($atkKillMax !== null && $r1 <= $atkKillMax) {
                    $defLosses++;
                    if ($defIsFighter && $this->checkRecoveryPilotSurvives($arr, $recoveryTable)) {
                        $recoveredPilots++;
                    }
                    continue;
                }
                $r2 = LogisticsEngine::rollD66($arr);
                $defKillMax = $this->lookupTacAirKillMax($killTable, $defDiff);
                if ($defKillMax !== null && $r2 <= $defKillMax) {
                    $atkLosses++;
                    if ($atkIsFighter && $this->checkRecoveryPilotSurvives($arr, $recoveryTable)) {
                        $recoveredPilots++;
                    }
                }
            }
        }

        $events = [
            LogisticsEngine::makeEvent(
                $arr,
                'air',
                'system',
                '45.5',
                sprintf(
                    'Air combat (%dx %s vs %dx %s, diff %+d): attacker lost %d, defender lost %d (%d pilots recovered).',
                    $atkCount,
                    $atkSpec['aircraft'],
                    $defCount,
                    $defSpec['aircraft'],
                    $atkDiff,
                    $atkLosses,
                    $defLosses,
                    $recoveredPilots
                ),
                'air_to_air_combat',
                null,
                ['attacker_losses' => $atkLosses, 'defender_losses' => $defLosses, 'diff' => $atkDiff, 'recovered_pilots' => $recoveredPilots]
            ),
        ];

        LogisticsEngine::writeState($state, $arr);
        return ['attacker_losses' => $atkLosses, 'defender_losses' => $defLosses, 'events' => $events];
    }

    // =========================================================================
    // §§43-44 MALTA RAIDS & CONSTRUCTION
    // =========================================================================

    /**
     * Axis strategic raids on Malta (§44.2, `axis-malta-commitment.json`, `axis-malta-availability.json`).
     *
     * @return array{ok: bool, damage_levels: int, axis_losses: int, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function resolveMaltaRaids(GameState $state, DataLoader $data, int $commitmentLevel = 1): array
    {
        $this->initFixedAirFacilities($state, $data);
        $arr = LogisticsEngine::readState($state);
        if (!($arr['rules_options']['full_air'] ?? true)) {
            return ['ok' => true, 'damage_levels' => 0, 'axis_losses' => 0, 'events' => [], 'error' => null];
        }

        $levelIdx = max(0, min(3, $commitmentLevel - 1));
        $scenarioId = (string) ($arr['scenario_id'] ?? 'scenario:campaign-game');
        $commitTable = $data->table('axis-malta-commitment');
        $matchedRow = null;

        // 1. Exact scenario match
        foreach (($commitTable['rows'] ?? []) as $row) {
            if (in_array($scenarioId, $row['scenarios'] ?? [], true)) {
                $matchedRow = $row;
                break;
            }
        }
        // 2. Fallback via scenario `extends_chain` (e.g. italian-campaign -> grazianis-offensive, desert-fox-campaign -> rommels-arrival)
        if ($matchedRow === null) {
            try {
                $sc = $data->scenario($scenarioId, false);
                $chain = array_reverse(is_array($sc['extends_chain'] ?? null) ? $sc['extends_chain'] : []);
                foreach ($chain as $ancestorId) {
                    foreach (($commitTable['rows'] ?? []) as $row) {
                        if (in_array($ancestorId, $row['scenarios'] ?? [], true)) {
                            $matchedRow = $row;
                            break 2;
                        }
                    }
                }
            } catch (\Throwable) {
                // Unknown synthetic scenario ID in tests; fall through to campaign-game default
            }
        }
        // 3. Final fallback to 'scenario:campaign-game' row
        if ($matchedRow === null) {
            foreach (($commitTable['rows'] ?? []) as $row) {
                if (in_array('scenario:campaign-game', $row['scenarios'] ?? [], true)) {
                    $matchedRow = $row;
                    break;
                }
            }
        }
        $allowedUses = $matchedRow !== null ? ($matchedRow['levels'][$levelIdx] ?? null) : 'unlimited';
        if ($allowedUses === null) {
            return ['ok' => false, 'damage_levels' => 0, 'axis_losses' => 0, 'events' => [], 'error' => "Malta commitment level {$commitmentLevel} is not permitted in {$scenarioId} (§44.41)."];
        }
        $usedCount = (int) ($arr['air']['malta']['commitment_uses'][$commitmentLevel] ?? 0);
        if (is_int($allowedUses) && $usedCount >= $allowedUses) {
            return ['ok' => false, 'damage_levels' => 0, 'axis_losses' => 0, 'events' => [], 'error' => "Malta commitment level {$commitmentLevel} exhausted ({$usedCount}/{$allowedUses}, §44.41)."];
        }
        $arr['air']['malta']['commitment_uses'][$commitmentLevel] = $usedCount + 1;
        $arr['air']['malta']['axis_commitment_level'] = $commitmentLevel;

        // Roll 2d6 on axis-malta-availability.json (§44.24)
        $availTable = $data->table('axis-malta-availability');
        $roll = LogisticsEngine::roll2D6($arr);
        $avail = null;
        foreach (($availTable['rows'] ?? []) as $row) {
            if ((int) ($row['dice'] ?? 0) === $roll) {
                $avail = $row['levels'][$levelIdx] ?? null;
                break;
            }
        }

        if ($avail === null) {
            $events = [
                LogisticsEngine::makeEvent($arr, 'air', 'axis', '44.24', "Axis Malta raid (Level {$commitmentLevel}, 2d6={$roll}): no aircraft available this turn.", 'malta_raid_none'),
            ];
            LogisticsEngine::writeState($state, $arr);
            return ['ok' => true, 'damage_levels' => 0, 'axis_losses' => 0, 'events' => $events, 'error' => null];
        }

        // Count Axis bombers in Italy & Sicily boxes
        $medBombers = 0;
        foreach ($arr['air']['squadrons'] ?? [] as $sq) {
            if (($sq['side'] ?? '') === 'axis' && in_array((string) ($sq['facility_id'] ?? ''), ['italy', 'sicily'], true)) {
                $medBombers += (int) ($sq['ready'] ?? 0);
            }
        }
        $inPlayPlanes = max(1, (int) floor($medBombers * ((int) $avail['in_play'] / 100.0)));
        $strategicPlanes = (int) floor(max(12, $medBombers) * ((int) $avail['strategic'] / 100.0));
        $totalRaid = $inPlayPlanes + $strategicPlanes;

        // Malta flak (§44.18, default 12 AA up to 48)
        $maltaAa = max(6, min(48, (int) ($arr['air']['malta']['aa_points'] ?? 12)));
        $flakTable = $data->table('anti-aircraft-results');
        $flakRoll = LogisticsEngine::rollD66($arr);
        $totalDestroyed = $this->lookupFlakResult($flakTable, $maltaAa, $totalRaid, false, false, $flakRoll, 'destroyed');
        $totalAborted = $this->lookupFlakResult($flakTable, $maltaAa, $totalRaid, false, false, LogisticsEngine::rollD66($arr), 'aborted');

        // §44.28: Out-of-game aircraft never lost; proportional in-play share rounded UP
        $inPlayShare = ($totalRaid > 0) ? ($inPlayPlanes / $totalRaid) : 0.0;
        $inPlayLosses = (int) ceil($totalDestroyed * $inPlayShare);
        $survivingRaid = max(0, $totalRaid - $totalDestroyed - $totalAborted);

        // Bomb Malta airfields (air-bombardment.json group air-facility-port)
        $bombPoints = $survivingRaid * 6;
        $bombTable = $data->table('air-bombardment');
        $bombLevels = ($bombPoints > 0)
            ? $this->lookupBombardmentResult($bombTable, 'air-facility-port', $bombPoints, false, LogisticsEngine::rollD66($arr))
            : 0;

        // Apply damage to Maltese airfields (never destroyed/removed, max_capacity = 6 each, §44.12)
        $remDmg = $bombLevels;
        $totalRemainingCap = 0;
        if (!isset($arr['air']['facilities']) || !is_array($arr['air']['facilities'])) {
            $arr['air']['facilities'] = [];
        }
        foreach ($arr['air']['facilities'] as $fid => &$fac) {
            if (($fac['area'] ?? '') !== 'malta') {
                continue;
            }
            $maxCap = (int) ($fac['max_capacity'] ?? 6);
            $curDmg = (int) ($fac['damage'] ?? 0);
            if ($remDmg > 0 && $curDmg < $maxCap) {
                $add = min($remDmg, $maxCap - $curDmg);
                $fac['damage'] = $curDmg + $add;
                $remDmg -= $add;
            }
            $totalRemainingCap += max(0, $maxCap - (int) ($fac['damage'] ?? 0));
        }
        unset($fac);

        $arr['air']['malta']['airfield_damage'] = (int) ($arr['air']['malta']['airfield_damage'] ?? 0) + $bombLevels;
        $arr['air']['malta']['raids_this_turn'] = (int) ($arr['air']['malta']['raids_this_turn'] ?? 0) + 1;
        $arr['air']['malta']['cw_availability'] = $totalRemainingCap;
        $arr['air']['malta']['status'] = ($totalRemainingCap <= 2) ? 'neutralized' : (($totalRemainingCap <= 10) ? 'suppressed' : 'active');

        $events = [
            LogisticsEngine::makeEvent(
                $arr,
                'air',
                'axis',
                '44.24/44.28',
                sprintf(
                    'Axis Malta Raid (Level %d, 2d6=%d => %d%%/%d%%): %d bombers (%d in-play), flak destroyed %d (%d in-play lost), Malta damaged -%d levels (status: %s).',
                    $commitmentLevel,
                    $roll,
                    (int) $avail['in_play'],
                    (int) $avail['strategic'],
                    $totalRaid,
                    $inPlayPlanes,
                    $totalDestroyed,
                    $inPlayLosses,
                    $bombLevels,
                    $arr['air']['malta']['status']
                ),
                'malta_raid',
                null,
                ['damage_levels' => $bombLevels, 'in_play_losses' => $inPlayLosses, 'malta_status' => $arr['air']['malta']['status']]
            ),
        ];

        LogisticsEngine::writeState($state, $arr);
        return ['ok' => true, 'damage_levels' => $bombLevels, 'axis_losses' => $inPlayLosses, 'events' => $events, 'error' => null];
    }

    /**
     * Once per Game-Turn Maltese Air Facility Construction/Repair (§44.13, `malta-construction.json`).
     *
     * @return array<int, array<string, mixed>>
     */
    public function processMaltaConstruction(GameState $state, DataLoader $data): array
    {
        $this->initFixedAirFacilities($state, $data);
        $arr = LogisticsEngine::readState($state);
        $table = $data->table('malta-construction');
        $repairedTotal = 0;
        $remainingCap = 0;

        if (!isset($arr['air']['facilities']) || !is_array($arr['air']['facilities'])) {
            $arr['air']['facilities'] = [];
        }
        foreach ($arr['air']['facilities'] as $fid => &$fac) {
            if (($fac['area'] ?? '') !== 'malta') {
                continue;
            }
            $dmg = (int) ($fac['damage'] ?? 0);
            if ($dmg > 0) {
                $die = LogisticsEngine::rollD6($arr);
                $levels = 0;
                foreach (($table['rows'] ?? []) as $r) {
                    if ($die >= (int) ($r['die']['from'] ?? 0) && $die <= (int) ($r['die']['to'] ?? 0)) {
                        $levels = (int) ($r['levels'] ?? 0);
                        break;
                    }
                }
                $actual = min($dmg, $levels);
                $fac['damage'] = max(0, $dmg - $actual);
                $repairedTotal += $actual;
            }
            $remainingCap += max(0, (int) ($fac['max_capacity'] ?? 6) - (int) ($fac['damage'] ?? 0));
        }
        unset($fac);

        $arr['air']['malta']['airfield_damage'] = max(0, (int) ($arr['air']['malta']['airfield_damage'] ?? 0) - $repairedTotal);
        $arr['air']['malta']['cw_availability'] = $remainingCap;
        $arr['air']['malta']['status'] = ($remainingCap <= 2) ? 'neutralized' : (($remainingCap <= 10) ? 'suppressed' : 'active');
        $arr['air']['malta']['raids_this_turn'] = 0;

        $events = [];
        if ($repairedTotal > 0) {
            $events[] = LogisticsEngine::makeEvent(
                $arr,
                'air',
                'cw',
                '44.13',
                "Malta engineers repaired {$repairedTotal} airfield capacity levels (total available: {$remainingCap}, status: {$arr['air']['malta']['status']}).",
                'malta_construction'
            );
        }

        LogisticsEngine::writeState($state, $arr);
        return $events;
    }

    // =========================================================================
    // §30 COMMONWEALTH MEDITERRANEAN FLEET & CHARIOT RAID
    // =========================================================================

    /**
     * Deploys arriving CW warships from `cw-fleet-schedule.json` (§30.59).
     *
     * @return array<int, array<string, mixed>>
     */
    public function processCwFleetSchedule(GameState $state, DataLoader $data): array
    {
        $arr = LogisticsEngine::readState($state);
        $turn = (int) ($arr['turn'] ?? 1);
        $stage = (int) ($arr['opstage'] ?? 1);
        $sched = $data->table('cw-fleet-schedule');
        $events = [];

        // Honor scenario-specific `sides.cw.fleet` composition when present (e.g. Oct 1942 El Alamein DD/CA/CL fleet without sunk HMS Barham!)
        $scenarioFleet = null;
        $scenarioId = (string) ($arr['scenario_id'] ?? '');
        if ($scenarioId !== '') {
            try {
                $sc = $data->scenario($scenarioId, false);
                $scenarioFleet = is_array($sc['sides']['cw']['fleet'] ?? null) ? $sc['sides']['cw']['fleet'] : null;
            } catch (\Throwable) {
                $scenarioFleet = null;
            }
        }

        if (is_array($scenarioFleet) && is_array($scenarioFleet['alexandria'] ?? null)) {
            if (!empty($arr['logistics']['shipping']['cw_fleet_scenario_initialized'])) {
                return [];
            }
            $typeMap = [
                'battleship' => ['BB'],
                'heavy-cruiser' => ['CA'],
                'light-cruiser' => ['CL', 'CLAA'],
                'destroyer' => ['DD'],
            ];
            $usedShips = [];
            foreach ($scenarioFleet['alexandria'] as $classKey => $needCount) {
                $need = max(0, (int) $needCount);
                $allowedTypes = $typeMap[strtolower((string) $classKey)] ?? [];
                if ($need <= 0 || $allowedTypes === []) {
                    continue;
                }
                foreach (($sched['rows'] ?? []) as $row) {
                    if ($need <= 0) {
                        break;
                    }
                    $shipId = (string) ($row['ship'] ?? '');
                    if ($shipId === '' || isset($usedShips[$shipId])) {
                        continue;
                    }
                    if (!in_array((string) ($row['type'] ?? ''), $allowedTypes, true)) {
                        continue;
                    }
                    $usedShips[$shipId] = true;
                    $need--;
                    if (!isset($arr['logistics']['shipping']['cw_fleet_status'][$shipId])) {
                        $arr['logistics']['shipping']['cw_fleet_status'][$shipId] = [
                            'ship' => $shipId,
                            'type' => (string) ($row['type'] ?? 'DD'),
                            'max_guns' => (int) ($row['gun_rating'] ?? 1),
                            'guns' => (int) ($row['gun_rating'] ?? 1),
                            'max_aa' => (int) ($row['aa_rating'] ?? 2),
                            'aa' => (int) ($row['aa_rating'] ?? 2),
                            'location' => (string) ($sched['default_port'] ?? 'alexandria'),
                            'hex' => 'E3613',
                            'status' => 'in_port',
                            'stages_in_port' => 2,
                            'stages_at_sea' => 0,
                            'repair_counter' => 0,
                        ];
                        $events[] = LogisticsEngine::makeEvent(
                            $arr,
                            'air',
                            'cw',
                            '30.59',
                            "HMS " . ucfirst($shipId) . " ({$row['type']}, {$row['gun_rating']}/{$row['aa_rating']}) deployed in Alexandria per scenario fleet setup.",
                            'cw_fleet_arrival'
                        );
                    }
                }
            }
            $arr['logistics']['shipping']['cw_fleet_scenario_initialized'] = true;
            LogisticsEngine::writeState($state, $arr);
            return $events;
        }

        foreach (($sched['rows'] ?? []) as $row) {
            $shipId = (string) ($row['ship'] ?? '');
            if ($shipId === '' || isset($arr['logistics']['shipping']['cw_fleet_status'][$shipId])) {
                continue;
            }
            $arrTurn = (int) ($row['arrival']['turn'] ?? 1);
            $arrStage = (int) ($row['arrival']['stage'] ?? 1);
            if ($turn > $arrTurn || ($turn === $arrTurn && $stage >= $arrStage)) {
                $arr['logistics']['shipping']['cw_fleet_status'][$shipId] = [
                    'ship' => $shipId,
                    'type' => (string) ($row['type'] ?? 'DD'),
                    'max_guns' => (int) ($row['gun_rating'] ?? 1),
                    'guns' => (int) ($row['gun_rating'] ?? 1),
                    'max_aa' => (int) ($row['aa_rating'] ?? 2),
                    'aa' => (int) ($row['aa_rating'] ?? 2),
                    'location' => (string) ($sched['default_port'] ?? 'alexandria'),
                    'hex' => 'E3613',
                    'status' => 'in_port',
                    'stages_in_port' => 2,
                    'stages_at_sea' => 0,
                    'repair_counter' => 0,
                ];
                $events[] = LogisticsEngine::makeEvent(
                    $arr,
                    'air',
                    'cw',
                    '30.59',
                    "HMS " . ucfirst($shipId) . " ({$row['type']}, {$row['gun_rating']}/{$row['aa_rating']}) joined the Mediterranean Fleet at Alexandria.",
                    'cw_fleet_arrival'
                );
            }
        }

        LogisticsEngine::writeState($state, $arr);
        return $events;
    }

    /**
     * Executes Commonwealth Fleet actions (§30, E-030, R-019):
     * - 'bombard': offshore coastal bombardment (max 100 sea hexes / east of Map B col 29, 2-stage port turnaround)
     * - 'transport': sea transport of troops port-to-port (E-030: cuts port supply tonnage 10% per SP landed)
     * - 'valletta_shuttle': move up to 5 ships to/from Malta
     * - 'repair': advance in-port repair (+1 gun per 6 consecutive stages in Alexandria)
     * - 'chariot_raid': Axis 10th Light Flotilla raid on Alexandria from July 1941 (§30.4 / chariot-raid.json)
     *
     * @param array<string, mixed> $action
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function executeCwFleetAction(GameState $state, DataLoader $data, MapGraph $map, array $action): array
    {
        $this->processCwFleetSchedule($state, $data);
        $arr = LogisticsEngine::readState($state);
        $mode = strtolower((string) ($action['mode'] ?? $action['subaction'] ?? 'bombard'));
        $events = [];

        if ($mode === 'bombard') {
            $shipIds = (array) ($action['ships'] ?? (isset($action['ship']) ? [$action['ship']] : []));
            $targetHex = (string) ($action['target_hex'] ?? '');
            if ($shipIds === [] || !$map->hasHex($targetHex)) {
                return ['ok' => false, 'events' => [], 'error' => 'Specify valid ships and target_hex for naval bombardment.'];
            }

            // R-019: Fleet western limit is row/col xx29 on Map B (no farther west, so sheet A or B col < 29 out of range)
            $hexInfo = $map->hex($targetHex);
            $sheet = (string) ($hexInfo['sheet'] ?? '');
            $col = (int) ($hexInfo['col'] ?? 0);
            if ($sheet === 'A' || ($sheet === 'B' && $col < 29)) {
                return ['ok' => false, 'events' => [], 'error' => "Target {$targetHex} exceeds 100-sea-hex fleet limit from Alexandria (west of B xx29, R-019)."];
            }

            $totalBarrage = 0;
            foreach ($shipIds as $sid) {
                $ship = $arr['logistics']['shipping']['cw_fleet_status'][$sid] ?? null;
                if ($ship === null || ($ship['status'] ?? '') === 'sunk') {
                    return ['ok' => false, 'events' => [], 'error' => "Ship {$sid} is not available."];
                }
                if ((int) $ship['guns'] < ((int) $ship['max_guns'] * 0.5)) {
                    return ['ok' => false, 'events' => [], 'error' => "Ship {$sid} is below 50% guns and cannot leave port (§30.36)."];
                }
                if ((int) ($ship['stages_at_sea'] ?? 0) >= 3) {
                    return ['ok' => false, 'events' => [], 'error' => "Ship {$sid} has reached max 3 consecutive stages at sea (§30.15)."];
                }
                $isAdjacentInland = empty($hexInfo['coastal']);
                if ($isAdjacentInland && (int) $ship['max_guns'] < 4) {
                    continue; // Only BB/CA (4+ guns) fire inland at half strength (§30.21)
                }
                $pts = $isAdjacentInland ? (int) floor((int) $ship['guns'] / 2) : (int) $ship['guns'];
                $totalBarrage += $pts;

                $arr['logistics']['shipping']['cw_fleet_status'][$sid]['hex'] = $targetHex;
                $arr['logistics']['shipping']['cw_fleet_status'][$sid]['status'] = 'returning_port';
                $arr['logistics']['shipping']['cw_fleet_status'][$sid]['stages_in_port'] = 0; // Must spend next 2 stages in Alexandria (§30.25)
                $arr['logistics']['shipping']['cw_fleet_status'][$sid]['stages_at_sea'] = (int) ($ship['stages_at_sea'] ?? 0) + 1;
                $arr['logistics']['shipping']['cw_fleet_status'][$sid]['repair_counter'] = 0;
            }

            // Apply barrage effect on Axis units in target hex (pins / cohesion)
            $pinnedCount = 0;
            $roll = LogisticsEngine::rollD66($arr);
            $bombTable = $data->table('air-bombardment');
            $hits = $totalBarrage > 0 ? $this->lookupBombardmentResult($bombTable, 'units', $totalBarrage * 5, false, $roll) : 0;
            if (!isset($arr['units']) || !is_array($arr['units'])) {
                $arr['units'] = [];
            }
            foreach ($arr['units'] as $uid => &$u) {
                if (($u['hex'] ?? '') === $targetHex && ($u['side'] ?? '') === 'axis' && $hits > 0) {
                    $u['status'] = 'pinned';
                    $u['cohesion'] = (int) ($u['cohesion'] ?? 0) - 1;
                    $pinnedCount++;
                    $hits--;
                }
            }
            unset($u);

            $events[] = LogisticsEngine::makeEvent(
                $arr,
                'air',
                'cw',
                '30.21/R-019',
                "CW Fleet bombarded {$targetHex} with {$totalBarrage} gun points (d66={$roll}, {$pinnedCount} Axis units pinned).",
                'cw_fleet_bombardment',
                null,
                ['ships' => $shipIds, 'target_hex' => $targetHex, 'barrage_points' => $totalBarrage, 'pinned' => $pinnedCount]
            );
            LogisticsEngine::writeState($state, $arr);
            return ['ok' => true, 'events' => $events, 'error' => null];
        }

        if ($mode === 'transport') {
            $fromPortId = (string) ($action['from_port'] ?? 'alexandria-west');
            $toPortId = (string) ($action['to_port'] ?? 'tobruk');
            $unitIds = (array) ($action['unit_ids'] ?? []);
            $fromPort = $arr['logistics']['ports'][$fromPortId] ?? null;
            $toPort = $arr['logistics']['ports'][$toPortId] ?? null;
            if ($fromPort === null || $toPort === null) {
                return ['ok' => false, 'events' => [], 'error' => 'Invalid CW naval transport ports (§30.5).'];
            }
            if (($fromPort['side'] ?? '') !== 'cw' || ($toPort['side'] ?? '') !== 'cw') {
                return ['ok' => false, 'events' => [], 'error' => 'Both ports must be CW-controlled for naval troop transport (§30.53).'];
            }
            // §30.58: port blocked/mined below 2/3 capacity (rounded up) cannot send/receive troops
            foreach ([$fromPort, $toPort] as $p) {
                $minEff = (int) ceil(((int) ($p['max_level'] ?? 1)) * (2.0 / 3.0));
                if ((int) ($p['efficiency'] ?? 0) < $minEff) {
                    return ['ok' => false, 'events' => [], 'error' => "Port {$p['place_id']} is below 2/3 efficiency ({$p['efficiency']}/{$minEff}) and cannot transport troops (§30.58)."];
                }
            }

            $spLimit = min((int) ($fromPort['sp_out'] ?? 5), (int) ($toPort['sp_in'] ?? 1));
            $totalSp = count($unitIds);
            if ($totalSp > $spLimit) {
                return ['ok' => false, 'events' => [], 'error' => "Troop load ({$totalSp} SP) exceeds port limit ({$spLimit} SP, §30.52)."];
            }
            $fromHex = (string) ($fromPort['hex'] ?? '');
            $alexHexes = ['E3613', 'E3714'];
            foreach ($unitIds as $uid) {
                if (!isset($arr['units'][$uid]) || ($arr['units'][$uid]['side'] ?? '') !== 'cw') {
                    return ['ok' => false, 'events' => [], 'error' => "Invalid CW unit for naval transport: {$uid}"];
                }
                $uHex = (string) ($arr['units'][$uid]['hex'] ?? '');
                $inPort = ($uHex !== '' && $uHex === $fromHex)
                    || (in_array($fromHex, $alexHexes, true) && in_array($uHex, $alexHexes, true));
                if (!$inPort) {
                    return ['ok' => false, 'events' => [], 'error' => "Unit {$uid} at {$uHex} is not in embarkation port {$fromPortId} ({$fromHex}, §30.5)."];
                }
                if ((float) ($arr['units'][$uid]['cpa_used'] ?? 0.0) > 0.0) {
                    return ['ok' => false, 'events' => [], 'error' => "Unit {$uid} already spent CP and cannot embark (§30.55)."];
                }
            }
            foreach ($unitIds as $uid) {
                $arr['units'][$uid]['hex'] = (string) ($toPort['hex'] ?? '');
                $arr['units'][$uid]['cpa_used'] = (float) ($arr['units'][$uid]['cpa_base'] ?? 10);
                $arr['units'][$uid]['moved_this_stage'] = true;
            }
            // E-030: Landing troops cuts destination port supply tonnage by 10% per SP landed
            $maxTons = (float) ($toPort['max_tons'] ?? 100.0);
            $tonPenalty = $maxTons * (0.10 * $totalSp);
            $arr['logistics']['ports'][$toPortId]['tonnage_used_this_turn'] = (float) ($toPort['tonnage_used_this_turn'] ?? 0.0) + $tonPenalty;

            $events[] = LogisticsEngine::makeEvent(
                $arr,
                'air',
                'cw',
                '30.5/E-030',
                "CW naval transport moved {$totalSp} SP from {$fromPortId} to {$toPortId} (-" . ($totalSp * 10) . '% destination supply tonnage).',
                'cw_naval_transport'
            );
            LogisticsEngine::writeState($state, $arr);
            return ['ok' => true, 'events' => $events, 'error' => null];
        }

        if ($mode === 'chariot_raid') {
            $turn = (int) ($arr['turn'] ?? 1);
            if ($turn < 39) {
                return ['ok' => false, 'events' => [], 'error' => 'Chariot Raid not available before July 1941 (GT 39, §30.41).'];
            }
            if (!empty($arr['logistics']['shipping']['chariot_raid_used'])) {
                return ['ok' => false, 'events' => [], 'error' => 'Chariot Raid may only be used once per campaign (§30.41).'];
            }
            $arr['logistics']['shipping']['chariot_raid_used'] = true;
            $table = $data->table('chariot-raid');
            $die = LogisticsEngine::rollD6($arr);
            $dmgDice = 0;
            foreach (($table['rows'] ?? []) as $r) {
                if ($die >= (int) ($r['die']['from'] ?? 0) && $die <= (int) ($r['die']['to'] ?? 0)) {
                    $dmgDice = (int) ($r['damage_dice'] ?? 0);
                    break;
                }
            }
            $totalDmg = 0;
            for ($i = 0; $i < $dmgDice; $i++) {
                $totalDmg += LogisticsEngine::rollD6($arr);
            }
            $remDmg = $totalDmg;
            if (!isset($arr['logistics']['shipping']['cw_fleet_status']) || !is_array($arr['logistics']['shipping']['cw_fleet_status'])) {
                $arr['logistics']['shipping']['cw_fleet_status'] = [];
            }
            foreach ($arr['logistics']['shipping']['cw_fleet_status'] as $sid => &$ship) {
                if ($remDmg <= 0 || ($ship['location'] ?? '') !== 'alexandria' || ($ship['status'] ?? '') === 'sunk') {
                    continue;
                }
                $hit = min((int) $ship['guns'], $remDmg);
                $ship['guns'] = max(0, (int) $ship['guns'] - $hit);
                $ship['aa'] = (int) floor(((int) $ship['max_aa']) * ($ship['guns'] / max(1, (int) $ship['max_guns'])));
                if ($ship['guns'] <= 0) {
                    $ship['status'] = 'sunk';
                }
                $remDmg -= $hit;
            }
            unset($ship);

            $events[] = LogisticsEngine::makeEvent(
                $arr,
                'air',
                'axis',
                '30.46',
                "Italian 10th Light Flotilla Chariot Raid on Alexandria (die={$die}, {$dmgDice}d6={$totalDmg} gun damage).",
                'chariot_raid'
            );
            LogisticsEngine::writeState($state, $arr);
            return ['ok' => true, 'events' => $events, 'error' => null];
        }

        if ($mode === 'repair') {
            if (!isset($arr['logistics']['shipping']['cw_fleet_status']) || !is_array($arr['logistics']['shipping']['cw_fleet_status'])) {
                $arr['logistics']['shipping']['cw_fleet_status'] = [];
            }
            foreach ($arr['logistics']['shipping']['cw_fleet_status'] as $sid => &$ship) {
                if (($ship['status'] ?? '') === 'sunk') {
                    continue;
                }
                if (($ship['status'] ?? '') === 'returning_port') {
                    $ship['location'] = 'alexandria';
                    $ship['hex'] = 'E3613';
                    $ship['status'] = 'in_port';
                    $ship['stages_at_sea'] = 0;
                }
                if (($ship['location'] ?? '') === 'alexandria' && ($ship['status'] ?? '') === 'in_port') {
                    $ship['stages_in_port'] = (int) ($ship['stages_in_port'] ?? 0) + 1;
                    if ((int) $ship['guns'] < (int) $ship['max_guns']) {
                        $ship['repair_counter'] = (int) ($ship['repair_counter'] ?? 0) + 1;
                        if ($ship['repair_counter'] >= 6) { // §30.37: 1 gun per 6 consecutive stages
                            $ship['guns']++;
                            $ship['aa'] = (int) floor(((int) $ship['max_aa']) * ($ship['guns'] / max(1, (int) $ship['max_guns'])));
                            $ship['repair_counter'] = 0;
                            $events[] = LogisticsEngine::makeEvent($arr, 'air', 'cw', '30.37', "HMS " . ucfirst($sid) . " repaired +1 gun point in Alexandria.", 'cw_ship_repair');
                        }
                    }
                }
            }
            unset($ship);
            LogisticsEngine::writeState($state, $arr);
            return ['ok' => true, 'events' => $events, 'error' => null];
        }

        return ['ok' => false, 'events' => [], 'error' => "Unknown CW fleet action mode: {$mode}"];
    }

    // =========================================================================
    // INTERNAL COMBAT, FLAK, RECON, STRAFING & BOMBARDMENT RESOLUTION
    // =========================================================================

    /**
     * @param array<string, mixed> $arr
     * @param array<int, array<string, mixed>> $group
     * @param array<int, array<string, mixed>> $events
     * @return array<int, array<string, mixed>>
     */
    private function resolveScramblesInternal(array &$arr, DataLoader $data, MapGraph $map, string $hex, array $group, bool $isNight, array &$events): array
    {
        $scrambleTable = $data->table('scramble');
        $out = [];
        foreach ($group as $m) {
            if (($m['mission_id'] ?? '') !== 'scramble') {
                $out[] = $m;
                continue;
            }
            $sq = $arr['air']['squadrons'][$m['squadron_id']] ?? [];
            $fac = $arr['air']['facilities'][$sq['facility_id'] ?? ''] ?? ['area' => 'on_map', 'hex' => $hex];
            $dist = $this->calculateAirDistance($data, $map, $fac, $hex);
            $needed = 0;
            foreach (($scrambleTable['rows'] ?? []) as $row) {
                if ($dist >= (int) ($row['distance']['from'] ?? 0) && $dist <= (int) ($row['distance']['to'] ?? 0)) {
                    $needed = (int) ($row['scramble'] ?? 0);
                    break;
                }
            }
            $die = LogisticsEngine::rollD6($arr) + ($isNight ? 2 : 0); // §40.91 night scramble +2
            if ($needed > 0 && $die <= $needed) {
                $m['mission_id'] = 'cap';
                $m['cap_mode'] = 'O';
                $out[] = $m;
                $events[] = LogisticsEngine::makeEvent($arr, 'air', (string) $m['squadron_id'], '40.32', "Scramble at {$hex} SUCCEEDED (dist={$dist}, roll={$die}<={$needed}).", 'scramble_success');
            } else {
                $events[] = LogisticsEngine::makeEvent($arr, 'air', (string) $m['squadron_id'], '40.32', "Scramble at {$hex} MISSED (dist={$dist}, roll={$die}>{$needed}).", 'scramble_miss');
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $arr
     * @param array<int, array<string, mixed>> $group
     * @param array<int, array<string, mixed>> $events
     * @return array<int, array<string, mixed>>
     */
    private function resolveAirToAirInternal(array &$arr, DataLoader $data, string $hex, array $group, bool $isNight, array &$events): array
    {
        $axisFighters = [];
        $cwFighters = [];
        $axisOthers = [];
        $cwOthers = [];

        foreach ($group as $idx => $m) {
            $isFighterCap = ($m['role'] ?? '') === 'fighter' && in_array((string) ($m['mission_id'] ?? ''), ['cap', 'cw-convoy-defensive-cap', 'cw-malta-cap', 'axis-malta-cap', 'axis-convoy-offensive-cap'], true);
            if (($m['side'] ?? '') === 'axis') {
                if ($isFighterCap) {
                    $axisFighters[] = $idx;
                } else {
                    $axisOthers[] = $idx;
                }
            } else {
                if ($isFighterCap) {
                    $cwFighters[] = $idx;
                } else {
                    $cwOthers[] = $idx;
                }
            }
        }

        // Round 1: Fighter vs Fighter (§45.2)
        if ($axisFighters !== [] && $cwFighters !== []) {
            $aIdx = $axisFighters[0];
            $cIdx = $cwFighters[0];
            $tmpState = GameState::fromArray($arr);
            $res = $this->resolveAirToAirCombat($tmpState, $data, $group[$aIdx], $group[$cIdx]);
            $arr = LogisticsEngine::readState($tmpState);
            $group[$aIdx]['planes'] = max(0, (int) $group[$aIdx]['planes'] - $res['attacker_losses']);
            $group[$cIdx]['planes'] = max(0, (int) $group[$cIdx]['planes'] - $res['defender_losses']);
            $this->recordSquadronLosses($arr, (string) $group[$aIdx]['squadron_id'], $res['attacker_losses']);
            $this->recordSquadronLosses($arr, (string) $group[$cIdx]['squadron_id'], $res['defender_losses']);
            $events = array_merge($events, $res['events']);
        }

        // Round 2: Excess surviving fighters vs enemy non-fighters (§45.3)
        foreach ([['axis', $axisFighters, $cwFighters, $cwOthers], ['cw', $cwFighters, $axisFighters, $axisOthers]] as [$side, $fList, $enemyFList, $enemyOthers]) {
            $myF = array_sum(array_map(static fn (int $i): int => (int) $group[$i]['planes'], $fList));
            $enF = array_sum(array_map(static fn (int $i): int => (int) $group[$i]['planes'], $enemyFList));
            $excess = max(0, $myF - $enF);
            if ($excess <= 0 || $enemyOthers === [] || $fList === []) {
                continue;
            }
            $fIdx = $fList[0];
            $bIdx = $enemyOthers[0];
            $atkSlice = $group[$fIdx];
            $atkSlice['planes'] = $excess;
            $tmpState = GameState::fromArray($arr);
            $res = $this->resolveAirToAirCombat($tmpState, $data, $atkSlice, $group[$bIdx]);
            $arr = LogisticsEngine::readState($tmpState);
            $group[$fIdx]['planes'] = max(0, (int) $group[$fIdx]['planes'] - $res['attacker_losses']);
            $group[$bIdx]['planes'] = max(0, (int) $group[$bIdx]['planes'] - $res['defender_losses']);
            $this->recordSquadronLosses($arr, (string) $group[$fIdx]['squadron_id'], $res['attacker_losses']);
            $this->recordSquadronLosses($arr, (string) $group[$bIdx]['squadron_id'], $res['defender_losses']);
            $events = array_merge($events, $res['events']);
        }

        return $group;
    }

    /**
     * Resolves flak suppression (§40.7) and anti-aircraft fire (§46, R-111, R-113).
     *
     * @param array<string, mixed> $arr
     * @param array<int, array<string, mixed>> $group
     * @param array<int, array<string, mixed>> $events
     * @return array<int, array<string, mixed>>
     */
    private function resolveFlakInternal(array &$arr, DataLoader $data, string $hex, array $group, bool $isNight, array &$events): array
    {
        $flakTable = $data->table('anti-aircraft-results');
        $printedFlakTable = $data->table('printed-flak');

        // Count flak suppression fighters per side (§40.74: 3 fighters suppress 1 light AA point)
        $suppression = ['axis' => 0, 'cw' => 0];
        $nonFighterCount = ['axis' => 0, 'cw' => 0];
        foreach ($group as $m) {
            $s = (string) ($m['side'] ?? 'cw');
            $mid = (string) ($m['mission_id'] ?? '');
            if (in_array($mid, ['strafe-flak-suppression', 'cw-convoy-flak-suppression', 'axis-malta-flak-suppression'], true)) {
                $suppression[$s] += (int) floor((int) ($m['planes'] ?? 0) / 3);
            } elseif (($m['role'] ?? '') !== 'fighter') {
                $nonFighterCount[$s] += (int) ($m['planes'] ?? 0);
            }
        }

        foreach ($group as &$m) {
            $planes = (int) ($m['planes'] ?? 0);
            $mid = (string) ($m['mission_id'] ?? '');
            // §46.23: flak-suppression & convoy-recon never fired on by flak
            if ($planes <= 0 || $mid === 'cw-convoy-recon' || str_contains($mid, 'flak-suppression')) {
                continue;
            }
            $atkSide = (string) ($m['side'] ?? 'cw');
            $defSide = ($atkSide === 'axis') ? 'cw' : 'axis';

            // Sum defender AA points in hex (NO division by 10, §46.0!)
            $lightAa = 0;
            $heavyAa = 0;
            foreach ($arr['units'] ?? [] as $u) {
                if (($u['hex'] ?? '') !== $hex || ($u['side'] ?? '') !== $defSide) {
                    continue;
                }
                if (in_array((string) ($u['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                    continue;
                }
                $uType = strtolower((string) ($u['unit_type'] ?? ''));
                $aaPerSp = (int) ($u['anti_air'] ?? ($uType === 'anti-aircraft' ? 2 : 0));
                if ($aaPerSp > 0) {
                    $pts = $aaPerSp * max(1, (int) ($u['strength_points'] ?? 1));
                    if (!empty($u['heavy_aa'])) {
                        $heavyAa += $pts;
                    } else {
                        $lightAa += $pts;
                    }
                }
            }
            // Printed box flak (R-111: heavy, unsuppressible!)
            foreach (($printedFlakTable['rows'] ?? []) as $pf) {
                if (strtolower((string) ($pf['box'] ?? '')) === strtolower($hex) && ($pf['side'] ?? '') === $defSide) {
                    $heavyAa += (int) ($pf['aa_points'] ?? 0);
                }
            }
            // Built-in airfield/basin 1 AA against strafing/dive-bombing (§36.18)
            foreach ($arr['air']['facilities'] ?? [] as $fac) {
                if (($fac['hex'] ?? '') === $hex && ($fac['side'] ?? '') === $defSide && (str_starts_with($mid, 'strafe-') || $mid === 'bomb-air-facilities')) {
                    $lightAa += 1;
                }
            }

            $effLightAa = max(0, $lightAa - ($suppression[$atkSide] ?? 0));
            $totalAa = $heavyAa + $effLightAa;
            if ($totalAa <= 0) {
                continue;
            }

            $isFighterGroup = (($m['role'] ?? '') === 'fighter');
            $d66 = LogisticsEngine::rollD66($arr);
            $destroyed = $this->lookupFlakResult($flakTable, $totalAa, $nonFighterCount[$atkSide] ?? $planes, $isFighterGroup, $isNight, $d66, 'destroyed');
            $destroyed = min($planes, $destroyed);
            $aborted = 0;
            if (!$isFighterGroup && ($planes - $destroyed) > 0) {
                $d66Abort = LogisticsEngine::rollD66($arr);
                $aborted = min($planes - $destroyed, $this->lookupFlakResult($flakTable, $totalAa, $nonFighterCount[$atkSide] ?? $planes, false, $isNight, $d66Abort, 'aborted'));
            }

            $m['planes'] = max(0, $planes - $destroyed - $aborted);
            if ($destroyed > 0) {
                $this->recordSquadronLosses($arr, (string) $m['squadron_id'], $destroyed);
            }

            $events[] = LogisticsEngine::makeEvent(
                $arr,
                'air',
                $defSide,
                '46.3/R-113',
                "Flak at {$hex} ({$totalAa} AA) vs {$m['squadron_id']} ({$planes} planes): {$destroyed} destroyed, {$aborted} aborted (d66={$d66}).",
                'flak_fire',
                ['planes' => $planes],
                ['planes' => $m['planes']],
                ['aa_points' => $totalAa, 'destroyed' => $destroyed, 'aborted' => $aborted]
            );
        }
        unset($m);

        return $group;
    }

    /**
     * Land Reconnaissance (§42.2 / `air-reconnaissance.json`) updating `spotted_by` FoW!
     *
     * @param array<string, mixed> $arr
     * @param array<string, mixed> $m
     * @param array<int, array<string, mixed>> $events
     */
    private function resolveLandReconInternal(array &$arr, DataLoader $data, string $hex, array $m, array &$events): void
    {
        $table = $data->table('air-reconnaissance');
        $planes = (int) ($m['planes'] ?? 1);
        $perPlus = max(1, (int) ($table['planes_per_plus_one'] ?? 4));
        $roll = LogisticsEngine::rollD6($arr) + (int) floor($planes / $perPlus);

        $reveal = 0;
        $revealAll = false;
        foreach (($table['rows'] ?? []) as $row) {
            $from = (int) ($row['roll']['from'] ?? 0);
            $to = $row['roll']['to'] ?? null;
            if ($roll >= $from && ($to === null || $roll <= (int) $to)) {
                $reveal = (int) ($row['reveal'] ?? 0);
                $revealAll = !empty($row['all']);
                break;
            }
        }

        $side = (string) ($m['side'] ?? 'cw');
        $spottedIds = [];
        if (!isset($arr['units']) || !is_array($arr['units'])) {
            $arr['units'] = [];
        }
        foreach ($arr['units'] as $uid => &$u) {
            if (($u['hex'] ?? '') !== $hex || ($u['side'] ?? '') === $side) {
                continue;
            }
            if ($revealAll || count($spottedIds) < $reveal) {
                $u['spotted_by'][$side] = true;
                $spottedIds[] = $uid;
            }
        }
        unset($u);

        $events[] = LogisticsEngine::makeEvent(
            $arr,
            'air',
            (string) $m['squadron_id'],
            '42.23',
            "Air recon over {$hex} (mod roll={$roll}): revealed " . count($spottedIds) . ' enemy units to ' . strtoupper($side) . '.',
            'air_reconnaissance',
            null,
            ['hex' => $hex, 'spotted_units' => $spottedIds, 'roll' => $roll]
        );
    }

    /**
     * Strategic Convoy Reconnaissance (§42.5 / `convoy-reconnaissance.json`).
     *
     * @param array<string, mixed> $arr
     * @param array<string, mixed> $m
     * @param array<int, array<string, mixed>> $events
     */
    private function resolveConvoyReconInternal(array &$arr, DataLoader $data, array $m, array &$events): void
    {
        $table = $data->table('convoy-reconnaissance');
        $planes = (int) ($m['planes'] ?? 1);
        $threshold = 12;
        foreach (($table['rows'] ?? []) as $row) {
            $from = (int) ($row['planes']['from'] ?? 0);
            $to = $row['planes']['to'] ?? null;
            if ($planes >= $from && ($to === null || $planes <= (int) $to)) {
                $threshold = (int) ($row['respond'] ?? 12);
                break;
            }
        }
        $roll = LogisticsEngine::rollD66($arr);
        $spotted = ($roll <= $threshold);
        $lane = (int) ($m['lane'] ?? 2);
        $arr['logistics']['shipping']['spotted_lanes'][$lane] = $spotted;

        $events[] = LogisticsEngine::makeEvent(
            $arr,
            'air',
            (string) $m['squadron_id'],
            '42.53',
            "Convoy recon on Lane {$lane} ({$planes} planes, d66={$roll} vs {$threshold}): " . ($spotted ? 'CONVOY SPOTTED.' : 'no sighting.'),
            'convoy_reconnaissance'
        );
    }

    /**
     * Air Bombardment (§41 / `air-bombardment.json`, `harbour-mining.json`).
     *
     * @param array<string, mixed> $arr
     * @param array<string, mixed> $m
     * @param array<int, array<string, mixed>> $events
     */
    private function resolveBombingInternal(array &$arr, DataLoader $data, string $hex, array $m, bool $isNight, array &$events): void
    {
        $mid = (string) ($m['mission_id'] ?? '');
        $planes = (int) ($m['planes'] ?? 0);
        $acSpec = $this->findAircraftSpec($data, (string) ($m['aircraft_type'] ?? ''));
        $bombPerPlane = $this->parseBombLoad($acSpec['bomb'] ?? 4, !empty($m['torpedo']));
        $totalPoints = $planes * $bombPerPlane;
        if ($isNight) {
            $totalPoints = (int) floor($totalPoints / 2); // §41.45 night halves bomb points
        }

        // Harbour mining (§41.39 / harbour-mining.json)
        if ($mid === 'bomb-mining-harbours') {
            $mineTable = $data->table('harbour-mining');
            $groupsOf6 = max(1, (int) floor($planes / 6));
            $minesLaid = 0;
            for ($i = 0; $i < $groupsOf6; $i++) {
                $die = LogisticsEngine::rollD6($arr);
                $needed = 0;
                foreach (($mineTable['rows'] ?? []) as $r) {
                    if ($bombPerPlane >= (int) ($r['bombload']['from'] ?? 0) && ($r['bombload']['to'] === null || $bombPerPlane <= (int) $r['bombload']['to'])) {
                        $needed = (int) ($r['mined'] ?? 0);
                        break;
                    }
                }
                if ($die <= $needed) {
                    $minesLaid++;
                }
            }
            if ($minesLaid > 0 && isset($arr['logistics']['ports']) && is_array($arr['logistics']['ports'])) {
                foreach ($arr['logistics']['ports'] as $pid => &$port) {
                    if (($port['hex'] ?? '') === $hex || $pid === strtolower($hex)) {
                        $port['mined'] = true;
                        $port['mines'] = (int) ($port['mines'] ?? 0) + $minesLaid;
                        $port['efficiency'] = max(0, (int) ($port['efficiency'] ?? 1) - $minesLaid);
                    }
                }
                unset($port);
            }
            $events[] = LogisticsEngine::makeEvent($arr, 'air', (string) $m['squadron_id'], '41.39', "Harbour mining at {$hex}: {$minesLaid} mines laid.", 'harbour_mining');
            return;
        }

        $groupId = match ($mid) {
            'bomb-air-facilities', 'axis-malta-bombing', 'bomb-ports' => 'air-facility-port',
            'bomb-supply-dumps' => 'supply-dump',
            'bomb-fortifications-cities' => 'fortification',
            'bomb-rail-road' => (($m['target_kind'] ?? '') === 'road' ? 'road' : 'railroad'),
            'cw-convoy-bombing' => 'axis-naval-convoy',
            default => 'units',
        };

        $bombTable = $data->table('air-bombardment');
        $d66 = LogisticsEngine::rollD66($arr);
        $useTorpedoCol = ($mid === 'bomb-cw-ships' && !empty($m['torpedo']));
        $result = $this->lookupBombardmentResult($bombTable, $groupId, $totalPoints, $useTorpedoCol, $d66);
        $atkSide = (string) ($m['side'] ?? 'cw');
        $defSide = ($atkSide === 'axis') ? 'cw' : 'axis';

        // Apply concrete damage by target type
        if ($mid === 'bomb-supply-dumps' && $result > 0 && isset($arr['logistics']['dumps']) && is_array($arr['logistics']['dumps'])) {
            foreach ($arr['logistics']['dumps'] as $did => &$dump) {
                if (($dump['hex'] ?? '') === $hex && ($dump['side'] ?? '') === $defSide) {
                    if (($dump['type'] ?? '') === 'dummy') {
                        unset($arr['logistics']['dumps'][$did]);
                        continue;
                    }
                    foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
                        $dump[$k] = max(0.0, (float) ($dump[$k] ?? 0.0) * (1.0 - $result / 100.0));
                    }
                }
            }
            unset($dump);
        } elseif (($mid === 'bomb-air-facilities' || $mid === 'axis-malta-bombing') && $result > 0 && isset($arr['air']['facilities']) && is_array($arr['air']['facilities'])) {
            foreach ($arr['air']['facilities'] as $fid => &$fac) {
                if (($fac['hex'] ?? '') === $hex || $fid === strtolower($hex)) {
                    $fac['damage'] = (int) ($fac['damage'] ?? 0) + $result;
                }
            }
            unset($fac);
        } elseif ($mid === 'bomb-ports' && $result > 0 && isset($arr['logistics']['ports']) && is_array($arr['logistics']['ports'])) {
            foreach ($arr['logistics']['ports'] as $pid => &$port) {
                if (($port['hex'] ?? '') === $hex || $pid === strtolower($hex)) {
                    $port['damage'] = (int) ($port['damage'] ?? 0) + $result;
                    $port['efficiency'] = max(0, (int) ($port['efficiency'] ?? 1) - $result);
                }
            }
            unset($port);
        } elseif ($mid === 'bomb-fortifications-cities' && $result > 0) {
            if (isset($arr['markers']['fortifications'][$hex])) {
                $arr['markers']['fortifications'][$hex]['level'] = max(0, (int) $arr['markers']['fortifications'][$hex]['level'] - 1);
            }
        } elseif ($mid === 'bomb-rail-road' && $result > 0) {
            if (!in_array($hex, $arr['logistics']['railroad']['damaged_hexes'] ?? [], true)) {
                $arr['logistics']['railroad']['damaged_hexes'][] = $hex;
            }
        } elseif ($mid === 'bomb-personnel' && $result > 0 && isset($arr['units']) && is_array($arr['units'])) {
            $pins = $result;
            foreach ($arr['units'] as $uid => &$u) {
                if (($u['hex'] ?? '') === $hex && ($u['side'] ?? '') === $defSide && $pins > 0) {
                    $u['status'] = 'pinned';
                    $u['bombed_pinned'] = true;
                    $pins--;
                }
            }
            unset($u);
        } elseif ($mid === 'bomb-cw-ships' && $result > 0 && isset($arr['logistics']['shipping']['cw_fleet_status']) && is_array($arr['logistics']['shipping']['cw_fleet_status'])) {
            $rem = $result;
            foreach ($arr['logistics']['shipping']['cw_fleet_status'] as $sid => &$ship) {
                if (($ship['hex'] ?? '') === $hex && $rem > 0 && ($ship['status'] ?? '') !== 'sunk') {
                    $hit = min((int) $ship['guns'], $rem);
                    $ship['guns'] = max(0, (int) $ship['guns'] - $hit);
                    if ($ship['guns'] <= 0) {
                        $ship['status'] = 'sunk';
                    }
                    $rem -= $hit;
                }
            }
            unset($ship);
        }

        $events[] = LogisticsEngine::makeEvent(
            $arr,
            'air',
            (string) $m['squadron_id'],
            '41.5',
            "Air bombardment ({$mid}) at {$hex}: {$totalPoints} pts, d66={$d66} => result {$result} ({$groupId}).",
            'air_bombardment',
            null,
            ['mission' => $mid, 'hex' => $hex, 'bomb_points' => $totalPoints, 'd66' => $d66, 'result' => $result]
        );
    }

    /**
     * Strafing (§40.5-40.8 / `strafing.json`).
     *
     * @param array<string, mixed> $arr
     * @param array<string, mixed> $m
     * @param array<int, array<string, mixed>> $events
     */
    private function resolveStrafingInternal(array &$arr, DataLoader $data, string $hex, array $m, array &$events): void
    {
        $strafingTable = $data->table('strafing');
        $acSpec = $this->findAircraftSpec($data, (string) ($m['aircraft_type'] ?? ''));
        $tacAir = $this->parseTacAir($acSpec['tac_air'] ?? 4) * (int) ($m['planes'] ?? 1); // Pilot rating NOT added (§40.61)

        $colIdx = 0;
        foreach (($strafingTable['columns'] ?? []) as $idx => $col) {
            $from = (int) ($col['from'] ?? 0);
            $to = $col['to'] ?? null;
            if ($tacAir >= $from && ($to === null || $tacAir <= (int) $to)) {
                $colIdx = $idx;
                break;
            }
        }

        $mid = (string) ($m['mission_id'] ?? 'strafe-infantry');
        $fortLevel = (int) ($arr['markers']['fortifications'][$hex]['level'] ?? -1);
        if ($mid === 'strafe-convoy-trucks' || $mid === 'strafe-supply-dumps') {
            $colIdx += 1;
        } elseif ($mid === 'strafe-infantry') {
            if ($fortLevel === 0 || $fortLevel === 1) {
                $colIdx -= 1;
            } elseif ($fortLevel >= 2) {
                $colIdx -= 2;
            }
        } elseif ($mid === 'strafe-tanks' && $fortLevel >= 2) {
            $colIdx -= 1;
        }
        $colIdx = max(0, min(count($strafingTable['columns'] ?? []) - 1, $colIdx));

        $d66 = LogisticsEngine::rollD66($arr);
        $result = 0;
        foreach (($strafingTable['rows'] ?? []) as $row) {
            $cell = $row['dice'][$colIdx] ?? null;
            if (is_array($cell) && $d66 >= (int) ($cell['from'] ?? 99) && $d66 <= (int) ($cell['to'] ?? 0)) {
                $result = (int) ($row['result'] ?? 0);
                break;
            }
        }

        $atkSide = (string) ($m['side'] ?? 'cw');
        $defSide = ($atkSide === 'axis') ? 'cw' : 'axis';
        if ($mid === 'strafe-infantry' && $result > 0 && isset($arr['units']) && is_array($arr['units'])) {
            foreach ($arr['units'] as $uid => &$u) {
                if (($u['hex'] ?? '') === $hex && ($u['side'] ?? '') === $defSide && ($u['unit_class'] ?? '') === 'infantry') {
                    $u['strength_points'] = max(0, (int) ($u['strength_points'] ?? 0) - $result);
                    if ($u['strength_points'] <= 0) {
                        $u['status'] = 'eliminated';
                    }
                    break;
                }
            }
            unset($u);
        } elseif ($mid === 'strafe-water-pipeline' && $result >= 2) {
            if (!in_array($hex, $arr['logistics']['pipeline']['damaged_hexes'] ?? [], true)) {
                $arr['logistics']['pipeline']['damaged_hexes'][] = $hex;
            }
        } elseif ($mid === 'strafe-convoy-trucks' && $result > 0 && isset($arr['logistics']['convoys']) && is_array($arr['logistics']['convoys'])) {
            foreach ($arr['logistics']['convoys'] as $cid => &$c) {
                if (($c['hex'] ?? '') === $hex && ($c['side'] ?? '') === $defSide) {
                    $c['trucks']['medium'] = max(0, (int) ($c['trucks']['medium'] ?? 0) - $result);
                    break;
                }
            }
            unset($c);
        }

        $events[] = LogisticsEngine::makeEvent(
            $arr,
            'air',
            (string) $m['squadron_id'],
            '40.8',
            "Strafing ({$mid}) at {$hex}: TacAir {$tacAir}, d66={$d66} => result {$result}.",
            'air_strafing',
            null,
            ['mission' => $mid, 'hex' => $hex, 'tac_air' => $tacAir, 'd66' => $d66, 'result' => $result]
        );
    }

    // =========================================================================
    // LOOKUP HELPERS
    // =========================================================================

    private function findAircraftSpec(DataLoader $data, string $idOrName): ?array
    {
        $table = $data->table('aircraft-characteristics');
        $needle = strtolower(trim($idOrName));
        foreach (($table['rows'] ?? []) as $row) {
            if (strtolower((string) ($row['id'] ?? '')) === $needle || strtolower((string) ($row['aircraft'] ?? '')) === $needle) {
                return $row;
            }
        }
        return null;
    }

    private function findMissionSpec(DataLoader $data, string $missionId): ?array
    {
        $table = $data->table('air-missions');
        foreach (($table['rows'] ?? []) as $row) {
            if (($row['id'] ?? '') === $missionId) {
                return $row;
            }
        }
        return null;
    }

    private function aircraftCanFlyMission(array $acSpec, array $missionSpec, bool $night): bool
    {
        $mid = (string) ($missionSpec['id'] ?? '');
        if ($mid === 'transfer') {
            return true; // Any aircraft may transfer (§39.18)
        }
        $m = $acSpec['missions'] ?? [];
        $check = static function (?string $flag) use ($night): bool {
            if ($flag === null || $flag === '.' || $flag === '') {
                return false;
            }
            if ($night) {
                return in_array($flag, ['N', '0', '*'], true);
            }
            return true;
        };

        return match (true) {
            $mid === 'scramble' => $check($m['S'] ?? null),
            $mid === 'land-recon', $mid === 'cw-convoy-recon' => $check($m['R'] ?? null),
            $mid === 'transport', $mid === 'airdrop' => !empty($m['Transport']) && $m['Transport'] !== '.',
            str_contains($mid, 'cap') => $check($m['F'] ?? null),
            str_starts_with($mid, 'strafe-') => $check($m['F'] ?? null) || $check($m['D'] ?? null),
            str_starts_with($mid, 'bomb-'), $mid === 'cw-convoy-bombing', $mid === 'axis-malta-bombing' => $check($m['B'] ?? null) || $check($m['D'] ?? null) || (($acSpec['bomb'] ?? null) !== null),
            default => true,
        };
    }

    private function defaultTargetKind(string $missionId): string
    {
        return match ($missionId) {
            'bomb-rail-road' => 'railroad',
            'bomb-supply-dumps' => 'supply-dump',
            'bomb-ports' => 'port',
            default => 'units',
        };
    }

    private function parseTacAir(mixed $raw): int
    {
        if (is_int($raw) || is_float($raw)) {
            return (int) $raw;
        }
        $clean = preg_replace('/[^0-9]/', '', (string) $raw);
        return $clean !== '' ? (int) $clean : 0;
    }

    private function parseBombLoad(mixed $raw, bool $torpedo): int
    {
        if (is_int($raw) || is_float($raw)) {
            return (int) $raw;
        }
        $str = (string) $raw;
        if ($torpedo && preg_match('/T(\d+)/i', $str, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/(\d+)/', $str, $m)) {
            return (int) $m[1];
        }
        return 4;
    }

    private function lookupManeuverAdjustment(array $table, int $diff): int
    {
        foreach (($table['rows'] ?? []) as $row) {
            $from = (int) ($row['differential']['from'] ?? 0);
            $to = $row['differential']['to'] ?? null;
            if ($diff >= $from && ($to === null || $diff <= (int) $to)) {
                return (int) ($row['adjustment'] ?? 0);
            }
        }
        return 0;
    }

    private function lookupTacAirKillMax(array $table, int $diff): ?int
    {
        foreach (($table['rows'] ?? []) as $row) {
            $from = $row['differential']['from'] ?? null;
            $to = $row['differential']['to'] ?? null;
            $geFrom = ($from === null) || ($diff >= (int) $from);
            $leTo = ($to === null) || ($diff <= (int) $to);
            if ($geFrom && $leTo) {
                return isset($row['kill_max']) && $row['kill_max'] !== null ? (int) $row['kill_max'] : null;
            }
        }
        return null;
    }

    private function lookupRefitPercent(array $table, int $die): int
    {
        $die = max(1, min(9, $die));
        foreach (($table['by_squadron'] ?? []) as $row) {
            $from = (int) ($row['die']['from'] ?? 1);
            $to = $row['die']['to'] ?? null;
            if ($die >= $from && ($to === null || $die <= (int) $to)) {
                return (int) ($row['percent_refitted'] ?? 50);
            }
        }
        return 33;
    }

    private function lookupFlakResult(array $table, int $aaPoints, int $nonFighters, bool $isFighterGroup, bool $isNight, int $d66, string $subTable): int
    {
        $colIdx = 0;
        $cols = $table['columns'] ?? [];
        foreach ($cols as $idx => $col) {
            $from = (int) ($col['from'] ?? 1);
            $to = $col['to'] ?? null;
            if ($aaPoints >= $from && ($to === null || $aaPoints <= (int) $to)) {
                $colIdx = $idx;
                break;
            }
        }
        // R-113 density shift for non-fighter groups
        if (!$isFighterGroup) {
            foreach (($table['density_shift'] ?? []) as $ds) {
                $from = (int) ($ds['planes']['from'] ?? 1);
                $to = $ds['planes']['to'] ?? null;
                if ($nonFighters >= $from && ($to === null || $nonFighters <= (int) $to)) {
                    $colIdx += (int) ($ds['shift'] ?? 0);
                    break;
                }
            }
        }
        // §41.48 night flak fires 1 column left (below col 0 = no effect)
        if ($isNight) {
            $colIdx -= 1;
            if ($colIdx < 0) {
                return 0;
            }
        }
        $colIdx = max(0, min(count($cols) - 1, $colIdx));
        $rows = $isFighterGroup
            ? ($table['fighter_missions'] ?? [])
            : ($table['other_missions'][$subTable] ?? []);

        foreach ($rows as $row) {
            $cell = $row['dice'][$colIdx] ?? null;
            if (is_array($cell) && $d66 >= (int) ($cell['from'] ?? 99) && $d66 <= (int) ($cell['to'] ?? 0)) {
                return (int) ($row['result'] ?? 0);
            }
        }
        return 0;
    }

    private function lookupBombardmentResult(array $table, string $groupId, int $points, bool $torpedo, int $d66): int
    {
        if ($points <= 0) {
            return 0;
        }
        $colKey = $torpedo ? 'torpedo' : 'bomb';
        $colIdx = 0;
        foreach (($table['columns'] ?? []) as $idx => $col) {
            $from = (int) ($col[$colKey]['from'] ?? 0);
            $to = $col[$colKey]['to'] ?? null;
            if ($points >= $from && ($to === null || $points <= (int) $to)) {
                $colIdx = $idx;
                break;
            }
        }
        foreach (($table['groups'] ?? []) as $grp) {
            if (($grp['id'] ?? '') !== $groupId) {
                continue;
            }
            foreach (($grp['rows'] ?? []) as $row) {
                $cell = $row['dice'][$colIdx] ?? null;
                if (is_array($cell) && $d66 >= (int) ($cell['from'] ?? 99) && $d66 <= (int) ($cell['to'] ?? 0)) {
                    $res = $row['result'] ?? 0;
                    if (is_numeric($res)) {
                        return (int) $res;
                    }
                    return in_array(strtolower((string) $res), ['destroyed', 'reduced', 'hit', 'yes'], true) ? 1 : 0;
                }
            }
        }
        return 0;
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function checkRecoveryPilotSurvives(array &$arr, array $recoveryTable): bool
    {
        $die = LogisticsEngine::rollD6($arr);
        foreach (($recoveryTable['rows'] ?? []) as $row) {
            if ($die >= (int) ($row['die']['from'] ?? 0) && $die <= (int) ($row['die']['to'] ?? 0)) {
                return (($row['shot_down']['pilot'] ?? 'lost') === 'survives');
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function recordSquadronLosses(array &$arr, string $sqId, int $losses): void
    {
        if ($losses <= 0 || !isset($arr['air']['squadrons'][$sqId])) {
            return;
        }
        $arr['air']['squadrons'][$sqId]['ready'] = max(0, (int) ($arr['air']['squadrons'][$sqId]['ready'] ?? 0) - $losses);
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function addAircraftToSidePool(array &$arr, string $side, string $nation, string $acId, int $count, string $defaultFacility): string
    {
        if (!isset($arr['air']['squadrons']) || !is_array($arr['air']['squadrons'])) {
            $arr['air']['squadrons'] = [];
        }
        foreach ($arr['air']['squadrons'] as $sqId => &$sq) {
            if (($sq['side'] ?? '') === $side && ($sq['nation'] ?? '') === $nation && ($sq['aircraft_type'] ?? '') === $acId) {
                $sq['ready'] = (int) ($sq['ready'] ?? 0) + $count;
                return $sqId;
            }
        }
        unset($sq);

        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($acId));
        $sqId = "sq:{$nation}:{$slug}:" . (count($arr['air']['squadrons'] ?? []) + 1);
        $arr['air']['squadrons'][$sqId] = [
            'id' => $sqId,
            'name' => strtoupper($nation) . ' ' . $acId,
            'side' => $side,
            'nation' => $nation,
            'facility_id' => $defaultFacility,
            'aircraft_type' => $acId,
            'ready' => $count,
            'damaged' => 0,
            'refitting' => 0,
            'not_ready' => 0,
            'pilots' => $count,
            'mission' => null,
            'target_hex' => null,
            'fuel_needed' => 0.0,
            'ammo_needed' => 0.0,
        ];
        return $sqId;
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function hexDumpAmount(array $arr, string $hex, string $key): float
    {
        $total = 0.0;
        foreach ($arr['logistics']['dumps'] ?? [] as $d) {
            if (($d['hex'] ?? '') === $hex && ($d['type'] ?? 'real') !== 'dummy') {
                $total += (float) ($d[$key] ?? 0.0);
            }
        }
        return $total;
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function deductHexDump(array &$arr, string $hex, string $key, float $amount): void
    {
        $rem = $amount;
        if (!isset($arr['logistics']['dumps']) || !is_array($arr['logistics']['dumps'])) {
            return;
        }
        foreach ($arr['logistics']['dumps'] as &$d) {
            if ($rem <= 0.0) {
                break;
            }
            if (($d['hex'] ?? '') !== $hex || ($d['type'] ?? 'real') === 'dummy') {
                continue;
            }
            $have = (float) ($d[$key] ?? 0.0);
            $take = min($have, $rem);
            $d[$key] = max(0.0, $have - $take);
            $rem -= $take;
        }
        unset($d);
    }

    /**
     * @return array{year: int, month: int, week: int}
     */
    private function calendarForTurn(int $turn, DataLoader $data): array
    {
        $cal = $data->table('calendar');
        foreach (($cal['rows'] ?? []) as $row) {
            if ((int) ($row['game_turn'] ?? 0) === $turn) {
                return [
                    'year' => (int) ($row['year'] ?? 1940),
                    'month' => (int) ($row['month'] ?? 9),
                    'week' => (int) ($row['week'] ?? 3),
                ];
            }
        }
        return ['year' => 1940, 'month' => 9, 'week' => 3];
    }
}
