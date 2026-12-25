# CNA DwemerDistro Custom Mod — Shared Architecture & Contracts

This document is the authoritative contract shared across all backend, engine, AI, and UI modules for the 1:1 *Campaign for North Africa (1940–1943)* DwemerDistro custom mod.

## 1. Stack & Runtime Constraints

- **Backend:** Pure PHP 8.4 (no Composer, no frameworks; PSR-4-style `lib/autoload.php` mapping `CNA\` → `lib/`).
- **Database:** PostgreSQL 17 (`pgsql` extension; parameterized `pg_query_params` only).
- **Frontend:** TypeScript + Vite + HTML5 Canvas 2D (`ui-src/` → built static assets in `ui/dist/`, served by `ui/index.php`). No Node runtime required in WSL.
- **DwemerDistro Custom Mod Contract:**
  - `dwemer-mod.json` (`schema_version: 1`, `id: "cna"`, `dashboard_path: "ui/"`, `health_path: "health.php"`, `setup.migrate_script: "scripts/migrate.php"`, `setup.service_script: "scripts/service.sh"`).
  - `config/config.example.php` (copied to untracked `config/config.php` by `ddistro_custom_mod`; contains `'CHANGE_ME_TOKEN'` and `'cna_ai_mod'` each exactly once).
  - Never track `config/config.php`, never add symlinks or submodules.
- **Canonical Static Data:**
  - `data/` (CC0-1.0): 78 JSON tables (`data/tables/`), 7 RFC-6902 errata overlays (`data/errata/E-*.json`), 5+1 map sheets (`data/map/`), 3 nation OA files (`data/oa/{cw,de,it}.json`), 9 scenarios (`data/scenarios/`).
  - `rules/` & `rulings/` (CC-BY-SA-4.0): §§1–65 restated rules and 175 rulings.

---

## 2. Directory Ownership

```text
dwemer-mod.json
health.php
index.php
api.php
config/config.example.php
sql/001_initial_schema.sql
scripts/
  migrate.php
  worker.php
  service.sh
lib/
  autoload.php              # Maps CNA\* -> lib/*
  App/                      # Config, Database, Migrations, Http, CampaignStore
  Data/                     # DataLoader, ErrataPatcher, MapGraph, OARegistry, ScenarioLoader
  Engine/                   # Rng, GameState, SequenceOfPlay, FogOfWar, MovementEngine,
                            # CombatEngine, OrganizationEngine, EngineeringEngine,
                            # LogisticsEngine, AirEngine, TurnDriver, CommandDispatcher
  AI/                       # LlmClient, CommandStaff, OperationalPlanner, SimulationRunner
  Api/                      # CampaignApi, MapApi, CommandApi, AiApi, ReplayApi, SettingsApi
ui/
  index.php                 # Loads built ui/dist/ assets + injects base path & CSRF token
  dist/                     # Built Vite output (JS/CSS)
ui-src/                     # TypeScript + Vite + Canvas Operations Room UI source
tests/
  run.php                   # Test runner
  DataLayerTest.php
  LandEngineTest.php
  LogisticsAirTest.php
  AiCampaignTest.php
```

---

## 3. Canonical PHP Namespace & Core Interfaces

All PHP classes live under `namespace CNA\...` with `declare(strict_types=1);`.

### 3.1 `CNA\Data\DataLoader`
- `public function __construct(string $dataDir)`
- `public function table(string $name, bool $applyErrata = true): array` — loads `data/tables/{$name}.json` and applies any matching RFC-6902 overlay from `data/errata/E-*.json`.
- `public function errataIndex(): array` — list of loaded errata overlays.
- `public function mapGraph(): MapGraph`
- `public function oa(): OARegistry`
- `public function scenario(string $idOrSlug): array` — loads `data/scenarios/{slug}.json`, resolving `"extends"` recursively (e.g., `campaign-game` extends `grazianis-offensive`).
- `public function listScenarios(): array` — metadata summary of all 9 scenarios.

### 3.2 `CNA\Data\MapGraph`
- Loads `sheets.json`, `hexes.json` (7,073 hexes), `hexsides.json` (4,365 hexsides), `seams.json` (A–E cross-sheet links), `places.json` (51 places), `regions.json`.
- `public function hex(string $hexId): ?array` — `{id, sheet, row, col, global_col, terrain, settlement, coastal, country, place_ids}`
- `public function hasHex(string $hexId): bool`
- `public function neighbors(string $hexId): array` — returns map `['E'|'SE'|'SW'|'W'|'NW'|'NE' => ['hex' => string, 'features' => string[], 'up' => ?string]]`, seamlessly crossing A–E seams!
- `public function hexsideFeatures(string $fromHex, string $toHex): array` — `['features' => string[], 'up' => ?string]`
- `public function distance(string $a, string $b): int` — unified cube-coordinate hex distance across sheets A–E (returns `9999` if comparing Malta `M` with A–E).
- `public function place(string $placeId): ?array` — `{id, name, kind, port, hex, hexes}`
- `public function places(): array`
- `public function shortestPath(string $from, string $to, callable $stepCostFn, int $maxCost = 999): ?array` — returns `['path' => string[], 'cost' => float]` or `null`.
- `public function allHexes(): array`
- `public function sheets(): array`

### 3.3 `CNA\Data\OARegistry`
- Loads `data/oa/{cw,de,it}.json`, plus merges weapon stats from `weapon-systems.json`, unit stats from `unit-characteristics.json`, truck stats from `truck-characteristics.json`, and aircraft stats from `aircraft-characteristics.json`.
- `public function formation(string $nation, string $formationId): ?array`
- `public function formations(?string $nation = null): array`
- `public function unit(string $unitId): ?array`
- `public function unitsByNation(string $nation): array`
- `public function weapon(string $name): ?array`
- `public function aircraft(string $idOrName): ?array`

---

## 4. Authoritative `CNA\Engine\GameState` Schema

`GameState` is a pure, JSON-serializable value object holding the complete campaign state. Every mutation occurs inside the Engine and returns an immutable list of structured `Event` records (with `prev`, `next`, `actor`, `cause`, `rule_ref`, `turn`, `opstage`, `phase`).

```php
// Core top-level structure of GameState::toArray() / GameState::fromArray(array $data):
[
  'schema_version' => 1,
  'campaign_id'    => string,
  'scenario_id'    => string,        // e.g. 'scenario:grazianis-offensive'
  'mode'           => 'spectator'|'takeover'|'player',
  'human_side'     => null|'axis'|'cw',
  'human_roles'    => string[],      // e.g. ['cinc','logistics','air','frontline','rear']
  'fow_tainted'    => bool,          // true if human took over after omniscient spectating
  'turn'           => int,           // Game-Turn 1..111
  'opstage'        => int,           // Operations Stage 1..3
  'phase'          => string,        // SequenceOfPlay phase key
  'active_side'    => 'axis'|'cw'|null,
  'initiative'     => [
    'axis_rating' => int,
    'cw_rating'   => int,
    'winner'      => 'axis'|'cw'|null,
    'first_side'  => 'axis'|'cw'|null,
    'second_side' => 'axis'|'cw'|null,
    'declared'    => ['axis' => ?int, 'cw' => ?int],
  ],
  'weather'        => [
    'season'       => 'spring'|'summer'|'autumn'|'winter',
    'condition'    => 'normal'|'hot'|'sandstorm'|'rainstorm',
    'affected_sheets' => string[],   // e.g. ['A','B','C','D','E']
    'water_mult'   => int,           // 1 normal, 2 hot, etc.
  ],
  'rng'            => ['s0' => string, 's1' => string, 'calls' => int], // deterministic 64-bit hex state
  'rules_options'  => [
    'full_logistics' => bool,        // default true (§§48–58)
    'full_air'       => bool,        // default true (§§33–47)
    'pasta_rule'     => bool,        // default true (§52.6 Italian extra water for pasta)
  ],
  // Active on-map and off-map units keyed by instance_id (defaults to OA unit id)
  'units'          => [
    '<unit_id>' => [
      'id'              => string,
      'name'            => string,
      'abbreviation'    => string,
      'side'            => 'axis'|'cw',
      'nation'          => 'cw'|'de'|'it',
      'formation_id'    => ?string,
      'parent_id'       => ?string,
      'echelon'         => string,   // division|brigade|regiment|battalion|company|...
      'unit_type'       => string,   // infantry|tank|recce|anti-tank|anti-aircraft|artillery|engineer|truck|hq|...
      'unit_class'      => string,   // infantry|armor|gun|truck
      'motorized'       => bool,
      'hex'             => ?string,  // null if off-map / pool / eliminated
      'off_map_box'     => ?string,  // e.g. 'alexandria','cairo','tripoli','tunis','italy'
      'status'          => 'active'|'reserve'|'pinned'|'broken_down'|'surrendered'|'eliminated'|'withdrawn'|'reinforcement',
      'arrives'         => ?array,   // ['opstage' => int, 'turn' => int]
      'toe'             => [ ['weapon' => string, 'max' => int, 'current' => int] ],
      'strength_points' => int,      // sum of current TOE points
      'cpa_base'        => int,
      'cpa_used'        => float,
      'cpa_excess'      => int,      // excess CP used -> cohesion/breakdown checks (§6.2)
      'cohesion'        => int,      // 0 normal, negative = disorganization (-17/-26 surrender thresholds)
      'basic_morale'    => int,
      'bar'             => string,   // Breakdown Adjustment Rating (e.g. '1R','2','0')
      'supplies'        => [         // organic unit stores (§§49–52)
        'fuel'   => float,
        'water'  => float,
        'ammo'   => float,
        'stores' => float,
      ],
      'supply_caps'     => ['fuel' => float, 'water' => float, 'ammo' => float, 'stores' => float],
      'trucks_assigned' => ['light' => int, 'medium' => int, 'heavy' => int],
      'water_shortage_stages' => int, // consecutive OpStages short of water/pasta
      'pasta_fed'       => bool,     // Italian pasta water tracking (§52.6)
      'entrenchment'    => int,      // fortification level 0..3
      'moved_this_stage' => bool,
      'fought_this_stage' => bool,
      'spotted_by'      => ['axis' => bool, 'cw' => bool],
    ],
  ],
  // Logistics state (§§48–58)
  'logistics'      => [
    'dumps' => [
      '<dump_id>' => [
        'id' => string, 'side' => 'axis'|'cw', 'hex' => string,
        'type' => 'real'|'dummy'|'loose', 'constructed' => bool,
        'fuel' => float, 'water' => float, 'ammo' => float, 'stores' => float,
        'max_capacity' => float, 'created_turn' => int,
      ],
    ],
    'convoys' => [
      '<convoy_id>' => [
        'id' => string, 'side' => 'axis'|'cw', 'nation' => 'cw'|'de'|'it',
        'hex' => string, 'trucks' => ['light' => int, 'medium' => int, 'heavy' => int],
        'cpa_base' => int, 'cpa_used' => float,
        'cargo' => ['fuel' => float, 'water' => float, 'ammo' => float, 'stores' => float],
        'leapfrog_locked' => bool, // §53.25
        'route' => string[],
      ],
    ],
    'ports' => [
      '<place_id>' => [
        'place_id' => string, 'hex' => string, 'side' => 'axis'|'cw',
        'max_level' => int, 'efficiency' => int, 'damage' => int,
        'mined' => bool, 'tonnage_used_this_turn' => float,
        'blockship_penalty' => int,
      ],
    ],
    'railroad' => [
      'cw_railhead'   => string, // starts D3714
      'axis_railhead' => ?string,
      'damaged_hexes' => string[],
      'trains_used'   => int,
    ],
    'pipeline' => [
      'end_hex'       => ?string,
      'damaged_hexes' => string[],
    ],
    'wells' => [
      '<hex_id>' => ['status' => 'working'|'poisoned'|'dry', 'capacity' => float],
    ],
    'shipping' => [
      'axis_convoy_level'   => int,
      'axis_planned_tons'   => float,
      'axis_arrived_tons'   => float,
      'axis_sunk_tons'      => float,
      'coastal_ships'       => array, // Axis coastal shipping counters
      'cw_fleet_status'     => array, // CW naval units & bombardment/transport availability
    ],
    'production' => [
      'axis' => ['pools' => array, 'in_transit' => array, 'lifetime_used' => array],
      'cw'   => ['pools' => array, 'in_transit' => array, 'lifetime_used' => array],
    ],
    'evaporation_log' => array,
  ],
  // Air & Malta state (§§33–47)
  'air' => [
    'facilities' => [
      '<fac_id>' => [
        'id' => string, 'name' => string, 'side' => 'axis'|'cw',
        'hex' => ?string, 'area' => 'on_map'|'malta'|'off_map',
        'kind' => 'airfield'|'landing_strip'|'flying_boat_basin'|'alighting_area',
        'max_capacity' => ?int, 'damage' => int, 'sgsus' => int,
      ],
    ],
    'squadrons' => [
      '<sq_id>' => [
        'id' => string, 'name' => string, 'side' => 'axis'|'cw', 'nation' => 'cw'|'de'|'it',
        'facility_id' => string, 'aircraft_type' => string,
        'ready' => int, 'damaged' => int, 'refitting' => int, 'not_ready' => int,
        'pilots' => int, 'mission' => ?string, 'target_hex' => ?string,
        'fuel_needed' => float, 'ammo_needed' => float,
      ],
    ],
    'malta' => [
      'status' => 'active'|'suppressed'|'neutralized',
      'axis_commitment_level' => int,
      'cw_availability' => int,
      'airfield_damage' => int,
      'raids_this_turn' => int,
    ],
    'active_missions' => array,
  ],
  // Engineering & special map markers (§§22–26, 28)
  'markers' => [
    'minefields'      => [ '<hex_id>' => ['side' => 'axis'|'cw', 'points' => int, 'dummy' => bool] ],
    'fortifications'  => [ '<hex_id>' => ['side' => 'axis'|'cw', 'level' => int] ],
    'broken_vehicles' => [ '<marker_id>' => ['hex' => string, 'nation' => string, 'weapon' => string, 'points' => int] ],
    'prisoners'       => [ 'axis_held' => array, 'cw_held' => array ],
    'raiders'         => array,
  ],
  // Pending interactive combat/decision queue
  'pending_combats' => array,
  'victory' => [
    'status' => 'ongoing'|'axis_victory'|'cw_victory'|'draw',
    'level'  => ?string,
    'axis_vp' => float,
    'cw_vp'   => float,
    'details' => array,
  ],
  'stats' => [
    'events_total' => int,
    'combats_total' => int,
    'dice_rolled' => int,
    'llm_calls' => int,
  ],
]
```

---

## 5. Sequence of Play Phases (`CNA\Engine\SequenceOfPlay`)

Exact ordered phases matching `rules/20-sequence-of-play.md`, `rules/air/00-overview-and-sequence.md`, and `rules/logistics/00-overview-and-sequence.md`:

**Game-Turn Start (once per Game-Turn, before OpStage 1):**
1. `gt_stores_and_production` — Strategic production planning & replacement pool arrivals (§20)
2. `gt_naval_convoy_planning` — Axis shipping lanes, Malta interdiction, convoy losses & port unloading (§§55–56, 44)
3. `gt_reinforcements` — Scheduled ground & air reinforcements and CW withdrawals (§4.43, §20)
4. `gt_weather` — Seasonal weather roll & affected map sheets (§29)
5. `gt_fuel_evaporation` — Fuel evaporation across dumps & units (§49.4)

**Operations Stage Loop (OpStage 1, 2, 3 per Game-Turn):**
6. `op_initiative` — Initiative determination & first/second mover choice (§7)
7. `op_air_allocation` — Squadron maintenance, refit, mission assignment & Malta raids (§§37–44)
8. `op_organisation` — Formation attachment/assignment, reorg, replacement absorption (§§19–20)
9. `op_cw_fleet` — Commonwealth naval movement, transport & coastal bombardment (§30)
10. `op_reserve_designation` — Designate Reserve units (§18)
11. `op_movement_combat_first` — First-mover movement, ZOC reactions, breakdown, engineering, barrage, anti-armor, close assault, air strikes, overrun (§§8–16, 21–26, 40–46)
12. `op_movement_combat_second` — Second-mover movement & combat
13. `op_truck_convoy` — Truck convoy loading/movement/unloading, dump creation, leapfrog enforcement (§§53–54)
14. `op_rail_and_pipeline` — Commonwealth & Axis rail transport, pipeline flow (§8.7, §54.4)
15. `op_water_and_stores` — Water consumption (incl. Italian pasta water §52.6), dehydration/cohesion penalties, stores check (§§51–52)
16. `op_repair_and_recovery` — Vehicle breakdown repair, destroyed tank recovery, airfield/port repair (§22)
17. `op_patrol` — Patrols, spotting, desert raider actions (§16, §27)
18. `op_victory_check` — Automatic & end-of-scenario victory evaluation (§§60–64)

---

## 6. REST JSON API Contract (`api.php`)

All endpoints return JSON `{ "ok": true, "data": ... }` or `{ "ok": false, "error": { "code": string, "message": string } }`.
State-changing `POST` requests include `X-CSRF-Token` (validated in PHP session for browser UI) or `Authorization: Bearer <token>` (for external/CLI clients).

| Method & Route | Purpose |
|---|---|
| `GET /api.php?action=health` (and `/health.php`) | Server, PostgreSQL, schema, and worker status |
| `GET /api.php?action=scenarios` | List all 9 scenarios with metadata, turn range, and descriptions |
| `GET /api.php?action=map_static` | Static map geometry (`sheets`, `hexes`, `hexsides`, `seams`, `places`, `regions`) — ETag/gzip cacheable |
| `GET /api.php?action=campaigns` | List saved campaigns (id, name, scenario, turn/opstage/phase, mode, worker status, updated_at) |
| `POST /api.php?action=campaign_create` | `{ name, scenario_id, mode, human_side, human_roles, seed, rules_options, ai_config }` → creates campaign & initial snapshot |
| `GET /api.php?action=campaign_state&id=<cid>&perspective=<auto|spectator|axis|cw>` | Full (or FoW-filtered) `GameState` + legal commands for active phase + recent events + active directives |
| `POST /api.php?action=campaign_step` | `{ campaign_id, count?: 1 }` — advances 1 phase (or N phases) via AI/engine synchronously and returns new state + emitted events |
| `POST /api.php?action=campaign_control` | `{ campaign_id, running: bool, speed_ms: int, pause_on_combat?: bool, pause_on_turn?: bool }` — toggles autonomous background worker execution |
| `POST /api.php?action=campaign_takeover` | `{ campaign_id, mode: 'spectator'|'takeover'|'player', human_side?: 'axis'|'cw', human_roles?: string[], create_branch?: bool }` — switches control safely (auto-branches if FoW tainted) |
| `POST /api.php?action=command_submit` | `{ campaign_id, command: { type, ...params } }` — validates & applies a human player command (`move_unit`, `attack_barrage`, `attack_anti_armor`, `attack_close_assault`, `create_dump`, `convoy_transfer`, `assign_air_mission`, `set_directive`, `end_phase`, etc.) |
| `GET /api.php?action=legal_actions&id=<cid>&unit_id=<uid>` | Computes legal destinations (with CP costs), legal targets, and legal logistics/air actions for a selected unit |
| `GET /api.php?action=events&id=<cid>&after_seq=<n>&limit=<100>&category=<all|combat|movement|logistics|air|ai|system>` | Paginated causal audit log (`prev`, `next`, `actor`, `cause`, `rule_ref`, `turn`, `opstage`, `phase`) |
| `GET /api.php?action=staff_messages&id=<cid>&side=<all|axis|cw>&limit=<60>` | In-character LLM staff dispatches, sitreps, disagreements, and approved directives |
| `POST /api.php?action=staff_directive` | `{ campaign_id, side, role, message }` — human commander issues directive/question to AI staff and gets structured response |
| `GET /api.php?action=replay_timeline&id=<cid>` | List of checkpoints/turn snapshots for timeline scrubbing |
| `GET /api.php?action=replay_snapshot&id=<cid>&seq=<n>` | Historical `GameState` at checkpoint `seq` for replay playback |
| `POST /api.php?action=checkpoint_create` | `{ campaign_id, label }` — manual named save/checkpoint |
| `POST /api.php?action=checkpoint_branch` | `{ campaign_id, checkpoint_id, name }` — forks a new campaign branch from a checkpoint |
| `GET /api.php?action=rules_lookup&ref=<case_or_topic>` | Returns restated rule section / ruling from `rules/` and `rulings/` for in-UI tooltips and rule citations |
| `GET /api.php?action=settings_get` | Current LLM provider/model per staff role, worker defaults (secrets masked as `saved: bool`) |
| `POST /api.php?action=settings_save` | Updates editable LLM/worker settings safely via `config_writer.php` |
| `POST /api.php?action=llm_test` | Tests active LLM connector with a tiny prompt |

---

## 7. PostgreSQL Schema (`sql/001_initial_schema.sql`)

Tables (all idempotent `CREATE TABLE IF NOT EXISTS`):
- `cna_schema_migrations (version TEXT PRIMARY KEY, applied_at TIMESTAMPTZ NOT NULL DEFAULT now())`
- `cna_campaigns (id TEXT PRIMARY KEY, name TEXT NOT NULL, scenario_id TEXT NOT NULL, mode TEXT NOT NULL, human_side TEXT, human_roles JSONB NOT NULL DEFAULT '[]', fow_tainted BOOLEAN NOT NULL DEFAULT FALSE, parent_campaign_id TEXT, branch_seq BIGINT, turn INT NOT NULL, opstage INT NOT NULL, phase TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'paused', auto_run BOOLEAN NOT NULL DEFAULT FALSE, speed_ms INT NOT NULL DEFAULT 1500, seed BIGINT NOT NULL, state_json JSONB NOT NULL, ai_config JSONB NOT NULL DEFAULT '{}', seq BIGINT NOT NULL DEFAULT 0, created_at TIMESTAMPTZ NOT NULL DEFAULT now(), updated_at TIMESTAMPTZ NOT NULL DEFAULT now())`
- `cna_events (id BIGSERIAL PRIMARY KEY, campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE, seq BIGINT NOT NULL, turn INT NOT NULL, opstage INT NOT NULL, phase TEXT NOT NULL, category TEXT NOT NULL, actor TEXT NOT NULL, rule_ref TEXT, summary TEXT NOT NULL, cause TEXT, prev_value JSONB, next_value JSONB, payload JSONB NOT NULL DEFAULT '{}', created_at TIMESTAMPTZ NOT NULL DEFAULT now())`
- `cna_checkpoints (id BIGSERIAL PRIMARY KEY, campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE, seq BIGINT NOT NULL, turn INT NOT NULL, opstage INT NOT NULL, phase TEXT NOT NULL, kind TEXT NOT NULL, label TEXT, state_json JSONB NOT NULL, created_at TIMESTAMPTZ NOT NULL DEFAULT now())`
- `cna_ai_messages (id BIGSERIAL PRIMARY KEY, campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE, seq BIGINT NOT NULL, turn INT NOT NULL, opstage INT NOT NULL, phase TEXT NOT NULL, side TEXT NOT NULL, role TEXT NOT NULL, recipient TEXT, kind TEXT NOT NULL, content TEXT NOT NULL, structured_json JSONB NOT NULL DEFAULT '{}', provider TEXT, model TEXT, latency_ms INT, created_at TIMESTAMPTZ NOT NULL DEFAULT now())`
- `cna_ai_directives (id BIGSERIAL PRIMARY KEY, campaign_id TEXT NOT NULL REFERENCES cna_campaigns(id) ON DELETE CASCADE, side TEXT NOT NULL, role TEXT NOT NULL, turn INT NOT NULL, opstage INT NOT NULL, priority INT NOT NULL DEFAULT 50, objective TEXT NOT NULL, target_hexes JSONB NOT NULL DEFAULT '[]', directive_json JSONB NOT NULL, active BOOLEAN NOT NULL DEFAULT TRUE, created_at TIMESTAMPTZ NOT NULL DEFAULT now())`

Indexes on `(campaign_id, seq)`, `(campaign_id, category, seq)`, `(campaign_id, side, created_at)`, and `(auto_run, status)`.
