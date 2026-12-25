import { useEffect, useState } from 'preact/hooks';
import { ApiError, createHttpApi, type Api, type Boot, type ControlRequest, type TakeoverRequest } from './api/client';
import { humanRole } from './format';
import { isOnMap } from './map/CounterRenderer';
import { HexMap } from './map/HexGeometry';
import type { MapCanvas, Overlays, OverlayId } from './map/MapCanvas';
import type {
  AiDecision, AiLearning, AiMemory, AppliedDirective, CampaignSummary, CampaignView, Checkpoint, Command, CreateCampaign, GameEvent, GameState, LegalActions, Perspective, ReplaySnapshot, RoleId,
  Scenario, Side, StaffMessage, TurningPoint, Unit,
} from './types';

export type SidePanel = 'inspector' | 'command' | 'staff';
export type BottomPanel = 'ledgers' | 'log';
export type LedgerTab = 'dumps' | 'convoys' | 'ports' | 'production' | 'air' | 'formations' | 'alerts';
export type LogScope = 'stage' | 'all';
/** How long each checkpoint stays on screen during playback. */
export const REPLAY_MS = { '1x': 1400, '2x': 700, '4x': 350 };
export type ReplaySpeed = keyof typeof REPLAY_MS;
/** An order waiting for its target hex on the map. */
export type ArmedOrder =
  | { type: 'move_unit' | 'attack_barrage' | 'attack_anti_armor' | 'attack_close_assault' | 'patrol' }
  | { type: 'assign_air_mission'; squadron_id: string; mission_id: string };

export interface Store {
  api: Api | null;
  /** Set while the first load has not finished; `failed` keeps its message. */
  boot: { stage: 'loading' | 'ready' | 'failed'; message: string };
  error: string | null;
  notice: string | null;
  busy: string | null;
  map: HexMap | null;
  scenarios: Scenario[];
  campaigns: CampaignSummary[];
  view: CampaignView | null;
  /** Whose knowledge the map shows; the server overrides it in Player mode. */
  viewAs: Perspective;
  events: GameEvent[];
  /** Every entry of the campaign is loaded, back to the first. */
  historyFull: boolean;
  messages: StaffMessage[];
  decisions: AiDecision[];
  memories: AiMemory[];
  /** What the staffs have learned; null when the server is too old to say. */
  learning: AiLearning | null;
  /** The binding order last confirmed by the server, until the next signal. */
  applied: { side: Side; order: AppliedDirective } | null;
  timeline: Checkpoint[];
  turningPoints: TurningPoint[];
  /** `stage` is the record sent with the snapshot of the checkpoint at `seq`. */
  replay: {
    index: number; state: GameState | null; stage: (Omit<ReplaySnapshot, 'state'> & { seq: number }) | null; loading: boolean; playing: boolean;
  } | null;
  replaySpeed: ReplaySpeed;
  /** How much of the record the Audit Log shows during a replay. */
  logScope: LogScope;
  hex: string | null;
  /** The off-map or port holding box open in the Inspector. */
  box: string | null;
  unitId: string | null;
  /** Stack-mates that join the selected unit's attack. */
  joined: ReadonlySet<string>;
  legal: LegalActions | null;
  order: ArmedOrder | null;
  overlays: Overlays;
  side: SidePanel | null;
  bottom: BottomPanel | null;
  ledger: LedgerTab;
  modal: 'hq' | 'settings' | 'charts' | 'aar' | null;
  /** The campaign whose after-action report is open, and the dialog to return to. */
  aar: { id: string; back: 'hq' | null } | null;
  /** A proposed change of command, waiting for confirmation in the Command panel. */
  proposal: { mode: 'spectator' | 'takeover' | 'player'; side: Side; roles: RoleId[] } | null;
}

let store: Store = {
  api: null,
  boot: { stage: 'loading', message: 'Contacting campaign server' },
  error: null,
  notice: null,
  busy: null,
  map: null,
  scenarios: [],
  campaigns: [],
  view: null,
  viewAs: 'auto',
  events: [],
  historyFull: false,
  messages: [],
  decisions: [],
  memories: [],
  learning: null,
  applied: null,
  timeline: [],
  turningPoints: [],
  replay: null,
  replaySpeed: '1x',
  logScope: 'stage',
  hex: null,
  box: null,
  unitId: null,
  joined: new Set(),
  legal: null,
  order: null,
  overlays: { units: true, labels: true, grid: true, coords: false, sheets: false, supply: true, ports: true, air: false, works: true, fog: true, warroom: true, combats: true, sorties: true, supplyArrows: true, objectives: true },
  side: innerWidth > 900 ? 'inspector' : null,
  bottom: null,
  ledger: 'dumps',
  modal: null,
  aar: null,
  proposal: null,
};
const listeners = new Set<() => void>();
export const getStore = () => store;
export function set(patch: Partial<Store>) {
  store = { ...store, ...patch };
  // Drawers cover the whole map on a phone, so only the latest one stays open.
  if (innerWidth <= 900 && store.side && store.bottom) store = patch.side ? { ...store, bottom: null } : { ...store, side: null };
  for (const listener of [...listeners]) listener();
}
export function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => void listeners.delete(listener);
}
export function useStore<T>(select: (s: Store) => T): T {
  const [, redraw] = useState(0);
  const value = select(store);
  useEffect(() => {
    let last = select(store);
    if (!Object.is(last, value)) redraw((n) => n + 1);
    const check = () => {
      const next = select(store);
      if (!Object.is(next, last)) {
        last = next;
        redraw((n) => n + 1);
      }
    };
    return subscribe(check);
  }, []);
  return value;
}

/** The live map, held outside the store because it draws itself. */
export const live: { canvas: MapCanvas | null } = { canvas: null };

// ── Derived views ─────────────────────────────────────────────────────────

/** The state on screen: the replayed one while scrubbing, otherwise the campaign's latest. */
export const shownState = (s: Store): GameState | null => s.replay?.state ?? s.view?.state ?? null;

/** The side whose fog of war applies to what is shown; null is the omniscient view. */
export function fogSide(s: Store): Side | null {
  const campaign = s.view?.campaign;
  if (!campaign) return null;
  if (campaign.mode === 'player' || s.viewAs === 'auto') return campaign.mode === 'spectator' ? null : campaign.human_side;
  return s.viewAs === 'spectator' ? null : s.viewAs;
}

/** The staff council in session, unless fog of war hides it. */
export function councilInSession(s: Store) {
  const council = (s.replay ? s.replay.stage : s.view)?.council_progress;
  const sees = fogSide(s);
  return council?.active && (!sees || !council.side || council.side === sees) ? council : null;
}

/** Whether the loaded events reach back to the first one. */
export const historyComplete = (s: Store) => s.historyFull || (s.events[0]?.seq ?? (s.view?.campaign.seq ? Infinity : 0)) <= 1;

/** The record of the Operations Stage on screen, up to the replayed point or the latest entry. */
export function stageLog(s: Store): { events: GameEvent[]; messages: StaffMessage[]; prevSeq: number | null; complete: boolean } {
  const point = s.replay ? s.timeline[s.replay.index] : s.view?.campaign;
  if (!point) return { events: [], messages: [], prevSeq: null, complete: true };
  const inStage = (r: GameEvent | StaffMessage) => r.seq <= point.seq && r.turn === point.turn && r.opstage === point.opstage;
  const side = fogSide(s);
  const sent = s.replay?.stage?.seq === point.seq ? s.replay.stage : null;
  const first = s.events[0];
  return {
    events: sent?.stage_events ?? s.events.filter(inStage),
    messages: (sent?.stage_messages ?? s.messages.filter(inStage)).filter((m) => !side || m.side === side),
    prevSeq: sent?.prev_seq ?? null,
    complete: !!sent?.stage_events || historyComplete(s) || (!!first && first.seq < point.seq && !inStage(first)),
  };
}

/** The human's role in the phase now in play, when orders are due. */
export function rolePending(s: Store): RoleId | null {
  if (!s.view || s.replay) return null;
  const { mode, human_side, human_roles } = s.view.campaign;
  return humanRole(s.view.state, mode, human_side, human_roles);
}
/** Whether the human commands this side now, whatever posts they hold. */
export function commandsSide(s: Store, side: Side): boolean {
  const campaign = s.view?.campaign;
  return !!campaign && !s.replay && campaign.mode !== 'spectator' && campaign.human_side === side;
}
/** Whether the human's posts allow an order. As on the server, the C-in-C and a human with no listed posts may give any order. */
export function canOrder(s: Store, side: Side, ...roles: RoleId[]): boolean {
  const held = s.view?.campaign.human_roles ?? [];
  return commandsSide(s, side) && (!held.length || held.includes('cinc') || roles.some((r) => held.includes(r)));
}

// ── Actions ───────────────────────────────────────────────────────────────

const describe = (error: unknown) => (error instanceof Error ? error.message : String(error));
const remember = (id: string | null) => {
  try {
    if (id) localStorage.setItem('cna.campaign', id);
    else localStorage.removeItem('cna.campaign');
  } catch { /* storage is a convenience only */ }
};

/** Runs a server call with a visible label; failures reach the error banner and return undefined. */
async function run<T>(label: string, work: (api: Api) => Promise<T>): Promise<T | undefined> {
  if (!store.api) return undefined;
  set({ busy: label, error: null });
  try {
    return await work(store.api);
  } catch (error) {
    set({ error: describe(error) });
    return undefined;
  } finally {
    set({ busy: null });
  }
}

export async function start(boot: Boot) {
  if (new URLSearchParams(location.search).has('demo')) return openDemo();
  const api = createHttpApi(boot);
  set({ api, boot: { stage: 'loading', message: 'Contacting campaign server' } });
  try {
    await load(api);
  } catch (error) {
    set({ boot: { stage: 'failed', message: await diagnose(api, error) } });
  }
}

export async function openDemo() {
  set({ boot: { stage: 'loading', message: 'Loading demonstration' }, error: null });
  try {
    const { createDemoApi } = await import('./api/demo');
    const api = createDemoApi();
    set({ api });
    await load(api);
  } catch (error) {
    set({ boot: { stage: 'failed', message: describe(error) } });
  }
}

/** Replaces a bare failure with the server's own account of what is not set up. */
async function diagnose(api: Api, error: unknown): Promise<string> {
  if (error instanceof ApiError && error.code !== 'network') {
    try {
      const health = await api.health();
      const faults = health.entries.filter((e) => e.ok === false).map((e) => e.detail);
      if (faults.length) return `The campaign server is not ready: ${faults.join('; ')}.`;
    } catch { /* the first error already says enough */ }
  }
  return describe(error);
}

async function load(api: Api) {
  const [campaigns, scenarios, mapData] = await Promise.all([api.campaigns(), api.scenarios(), api.mapStatic()]);
  set({ campaigns, scenarios, map: new HexMap(mapData), boot: { stage: 'ready', message: '' } });
  let last: string | null = null;
  try {
    last = localStorage.getItem('cna.campaign');
  } catch { /* storage is a convenience only */ }
  const target = campaigns.find((c) => c.id === last) ?? campaigns[0];
  if (target) await openCampaign(target.id);
  else set({ modal: 'hq' });
  schedule();
}

export async function openCampaign(id: string) {
  await run('Opening campaign', async (api) => {
    const view = await api.campaignState(id, 'auto');
    remember(api.demo ? null : id);
    set({
      view, viewAs: 'auto', events: [], historyFull: false, messages: [], decisions: [], memories: [], learning: null, applied: null, timeline: [], turningPoints: [], replay: null, hex: null, box: null, unitId: null, joined: new Set(),
      legal: null, order: null, proposal: null, modal: null,
    });
    await fillRecords(api, view);
  });
}

const mergeEvents = (...lists: GameEvent[][]) =>
  [...new Map(lists.flat().map((e) => [`${e.seq}:${e.id}`, e])).values()].sort((a, b) => a.seq - b.seq);

const EVENT_PAGE = 500;
/** Every event after one number, up to another, however many pages that takes. */
async function eventsBetween(api: Api, id: string, after: number, until: number, progress?: (seq: number) => void) {
  const found: GameEvent[] = [];
  while (after < until && store.view?.campaign.id === id) {
    const page = await api.events(id, after, EVENT_PAGE);
    found.push(...page);
    // Fog of war can hide a whole page, so an empty one does not end the record.
    after = Math.max(page.at(-1)?.seq ?? 0, after + (page.length ? 1 : EVENT_PAGE));
    progress?.(after);
  }
  return found;
}

/** Loads the record of play behind the current view: recent events, dispatches and checkpoints. */
async function fillRecords(api: Api, view: CampaignView) {
  const { id, seq } = view.campaign;
  const known = store.events.at(-1)?.seq;
  const [events, messages, { checkpoints: timeline, turning_points: turningPoints }, decisions, memories, learning] = await Promise.all([
    known !== undefined && seq - known <= view.events.length ? view.events : eventsBetween(api, id, known ?? Math.max(0, seq - 400), seq),
    api.staffMessages(id),
    api.timeline(id),
    // Older servers lack some of these records, and play does not depend on them.
    api.aiDecisions(id).catch(() => store.decisions),
    api.aiMemory(id).catch(() => store.memories),
    api.aiLearning(id).catch(() => store.learning),
  ]);
  if (store.view?.campaign.id !== id) return;
  set({ events: mergeEvents(store.events, events, view.events), messages, timeline, turningPoints, decisions, memories, learning });
}

export async function loadEarlierEvents() {
  const first = store.events[0]?.seq;
  if (!store.view || !first || first <= 1) return;
  const id = store.view.campaign.id;
  const older = await run('Loading earlier entries', (api) => api.events(id, Math.max(0, first - 401), Math.min(400, first - 1)));
  if (older && store.view?.campaign.id === id) set({ events: [...older.filter((e) => e.seq < first), ...store.events] });
}

/** Loads every entry from the start of the campaign, so that nothing in the log is left out. */
export async function loadFullHistory() {
  const campaign = store.view?.campaign;
  if (!campaign) return;
  const until = store.events.length ? store.events[0]!.seq - 1 : campaign.seq;
  await run('Loading full history', async (api) => {
    const older = await eventsBetween(api, campaign.id, 0, until, (seq) =>
      set({ busy: `Loading full history: ${Math.min(seq, until)} of ${until}` }));
    if (store.view?.campaign.id === campaign.id) set({ events: mergeEvents(older, store.events), historyFull: true });
  });
}

export const slug = (text: string) => text.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
/** Hands the reader a text file to keep. */
export function saveFile(name: string, content: string, type: string) {
  const link = document.createElement('a');
  link.href = URL.createObjectURL(new Blob([content], { type }));
  link.download = name;
  link.click();
  setTimeout(() => URL.revokeObjectURL(link.href), 60000);
}

/** Saves the whole campaign record as a JSON file. */
export async function exportReplay() {
  const { view, viewAs } = store;
  if (!view) return;
  const { id, name, turn } = view.campaign;
  const bundle = await run('Exporting full log', (api) => api.replayExport(id, viewAs));
  if (!bundle) return;
  saveFile(`cna-replay-${slug(name) || slug(id)}-gt${turn}.json`, JSON.stringify(bundle, null, 2), 'application/json');
}

/** Fetches the campaign again; the records follow only when play has moved on. */
export async function refresh() {
  const { api, view, viewAs } = store;
  if (!api || !view) return;
  const next = await api.campaignState(view.campaign.id, viewAs);
  if (store.view?.campaign.id !== next.campaign.id || store.viewAs !== viewAs) return;
  const changed = next.campaign.seq !== view.campaign.seq;
  const unitGone = store.unitId && !next.state.units[store.unitId];
  set({ view: next, ...(unitGone ? { unitId: null, legal: null, order: null } : {}) });
  if (changed) {
    await fillRecords(api, next);
    void loadLegal();
  }
}

const WORKER_STOPPED = 'The simulation worker is stopped, so the campaign will not advance by itself. Start the CNA service in DwemerDistro, or use Step.';
let timer = 0;
let polling = false;
// The worker finishes the phase it is running after a pause, so polling carries on for a little while.
let followUntil = 0;
/** Follows a running campaign at its own pace, and never overlaps two requests. */
function schedule() {
  clearTimeout(timer);
  timer = window.setTimeout(async () => {
    if ((store.view?.campaign.auto_run || Date.now() < followUntil) && !polling && !document.hidden) {
      polling = true;
      const seq = store.view?.campaign.seq;
      try {
        await refresh();
        if (store.view?.campaign.seq !== seq && store.notice === WORKER_STOPPED) set({ notice: null });
      } catch (error) {
        set({ error: describe(error) });
      }
      polling = false;
    }
    schedule();
  }, Math.max(1000, Math.min(5000, store.view?.campaign.speed_ms ?? 1500)));
}
addEventListener('focus', () => {
  if (store.view && !store.busy) refresh().catch((error) => set({ error: describe(error) }));
});

/** Runs a change to the open campaign, then shows the result. */
async function change(label: string, work: (api: Api, id: string) => Promise<unknown>): Promise<boolean> {
  const id = store.view?.campaign.id;
  if (!id) return false;
  const done = await run(label, async (api) => {
    await work(api, id);
    await refresh();
    return true;
  });
  return done === true;
}

export const step = (count = 1) => change('Running phase', (api, id) => api.step(id, count));

export async function control(input: ControlRequest) {
  if (store.notice === WORKER_STOPPED) set({ notice: null });
  await change(input.running ? 'Starting' : 'Pausing', (api, id) => api.control(id, input));
  if (!input.running) followUntil = Date.now() + 15000;
  if (!input.running || !store.api || store.api.demo) return;
  const health = await store.api.health().catch(() => null);
  if (health?.entries.some((e) => e.key === 'worker' && e.ok !== true)) {
    set({ notice: WORKER_STOPPED });
  }
}

export async function takeover(input: TakeoverRequest) {
  const id = store.view?.campaign.id;
  if (!id) return;
  const result = await run('Transferring command', (api) => api.takeover(id, input));
  if (!result) return;
  set({ proposal: null });
  if (result.id !== id) {
    await reloadCampaigns();
    await openCampaign(result.id);
    set({ notice: 'A new branch was opened for your command. The original campaign is unchanged.' });
  } else {
    set({ viewAs: 'auto' });
    await refresh().catch((error) => set({ error: describe(error) }));
    void loadLegal();
  }
}

export async function reloadCampaigns() {
  const campaigns = await run('Loading campaigns', (api) => api.campaigns());
  if (campaigns) set({ campaigns });
}
export async function createCampaign(input: CreateCampaign) {
  const id = await run('Setting up campaign', (api) => api.createCampaign(input));
  if (!id) return;
  await reloadCampaigns();
  await openCampaign(id);
}
export async function branchFrom(checkpointId: string, name: string) {
  const parent = store.view?.campaign.id;
  if (!parent) return;
  const id = await run('Opening branch', (api) => api.branch(parent, checkpointId, name));
  if (!id) return;
  await reloadCampaigns();
  await openCampaign(id);
}
export const saveCheckpoint = (label: string) =>
  change('Saving checkpoint', async (api, id) => {
    await api.saveCheckpoint(id, label);
    const { checkpoints: timeline, turning_points: turningPoints } = await api.timeline(id);
    set({ timeline, turningPoints });
  });
export const sendDirective = (side: Side, role: RoleId, message: string, issueOrder: boolean) =>
  change(issueOrder ? 'Issuing order' : 'Sending signal', async (api, id) => {
    const { applied_directive: order, staff_reactions } = await api.directive(id, side, role, message, issueOrder);
    set({
      applied: order && { side, order },
      ...(issueOrder && !order && !api.demo ? { notice: 'The server did not confirm a binding order. The staff received an ordinary signal.' } : {}),
    });
    // The reactions are usually in the record already, so each message is kept once.
    const messages = [...new Map([...staff_reactions, ...await api.staffMessages(id)].map((m) => [m.id, m])).values()];
    set({ messages: messages.sort((a, b) => a.seq - b.seq || Number(a.id) - Number(b.id)) });
  });

export async function setViewAs(viewAs: Perspective) {
  set({ viewAs, replay: store.replay && { ...store.replay, playing: false } });
  await run('Changing view', async () => {
    snapshots.clear();
    await refresh();
    if (store.replay) await seek(store.replay.index);
  });
}
export const toggleOverlay = (id: OverlayId) => set({ overlays: { ...store.overlays, [id]: !store.overlays[id] } });

// ── Selection and orders ──────────────────────────────────────────────────

const stackAt = (state: GameState | null, hex: string): Unit[] =>
  Object.values(state?.units ?? {}).filter((u) => u.hex === hex && isOnMap(u));

/** Selects a hex, and the unit in it the human is most likely to want. */
export function selectHex(hex: string | null, unitId?: string) {
  const mine = store.view?.campaign.human_side;
  const stack = hex ? stackAt(shownState(store), hex).sort((a, b) =>
    Number(b.side === mine) - Number(a.side === mine) || (b.strength_points ?? 0) - (a.strength_points ?? 0)) : [];
  set({
    hex, box: null, unitId: unitId ?? stack[0]?.id ?? null, joined: new Set(), legal: null, order: null,
    side: hex && innerWidth > 900 ? 'inspector' : store.side,
  });
  void loadLegal();
}

export function selectUnit(id: string, fly = false) {
  const unit = shownState(store)?.units[id];
  if (!unit) return;
  set({ hex: unit.hex, box: null, unitId: id, joined: new Set(), legal: null, order: null, side: 'inspector' });
  if (fly && unit.hex) live.canvas?.flyToHex(unit.hex);
  void loadLegal();
}
/** Opens a holding box, which has no hex of its own to select. */
export const selectBox = (box: string) => set({ box, hex: null, unitId: null, joined: new Set(), legal: null, order: null, side: 'inspector' });
/** Goes to a hex. Supplies off the map name a holding box instead, which opens in the Inspector. */
export function showHex(hex: string) {
  if (!store.map?.byId.has(hex)) return selectBox(hex);
  live.canvas?.flyToHex(hex);
  selectHex(hex);
}
export function toggleJoined(id: string) {
  const joined = new Set(store.joined);
  if (!joined.delete(id)) joined.add(id);
  set({ joined });
}

async function loadLegal() {
  const { api, view, unitId, viewAs } = store;
  const unit = unitId ? view?.state.units[unitId] : undefined;
  if (!api || !view || !unit || !canOrder(store, unit.side, 'frontline', 'logistics', 'rear')) return;
  try {
    const legal = await api.legalActions(view.campaign.id, unit.id, viewAs);
    if (store.unitId === unit.id) set({ legal });
  } catch (error) {
    set({ error: describe(error) });
  }
}

export const arm = (order: ArmedOrder | null) => set({ order });

/** Sends an order; true when the server accepted it. */
export async function submit(command: Command, label: string): Promise<boolean> {
  const done = await change(label, (api, id) => api.submit(id, command));
  if (done) {
    const unit = store.unitId ? store.view?.state.units[store.unitId] : undefined;
    set({ order: null, hex: unit?.hex ?? store.hex, joined: new Set() });
    void loadLegal();
  }
  return done;
}

/** Handles a click on the map: completes the armed order when the hex allows it, otherwise selects. */
export function pickHex(hex: string | null) {
  const { order, legal, unitId, joined } = store;
  if (!order || !hex) return selectHex(hex);
  if (order.type === 'assign_air_mission') {
    return void submit({ ...order, target_hex: hex }, 'Assigning mission');
  }
  if (!unitId) return;
  if (order.type === 'move_unit') {
    const to = legal?.destinations.find((d) => d.hex === hex);
    if (!to?.path) return selectHex(hex);
    return void submit({ type: order.type, unit_id: unitId, path: to.path }, 'Moving unit');
  }
  if (!legal?.targets.some((t) => t.hex === hex && t.command === order.type)) return selectHex(hex);
  void submit(order.type === 'patrol'
    ? { type: order.type, unit_id: unitId, points: 1, target_hex: hex }
    : { type: order.type, unit_ids: [unitId, ...joined], target_hex: hex }, 'Issuing attack order');
}

// ── Replay ────────────────────────────────────────────────────────────────

/** Recent snapshots, so scrubbing back and forth does not repeat requests. */
const snapshots = new Map<string, Promise<ReplaySnapshot>>();
function snapshot(index: number): Promise<ReplaySnapshot> | null {
  const { api, view, timeline, viewAs } = store;
  const point = timeline[index];
  if (!api || !view || !point) return null;
  const key = `${view.campaign.id}:${point.seq}`;
  let found = snapshots.get(key);
  if (!found) {
    found = api.snapshot(view.campaign.id, point.seq, viewAs);
    found.catch(() => snapshots.delete(key));
    snapshots.set(key, found);
    if (snapshots.size > 24) snapshots.delete(snapshots.keys().next().value!);
  }
  return found;
}

export async function seek(index: number) {
  set({ replay: { index, state: store.replay?.state ?? null, stage: store.replay?.stage ?? null, loading: true, playing: store.replay?.playing ?? false }, order: null, legal: null });
  try {
    const found = await snapshot(index);
    if (!found || store.replay?.index !== index) return;
    const { state, ...stage } = found;
    set({ replay: { ...store.replay, state, stage: { ...stage, seq: store.timeline[index]!.seq }, loading: false } });
  } catch (error) {
    set({ error: describe(error), replay: store.replay && { ...store.replay, loading: false, playing: false } });
  }
}
/** Goes to the checkpoint nearest a turning point, and to its hex when it names one. */
export function jumpTo(point: { seq: number; hex?: string }) {
  const off = store.timeline.map((c) => Math.abs(c.seq - point.seq));
  set({ modal: null, aar: null });
  void seek(off.indexOf(Math.min(...off)));
  if (point.hex) showHex(point.hex);
}
export function endReplay() {
  set({ replay: null });
  void loadLegal();
}

/** Moves one checkpoint back or forward. Stepping back from live play opens the latest checkpoint behind it. */
export function stepReplay(by: -1 | 1) {
  const { replay, timeline, view } = store;
  const last = timeline.length - 1;
  const live = (view?.campaign.seq ?? 0) > (timeline[last]?.seq ?? 0) ? last + 1 : last;
  const index = Math.max(0, Math.min(last, (replay?.index ?? live) + by));
  if (replay) set({ replay: { ...replay, playing: false } });
  void seek(index);
}

/** Counts playbacks, so that one paused and restarted between checkpoints does not run twice. */
let playback = 0;
export async function playReplay() {
  if (store.replay?.playing) return set({ replay: { ...store.replay, playing: false } });
  const mine = ++playback;
  await seek(store.replay && store.replay.index < store.timeline.length - 1 ? store.replay.index : 0);
  if (store.replay) set({ replay: { ...store.replay, playing: true } });
  while (mine === playback && store.replay?.playing && store.replay.index < store.timeline.length - 1) {
    const { index } = store.replay;
    await Promise.all([snapshot(index + 1)?.catch(() => null), new Promise((done) => setTimeout(done, REPLAY_MS[store.replaySpeed]))]);
    // The slider may have moved meanwhile; playback then carries on from there.
    if (mine === playback && store.replay?.playing && store.replay.index === index) await seek(index + 1);
  }
  if (mine === playback && store.replay) set({ replay: { ...store.replay, playing: false } });
}
