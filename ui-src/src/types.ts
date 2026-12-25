// Client view of the contracts in docs/ARCHITECTURE.md §§3.2, 4, 5 and 6.

export type Side = 'axis' | 'cw';
export type Nation = 'cw' | 'de' | 'it';
export type Mode = 'spectator' | 'takeover' | 'player';
export type Perspective = 'auto' | 'spectator' | Side;
export type RoleId = 'cinc' | 'logistics' | 'frontline' | 'air' | 'rear';

export type Terrain =
  | 'clear' | 'gravel' | 'salt-marsh' | 'heavy-vegetation' | 'rough' | 'mountain'
  | 'delta' | 'desert' | 'major-city' | 'swamp' | 'sea';

export type HexsideFeature =
  | 'road' | 'unfinished-road' | 'railroad' | 'unfinished-railroad' | 'track'
  | 'escarpment' | 'ridge' | 'slope' | 'wadi' | 'major-river' | 'minor-river' | 'coast' | 'lake';

export type SideName = 'E' | 'SE' | 'SW' | 'W' | 'NW' | 'NE';

// ── Static map ────────────────────────────────────────────────────────────

export interface SheetDef {
  zone: string;
  odd_rows_shift: 'west' | 'east';
  rows: [number, number];
  cols: [number, number];
}
export interface RawHex {
  id: string;
  sheet: string;
  terrain: Terrain;
  settlement: 'major-city' | 'village' | 'bir' | 'oasis' | null;
  coastal: boolean;
}
export interface RawHexside {
  key: string;
  a: string;
  b: string | null;
  side: SideName | null;
  features: HexsideFeature[];
  up: string | null;
}
export interface Seam {
  west: string;
  east: string;
  pairs: {
    west: string;
    west_side: SideName;
    east: string;
    east_side: SideName;
    features: HexsideFeature[];
    up?: string | null;
  }[];
}
export interface Place {
  id: string;
  hex: string;
  hexes?: string[];
  name: string;
  kind: string;
  port: boolean;
}
export interface Regions {
  whole_sheets: Record<string, string>;
  split_sheet: { sheet: string; west: string; east: string; first_east_col: Record<string, number> };
}
export interface MapStatic {
  sheets: Record<string, SheetDef>;
  hexes: RawHex[];
  hexsides: RawHexside[];
  seams: Seam[];
  places: Place[];
  regions: Regions | null;
}

// ── GameState ─────────────────────────────────────────────────────────────

export interface Supplies { fuel: number; water: number; ammo: number; stores: number }
export interface Trucks { light: number; medium: number; heavy: number }
export interface ToeLine { weapon: string; max: number; current: number }

// Fields are null where fog of war hides them: null means unknown, never zero.
export interface Unit {
  id: string;
  name: string;
  abbreviation: string;
  side: Side;
  nation: Nation;
  formation_id: string | null;
  parent_id: string | null;
  echelon: string;
  unit_type: string;
  unit_class: string;
  motorized: boolean;
  hex: string | null;
  off_map_box: string | null;
  status: string;
  arrives: { game_turn: number; opstage: number } | null;
  toe: ToeLine[];
  strength_points: number | null;
  cpa_base: number | null;
  cpa_used: number | null;
  cpa_excess: number | null;
  cohesion: number | null;
  basic_morale: number | null;
  bar: string | null;
  supplies: Supplies | null;
  supply_caps: Supplies | null;
  trucks_assigned: Trucks | null;
  water_shortage_stages: number | null;
  pasta_fed: boolean | null;
  entrenchment: number | null;
  moved_this_stage: boolean;
  fought_this_stage: boolean;
  spotted_by: Partial<Record<Side, boolean>>;
  intel_level: string | null;
  ratings: Record<string, Json>;
}

export interface Dump extends Record<keyof Supplies, number | null> {
  id: string; side: Side; hex: string; type: 'real' | 'dummy' | 'loose' | string;
  constructed: boolean; max_capacity: number | null; created_turn: number;
}
export interface Convoy {
  id: string; side: Side; nation: Nation; hex: string; trucks: Trucks | null;
  cpa_base: number | null; cpa_used: number | null; cargo: Supplies | null; leapfrog_locked: boolean; route: string[];
}
export interface Port {
  place_id: string; hex: string; side: Side; max_level: number; efficiency: number; damage: number;
  mined: boolean; tonnage_used_this_turn: number; blockship_penalty: number;
  /** Stacking points one sea move may land here or take away. */
  sp_in?: number; sp_out?: number;
}
export interface Facility {
  id: string; name: string; side: Side; hex: string | null; area: string; kind: string;
  max_capacity: number | null; damage: number; sgsus: number;
  /** The off-map holding box a base stands in. */
  box?: string | null;
}
export interface Squadron {
  id: string; name: string; side: Side; nation: Nation; facility_id: string; aircraft_type: string;
  ready: number; damaged: number; refitting: number; not_ready: number; pilots: number;
  mission: string | null; target_hex: string | null; fuel_needed: number; ammo_needed: number;
}
export type Json = null | boolean | number | string | Json[] | { [k: string]: Json };
export interface ProductionSide { pools: Record<string, Json>; in_transit: Json[]; lifetime_used: Record<string, Json>; redacted: boolean }

export interface GameState {
  schema_version: number;
  campaign_id: string;
  scenario_id: string;
  mode: Mode;
  human_side: Side | null;
  human_roles: RoleId[];
  fow_tainted: boolean;
  turn: number;
  opstage: number;
  phase: string;
  active_side: Side | null;
  initiative: {
    axis_rating: number; cw_rating: number;
    winner: Side | null; first_side: Side | null; second_side: Side | null;
    /** "turn:opstage" of the stage the roll belongs to; an older tag means this stage has not rolled yet. */
    stage_tag?: string;
    /** Die plus rating for each side; null when nothing was rolled. */
    declared?: Record<Side, number | null>;
    choice_made?: boolean;
    /** The scenario gives this side the initiative until the end of `fixed_through`. */
    fixed_side?: Side | null;
    fixed_through?: { game_turn: number; opstage: number } | null;
  };
  weather: { season: string; condition: string; affected_sheets: string[]; water_mult: number; delta_sandstorm_is_normal?: boolean };
  rules_options: Record<string, boolean>;
  units: Record<string, Unit>;
  logistics: {
    dumps: Record<string, Dump>;
    convoys: Record<string, Convoy>;
    ports: Record<string, Port>;
    railroad: {
      cw_railhead: string | null; axis_railhead: string | null; damaged_hexes: string[]; trains_used: number;
      axis_controlled_hexes?: string[]; axis_rolling_stock_lots?: number; cw_water_hauling_stage?: boolean;
    };
    pipeline: { end_hex: string | null; damaged_hexes: string[] };
    wells: Record<string, { status: string; capacity: number }>;
    shipping: Record<string, Json>;
    production: Record<Side, ProductionSide>;
    evaporation_log: Json[];
  };
  air: {
    facilities: Record<string, Facility>;
    squadrons: Record<string, Squadron>;
    malta: { status: string; axis_commitment_level: number; cw_availability: number; airfield_damage: number; raids_this_turn: number };
    active_missions: Record<string, Json>[];
  };
  markers: {
    minefields: Record<string, { side: Side; points: number; dummy: boolean }>;
    fortifications: Record<string, { side: Side; level: number }>;
    broken_vehicles: Record<string, { hex: string; nation: Nation; weapon: string; points: number }>;
    prisoners: Record<string, Json>;
    raiders: Json[];
  };
  pending_combats: Record<string, Json>[];
  victory: { status: string; level: string | null; axis_vp: number; cw_vp: number };
  stats: Record<string, number>;
  /** Hexes the server says this perspective can see; absent when it does not send them. */
  visible_hexes?: string[];
}

// ── API records ───────────────────────────────────────────────────────────

export interface Scenario {
  id: string;
  name: string;
  group: number | null;
  start: { turn: number; opstage: number };
  end: { turn: number; opstage: number };
  description: string;
}
export interface CampaignSummary {
  id: string;
  name: string;
  scenario_id: string;
  turn: number;
  opstage: number;
  phase: string;
  mode: Mode;
  status: string;
  auto_run: boolean;
  speed_ms: number;
  human_side: Side | null;
  parent_campaign_id: string | null;
  updated_at: string;
  seq: number;
  fow_tainted: boolean;
  human_roles: RoleId[];
  /** Conditions that stop a running campaign. */
  pauses: Pauses;
  /** The campaign keeps its own commander personalities instead of the saved settings. */
  has_roster?: boolean;
}
export interface Pauses { pause_on_combat: boolean; pause_on_turn: boolean; pause_on_human_phase: boolean }
export interface GameEvent {
  id: string;
  seq: number;
  turn: number;
  opstage: number;
  phase: string;
  category: string;
  actor: string;
  rule_ref: string | null;
  summary: string;
  cause: string | null;
  prev: Json;
  next: Json;
  payload: Record<string, Json>;
  created_at: string | null;
}
export interface StaffMessage {
  id: string;
  seq: number;
  turn: number;
  opstage: number;
  phase: string;
  side: Side;
  role: string;
  recipient: string | null;
  kind: string;
  content: string;
  structured: Record<string, Json>;
  provider: string | null;
  model: string | null;
  latency_ms: number | null;
  created_at: string | null;
}
/** One choice put to the stage decision model, with every option it was offered. */
export interface AiDecision {
  id: string;
  campaign_id: string;
  seq: number;
  turn: number;
  opstage: number;
  phase: string;
  side: Side;
  role: string;
  decision_key: string;
  baseline_id: string;
  chosen_id: string;
  /** `baseline` means the provider's answer was not used; `reason` says why. */
  source: 'provider' | 'mock' | 'baseline';
  confidence: number | null;
  reason: string | null;
  rationale: string | null;
  candidates: { id: string; label: string; cues: string }[];
  provider: string | null;
  model: string | null;
  latency_ms: number;
  created_at: string | null;
}
/** A lesson one side's staff carries forward from earlier stages. */
export interface AiMemory {
  id: string;
  campaign_id: string;
  seq: number;
  side: Side;
  role: string;
  turn: number;
  opstage: number;
  kind: string;
  sector_hex: string | null;
  importance: number;
  summary: string;
  tags: string[];
  created_at: string | null;
}
export interface AiCouncil {
  id: string;
  campaign_id: string;
  seq: number;
  turn: number;
  opstage: number;
  phase: string;
  side: Side;
  reason: string | null;
  rounds_count: number;
  disputes_count: number;
  consensus_posture: string | null;
  summary: string | null;
  latency_ms: number;
  created_at: string | null;
}
export interface Directive {
  id: string;
  side: Side;
  role: string;
  turn: number;
  opstage: number;
  priority: number;
  objective: string;
  target_hexes: string[];
  active: boolean;
}
export interface Checkpoint {
  id: string;
  seq: number;
  turn: number;
  opstage: number;
  phase: string;
  kind: string;
  label: string | null;
  created_at: string | null;
}
/** The state at a checkpoint, with the record of the Operations Stage that led to it. */
export interface ReplaySnapshot {
  state: GameState;
  /** Null when the server does not send the stage's record. */
  stage_events: GameEvent[] | null;
  stage_messages: StaffMessage[] | null;
  /** The last entry before the stage's record begins. */
  prev_seq: number | null;
  council_progress?: CouncilProgress;
  commander_roster?: Record<Side, SideCommanders>;
  war_room_overlays?: WarRoomOverlays;
}
/** The whole campaign as one JSON archive, saved to a file as the server sends it. */
export interface ReplayExport {
  campaign: CampaignSummary;
  seed: number | string | null;
  perspective: Perspective;
  exported_at: string;
  timeline: Checkpoint[];
  events: GameEvent[];
  staff_messages: StaffMessage[];
  directives: Directive[];
}
export interface LegalDestination { hex: string; cost: number; path: string[] | null; warnings: string[] }
export interface LegalTarget { hex: string; command: string; unit_ids: string[]; label: string | null; odds: string | null }
export interface LegalActions {
  unit_id: string;
  destinations: LegalDestination[];
  targets: LegalTarget[];
  /** Command types the server allows for this unit now; null when it does not list them. */
  commands: string[] | null;
  /** Per-command refusal reasons, when the server gives them. */
  notes: string[];
}
export interface CampaignView {
  campaign: CampaignSummary;
  state: GameState;
  legal_commands: string[];
  events: GameEvent[];
  directives: Directive[];
  perspective: Perspective;
  /** Absent when the server is too old to have these. */
  council_progress?: CouncilProgress;
  commander_roster?: Record<Side, SideCommanders>;
  war_room_overlays?: WarRoomOverlays;
}
export interface RuleEntry { ref: string; title: string; body: string; source: string | null }
export interface TableGroup { id: string; label: string; tables: { id: string; name: string }[] }
export interface TableData { id: string; name: string; errata_applied: boolean; table: Record<string, Json> }

export interface RoleModel { provider: string; model: string; base_url: string; api_key_saved: boolean }
export interface DecisionSettings {
  enabled: boolean;
  provider: 'mock' | 'jev' | 'llm';
  url: string;
  model: string;
  api_key_saved: boolean;
  timeout_ms: number;
  min_confidence: number;
}
export interface CouncilSettings {
  enabled: boolean;
  mode: 'council' | 'single';
  max_rounds: number;
  rebuttal_enabled: boolean;
  memory_limit: number;
  digest_turns: number;
}
export type AirDoctrine = 'balanced' | 'cap_supremacy' | 'close_support' | 'interdiction';
/** A ready-made personality. Its three ratings run from 0 to 100. */
export interface CommanderArchetype {
  id: string;
  label: string;
  aggression: number;
  logistics_caution: number;
  air_doctrine: AirDoctrine;
  friction: number;
  blurb: string;
}
export interface CommanderProfile {
  /** An archetype's id, or `custom`. */
  archetype: string;
  aggression: number;
  logistics_caution: number;
  air_doctrine: AirDoctrine;
  friction: number;
  /** Free text for the officer's prompt, at most 300 characters. */
  standing_orders: string;
}
export type SideCommanders = Record<RoleId, CommanderProfile>;
export interface AiSettings {
  provider: string;
  model: string;
  base_url: string;
  api_key_saved: boolean;
  roles: Record<string, RoleModel>;
  timeout_seconds: number;
  max_tokens: number;
  temperature: number;
  /** Null when the server is too old to have these. */
  decision: DecisionSettings | null;
  council: CouncilSettings | null;
  /** Absent when the server is too old to have these. */
  commander_archetypes?: CommanderArchetype[];
  commanders?: Record<Side, SideCommanders>;
  sides?: Record<Side, Record<string, RoleModel>>;
  /** Whether DwemerDistro has its own OpenRouter key, used when none is saved here. */
  distro_openrouter_key_available?: boolean;
  /** Why the server cannot save settings; empty when it can. */
  write_problems: string[];
}
export interface Health { ok: boolean; entries: { key: string; ok: boolean | null; detail: string }[] }
export interface LlmTest { ok: boolean; message: string; latency_ms: number | null }

export interface CreateCampaign {
  name: string;
  scenario_id: string;
  mode: Mode;
  human_side: Side | null;
  human_roles: RoleId[];
  seed: number | null;
  rules_options: Record<string, boolean>;
  ai_config: Record<string, Json>;
  randomize_commanders?: boolean;
}

/** How far a staff officer's advice has proved right, from 10 to 95. */
export interface StaffCredibility { side: Side; role: RoleId; score: number; hits: number; misses: number; last_reason: string }
export interface SectorThreat {
  side: Side;
  hex: string;
  threat_score: number;
  losses: number;
  enemy_kills: number;
  last_turn: number;
  note: string;
}
/** The staff council in session now. */
export interface CouncilProgress {
  active: boolean;
  side?: Side;
  turn?: number;
  /** 1 to 3. */
  round?: number;
  label?: string;
  started_at?: string;
}
export interface CampaignPhaseState {
  campaign_phase?: 'stockpile' | 'breakthrough' | 'exploit' | 'consolidate_port';
  phase_turns_remaining?: number;
  operation_name?: string;
  schwerpunkt_hex?: string;
}
export interface AiLearning {
  credibility: StaffCredibility[];
  sector_threats: SectorThreat[];
  council_progress?: CouncilProgress;
  commander_roster?: Record<Side, SideCommanders>;
  campaign_phases?: Partial<Record<Side, CampaignPhaseState>>;
}
/** What the server prints over the map: recent fighting, flights, convoys and aims. */
export interface WarRoomOverlays {
  combats: { hex: string; kind: 'barrage' | 'anti_armour' | 'close_assault'; side: Side; turn: number; opstage: number; summary?: string }[];
  air_arcs: { from_hex: string; to_hex: string; side: Side; mission: string }[];
  supply_arrows: { from_hex: string; to_hex: string; side: Side }[];
  objectives: { side: Side; hex: string; operation_name: string; campaign_phase: string; posture: string }[];
}
export interface TurningPoint {
  seq: number;
  turn: number;
  opstage: number;
  kind: 'rommel' | 'port_flip' | 'major_battle' | 'operation';
  label: string;
  hex?: string;
  side?: Side;
}
export interface ModelTelemetryRow {
  model: string;
  calls: number;
  real_calls: number;
  fallbacks: number;
  avg_latency_ms: number;
  est_cost_usd: number;
}
export interface SideTelemetrySummary {
  calls: number;
  real_calls: number;
  fallbacks: number;
  rebuttals: number;
  avg_latency_ms: number;
  est_cost_usd: number;
  models: string[];
}
/** What the AI staff has cost so far. Tokens and dollars are estimates. */
export interface AiTelemetry {
  campaign_id: string;
  side: string;
  estimated: boolean;
  total_calls: number;
  real_llm_calls: number;
  fallback_calls: number;
  fallback_rate: number;
  councils_count: number;
  rebuttals_count: number;
  avg_latency_ms: number;
  est_prompt_tokens: number;
  est_completion_tokens: number;
  est_cost_usd: number;
  by_model: ModelTelemetryRow[];
  by_side: { axis?: SideTelemetrySummary; cw?: SideTelemetrySummary };
  /** The stage decision model. */
  jev: {
    total: number;
    provider: number;
    baseline: number;
    override_count: number;
    override_rate: number;
    avg_confidence: number;
    avg_latency_ms: number;
    by_key?: Record<string, { total: number; provider: number; overrides: number; avg_confidence: number }>;
  };
}
export type AarPerspective = 'auto' | 'axis' | 'cw' | 'both';
/** The after-action report of a campaign, finished or not. */
export interface CampaignAar {
  campaign_id: string;
  campaign_name: string;
  scenario_id: string;
  mode: string;
  turn: number;
  opstage: number;
  phase: string;
  status: string;
  victory: { axis_vp: number; cw_vp: number; level?: string; status?: string };
  vp_timeline: { turn: number; opstage: number; axis_vp: number; cw_vp: number }[];
  turning_points: { seq: number; turn: number; opstage: number; kind: string; label: string; hex?: string; side?: Side }[];
  stats: {
    combats: number; barrages: number; anti_armour: number; close_assaults: number;
    dogfights: number; air_missions: number; eliminations: number; surrenders: number;
    dehydrated: number; pasta_short: number; port_flips: number; convoy_moves: number;
    rail_runs: number; rommel_events: number;
  };
  credibility_leaderboard: { side: Side; role: string; score: number; hits: number; misses: number; last_reason: string }[];
  council_quotes: {
    turn: number; side: Side; role: string; round: number; archetype?: string; operation_name?: string; model?: string; quote: string;
  }[];
  ai_summary: {
    total_llm_calls: number; real_llm_calls: number; rebuttals: number; jev_provider: number; jev_overrides: number; avg_jev_confidence: number;
  };
}
/** The standing orders a binding signal changed. */
export interface AppliedDirective {
  posture: string;
  operation_name?: string;
  schwerpunkt_hex?: string;
  priority_hexes?: string[];
  supply_priority?: string;
  air_priority?: string;
  assault_doctrine?: string;
  min_attack_odds?: number;
  ration_policy?: string;
  campaign_phase?: string;
  human_intent?: string;
}
export interface DirectiveReply { applied_directive: AppliedDirective | null; staff_reactions: StaffMessage[] }
export type Command = { type: string } & Record<string, Json>;
