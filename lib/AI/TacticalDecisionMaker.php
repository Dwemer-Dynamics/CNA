<?php

declare(strict_types=1);

namespace CNA\AI;

/** Stage preferences only. The operational planner still validates individual orders. */
final class TacticalDecisionMaker
{
    private DecisionClient $client;

    public function __construct(?DecisionClient $client = null)
    {
        $this->client = $client ?? new DecisionClient();
    }

    public function decideInitiativeOrder(array $sitrep, array $directive, string $winnerSide, bool $fixedInitiative = false, array $decisionOverrides = []): array
    {
        $first = ['id' => 'move_first', 'label' => 'Blitz', 'cues' => 'Seize the initiative before the enemy can react.'];
        if ($fixedInitiative) {
            return [
                'decision_key' => 'initiative_order', 'chosen_id' => 'move_first', 'baseline_id' => 'move_first',
                'source' => 'baseline', 'confidence' => 1.0, 'reason' => 'fixed_initiative', 'rationale' => '',
                'provider' => 'none', 'model' => '', 'latency_ms' => 0, 'candidates' => [$first],
            ] + self::stage($sitrep, $winnerSide, 'cinc');
        }
        return $this->choose('initiative_order', $sitrep, $directive, $winnerSide, 'cinc', [
            $first + ['score' => 1],
            ['id' => 'move_second', 'label' => 'Counter-punch', 'cues' => 'Hold and react to enemy movement.',
                'score' => ($directive['posture'] ?? '') === 'defensive' ? 2 : 0],
        ], $decisionOverrides);
    }

    public function decideOperationalAxis(array $sitrep, array $directive, string $side, array $enemyPortHexes, array $decisionOverrides = []): array
    {
        $friendly = $sitrep['friendly'] ?? [];
        $active = max(1, (int) ($friendly['active_units'] ?? 1));
        $ready = (int) ($friendly['ready_sp'] ?? $friendly['ready_combat_sp'] ?? 0);
        $enemy = (int) ($sitrep['enemy_front_sp'] ?? array_sum(array_column($sitrep['spotted_enemies'] ?? [], 'strength_points')));
        $ratio = $enemy > 0 ? round($ready / $enemy, 3) : null;
        $dry = round(100 * ($friendly['dehydrated_units'] ?? 0) / $active, 2);
        $fuel = round(100 * ($friendly['low_fuel_units'] ?? 0) / max(1, $friendly['motorized_units'] ?? $active), 2);
        $aggression = $directive['commander_aggression'] ?? 50;
        $caution = $directive['commander_logistics_caution'] ?? 50;
        $ports = $sitrep['enemy_fortified_ports'] ?? count($enemyPortHexes);
        $mobile = !empty($friendly['mobile_armour']);
        $open = !empty($sitrep['open_desert_flank']);
        $rest = $dry >= 20 || $fuel >= 45 || ($ratio !== null && $ratio < 0.85)
            || ($directive['posture'] ?? '') === 'withdraw' || ($friendly['ready_sp_ratio'] ?? 1) < 0.42;
        $storm = !$rest && $ports > 0 && $ratio >= 1.2;
        $flank = !$rest && !$storm && $aggression >= 65 && $mobile && $open;
        $sitrep['axis_metrics'] = [
            'ready_sp' => $ready, 'enemy_front_sp' => $enemy, 'sp_ratio' => $ratio,
            'dehyd_pct' => $dry, 'low_fuel_pct' => $fuel, 'enemy_fortified_ports' => $ports,
            'mobile_armour' => $mobile, 'open_desert_flank' => $open,
            'cinc_doctrine' => $directive['assault_doctrine'] ?? 'unspecified',
        ];
        $options = [
            ['id' => 'consolidate_front', 'label' => 'Hold and resupply',
                'cues' => '1. Stop if dehyd_pct >= 20 OR low_fuel_pct >= 45 OR known sp_ratio < 0.85 OR ready_sp_ratio < 0.42 OR withdraw.',
                'score' => $rest ? 30 : ($caution - $aggression) / 10],
            ['id' => 'fortress_storm', 'label' => 'Storm fortified port',
                'cues' => '2. Only if rule 1 false, adjacent enemy_fortified_ports >= 1 AND sp_ratio >= 1.20.',
                'score' => $storm ? 15 : -20],
            ['id' => 'flank_encircle', 'label' => 'Desert armour sweep',
                'cues' => '3. Only if rules 1-2 false, commander_aggression >= 65 AND mobile_armour AND open_desert_flank.',
                'score' => $flank ? 10 + ($directive['frontline_aggression'] ?? 50) / 25 : -20],
            ['id' => 'coastal_push', 'label' => 'Advance along Via Balbia',
                'cues' => '4. Only if rules 1-3 false. Balanced or unknown odds, dehyd_pct < 20 and low_fuel_pct < 45.',
                'score' => 5],
        ];
        return $this->choose('operational_axis', $sitrep, $directive, $side, 'frontline', $options, $decisionOverrides);
    }

    public function decideAirFocus(array $sitrep, array $directive, string $side, array $decisionOverrides = []): array
    {
        $priority = $directive['air_priority'] ?? '';
        $maritime = $side === 'axis' ? 'malta' : 'interdiction';
        return $this->choose('air_focus', $sitrep, $directive, $side, 'air', [
            ['id' => 'air_superiority', 'label' => 'Air superiority', 'cues' => '50% combat air patrol plus fighter sweeps.', 'score' => 3],
            ['id' => 'close_air_support', 'label' => 'Close air support', 'cues' => 'Heavy bombing and strafing with escorts at the front and ports.',
                'score' => ($priority === 'tactical' ? 5 : 0) + (!empty($sitrep['spotted_enemies']) && ($directive['posture'] ?? '') === 'offensive' ? 4 : 0)],
            ['id' => 'malta_or_interdiction', 'label' => 'Maritime operations',
                'cues' => $side === 'axis' ? 'Malta Raid Level 2.' : 'Interdict sea-lane convoys.',
                'score' => $priority === $maritime ? 6 : 0],
        ], $decisionOverrides);
    }

    public function decideLogisticsFocus(array $sitrep, array $directive, string $side, array $decisionOverrides = []): array
    {
        $friendly = $sitrep['friendly'] ?? [];
        $priority = $directive['supply_priority'] ?? '';
        $thirst = ($friendly['dehydrated_units'] ?? 0) > 0 || ($side === 'axis' && ($friendly['pasta_short_units'] ?? 0) > 0);
        return $this->choose('logistics_focus', $sitrep, $directive, $side, 'logistics', [
            ['id' => 'emergency_water_pasta', 'label' => 'Emergency water', 'cues' => 'Supply dehydrated units and Italian pasta rations (§52.6).',
                'score' => $thirst ? 10 : ($priority === 'water' ? 6 : 0)],
            ['id' => 'armored_fuel_push', 'label' => 'Armored fuel push', 'cues' => 'Send fuel convoys to forward dumps for mobile spearheads.',
                'score' => $priority === 'fuel' || ($friendly['low_fuel_units'] ?? 0) > 0 ? 5 : 0],
            ['id' => 'balanced_sustainment', 'label' => 'Balanced sustainment', 'cues' => 'Balance fuel, water, stores and ammunition lift.', 'score' => 3],
        ], $decisionOverrides);
    }

    private static function stage(array $sitrep, string $side, string $role): array
    {
        return [
            'side' => $side, 'role' => $role, 'turn' => (int) ($sitrep['turn'] ?? 1),
            'opstage' => (int) ($sitrep['opstage'] ?? 1), 'phase' => (string) ($sitrep['phase'] ?? ''),
        ];
    }

    // Export only own-force totals and visible contact counts. Never serialize the full sitrep or directive.
    private function choose(string $key, array $sitrep, array $directive, string $side, string $role, array $options, array $overrides): array
    {
        $stage = self::stage($sitrep, $side, $role);
        $friendly = $sitrep['friendly'] ?? [];
        $aggression = $directive['commander_aggression'] ?? 50;
        $caution = $directive['commander_logistics_caution'] ?? 50;
        $doctrine = $directive['air_doctrine'] ?? 'balanced';
        $tempo = ($aggression - $caution) / 35;
        $summary = $stage + ($sitrep['axis_metrics'] ?? []) + [
            'commander_aggression' => $aggression, 'commander_logistics_caution' => $caution,
            'air_doctrine' => $doctrine, 'ration_policy' => $directive['ration_policy'] ?? 'balanced_stockpile',
            'posture' => (string) ($directive['posture'] ?? 'consolidate'),
            'air_priority' => (string) ($directive['air_priority'] ?? ''),
            'supply_priority' => (string) ($directive['supply_priority'] ?? ''),
            'ready_sp_ratio' => (float) ($friendly['ready_sp_ratio'] ?? 0.5),
            'dehydrated_units' => (int) ($friendly['dehydrated_units'] ?? 0),
            'pasta_short_units' => (int) ($friendly['pasta_short_units'] ?? 0),
            'low_fuel_units' => (int) ($friendly['low_fuel_units'] ?? 0),
            'ready_aircraft' => (int) ($friendly['air']['ready_aircraft'] ?? 0),
            'vp_margin' => (float) ($sitrep['victory']['vp_margin'] ?? 0),
            'spotted_enemies' => count($sitrep['spotted_enemies'] ?? []),
        ];
        $ration = $directive['ration_policy'] ?? '';
        $lift = (($directive['logistics_caution'] ?? 50) - 50) / 25;
        foreach ($options as &$option) {
            $option['score'] += match ($option['id']) {
                'move_first' => $tempo,
                'move_second' => -$tempo,
                'air_superiority' => ($doctrine === 'cap_supremacy' ? 9 : 0) - $tempo,
                'close_air_support' => ($doctrine === 'close_support' ? 8 : 0) + $tempo,
                'malta_or_interdiction' => $doctrine === 'interdiction' ? 8 : 0,
                'emergency_water_pasta' => ($ration === 'water_and_pasta_first' ? 7 : 0) + $lift - $tempo,
                'armored_fuel_push' => ($ration === 'fuel_to_armour' ? 5 : 0) + $tempo - $lift,
                'balanced_sustainment' => $ration === 'balanced_stockpile' ? 3 : 0,
                default => 0,
            };
        }
        unset($option);
        $scores = array_column($options, 'score');
        $baseline = $options[array_search(max($scores), $scores, true)]['id'];
        $result = $this->client->decide($key, json_encode($summary, JSON_INVALID_UTF8_SUBSTITUTE),
            "Choose the best $key for this stage consistent with the commander's priorities.", $baseline, $options, $overrides);
        foreach ($options as $i => $option) {
            unset($options[$i]['score']);
        }
        return $result + $stage + ['candidates' => $options];
    }
}
