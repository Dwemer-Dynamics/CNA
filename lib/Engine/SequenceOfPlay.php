<?php

declare(strict_types=1);

namespace CNA\Engine;

use InvalidArgumentException;

/**
 * Exact 18-phase CNA Sequence of Play (docs/ARCHITECTURE.md §5, SPI §5 & §7)
 * plus calendar turn-to-date and season resolution (SPI 5.1, 29.1, E-024, E-025).
 */
final class SequenceOfPlay
{
    public const string GT_STORES_AND_PRODUCTION = 'gt_stores_and_production';
    public const string GT_NAVAL_CONVOY_PLANNING = 'gt_naval_convoy_planning';
    public const string GT_REINFORCEMENTS        = 'gt_reinforcements';
    public const string GT_WEATHER               = 'gt_weather';
    public const string GT_FUEL_EVAPORATION      = 'gt_fuel_evaporation';

    public const string OP_INITIATIVE            = 'op_initiative';
    public const string OP_AIR_ALLOCATION        = 'op_air_allocation';
    public const string OP_ORGANISATION          = 'op_organisation';
    public const string OP_CW_FLEET              = 'op_cw_fleet';
    public const string OP_RESERVE_DESIGNATION   = 'op_reserve_designation';
    public const string OP_MOVEMENT_COMBAT_FIRST = 'op_movement_combat_first';
    public const string OP_MOVEMENT_COMBAT_SECOND = 'op_movement_combat_second';
    public const string OP_TRUCK_CONVOY          = 'op_truck_convoy';
    public const string OP_RAIL_AND_PIPELINE     = 'op_rail_and_pipeline';
    public const string OP_WATER_AND_STORES      = 'op_water_and_stores';
    public const string OP_REPAIR_AND_RECOVERY   = 'op_repair_and_recovery';
    public const string OP_PATROL                = 'op_patrol';
    public const string OP_VICTORY_CHECK         = 'op_victory_check';

    /** @var string[] */
    public const array GAME_TURN_START_PHASES = [
        self::GT_STORES_AND_PRODUCTION,
        self::GT_NAVAL_CONVOY_PLANNING,
        self::GT_REINFORCEMENTS,
        self::GT_WEATHER,
        self::GT_FUEL_EVAPORATION,
    ];

    /** @var string[] */
    public const array OP_STAGE_PHASES = [
        self::OP_INITIATIVE,
        self::OP_AIR_ALLOCATION,
        self::OP_ORGANISATION,
        self::OP_CW_FLEET,
        self::OP_RESERVE_DESIGNATION,
        self::OP_MOVEMENT_COMBAT_FIRST,
        self::OP_MOVEMENT_COMBAT_SECOND,
        self::OP_TRUCK_CONVOY,
        self::OP_RAIL_AND_PIPELINE,
        self::OP_WATER_AND_STORES,
        self::OP_REPAIR_AND_RECOVERY,
        self::OP_PATROL,
        self::OP_VICTORY_CHECK,
    ];

    /** @var array<string, array{label: string, spi_letter: string, rule_ref: string}> */
    private const array PHASE_META = [
        self::GT_STORES_AND_PRODUCTION  => ['label' => 'Stores & Production Planning',   'spi_letter' => 'GT-1', 'rule_ref' => 'SPI 20.6, 20.7, 51'],
        self::GT_NAVAL_CONVOY_PLANNING  => ['label' => 'Naval Convoy Planning',          'spi_letter' => 'GT-2', 'rule_ref' => 'SPI 5.2-II, 44, 55-56'],
        self::GT_REINFORCEMENTS         => ['label' => 'Reinforcements & Withdrawals',   'spi_letter' => 'GT-3', 'rule_ref' => 'SPI 4.43, 20.1, 20.8'],
        self::GT_WEATHER                => ['label' => 'Seasonal Weather',               'spi_letter' => 'GT-4', 'rule_ref' => 'SPI 29.0-29.7'],
        self::GT_FUEL_EVAPORATION       => ['label' => 'Fuel Evaporation',               'spi_letter' => 'GT-5', 'rule_ref' => 'SPI 49.4'],
        self::OP_INITIATIVE             => ['label' => 'Initiative Declaration',         'spi_letter' => 'A',    'rule_ref' => 'SPI 5.2-A, 7.1'],
        self::OP_AIR_ALLOCATION         => ['label' => 'Air Allocation & Maintenance',   'spi_letter' => 'Air',  'rule_ref' => 'SPI 37-44'],
        self::OP_ORGANISATION           => ['label' => 'Organisation, Construction & Training', 'spi_letter' => 'C', 'rule_ref' => 'SPI 5.2-C, 17.3, 19, 24'],
        self::OP_CW_FLEET               => ['label' => 'Commonwealth Fleet',             'spi_letter' => 'E',    'rule_ref' => 'SPI 5.2-E, 30'],
        self::OP_RESERVE_DESIGNATION    => ['label' => 'Reserve Designation',            'spi_letter' => 'F',    'rule_ref' => 'SPI 5.2-F, 18'],
        self::OP_MOVEMENT_COMBAT_FIRST  => ['label' => 'Movement & Combat (First Mover)','spi_letter' => 'G-A',  'rule_ref' => 'SPI 5.2-G, 8-15, 21'],
        self::OP_MOVEMENT_COMBAT_SECOND => ['label' => 'Movement & Combat (Second Mover)','spi_letter' => 'G-B', 'rule_ref' => 'SPI 5.2-G, 8-15, 21'],
        self::OP_TRUCK_CONVOY           => ['label' => 'Truck Convoy & Prisoner Movement','spi_letter' => 'H',   'rule_ref' => 'SPI 5.2-H, 28, 53-54'],
        self::OP_RAIL_AND_PIPELINE      => ['label' => 'Rail & Pipeline',                'spi_letter' => 'J',    'rule_ref' => 'SPI 5.2-J, 8.7, 54.4'],
        self::OP_WATER_AND_STORES       => ['label' => 'Water & Stores Consumption',     'spi_letter' => 'Log',  'rule_ref' => 'SPI 51-52, 52.6'],
        self::OP_REPAIR_AND_RECOVERY    => ['label' => 'Repair & Vehicle Recovery',      'spi_letter' => 'K',    'rule_ref' => 'SPI 5.2-K, 21.6, 22'],
        self::OP_PATROL                 => ['label' => 'Patrol & Desert Raiders',        'spi_letter' => 'L',    'rule_ref' => 'SPI 5.2-L, 16, 27'],
        self::OP_VICTORY_CHECK          => ['label' => 'Victory & Stage End Check',      'spi_letter' => 'End',  'rule_ref' => 'SPI 5.2-VI, 60-64'],
    ];

    private const array MONTH_NAMES = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug',
        9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec',
    ];

    private const array WEEK_ROMAN = [
        1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV',
    ];

    /**
     * @return string[]
     */
    public static function allPhases(): array
    {
        return array_merge(self::GAME_TURN_START_PHASES, self::OP_STAGE_PHASES);
    }

    /**
     * @return string[]
     */
    public static function gameTurnStartPhases(): array
    {
        return self::GAME_TURN_START_PHASES;
    }

    /**
     * @return string[]
     */
    public static function opStagePhases(): array
    {
        return self::OP_STAGE_PHASES;
    }

    public static function isValidPhase(string $phase): bool
    {
        return isset(self::PHASE_META[$phase]);
    }

    public static function isGameTurnStartPhase(string $phase): bool
    {
        return in_array($phase, self::GAME_TURN_START_PHASES, true);
    }

    public static function isMovementCombatPhase(string $phase): bool
    {
        return $phase === self::OP_MOVEMENT_COMBAT_FIRST || $phase === self::OP_MOVEMENT_COMBAT_SECOND;
    }

    public static function phaseLabel(string $phase): string
    {
        return self::PHASE_META[$phase]['label'] ?? $phase;
    }

    public static function phaseRuleRef(string $phase): string
    {
        return self::PHASE_META[$phase]['rule_ref'] ?? 'SPI 5.2';
    }

    public static function phaseSpiLetter(string $phase): string
    {
        return self::PHASE_META[$phase]['spi_letter'] ?? '';
    }

    /**
     * Computes the next (turn, opstage, phase) transition across the 18-phase sequence.
     *
     * @return array{turn: int, opstage: int, phase: string, new_opstage: bool, new_turn: bool}
     */
    public static function nextPhase(int $turn, int $opstage, string $phase): array
    {
        if (!self::isValidPhase($phase)) {
            throw new InvalidArgumentException("Unknown SequenceOfPlay phase: {$phase}");
        }

        $gtIdx = array_search($phase, self::GAME_TURN_START_PHASES, true);
        if ($gtIdx !== false) {
            if ($gtIdx + 1 < count(self::GAME_TURN_START_PHASES)) {
                return [
                    'turn' => $turn,
                    'opstage' => max(1, $opstage),
                    'phase' => self::GAME_TURN_START_PHASES[$gtIdx + 1],
                    'new_opstage' => false,
                    'new_turn' => false,
                ];
            }
            return [
                'turn' => $turn,
                'opstage' => max(1, $opstage),
                'phase' => self::OP_STAGE_PHASES[0],
                'new_opstage' => false,
                'new_turn' => false,
            ];
        }

        $opIdx = array_search($phase, self::OP_STAGE_PHASES, true);
        if ($opIdx !== false && $opIdx + 1 < count(self::OP_STAGE_PHASES)) {
            return [
                'turn' => $turn,
                'opstage' => $opstage,
                'phase' => self::OP_STAGE_PHASES[$opIdx + 1],
                'new_opstage' => false,
                'new_turn' => false,
            ];
        }

        // End of OpStage (after op_victory_check)
        if ($opstage < 3) {
            return [
                'turn' => $turn,
                'opstage' => $opstage + 1,
                'phase' => self::OP_STAGE_PHASES[0],
                'new_opstage' => true,
                'new_turn' => false,
            ];
        }

        // End of Game-Turn (after OpStage 3)
        return [
            'turn' => $turn + 1,
            'opstage' => 1,
            'phase' => self::GAME_TURN_START_PHASES[0],
            'new_opstage' => true,
            'new_turn' => true,
        ];
    }

    /**
     * Looks up calendar date metadata for a Game-Turn (1..111) using calendar.json.
     *
     * @param array<string, mixed> $calendarTable
     * @return array{game_turn: int, year: int, month: int, week: int, label: string}
     */
    public static function calendarForTurn(array $calendarTable, int $turn): array
    {
        $rows = $calendarTable['rows'] ?? [];
        foreach ($rows as $row) {
            if ((int) ($row['game_turn'] ?? 0) === $turn) {
                $year = (int) $row['year'];
                $month = (int) $row['month'];
                $week = (int) $row['week'];
                return [
                    'game_turn' => $turn,
                    'year' => $year,
                    'month' => $month,
                    'week' => $week,
                    'label' => self::formatDate($year, $month, $week),
                ];
            }
        }

        // Fallback arithmetic (4 weeks per month, GT 1 = Sep III 1940)
        $offset = max(0, $turn - 1) + ((1940 * 12 + 8) * 4 + 2);
        $week = ($offset % 4) + 1;
        $totalMonths = intdiv($offset, 4);
        $year = intdiv($totalMonths, 12);
        $month = ($totalMonths % 12) + 1;

        return [
            'game_turn' => $turn,
            'year' => $year,
            'month' => $month,
            'week' => $week,
            'label' => self::formatDate($year, $month, $week),
        ];
    }

    /**
     * Resolves the calendar season ('spring'|'summer'|'autumn'|'winter') for a Game-Turn
     * using calendar.json and seasons.json (SPI 29.1, E-024, E-025).
     *
     * @param array<string, mixed> $calendarTable
     * @param array<string, mixed> $seasonsTable
     */
    public static function seasonForTurn(array $calendarTable, array $seasonsTable, int $turn): string
    {
        $cal = self::calendarForTurn($calendarTable, $turn);
        $point = ($cal['month'] * 10) + $cal['week'];

        foreach (($seasonsTable['rows'] ?? []) as $row) {
            $from = ((int) $row['from']['month'] * 10) + (int) $row['from']['week'];
            $to = ((int) $row['to']['month'] * 10) + (int) $row['to']['week'];
            if ($from <= $to) {
                if ($point >= $from && $point <= $to) {
                    return (string) $row['season'];
                }
            } else {
                // Wraps across year boundary (winter: Dec 3 .. Mar 2)
                if ($point >= $from || $point <= $to) {
                    return (string) $row['season'];
                }
            }
        }

        return 'autumn';
    }

    private static function formatDate(int $year, int $month, int $week): string
    {
        $m = self::MONTH_NAMES[$month] ?? (string) $month;
        $w = self::WEEK_ROMAN[$week] ?? (string) $week;
        return "{$m} {$w}, {$year}";
    }
}
