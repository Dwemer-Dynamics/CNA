<?php
declare(strict_types=1);

namespace CNA\AI;

use Random\Engine\Mt19937;
use Random\Randomizer;

final class CommanderProfiles
{
    public const AIR = ['balanced', 'cap_supremacy', 'close_support', 'interdiction'];
    public const ARCHETYPES = [
        'desert_fox' => [
            'id' => 'desert_fox', 'label' => 'Desert Fox (Bold Flanker)',
            'aggression' => 88, 'logistics_caution' => 30, 'air_doctrine' => 'close_support', 'friction' => 75,
            'blurb' => 'Bypass strongpoints and cut the coastal road.',
        ],
        'set_piece' => [
            'id' => 'set_piece', 'label' => 'Set-Piece Grinder (Monty)',
            'aggression' => 58, 'logistics_caution' => 82, 'air_doctrine' => 'cap_supremacy', 'friction' => 45,
            'blurb' => 'Build reserves and soften the line before attacking.',
        ],
        'quartermaster' => [
            'id' => 'quartermaster', 'label' => 'Strict Quartermaster',
            'aggression' => 25, 'logistics_caution' => 94, 'air_doctrine' => 'balanced', 'friction' => 82,
            'blurb' => 'Demand proof of lift and water before advancing.',
        ],
        'gambler' => [
            'id' => 'gambler', 'label' => 'Reckless Gambler',
            'aggression' => 95, 'logistics_caution' => 18, 'air_doctrine' => 'close_support', 'friction' => 88,
            'blurb' => 'Exploit fleeting gaps even at the limit of supply.',
        ],
        'air_supremacist' => [
            'id' => 'air_supremacist', 'label' => 'Air Supremacist (Tedder)',
            'aggression' => 65, 'logistics_caution' => 55, 'air_doctrine' => 'cap_supremacy', 'friction' => 70,
            'blurb' => 'Secure the skies before committing ground forces.',
        ],
        'fortress_fanatic' => [
            'id' => 'fortress_fanatic', 'label' => 'Fortress Fanatic',
            'aggression' => 35, 'logistics_caution' => 72, 'air_doctrine' => 'balanced', 'friction' => 65,
            'blurb' => 'Anchor the defence on fortified ports.',
        ],
        'attrition_grinder' => [
            'id' => 'attrition_grinder', 'label' => 'Attrition Grinder',
            'aggression' => 72, 'logistics_caution' => 60, 'air_doctrine' => 'interdiction', 'friction' => 55,
            'blurb' => 'Wear down enemy replacements and supply routes.',
        ],
        'by_the_book' => [
            'id' => 'by_the_book', 'label' => 'By-the-Book Staff Officer',
            'aggression' => 50, 'logistics_caution' => 65, 'air_doctrine' => 'balanced', 'friction' => 30,
            'blurb' => 'Coordinate arms and keep a measured reserve.',
        ],
    ];

    public static function archetypes(): array
    {
        return array_values(self::ARCHETYPES);
    }

    private static function preset(string $id): array
    {
        return ['archetype' => $id, 'standing_orders' => '']
            + array_diff_key(self::ARCHETYPES[$id], array_flip(['id', 'label', 'blurb']));
    }

    public static function historicalDefaults(): array
    {
        $roles = ['cinc', 'logistics', 'frontline', 'air', 'rear'];
        $out = [];
        foreach ([
            'axis' => ['desert_fox', 'quartermaster', 'gambler', 'attrition_grinder', 'fortress_fanatic'],
            'cw' => ['set_piece', 'quartermaster', 'desert_fox', 'air_supremacist', 'by_the_book'],
        ] as $side => $ids) {
            $out[$side] = array_combine($roles, array_map(self::preset(...), $ids));
        }
        return $out;
    }

    public static function sanitizeProfile(array $raw, array $fallback): array
    {
        $id = $raw['archetype'] ?? null;
        if (!is_string($id) || ($id !== 'custom' && !isset(self::ARCHETYPES[$id]))) {
            $id = $fallback['archetype'] ?? 'custom';
        }
        $base = $id !== 'custom' && $id !== ($fallback['archetype'] ?? null)
            ? self::preset($id) : $fallback + self::preset('by_the_book');
        $out = ['archetype' => $id];
        foreach (['aggression', 'logistics_caution', 'friction'] as $field) {
            $out[$field] = is_numeric($raw[$field] ?? null)
                ? (int) max(0, min(100, (float) $raw[$field])) : $base[$field];
        }
        $out['air_doctrine'] = in_array($raw['air_doctrine'] ?? null, self::AIR, true)
            ? $raw['air_doctrine'] : $base['air_doctrine'];
        $orders = is_string($raw['standing_orders'] ?? null) ? $raw['standing_orders'] : ($fallback['standing_orders'] ?? '');
        $out['standing_orders'] = mb_substr(trim(preg_replace('/\p{Cc}+/u', ' ', $orders) ?? ''), 0, 300);
        return $out;
    }

    public static function randomizeAll(?int $seed = null): array
    {
        $rng = new Randomizer($seed === null ? null : new Mt19937($seed));
        $out = [];
        foreach (['axis', 'cw'] as $side) {
            foreach ([
                'cinc' => array_keys(self::ARCHETYPES),
                'logistics' => ['quartermaster', 'quartermaster', 'set_piece', 'by_the_book'],
                'frontline' => ['gambler', 'desert_fox', 'desert_fox', 'attrition_grinder'],
                'air' => ['air_supremacist', 'desert_fox', 'attrition_grinder', 'by_the_book'],
                'rear' => ['fortress_fanatic', 'by_the_book', 'quartermaster'],
            ] as $role => $pool) {
                $out[$side][$role] = self::preset($pool[$rng->getInt(0, count($pool) - 1)]);
            }
        }
        return $out;
    }

    public static function profileFor(array $config, string $side, string $role): array
    {
        $raw = ($config['llm'] ?? $config)['commanders'][$side][$role] ?? [];
        return self::sanitizeProfile(is_array($raw) ? $raw : [], self::historicalDefaults()[$side][$role]);
    }

    // Shared defaults for mock orders, incomplete reports and stages without a council.
    public static function planningDefaults(array $profiles): array
    {
        $chief = $profiles['cinc'];
        $bold = $chief['aggression'] >= 65;
        $caution = $profiles['logistics']['logistics_caution'];
        return [
            'commander_aggression' => $chief['aggression'],
            'commander_logistics_caution' => $chief['logistics_caution'],
            'frontline_aggression' => $profiles['frontline']['aggression'],
            'logistics_caution' => $caution,
            'air_doctrine' => $profiles['air']['air_doctrine'],
            'assault_doctrine' => $bold ? 'armored_flank' : 'attrition_barrage',
            'min_attack_odds' => round(max(1.5, min(3.0, 2.25 + ($chief['logistics_caution'] - $chief['aggression']) / 75)), 2),
            'ration_policy' => $bold && $chief['logistics_caution'] < 45 ? 'fuel_to_armour'
                : ($caution >= 75 ? 'water_and_pasta_first' : 'balanced_stockpile'),
            'production_focus' => $profiles['rear']['logistics_caution'] >= 80 ? 'trucks'
                : ($bold ? 'heavy_armour' : 'anti_tank_artillery'),
        ];
    }

    public static function promptPersonaBlock(string $side, string $role, array $profile, int $turn): string
    {
        $chief = $side === 'axis' ? ($turn < 20 ? 'Graziani' : 'Rommel')
            : ($turn < 29 ? 'Wavell' : ($turn < 77 ? 'Auchinleck' : 'Montgomery'));
        $preset = self::ARCHETYPES[$profile['archetype']] ?? ['label' => 'Custom', 'blurb' => ''];
        return "GT $turn under $chief. $role archetype {$preset['label']}. {$preset['blurb']} "
            . "Aggression {$profile['aggression']}/100, logistics caution {$profile['logistics_caution']}/100, "
            . "air doctrine {$profile['air_doctrine']}, friction {$profile['friction']}/100 (higher means challenge colleagues). "
            . 'Standing orders within your mandate and visible intelligence only: ' . json_encode($profile['standing_orders']);
    }
}
