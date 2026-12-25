import type {
  AarPerspective, AiCouncil, AiDecision, AiLearning, AiMemory, AiSettings, AiTelemetry, CampaignAar, CampaignSummary, CampaignView, Checkpoint, Command, CouncilSettings, CreateCampaign,
  DecisionSettings, Directive, DirectiveReply, GameEvent, GameState,
  Health, LegalActions, LlmTest, MapStatic, Mode, Pauses, Perspective, ReplayExport, ReplaySnapshot, RoleId, RoleModel, RuleEntry, Scenario, Side,
  SideCommanders, StaffMessage, TableData, TableGroup, TurningPoint, WarRoomOverlays,
} from '../types';

export interface Boot { apiBase: string; csrfToken: string; version: string }
export interface TakeoverRequest {
  mode: Mode;
  human_side: Side | null;
  human_roles: RoleId[];
  /** Left out, the server decides: it branches when omniscient viewing would taint the campaign. */
  create_branch?: boolean;
  branch_name?: string;
}
export interface ControlRequest extends Partial<Pauses> { running: boolean; speed_ms?: number }
export interface ModelInput { provider: string; base_url: string; model: string; api_key?: string; clear_api_key?: boolean }
export type DecisionInput = Omit<DecisionSettings, 'api_key_saved'> & Pick<ModelInput, 'api_key' | 'clear_api_key'>;
export interface SettingsSaveInput extends ModelInput {
  timeout_seconds: number;
  max_tokens: number;
  temperature: number;
  roles: Record<string, ModelInput>;
  decision?: DecisionInput;
  council?: CouncilSettings;
  commanders: Record<Side, SideCommanders>;
  /** Each side's own overrides; an empty string inherits. */
  sides: Record<Side, Record<string, Omit<RoleModel, 'api_key_saved'>>>;
}

export interface Api {
  readonly demo: boolean;
  health(): Promise<Health>;
  scenarios(): Promise<Scenario[]>;
  mapStatic(): Promise<MapStatic>;
  campaigns(): Promise<CampaignSummary[]>;
  createCampaign(input: CreateCampaign): Promise<string>;
  campaignState(id: string, perspective: Perspective): Promise<CampaignView>;
  step(id: string, count: number): Promise<void>;
  control(id: string, input: ControlRequest): Promise<void>;
  /** Returns the campaign to open next, which is a new one when the server branched. */
  takeover(id: string, input: TakeoverRequest): Promise<{ id: string; branched: boolean }>;
  submit(id: string, command: Command): Promise<void>;
  legalActions(id: string, unitId: string, perspective: Perspective): Promise<LegalActions>;
  events(id: string, afterSeq: number, limit: number): Promise<GameEvent[]>;
  staffMessages(id: string): Promise<StaffMessage[]>;
  aiDecisions(id: string, side?: Side): Promise<AiDecision[]>;
  aiMemory(id: string, side?: Side): Promise<AiMemory[]>;
  aiCouncils(id: string, side?: Side): Promise<AiCouncil[]>;
  aiLearning(id: string, side?: Side): Promise<AiLearning>;
  aiTelemetry(id: string, side?: Side): Promise<AiTelemetry>;
  campaignAar(id: string, perspective: AarPerspective): Promise<CampaignAar>;
  /** With `issueOrder` the message binds the staff as an operational order. */
  directive(id: string, side: Side, role: RoleId, message: string, issueOrder: boolean): Promise<DirectiveReply>;
  timeline(id: string): Promise<{ checkpoints: Checkpoint[]; turning_points: TurningPoint[] }>;
  snapshot(id: string, seq: number, perspective: Perspective): Promise<ReplaySnapshot>;
  replayExport(id: string, perspective: Perspective): Promise<ReplayExport>;
  saveCheckpoint(id: string, label: string): Promise<void>;
  branch(id: string, checkpointId: string, name: string): Promise<string>;
  rule(ref: string): Promise<RuleEntry[]>;
  tablesList(): Promise<TableGroup[]>;
  tableData(id: string): Promise<TableData>;
  settings(): Promise<AiSettings>;
  saveSettings(input: SettingsSaveInput): Promise<AiSettings>;
  testLlm(input: Partial<ModelInput> & { role?: string }): Promise<LlmTest>;
}

export class ApiError extends Error {
  constructor(readonly code: string, message: string) {
    super(message);
  }
}

// ── Normalisers ───────────────────────────────────────────────────────────

type Raw = Record<string, any>;

/** PHP encodes an empty map as [], so maps are restored to objects here. */
const record = (v: unknown): Raw => (v && typeof v === 'object' && !Array.isArray(v) ? (v as Raw) : {});
const list = (v: unknown, name?: string): Raw[] => (Array.isArray(v) ? v : name ? list(record(v)[name]) : []);
const text = (v: unknown): string | null => (v === null || v === undefined || v === '' ? null : String(v));

export function toState(raw: Raw): GameState {
  const { logistics = {}, air = {}, markers = {} } = raw;
  const production = (side: Side) => {
    const p = record(record(logistics.production)[side]);
    return {
      pools: record(p.pools),
      in_transit: list(p.in_transit),
      lifetime_used: record(p.lifetime_used),
      redacted: p.redacted === true,
    };
  };
  return {
    ...raw,
    units: record(raw.units),
    rules_options: record(raw.rules_options),
    logistics: {
      ...logistics,
      dumps: record(logistics.dumps),
      convoys: record(logistics.convoys),
      ports: record(logistics.ports),
      wells: record(logistics.wells),
      shipping: { ...record(logistics.shipping), cw_fleet_status: record(record(logistics.shipping).cw_fleet_status) },
      production: { axis: production('axis'), cw: production('cw') },
      evaporation_log: list(logistics.evaporation_log),
    },
    air: {
      ...air,
      facilities: record(air.facilities),
      squadrons: record(air.squadrons),
      malta: record(air.malta),
      active_missions: list(air.active_missions),
    },
    markers: {
      ...markers,
      minefields: record(markers.minefields),
      fortifications: record(markers.fortifications),
      broken_vehicles: record(markers.broken_vehicles),
      prisoners: record(markers.prisoners),
      raiders: list(markers.raiders),
    },
    pending_combats: list(raw.pending_combats),
    stats: record(raw.stats),
  } as unknown as GameState;
}

export function toScenario(raw: Raw): Scenario {
  const at = (v: Raw) => ({ turn: v.game_turn ?? v.turn, opstage: v.opstage });
  return {
    id: raw.id,
    name: raw.name,
    group: raw.group ?? null,
    start: at(raw.start),
    end: at(raw.end),
    description: raw.description ?? list(raw.notes).slice(0, 2).join(' '),
  };
}

function toCampaign(raw: Raw): CampaignSummary {
  const control = record(record(raw.ai_config).control);
  return {
    ...raw,
    human_roles: Array.isArray(raw.human_roles) ? raw.human_roles : [],
    pauses: {
      pause_on_combat: control.pause_on_combat === true,
      pause_on_turn: control.pause_on_turn === true,
      pause_on_human_phase: control.pause_on_human_phase !== false,
    },
    has_roster: [raw.commander_roster, record(raw.ai_config).commander_roster, record(raw.ai_config).commanders].some((r) => Object.keys(record(r)).length > 0),
  } as CampaignSummary;
}

export function toEvent(raw: Raw): GameEvent {
  const value = (v: unknown) => (Array.isArray(v) && !v.length ? null : (v ?? null));
  return {
    ...raw,
    id: String(raw.id ?? raw.seq),
    rule_ref: text(raw.rule_ref),
    // The engine repeats the summary as the cause when it has nothing more to say.
    cause: raw.cause === raw.summary ? null : text(raw.cause),
    prev: value(raw.prev),
    next: value(raw.next),
    payload: record(raw.payload),
    created_at: raw.created_at ?? null,
  } as GameEvent;
}

const toMessage = (raw: Raw) => ({ ...raw, id: String(raw.id), structured: record(raw.structured) }) as unknown as StaffMessage;
const toDecision = (raw: Raw) => ({
  ...raw,
  id: String(raw.id),
  candidates: list(raw.candidates).map((c) => ({
    id: String(c.id), label: String(c.label ?? c.id), cues: Array.isArray(c.cues) ? c.cues.join('; ') : String(c.cues ?? ''),
  })),
}) as unknown as AiDecision;
const toMemory = (raw: Raw) =>
  ({ ...raw, id: String(raw.id), sector_hex: text(raw.sector_hex), tags: Array.isArray(raw.tags) ? raw.tags : [] }) as unknown as AiMemory;

/** The war-room additions to a view or snapshot. Older servers send none of them. */
function toWarRoom(raw: Raw): Pick<CampaignView, 'council_progress' | 'commander_roster' | 'war_room_overlays'> {
  const ink = raw.war_room_overlays;
  return {
    council_progress: raw.council_progress ?? undefined,
    commander_roster: raw.commander_roster ?? undefined,
    war_room_overlays: ink ? {
      combats: list(ink.combats), air_arcs: list(ink.air_arcs), supply_arrows: list(ink.supply_arrows), objectives: list(ink.objectives),
    } as unknown as WarRoomOverlays : undefined,
  };
}

function toView(raw: Raw): CampaignView {
  return {
    campaign: toCampaign(raw.campaign),
    state: toState(raw.state),
    legal_commands: Array.isArray(raw.legal_commands) ? raw.legal_commands : [],
    events: list(raw.events).map(toEvent),
    directives: list(raw.directives).map((d) =>
      ({ ...d, id: String(d.id), target_hexes: Array.isArray(d.target_hexes) ? d.target_hexes : [] }) as Directive),
    perspective: raw.perspective ?? 'auto',
    ...toWarRoom(raw),
  };
}

function toSettings(raw: Raw): AiSettings {
  const models = (v: unknown) => Object.fromEntries(Object.entries(record(v)).map(([id, r]) => [id, {
    provider: r.provider ?? r.mode ?? '', model: r.model ?? '', base_url: r.base_url ?? '', api_key_saved: r.api_key_saved === true,
  }]));
  const sides = raw.sides ?? raw.llm?.sides;
  return {
    ...raw,
    roles: models(raw.roles),
    decision: raw.decision ?? null,
    council: raw.council ?? null,
    commander_archetypes: raw.commander_archetypes,
    commanders: raw.commanders ?? raw.llm?.commanders,
    sides: sides && { axis: models(sides.axis), cw: models(sides.cw) },
    distro_openrouter_key_available: raw.distro_openrouter_key_available === true,
    write_problems: Array.isArray(raw.write_problems) ? raw.write_problems : [],
  } as unknown as AiSettings;
}

function toTelemetry(raw: Raw): AiTelemetry {
  const sides = record(raw.by_side);
  const jev = record(raw.jev);
  return { ...raw, by_model: list(raw.by_model), by_side: sides, jev: { ...jev, by_key: record(jev.by_key) } } as unknown as AiTelemetry;
}

function toAar(raw: Raw): CampaignAar {
  return {
    ...raw,
    victory: { axis_vp: 0, cw_vp: 0, ...record(raw.victory) },
    vp_timeline: list(raw.vp_timeline),
    turning_points: list(raw.turning_points),
    stats: record(raw.stats),
    credibility_leaderboard: list(raw.credibility_leaderboard),
    council_quotes: list(raw.council_quotes),
    ai_summary: record(raw.ai_summary),
  } as unknown as CampaignAar;
}

export function toRule(raw: Raw): RuleEntry {
  return {
    ref: String(raw.ref ?? raw.id),
    title: String(raw.title ?? raw.id),
    body: String(raw.body ?? raw.excerpt ?? ''),
    source: raw.source ?? raw.file ?? null,
  };
}

// ── HTTP ──────────────────────────────────────────────────────────────────

export function createHttpApi(boot: Boot): Api {
  type Query = Record<string, string | number>;

  async function request(action: string, options: { query?: Query; body?: object; keepData?: boolean }): Promise<Raw> {
    const query = new URLSearchParams({ action });
    for (const [key, value] of Object.entries(options.query ?? {})) query.set(key, String(value));
    let response: Response;
    try {
      response = await fetch(`${boot.apiBase}?${query}`, options.body
        ? {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': boot.csrfToken },
          body: JSON.stringify(options.body),
        }
        : { credentials: 'same-origin' });
    } catch {
      throw new ApiError('network', 'The campaign server did not answer. Check that DwemerDistro is running, then retry.');
    }
    let payload: Raw;
    try {
      payload = record(JSON.parse(await response.text()));
    } catch {
      throw new ApiError('bad_response', `The server did not send JSON for "${action}" (HTTP ${response.status}). Check the PHP error log.`);
    }
    if (payload.ok === true || (options.keepData && payload.data)) return payload.data ?? {};
    if (response.status === 401) throw new ApiError('unauthorized', 'Your session has expired. Reload the page, then try again.');
    const error = record(payload.error);
    throw new ApiError(String(error.code ?? response.status), String(error.message ?? `Request failed (HTTP ${response.status}).`));
  }
  const get = (action: string, query?: Query) => request(action, { query });
  const post = (action: string, body: object) => request(action, { body });

  return {
    demo: false,
    // An unhealthy server answers 503 but still lists what is wrong.
    health: async () => {
      const data = await request('health', { keepData: true });
      return { ok: data.ok === true, entries: list(data.entries) } as unknown as Health;
    },
    scenarios: async () => list(await get('scenarios'), 'scenarios').map(toScenario),
    mapStatic: async () => (await get('map_static')) as unknown as MapStatic,
    campaigns: async () => list(await get('campaigns'), 'campaigns').map(toCampaign),
    createCampaign: async (input) => String(record((await post('campaign_create', input)).campaign).id),
    campaignState: async (id, perspective) => toView(await get('campaign_state', { id, perspective, events_limit: 200 })),
    step: async (campaign_id, count) => void (await post('campaign_step', { campaign_id, count })),
    control: async (campaign_id, input) => void (await post('campaign_control', { campaign_id, ...input })),
    takeover: async (campaign_id, input) => {
      const data = await post('campaign_takeover', { campaign_id, ...input });
      return { id: String(record(data.campaign).id ?? campaign_id), branched: data.branched === true };
    },
    submit: async (campaign_id, command) => void (await post('command_submit', { campaign_id, command })),
    legalActions: async (id, unit_id, perspective) => {
      const data = await get('legal_actions', { id, unit_id, perspective });
      return {
        unit_id,
        destinations: list(data.destinations).map((d) => ({
          hex: d.hex, cost: d.cost ?? d.cp_cost, path: d.path ?? null, warnings: d.warnings ?? [],
        })),
        targets: list(data.targets).map((t) => ({
          hex: t.hex, command: t.command, unit_ids: t.unit_ids ?? [unit_id], label: t.label ?? null, odds: t.odds ?? null,
        })),
        commands: Array.isArray(data.commands) ? data.commands : null,
        notes: Array.isArray(data.notes) ? data.notes : [],
      };
    },
    events: async (id, after_seq, limit) => list(await get('events', { id, after_seq, limit }), 'events').map(toEvent),
    staffMessages: async (id) =>
      list(await get('staff_messages', { id, limit: 200 }), 'messages').map(toMessage),
    aiDecisions: async (id, side) => list(await get('ai_decisions', { id, side: side ?? 'all', limit: 200 }), 'decisions').map(toDecision),
    aiMemory: async (id, side) => list(await get('ai_memory', { id, side: side ?? 'all', limit: 100 }), 'memories').map(toMemory),
    aiCouncils: async (id, side) =>
      list(await get('ai_councils', { id, side: side ?? 'all', limit: 30 }), 'councils').map((c) => ({ ...c, id: String(c.id) }) as unknown as AiCouncil),
    aiLearning: async (id, side) => {
      const data = await get('ai_learning', { id, side: side ?? 'all' });
      return {
        credibility: list(data.credibility),
        sector_threats: list(data.sector_threats),
        council_progress: data.council_progress ?? undefined,
        commander_roster: data.commander_roster ?? undefined,
        campaign_phases: record(data.campaign_phases),
      } as unknown as AiLearning;
    },
    aiTelemetry: async (id, side) => toTelemetry(await get('ai_telemetry', { id, side: side ?? 'all' })),
    campaignAar: async (id, perspective) => toAar(await get('campaign_aar', { id, perspective })),
    directive: async (campaign_id, side, role, message, issueOrder) => {
      const data = record(await post('staff_directive', { campaign_id, side, role, message, issue_order: issueOrder }));
      return { applied_directive: data.applied_directive ?? null, staff_reactions: list(data.staff_reactions).map(toMessage) };
    },
    timeline: async (id) => {
      const data = await get('replay_timeline', { id });
      return {
        checkpoints: list(data, 'checkpoints').map((c) => ({ ...c, id: String(c.id) }) as unknown as Checkpoint),
        turning_points: list(record(data).turning_points) as unknown as TurningPoint[],
      };
    },
    snapshot: async (id, seq, perspective) => {
      const data = await get('replay_snapshot', { id, seq, perspective });
      return {
        state: toState(data.state),
        stage_events: Array.isArray(data.stage_events) ? data.stage_events.map(toEvent) : null,
        stage_messages: Array.isArray(data.stage_messages) ? data.stage_messages.map(toMessage) : null,
        prev_seq: data.prev_seq ?? null,
        ...toWarRoom(data),
      };
    },
    replayExport: async (id, perspective) => (await get('replay_export', { id, perspective })) as unknown as ReplayExport,
    saveCheckpoint: async (campaign_id, label) => void (await post('checkpoint_create', { campaign_id, label })),
    branch: async (campaign_id, checkpointId, name) =>
      String(record((await post('checkpoint_branch', { campaign_id, checkpoint_id: Number(checkpointId), name })).campaign).id),
    rule: async (ref) => list(await get('rules_lookup', { ref }), 'results').map(toRule),
    tablesList: async () => Object.entries(record((await get('tables_list')).groups)).map(([id, g]) => ({ id, label: g.label ?? id, tables: list(g.tables) }) as TableGroup),
    tableData: async (name) => {
      const data = await get('table_data', { name });
      return { id: data.id, name: data.name, errata_applied: data.errata_applied === true, table: record(data.table) };
    },
    settings: async () => toSettings(await get('settings_get')),
    saveSettings: async (input) => toSettings(await post('settings_save', input)),
    testLlm: async (input) => {
      const data = await post('llm_test', input);
      return { ok: data.ok === true, message: String(data.message ?? data.error ?? ''), latency_ms: data.latency_ms ?? null };
    },
  };
}
