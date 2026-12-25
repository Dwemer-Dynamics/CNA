import hexes from '../../../data/map/hexes.json?raw';
import hexsides from '../../../data/map/hexsides.json?raw';
import places from '../../../data/map/places.json?raw';
import regions from '../../../data/map/regions.json?raw';
import seams from '../../../data/map/seams.json?raw';
import sheets from '../../../data/map/sheets.json?raw';
import { ARCHETYPES, historicalStaff } from '../commanders';
import { movingSide } from '../format';
import type {
  AiSettings, AiTelemetry, CampaignAar, CampaignSummary, Checkpoint, Dump, GameEvent, GameState, LegalActions, MapStatic, Perspective, RoleId, Side,
  StaffMessage, Unit,
} from '../types';
import { ApiError, toEvent, toRule, toScenario, toState, type Api } from './client';
import run from './demo-run.json?raw';

type Change = [path: string[], value: unknown] | [path: string[]];
interface Frame {
  seq: number;
  turn: number;
  opstage: number;
  phase: string;
  changes: Change[];
  events: Record<string, unknown>[];
  legal: Record<string, { steps: [hex: string, cost: number, from: string][]; targets: Record<string, { hex: string }[]> }>;
  legal_commands: string[];
}

const ID = 'demo:crusader';
/** The demonstration opens on the first side's movement phase, before its orders. */
const OPENING_FRAME = 10;
const COMMANDS: Record<string, string> = {
  barrage: 'attack_barrage', anti_armour: 'attack_anti_armor', close_assault: 'attack_close_assault', patrol: 'patrol',
};
const NOT_HERE = 'The demonstration replays one recorded engine run, so this needs the campaign server.';

const MESSAGES: [frame: number, side: Side, role: RoleId, recipient: string, kind: string, content: string][] = [
  [5, 'cw', 'logistics', 'cinc', 'sitrep', 'Railhead at C3430. Frontier dumps will carry 30 Corps for the approach, not for a second week. Request one road convoy lane be kept clear for water.'],
  [5, 'cw', 'frontline', 'cinc', 'sitrep', '7th Armoured is astride the wire and in contact south of Gambut. I want Sidi Rezegh before the Panzer divisions concentrate.'],
  [5, 'cw', 'logistics', 'frontline', 'disagreement', 'Cannot support that tempo. At present fuel, two armoured brigades reach the airfield and one gets back. Hold 22nd Armoured until the forward dump is filled.'],
  [5, 'cw', 'cinc', 'all', 'directive', 'Tobruk garrison breaks out to the south-east when 30 Corps engages. The corridor at C4608 is the objective of the stage. Supply is second to the junction of forces.'],
  [5, 'axis', 'logistics', 'cinc', 'sitrep', 'Convoys through Malta’s reach continue to lose tonnage. Forward units hold fuel for one full move. I advise no advance beyond the frontier.'],
  [5, 'axis', 'cinc', 'all', 'directive', 'Hold the ring at Tobruk. Both Panzer divisions stay concentrated and strike the armour that comes forward alone.'],
  [11, 'cw', 'frontline', 'cinc', 'sitrep', '32nd Army Tank Brigade has left the perimeter for C4708. Four assaults put in at C4608: heavy loss, ground not taken.'],
  [13, 'axis', 'air', 'cinc', 'sitrep', 'Escarpment airfields remain usable. Serviceable aircraft go to the Tobruk sector first; no reserve is held for Malta this stage.'],
];

// The recording holds no AI calls, so these two records are specimens. The panels that show them say so.
const TELEMETRY: AiTelemetry = {
  campaign_id: ID, side: 'all', estimated: true, total_calls: 148, real_llm_calls: 141, fallback_calls: 7, fallback_rate: 0.047,
  councils_count: 14, rebuttals_count: 38, avg_latency_ms: 2150, est_prompt_tokens: 231400, est_completion_tokens: 38200, est_cost_usd: 0.042,
  by_model: [
    { model: 'sample/model-a', calls: 76, real_calls: 74, fallbacks: 2, avg_latency_ms: 1720, est_cost_usd: 0.017 },
    { model: 'sample/model-b', calls: 72, real_calls: 67, fallbacks: 5, avg_latency_ms: 2604, est_cost_usd: 0.025 },
  ],
  by_side: {
    axis: { calls: 76, real_calls: 74, fallbacks: 2, rebuttals: 21, avg_latency_ms: 1720, est_cost_usd: 0.017, models: ['sample/model-a'] },
    cw: { calls: 72, real_calls: 67, fallbacks: 5, rebuttals: 17, avg_latency_ms: 2604, est_cost_usd: 0.025, models: ['sample/model-b'] },
  },
  jev: {
    total: 56, provider: 49, baseline: 7, override_count: 13, override_rate: 0.265, avg_confidence: 0.71, avg_latency_ms: 412,
    by_key: {
      operational_axis: { total: 14, provider: 13, overrides: 5, avg_confidence: 0.74 },
      logistics_focus: { total: 14, provider: 12, overrides: 4, avg_confidence: 0.68 },
      air_focus: { total: 14, provider: 13, overrides: 3, avg_confidence: 0.66 },
      initiative_order: { total: 14, provider: 11, overrides: 1, avg_confidence: 0.77 },
    },
  },
};
const AAR: Omit<CampaignAar, 'campaign_name' | 'mode'> = {
  campaign_id: ID, scenario_id: 'scenario:operation-crusader', turn: 62, opstage: 1, phase: 'op_victory_check', status: 'paused',
  victory: { axis_vp: 74, cw_vp: 118, status: 'ongoing' },
  vp_timeline: [
    [57, 3, 0, 0], [58, 1, 12, 8], [58, 2, 20, 14], [58, 3, 26, 30], [59, 1, 38, 34], [59, 2, 46, 41], [59, 3, 52, 58],
    [60, 1, 58, 66], [60, 2, 61, 80], [60, 3, 66, 88], [61, 1, 70, 97], [61, 2, 70, 104], [61, 3, 74, 112], [62, 1, 74, 118],
  ].map(([turn, opstage, axis_vp, cw_vp]) => ({ turn: turn!, opstage: opstage!, axis_vp: axis_vp!, cw_vp: cw_vp! })),
  turning_points: [
    { seq: 229, turn: 57, opstage: 3, kind: 'operation', label: 'Operation Crusader opens. The Tobruk garrison is ordered to break out.', hex: 'C4608', side: 'cw' },
    { seq: 288, turn: 57, opstage: 3, kind: 'major_battle', label: 'Assaults at C4608 fail with heavy loss.', hex: 'C4608', side: 'cw' },
    { seq: 1620, turn: 59, opstage: 2, kind: 'rommel', label: 'Rommel leads both Panzer divisions to the frontier wire.', side: 'axis' },
    { seq: 2140, turn: 60, opstage: 2, kind: 'port_flip', label: 'Bardia passes to the Commonwealth.', side: 'cw' },
    { seq: 2710, turn: 61, opstage: 2, kind: 'operation', label: 'Axis staff orders withdrawal to the Gazala position.', side: 'axis' },
  ],
  stats: {
    combats: 87, barrages: 34, anti_armour: 22, close_assaults: 31, dogfights: 19, air_missions: 64, eliminations: 17, surrenders: 6,
    dehydrated: 9, pasta_short: 11, port_flips: 1, convoy_moves: 142, rail_runs: 28, rommel_events: 3,
  },
  credibility_leaderboard: [
    { side: 'cw', role: 'logistics', score: 74, hits: 6, misses: 1, last_reason: 'Warned that the forward dump would not carry a second week.' },
    { side: 'axis', role: 'frontline', score: 62, hits: 2, misses: 0, last_reason: 'The counter-stroke on the escarpment held.' },
    { side: 'cw', role: 'cinc', score: 58, hits: 3, misses: 2, last_reason: 'The junction with Tobruk was made in the end.' },
    { side: 'axis', role: 'air', score: 51, hits: 1, misses: 1, last_reason: 'Escarpment airfields stayed usable.' },
    { side: 'axis', role: 'logistics', score: 40, hits: 0, misses: 2, last_reason: 'Promised fuel that never reached the ring.' },
    { side: 'cw', role: 'frontline', score: 34, hits: 1, misses: 5, last_reason: 'Repeated assaults at C4608 for no ground.' },
  ],
  council_quotes: [
    { turn: 57, side: 'cw', role: 'logistics', round: 2, archetype: 'quartermaster', operation_name: 'Operation Crusader', model: 'written sample', quote: 'Cannot support that tempo. At present fuel, two armoured brigades reach the airfield and one gets back. Hold 22nd Armoured until the forward dump is filled.' },
    { turn: 57, side: 'cw', role: 'cinc', round: 3, archetype: 'set_piece', operation_name: 'Operation Crusader', model: 'written sample', quote: 'Tobruk garrison breaks out to the south-east when 30 Corps engages. Supply is second to the junction of forces.' },
    { turn: 59, side: 'axis', role: 'logistics', round: 2, archetype: 'quartermaster', model: 'written sample', quote: 'I object. The dash to the wire spends the fuel that holds the ring. The columns cannot follow, and the Italian battalions have no water for their pasta.' },
    { turn: 59, side: 'axis', role: 'cinc', round: 3, archetype: 'desert_fox', model: 'written sample', quote: 'Objection noted. The enemy is shaken now and will not be next week. Both divisions go to the frontier at first light.' },
  ],
  ai_summary: { total_llm_calls: 148, real_llm_calls: 141, rebuttals: 38, jev_provider: 49, jev_overrides: 13, avg_jev_confidence: 0.71 },
};

/** Applies a frame's changes and copies only the branches they touch. */
function apply(state: Record<string, unknown>, changes: Change[]): Record<string, unknown> {
  const fresh = new Set<unknown>();
  const copy = (value: unknown): Record<string, unknown> => {
    if (fresh.has(value)) return value as Record<string, unknown>;
    const next = Array.isArray(value) ? (value.length ? [...value] : {}) : { ...(value as object) };
    fresh.add(next);
    return next as Record<string, unknown>;
  };
  let root = copy(state);
  for (const change of changes) {
    const [path] = change;
    if (!path.length) {
      root = copy(change[1]);
      continue;
    }
    let node = root;
    for (const key of path.slice(0, -1)) node = node[key] = copy(node[key]);
    const last = path.at(-1)!;
    if (change.length === 2) node[last] = change[1];
    else delete node[last];
  }
  return root;
}

const HIDDEN_NUMBERS = {
  strength_points: null, cpa_base: null, cpa_used: null, cpa_excess: null, cohesion: null, basic_morale: null, bar: null,
  supplies: null, supply_caps: null, trucks_assigned: null, water_shortage_stages: null, pasta_fed: null,
};

/** The same view limits the server applies: unspotted enemies vanish and spotted ones lose their details. */
function limitTo(side: Side, state: GameState): GameState {
  const enemy: Side = side === 'axis' ? 'cw' : 'axis';
  const own = <T extends { side: Side }>(items: Record<string, T>) =>
    Object.fromEntries(Object.entries(items).filter(([, item]) => item.side === side));
  const units: Record<string, Unit> = {};
  const seen = new Set<string>();
  for (const u of Object.values(state.units)) {
    if (u.side === side) units[u.id] = u;
    else if (u.spotted_by[side]) {
      if (u.hex) seen.add(u.hex);
      units[u.id] = { ...u, ...HIDDEN_NUMBERS, name: `Unidentified ${u.unit_class}`, abbreviation: '?', unit_type: 'unknown', toe: [], intel_level: 'spotted' };
    }
  }
  const dumps: Record<string, Dump> = own(state.logistics.dumps);
  for (const d of Object.values(state.logistics.dumps)) {
    if (d.side !== side && seen.has(d.hex)) {
      dumps[d.id] = { ...d, type: 'unknown', fuel: null, water: null, ammo: null, stores: null, max_capacity: null };
    }
  }
  const { production, shipping } = state.logistics;
  return {
    ...state,
    units,
    logistics: {
      ...state.logistics,
      dumps,
      convoys: own(state.logistics.convoys),
      production: { ...production, [enemy]: { pools: {}, in_transit: [], lifetime_used: {}, redacted: true } },
      shipping: side === 'cw' ? { ...shipping, axis_planned_tons: null, axis_convoy_level: null } : shipping,
    },
    air: { ...state.air, squadrons: own(state.air.squadrons), active_missions: state.air.active_missions.filter((m) => m.side === side) },
  };
}

export function createDemoApi(): Api {
  const recording = JSON.parse(run) as {
    scenarios: Record<string, unknown>[];
    state: Record<string, unknown>;
    frames: Frame[];
    rules: Record<string, Record<string, unknown>[]>;
  };
  const { frames } = recording;
  const states = [recording.state];
  /** The recorded state at a frame, built once from the frames before it. */
  const stateAt = (index: number) => {
    while (states.length <= index) states.push(apply(states.at(-1)!, frames[states.length]!.changes));
    return states[index]!;
  };

  let index = OPENING_FRAME;
  let current = stateAt(index);
  let localEvents: GameEvent[] = [];
  /** Every order given here, kept for the record after its phase has passed. */
  const localLog: GameEvent[] = [];
  const localMessages: StaffMessage[] = [];
  const moved = new Set<string>();
  let lastTick = 0;
  let campaign: CampaignSummary = {
    id: ID, name: 'Demonstration: Operation Crusader', scenario_id: 'scenario:operation-crusader', turn: 0, opstage: 0, phase: '',
    mode: 'spectator', status: 'paused', auto_run: false, speed_ms: 1500, human_side: null, parent_campaign_id: null,
    updated_at: '', seq: 0, fow_tainted: false, human_roles: [],
    pauses: { pause_on_combat: false, pause_on_turn: false, pause_on_human_phase: true },
  };

  const frame = () => frames[index]!;
  const now = () => new Date().toISOString();
  const summary = (): CampaignSummary => {
    const { turn, opstage, phase, seq } = frame();
    return { ...campaign, turn, opstage, phase, seq: seq + localEvents.length, updated_at: now() };
  };
  const sideOf = (perspective: Perspective): Side | null =>
    campaign.mode === 'player' || perspective === 'auto' ? campaign.human_side : perspective === 'spectator' ? null : perspective;
  const view = (raw: Record<string, unknown>, perspective: Perspective): GameState => {
    const { mode, human_side, human_roles } = campaign;
    const state = { ...toState(raw), campaign_id: ID, mode, human_side, human_roles };
    const side = sideOf(perspective);
    return side ? limitTo(side, state) : state;
  };
  function advance() {
    if (index + 1 >= frames.length) {
      campaign = { ...campaign, auto_run: false, status: 'finished' };
      return false;
    }
    index++;
    current = apply(current, frame().changes);
    localEvents = [];
    moved.clear();
    return true;
  }
  const messages = (): StaffMessage[] => [
    ...MESSAGES.flatMap(([at, side, role, recipient, kind, content], i): StaffMessage[] => {
      if (at > index) return [];
      const { seq, turn, opstage, phase } = frames[at]!;
      return [{
        id: `sample-${i}`, seq, turn, opstage, phase, side, role, recipient, kind, content, structured: {},
        provider: 'sample', model: null, latency_ms: null, created_at: null,
      }];
    }),
    ...localMessages,
  ];
  const directives = () => messages().filter((m) => m.kind === 'directive').map((m) => ({
    id: m.id, side: m.side, role: m.role, turn: m.turn, opstage: m.opstage, priority: 60, objective: m.content, target_hexes: [], active: true,
  }));
  const record = (): GameEvent[] =>
    [...frames.slice(0, index + 1).flatMap((f) => f.events.map(toEvent)), ...localLog].sort((a, b) => a.seq - b.seq);
  const timeline = () => frames.slice(0, index + 1).map((f, i): Checkpoint => ({
    id: String(i), seq: f.seq, turn: f.turn, opstage: f.opstage, phase: f.phase, kind: 'auto', created_at: null,
    label: frames[i + 1]?.phase === f.phase ? 'Before orders' : null,
  }));
  const refuse = async () => {
    throw new ApiError('demo', NOT_HERE);
  };

  return {
    demo: true,
    health: async () => ({ ok: true, entries: [{ key: 'demonstration', ok: true, detail: 'Recorded engine run; no server or AI model in use' }] }),
    scenarios: async () => recording.scenarios.map(toScenario),
    mapStatic: async () => {
      const table = <T>(source: string, name: string) => (JSON.parse(source) as Record<string, unknown>)[name] as T;
      return {
        sheets: table<MapStatic['sheets']>(sheets, 'sheets'),
        hexes: table<MapStatic['hexes']>(hexes, 'hexes'),
        hexsides: table<MapStatic['hexsides']>(hexsides, 'hexsides'),
        seams: table<MapStatic['seams']>(seams, 'seams'),
        places: table<MapStatic['places']>(places, 'places'),
        regions: JSON.parse(regions) as MapStatic['regions'],
      };
    },
    campaigns: async () => [summary()],
    createCampaign: refuse,
    campaignState: async (_, perspective) => {
      if (campaign.auto_run && performance.now() - lastTick >= campaign.speed_ms) {
        lastTick = performance.now();
        advance();
      }
      return {
        campaign: summary(),
        state: view(current, perspective),
        legal_commands: frame().legal_commands,
        events: [...frame().events.map(toEvent), ...localEvents],
        directives: directives(),
        perspective: campaign.mode === 'player' ? campaign.human_side! : perspective,
      };
    },
    step: async (_, count) => {
      for (let i = 0; i < count && advance(); i++);
    },
    control: async (_, { running, speed_ms, ...pauses }) => {
      lastTick = performance.now();
      campaign = {
        ...campaign, auto_run: running, status: running ? 'running' : 'paused', speed_ms: speed_ms ?? campaign.speed_ms,
        pauses: { ...campaign.pauses, ...pauses },
      };
    },
    takeover: async (_, { mode, human_side, human_roles }) => {
      campaign = { ...campaign, mode, human_side, human_roles, auto_run: false, status: 'paused' };
      return { id: ID, branched: false };
    },
    submit: async (_, command) => {
      if (command.type === 'end_phase') return void advance();
      if (command.type !== 'move_unit') return refuse();
      const id = String(command.unit_id);
      const path = command.path as string[];
      const unit = toState(current).units[id]!;
      const to = path.at(-1)!;
      const cost = frame().legal[id]?.steps.find(([hex]) => hex === to)?.[1] ?? 0;
      const used = (unit.cpa_used ?? 0) + cost;
      current = apply(current, [[['units', id, 'hex'], to], [['units', id, 'cpa_used'], used], [['units', id, 'moved_this_stage'], true]]);
      moved.add(id);
      const { turn, opstage, phase, seq } = frame();
      const event: GameEvent = {
        id: `local-${localEvents.length}`, seq: seq + localEvents.length + 1, turn, opstage, phase, category: 'movement', actor: id,
        rule_ref: 'SPI 8.3', summary: `${unit.name} moved ${unit.hex} -> ${to} (${cost} CP).`, cause: null,
        prev: { hex: unit.hex, cpa_used: unit.cpa_used }, next: { hex: to, cpa_used: used, path }, payload: {}, created_at: now(),
      };
      localEvents = [...localEvents, event];
      localLog.push(event);
    },
    legalActions: async (_, unitId): Promise<LegalActions> => {
      const entry = moved.has(unitId) ? undefined : frame().legal[unitId];
      const origin = toState(current).units[unitId]?.hex ?? '';
      const cameFrom = new Map(entry?.steps.map(([hex, , from]) => [hex, from]));
      const pathTo = (hex: string) => {
        const path = [hex];
        while (path[0] !== origin && cameFrom.has(path[0]!)) path.unshift(cameFrom.get(path[0]!)!);
        return path;
      };
      const side = toState(current).units[unitId]?.side;
      const mover = movingSide(toState(current));
      return {
        unit_id: unitId,
        destinations: entry?.steps.map(([hex, cost]) => ({ hex, cost, path: pathTo(hex), warnings: [] })) ?? [],
        targets: Object.entries(entry?.targets ?? {}).flatMap(([kind, targets]) => targets.map((t) => ({
          hex: t.hex, command: COMMANDS[kind] ?? kind, unit_ids: [unitId], label: null, odds: null,
        }))),
        commands: entry ? frame().legal_commands : [],
        notes: entry ? [] : [
          moved.has(unitId) ? 'The demonstration allows one move for each unit in a phase.'
            : mover && mover !== side ? 'The other side is moving in this phase.'
              : 'The recording holds legal moves for the 30 strongest units in the first movement phases only.',
        ],
      };
    },
    events: async (_, afterSeq, limit) => record().filter((e) => e.seq > afterSeq).slice(0, limit),
    staffMessages: async () => messages(),
    aiDecisions: async () => [],
    aiMemory: async () => [],
    aiCouncils: async () => [],
    aiLearning: async () => ({ credibility: [], sector_threats: [] }),
    aiTelemetry: async (_, side) => {
      const own = side && TELEMETRY.by_side[side];
      if (!own) return TELEMETRY;
      const share = own.calls / TELEMETRY.total_calls;
      return {
        ...TELEMETRY, side, total_calls: own.calls, real_llm_calls: own.real_calls, fallback_calls: own.fallbacks, fallback_rate: own.fallbacks / own.calls,
        rebuttals_count: own.rebuttals, avg_latency_ms: own.avg_latency_ms, est_cost_usd: own.est_cost_usd,
        est_prompt_tokens: Math.round(TELEMETRY.est_prompt_tokens * share), est_completion_tokens: Math.round(TELEMETRY.est_completion_tokens * share),
        by_model: TELEMETRY.by_model.filter((m) => own.models.includes(m.model)), by_side: { [side]: own },
      };
    },
    campaignAar: async (_, perspective) => {
      const side = perspective === 'both' ? null : sideOf(perspective);
      const own = (r: { side?: Side; kind?: string }) => !side || r.side === side || (!!r.kind && r.kind !== 'operation');
      return {
        ...AAR, campaign_name: campaign.name, mode: campaign.mode, turning_points: AAR.turning_points.filter(own),
        credibility_leaderboard: AAR.credibility_leaderboard.filter(own), council_quotes: AAR.council_quotes.filter(own),
      };
    },
    directive: async (_, side, role, content) => {
      const { seq, turn, opstage, phase } = frame();
      const common = { seq, turn, opstage, phase, side, structured: {}, model: null, latency_ms: null, created_at: now() };
      localMessages.push(
        { ...common, id: `local-${localMessages.length}`, role: 'commander', recipient: role, kind: 'human_directive', content, provider: 'human' },
        {
          ...common, id: `local-${localMessages.length + 1}`, role, recipient: 'commander', kind: 'staff_reply', provider: 'sample',
          content: 'Message received. No AI staff is on duty in the demonstration; connect the campaign server for a real answer.',
        },
      );
      return { applied_directive: null, staff_reactions: [] };
    },
    timeline: async () => ({ checkpoints: timeline(), turning_points: [] }),
    snapshot: async (_, seq, perspective) => {
      const at = Math.max(0, frames.findLastIndex((f) => f.seq <= seq));
      const { turn, opstage } = frames[at]!;
      const inStage = (r: GameEvent | StaffMessage) => r.seq <= seq && r.turn === turn && r.opstage === opstage;
      const side = sideOf(perspective);
      const stage_events = record().filter(inStage);
      return {
        state: view(stateAt(at), perspective),
        stage_events,
        stage_messages: messages().filter((m) => inStage(m) && (!side || m.side === side)),
        prev_seq: stage_events.length ? stage_events[0]!.seq - 1 : null,
      };
    },
    replayExport: async (_, perspective) => {
      const side = sideOf(perspective);
      const own = (r: { side: Side }) => !side || r.side === side;
      return {
        campaign: summary(),
        seed: (recording.state.seed as number | undefined) ?? null,
        perspective: side ?? 'spectator',
        exported_at: now(),
        timeline: timeline(),
        events: record(),
        staff_messages: messages().filter(own),
        directives: directives().filter(own),
      };
    },
    saveCheckpoint: refuse,
    branch: refuse,
    rule: async (ref) => (recording.rules[ref] ?? []).map(toRule),
    tablesList: refuse,
    tableData: refuse,
    settings: async (): Promise<AiSettings> => ({
      provider: 'mock', model: '', base_url: '', api_key_saved: false, roles: {}, timeout_seconds: 30, max_tokens: 800, temperature: 0.4,
      decision: { enabled: true, provider: 'mock', url: '', model: '', api_key_saved: false, timeout_ms: 1500, min_confidence: 0.5 },
      council: { enabled: true, mode: 'council', max_rounds: 3, rebuttal_enabled: true, memory_limit: 8, digest_turns: 3 },
      commander_archetypes: ARCHETYPES,
      commanders: { axis: historicalStaff('axis', ARCHETYPES), cw: historicalStaff('cw', ARCHETYPES) },
      sides: { axis: {}, cw: {} },
      write_problems: [NOT_HERE],
    }),
    saveSettings: refuse,
    testLlm: refuse,
  };
}
