import type { ComponentChildren } from 'preact';
import { useEffect, useId, useMemo, useState } from 'preact/hooks';
import { num, titled, words } from '../format';
import { isOnMap } from '../map/CounterRenderer';
import type { HexMap, Neighbour } from '../map/HexGeometry';
import { canOrder, submit, useStore } from '../store';
import type { Convoy, GameState, Json, RoleId, Side, Supplies, Trucks } from '../types';
import { SUPPLIES, dumpKind } from './Inspector';
import { itemName } from './Ledgers';
import { Choice, RoleLock, RuleRefs, usePlaceName } from './parts';

// Order forms for the ledgers. The engine checks tonnage, stock and CP; routes, railways and embarkation
// ports are checked only here.

/** The frame around an order: who may give it, and in which phase. The form inside opens only when both hold. */
function Order({ title, rule, side, roles, commands, when, children }: {
  title: string; rule: string; side: Side; roles: RoleId[]; commands: string[]; when: string; children: ComponentChildren;
}) {
  const s = useStore((all) => all);
  return (
    <section class="ledger-order">
      <h3>{title} <RuleRefs code={rule} /></h3>
      {!canOrder(s, side, ...roles) ? <RoleLock side={side} roles={roles} />
        : !commands.some((c) => s.view!.legal_commands.includes(c)) ? <p class="quiet">This order is given in the {when} phase.</p>
          : children}
    </section>
  );
}

interface HexOption { hex: string; label: string }

/** A hex typed, picked from a list, or taken from the map selection. */
function HexField({ label, value, options, onChange }: { label: string; value: string; options: HexOption[]; onChange: (hex: string) => void }) {
  const list = useId();
  const selected = useStore((s) => s.hex);
  return (
    <>
      <label>{label}
        <input class="mono hex-input" required list={list} value={value} placeholder="C4807" autocomplete="off" spellcheck={false} onInput={(e) => onChange(e.currentTarget.value.trim().toUpperCase())} />
        <datalist id={list}>{options.map((o) => <option key={o.hex} value={o.hex}>{o.label}</option>)}</datalist>
      </label>
      {selected && selected !== value && <button type="button" onClick={() => onChange(selected)}>Use {selected}</button>}
    </>
  );
}

/** Whole numbers only; an empty box counts as none. */
const amount = (text: string) => Math.max(0, Math.floor(Number(text) || 0));

const CAIRO = ['E1829', 'E1730', 'E1830', 'E1930', 'E1931'];
const ALEXANDRIA = ['E3613', 'E3714'];
/** Places the rules treat as bottomless supply bases, including Cairo for the Commonwealth (R-026). */
const isBase = (state: GameState, side: Side, hex: string) =>
  ['tunis', 'gabes', 'tripoli', 'tripolitania', 'cairo', 'alexandria'].includes(hex)
  || (side === 'cw' && (CAIRO.includes(hex) || (state.scenario_id === 'scenario:italian-campaign' && ALEXANDRIA.includes(hex))));

// ── Truck convoys ─────────────────────────────────────────────────────────

/** Supply Points one truck of each class lifts (chart 54.2). */
const LIFT: Record<keyof Trucks, Supplies> = {
  light: { ammo: 2, fuel: 50, stores: 6, water: 40 }, medium: { ammo: 4, fuel: 120, stores: 15, water: 100 }, heavy: { ammo: 8, fuel: 250, stores: 30, water: 200 },
};
const NONE: Supplies = { fuel: 0, water: 0, ammo: 0, stores: 0 };
const BASE_CP: Record<string, number> = { rough: 2, delta: 2, mountain: 4, swamp: 4, 'salt-marsh': 4 };

/** CP a convoy pays to enter a hex, as the engine charges it; null where trucks cannot go or would be lost. */
function truckStep({ weather }: GameState, { hex, features }: Neighbour): number | null {
  const road = features.includes('road');
  const track = features.includes('track');
  const storm = weather.affected_sheets.includes(hex.sheet) ? weather.condition : 'normal';
  if (!road && !track) {
    if (hex.terrain === 'sea' || hex.terrain === 'salt-marsh' || features.includes('escarpment')) return null;
    if (hex.terrain === 'delta' && storm === 'rainstorm' && !features.includes('railroad')) return null;
  }
  const base = BASE_CP[hex.terrain] ?? 1;
  let cost = road && storm !== 'rainstorm' ? 0.5 : road || track ? base / 2 : base;
  if (features.includes('wadi') && !road) {
    if (storm === 'rainstorm') return null;
    cost += 1;
  }
  return storm === 'sandstorm' && hex.terrain !== 'delta' ? cost * 2 : cost;
}

/** Every hex a convoy can still reach, with the cheapest way there. Costs come in halves, so each half is one bucket. */
function convoyReach(map: HexMap, state: GameState, start: string, limit: number) {
  const found = new Map<string, { cost: number; from: string | null }>([[start, { cost: 0, from: null }]]);
  const buckets: string[][] = [[start]];
  for (let i = 0; i <= limit * 2; i++) {
    for (const id of buckets[i] ?? []) {
      const hex = map.byId.get(id);
      if (!hex || found.get(id)!.cost * 2 !== i) continue;
      for (const next of map.neighbours(hex)) {
        const step = truckStep(state, next);
        if (step === null) continue;
        const cost = i / 2 + step;
        if (cost > limit || cost >= (found.get(next.hex.id)?.cost ?? Infinity)) continue;
        found.set(next.hex.id, { cost, from: id });
        (buckets[cost * 2] ??= []).push(next.hex.id);
      }
    }
  }
  return found;
}

export function ConvoyOrders({ side, state }: { side: Side; state: GameState }) {
  const place = usePlaceName();
  const [id, setId] = useState('');
  const convoys = Object.values(state.logistics.convoys).filter((c) => c.side === side && c.trucks && c.cargo);
  const convoy = convoys.find((c) => c.id === id) ?? convoys[0];
  return (
    <Order title="Convoy orders" rule="53" side={side} roles={['logistics']} commands={['convoy_load', 'convoy_move', 'convoy_unload']} when="Organisation or Truck Convoys">
      {!convoy ? <p class="quiet">You have no truck convoys.</p> : (
        <>
          <div class="mission-form">
            <label>Convoy
              <select value={convoy.id} onChange={(e) => setId(e.currentTarget.value)}>
                {convoys.map((c) => <option key={c.id} value={c.id}>{place(c.hex) || (/\d/.test(c.hex) ? c.hex : words(c.hex))}: {c.trucks!.light} light, {c.trucks!.medium} medium, {c.trucks!.heavy} heavy</option>)}
              </select>
            </label>
          </div>
          <ConvoyForm key={convoy.id} convoy={convoy} state={state} />
        </>
      )}
    </Order>
  );
}

/** Puts loose trucks on the map as a new convoy. */
export function FormConvoy({ side }: { side: Side }) {
  const busy = useStore((s) => s.busy);
  const map = useStore((s) => s.map);
  const [hex, setHex] = useState('');
  const [trucks, setTrucks] = useState<Trucks>({ light: 0, medium: 0, heavy: 0 });
  return (
    <Order title="Form Truck Convoy" rule="53" side={side} roles={['logistics']} commands={['create_convoy']} when="Organisation or Truck Convoys">
      <form
        class="mission-form"
        onSubmit={async (e) => {
          e.preventDefault();
          if (await submit({ type: 'create_convoy', side, hex, ...trucks }, 'Forming truck convoy')) setTrucks({ light: 0, medium: 0, heavy: 0 });
        }}
      >
        <HexField label="Form at" value={hex} options={[]} onChange={setHex} />
        {(['light', 'medium', 'heavy'] as const).map((size) => (
          <label key={size}>{words(size)} trucks<input type="number" min={0} step={1} value={trucks[size]} onInput={(e) => setTrucks({ ...trucks, [size]: amount(e.currentTarget.value) })} /></label>
        ))}
        <button type="submit" class="primary" disabled={!!busy || !map?.byId.has(hex) || !(trucks.light + trucks.medium + trucks.heavy)}>Form convoy</button>
      </form>
    </Order>
  );
}

type ConvoyAction = 'convoy_load' | 'convoy_move' | 'convoy_unload';

function ConvoyForm({ convoy, state }: { convoy: Convoy; state: GameState }) {
  const s = useStore((all) => all);
  const legal = s.view!.legal_commands;
  const [chosen, setAction] = useState<ConvoyAction | null>(null);
  const action = chosen && legal.includes(chosen) ? chosen : (['convoy_load', 'convoy_move', 'convoy_unload'] as const).find((a) => legal.includes(a))!;
  const trucks = convoy.trucks!;
  const left = (trucks.medium + trucks.heavy > 0 ? 30 : 40) - (convoy.cpa_used ?? 0);
  return (
    <>
      <Choice<ConvoyAction>
        label="Convoy order" value={action} onChange={setAction}
        options={([['convoy_load', 'Load'], ['convoy_move', 'Move'], ['convoy_unload', 'Unload']] as const).map(([id, label]) => ({
          id, label, disabled: !legal.includes(id), title: legal.includes(id) ? undefined : 'Not in this phase',
        }))}
      />
      {action === 'convoy_move' ? <ConvoyMove convoy={convoy} state={state} left={left} /> : <ConvoyCargo key={action} convoy={convoy} state={state} left={left} loading={action === 'convoy_load'} />}
    </>
  );
}

/** Loading from a dump in the convoy's hex, or unloading into one. */
function ConvoyCargo({ convoy, state, left, loading }: { convoy: Convoy; state: GameState; left: number; loading: boolean }) {
  const busy = useStore((s) => !!s.busy);
  const [picked, setPicked] = useState<string | null>(null);
  const [cargo, setCargo] = useState(NONE);
  const dumps = Object.values(state.logistics.dumps).filter((d) => d.hex === convoy.hex && d.side === convoy.side && d.type !== 'dummy');
  // An empty id means the base's own stores when loading, and a new loose dump when unloading.
  const open = !loading || isBase(state, convoy.side, convoy.hex);
  const dumpId = picked ?? (loading && open ? '' : dumps[0]?.id ?? '');
  const dump = dumps.find((d) => d.id === dumpId);
  if (!open && !dumps.length) return <p class="order-note">There is no dump of yours in {convoy.hex} to load from.</p>;
  const carried = convoy.cargo!;
  const limit = (id: keyof Supplies) => (!loading ? carried[id] : dump ? dump[id] ?? 0 : undefined);
  const after = (id: keyof Supplies) => carried[id] + (loading ? cargo[id] : -cargo[id]);
  const used = SUPPLIES.reduce((sum, { id }) => {
    const lift = (Object.keys(LIFT) as (keyof Trucks)[]).reduce((n, kind) => n + convoy.trucks![kind] * LIFT[kind][id], 0);
    return sum + (after(id) > 0 ? after(id) / lift : 0);
  }, 0);
  const cost = state.phase === 'op_organisation' ? 0 : 2;
  const over = loading && used > 1.000001;
  return (
    <form
      class="mission-form"
      onSubmit={async (e) => {
        e.preventDefault();
        const done = await submit({ type: loading ? 'convoy_load' : 'convoy_unload', convoy_id: convoy.id, dump_id: dumpId || (loading ? '' : null), cargo: { ...cargo } }, loading ? 'Loading convoy' : 'Unloading convoy');
        if (done) setCargo(NONE);
      }}
    >
      <label>{loading ? 'Load from' : 'Unload into'}
        <select value={dumpId} onChange={(e) => setPicked(e.currentTarget.value)}>
          {open && <option value="">{loading ? 'Base stores, no limit' : 'New loose dump'}</option>}
          {dumps.map((d) => <option key={d.id} value={d.id}>{dumpKind(d)} ({SUPPLIES.map(({ id, label }) => `${label.toLowerCase()} ${num(d[id])}`).join(', ')})</option>)}
        </select>
      </label>
      {SUPPLIES.map(({ id, label }) => (
        <label key={id}>{label}
          <input type="number" min={0} max={limit(id)} step={1} value={cargo[id] || ''} placeholder="0" onInput={(e) => setCargo({ ...cargo, [id]: amount(e.currentTarget.value) })} />
        </label>
      ))}
      <button type="submit" class="primary" disabled={busy || over || cost > left || !SUPPLIES.some(({ id }) => cargo[id] > 0)}>{loading ? 'Load convoy' : 'Unload convoy'}</button>
      <p class={`order-note${over || cost > left ? ' bad' : ''}`}>
        {cost > left ? 'The convoy has too few CP left this stage.' : `Trucks ${Number.isFinite(used) ? Math.round(used * 100) : 0}% full afterwards${over ? ', which is more than they can lift' : ''}. ${cost ? `Costs ${cost} CP.` : 'Free in this phase.'}${!loading && !dumpId ? ' Outside a major city a loose dump holds only a little ammo and stores, and no fuel or water.' : ''}`}
      </p>
    </form>
  );
}

function ConvoyMove({ convoy, state, left }: { convoy: Convoy; state: GameState; left: number }) {
  const map = useStore((s) => s.map!);
  const busy = useStore((s) => !!s.busy);
  const place = usePlaceName();
  const [to, setTo] = useState('');
  const reach = useMemo(() => convoyReach(map, state, convoy.hex, left), [map, state.weather, convoy.hex, left]);
  if (!map.byId.has(convoy.hex)) return <p class="order-note">This convoy stands in the {words(convoy.hex)} box, which has no map route.</p>;
  const goals = new Map<string, string[]>();
  const add = (hex: string | null, what: string) => {
    if (hex && hex !== convoy.hex && reach.has(hex) && !goals.get(hex)?.includes(what)) goals.set(hex, [...(goals.get(hex) ?? []), what]);
  };
  for (const d of Object.values(state.logistics.dumps)) if (d.side === convoy.side) add(d.hex, 'dump');
  for (const p of Object.values(state.logistics.ports)) if (p.side === convoy.side) add(p.hex, 'port');
  for (const u of Object.values(state.units)) if (u.side === convoy.side && isOnMap(u)) add(u.hex, 'units');
  const options = [...goals].map(([hex, what]) => ({ hex, label: `${[place(hex), ...what].filter(Boolean).join(', ')}, ${reach.get(hex)!.cost} CP` }));

  const end = to === convoy.hex ? undefined : reach.get(to);
  const path: string[] = [];
  for (let at: string | null = end ? to : null; at && at !== convoy.hex; at = reach.get(at)!.from) path.unshift(at);
  // Trucks burn one Fuel Point each for every 5 CP or part of it, first from dumps where they start, then from cargo.
  const { light, medium, heavy } = convoy.trucks!;
  const burn = end && state.rules_options.full_logistics !== false && !isBase(state, convoy.side, convoy.hex) ? Math.ceil(end.cost / 5) * (light + medium + heavy) : 0;
  const fuel = Object.values(state.logistics.dumps).reduce((sum, d) => sum + (d.hex === convoy.hex && d.side === convoy.side ? d.fuel ?? 0 : 0), convoy.cargo!.fuel);
  return (
    <form class="mission-form" onSubmit={(e) => { e.preventDefault(); void submit({ type: 'convoy_move', convoy_id: convoy.id, path }, 'Moving convoy').then((done) => done && setTo('')); }}>
      <HexField label="Destination" value={to} options={options} onChange={setTo} />
      <button type="submit" class="primary" disabled={busy || !end || burn > fuel}>Move convoy</button>
      <p class={`order-note${(to && !end) || burn > fuel ? ' bad' : ''}`}>
        {!to ? `${left} CP left. Destinations in the list are within reach.`
          : !map.byId.has(to) ? 'Enter a map hex, such as C4807.'
            : !end ? to === convoy.hex ? 'The convoy is already there.' : `Out of reach with ${left} CP left.`
              : `${path.length} ${path.length === 1 ? 'hex' : 'hexes'}, ${end.cost} of ${left} CP${burn ? `, burns ${burn} fuel` : ''}${burn > fuel ? ` but only ${num(fuel)} is at hand` : ''}.`}
      </p>
    </form>
  );
}

// ── Railroad ──────────────────────────────────────────────────────────────

const RAIL_LOADS = SUPPLIES.filter(({ id }) => id !== 'water');
/** Tons in one Supply Point (chart of equivalent weights). */
const TONS: Record<keyof Supplies, number> = { ammo: 4, fuel: 1 / 8, stores: 1, water: 0 };

/** The part of the unfinished line already built: the shortest way from the railhead back to the finished network. */
function builtLine(map: HexMap, railhead: string | null | undefined): Set<string> {
  const from = new Map<string, string | null>(railhead ? [[railhead, null]] : []);
  for (const id of from.keys()) {
    const near = map.byId.has(id) ? map.neighbours(map.byId.get(id)!) : [];
    if (near.some((n) => n.features.includes('railroad'))) {
      const line = new Set<string>();
      for (let at: string | null = id; at; at = from.get(at)!) line.add(at);
      return line;
    }
    for (const n of near) if (n.features.includes('unfinished-railroad') && !from.has(n.hex.id)) from.set(n.hex.id, id);
  }
  return new Set();
}

/** Hexes a train can run to along unbroken, finished track. */
function railReach(map: HexMap, state: GameState, side: Side, start: string): string[] {
  const { damaged_hexes, axis_controlled_hexes = [], cw_railhead } = state.logistics.railroad;
  const built = builtLine(map, cw_railhead);
  const runs = (hex: string) => !damaged_hexes.includes(hex) && (side === 'cw' || axis_controlled_hexes.includes(hex));
  if (!runs(start)) return [];
  const found = new Set([start]);
  for (const id of found) {
    const hex = map.byId.get(id);
    if (!hex) continue;
    for (const next of map.neighbours(hex)) {
      const track = next.features.includes('railroad') || (next.features.includes('unfinished-railroad') && built.has(id) && built.has(next.hex.id));
      if (track && runs(next.hex.id)) found.add(next.hex.id);
    }
  }
  found.delete(start);
  return [...found];
}

export function RailOrders({ side, state }: { side: Side; state: GameState }) {
  return (
    <Order title="Send supplies by rail" rule="54.3" side={side} roles={['logistics', 'rear']} commands={['rail_transport']} when="Rail & Pipeline">
      <RailForm side={side} state={state} />
    </Order>
  );
}

function RailForm({ side, state }: { side: Side; state: GameState }) {
  const map = useStore((s) => s.map!);
  const busy = useStore((s) => !!s.busy);
  const place = usePlaceName();
  const [picked, setPicked] = useState('');
  const [to, setTo] = useState('');
  const [load, setLoad] = useState<keyof Supplies>('fuel');
  const [points, setPoints] = useState(0);
  const { railroad, dumps } = state.logistics;
  const lines = useMemo(() => {
    const stocked = Object.values(dumps).filter((d) => d.side === side && d.type !== 'dummy').map((d) => d.hex);
    const bases = [...CAIRO, ...ALEXANDRIA].filter((hex) => isBase(state, side, hex));
    return new Map([...new Set([...bases, ...stocked])].map((hex) => [hex, railReach(map, state, side, hex)] as const).filter(([, reach]) => reach.length));
  }, [map, state, side]);
  const lots = railroad.axis_rolling_stock_lots ?? 0;
  if (side === 'cw' && railroad.cw_water_hauling_stage) return <p class="order-note">The railroad is hauling its own water this stage and carries no supplies. <RuleRefs code="54.34" /></p>;
  if (side === 'axis' && ((railroad.axis_controlled_hexes?.length ?? 0) < 5 || !lots)) return <p class="order-note">The Axis needs five connected rail hexes and rolling stock before trains can run. <RuleRefs code="54.4" /></p>;
  if (!lines.size) return <p class="order-note">You have no supplies standing on a working railroad.</p>;
  const from = lines.has(picked) ? picked : [...lines.keys()][0]!;
  const reach = lines.get(from)!;
  const name = (hex: string) => (place(hex) ? `${place(hex)} (${hex})` : hex);
  const base = isBase(state, side, from);
  const stock = Object.values(dumps).reduce((sum, d) => sum + (d.hex === from && d.side === side ? d[load] ?? 0 : 0), 0);
  const maxTons = side === 'cw' ? 1500 : lots * 300;
  const tons = points * TONS[load];
  const railhead = side === 'cw' ? railroad.cw_railhead : railroad.axis_railhead;
  const options = reach.filter((hex) => hex === railhead || place(hex) || Object.values(dumps).some((d) => d.hex === hex && d.side === side))
    .map((hex) => ({ hex, label: [hex === railhead && 'Railhead', place(hex)].filter(Boolean).join(', ') || 'Dump' }));
  const problem = to && !reach.includes(to) ? `No working line runs from ${name(from)} to ${to}.`
    : tons > maxTons ? `${num(tons)} tons is over the ${num(maxTons)} ton limit.`
      : !base && points > stock ? `Only ${num(stock)} ${load} stands at ${name(from)}.` : null;
  return (
    <form
      class="mission-form"
      onSubmit={(e) => {
        e.preventDefault();
        void submit({ type: 'rail_transport', side, from_hex: from, to_hex: to, supply_type: load, points }, 'Sending train').then((done) => done && setPoints(0));
      }}
    >
      <label>From
        <select value={from} onChange={(e) => setPicked(e.currentTarget.value)}>{[...lines.keys()].map((hex) => <option key={hex} value={hex}>{name(hex)}{isBase(state, side, hex) ? ', no limit' : ''}</option>)}</select>
      </label>
      <HexField label="To" value={to} options={options} onChange={setTo} />
      <label>Supply
        <select value={load} onChange={(e) => setLoad(e.currentTarget.value as keyof Supplies)}>{RAIL_LOADS.map(({ id, label }) => <option key={id} value={id}>{label}</option>)}</select>
      </label>
      <label>Points
        <input type="number" required min={1} max={Math.floor(Math.min(maxTons / TONS[load], base ? Infinity : stock))} step={1} value={points || ''} onInput={(e) => setPoints(amount(e.currentTarget.value))} />
      </label>
      <button type="submit" class="primary" disabled={busy || !to || !points || !!problem}>Send train</button>
      <p class={`order-note${problem ? ' bad' : ''}`}>{problem ?? `${num(tons)} of ${num(maxTons)} tons. Trains never carry water; a working line pipes its own.`} <RuleRefs code="54.32" /></p>
    </form>
  );
}

// ── Production ────────────────────────────────────────────────────────────

interface PoolItem { id: string; label: string; group: string; max: number; per: string | null; left: number | null }
type Row = Record<string, Json>;
const rowsOf = (part: Json | undefined) => ((part as { rows?: Row[] } | undefined)?.rows ?? []);

/** What the side's replacement chart offers this turn, less what has been drawn already. */
function poolItems(table: Record<string, Json>, side: Side, state: GameState): PoolItem[] {
  const used = state.logistics.production[side].lifetime_used;
  const parts: [group: string, part: Json | undefined][] = side === 'cw' ? [['Commonwealth', table.chart]] : [['Trucks', table.trucks], ['German', table.german], ['Italian', table.italian]];
  const barred = (table.italian as { no_replacements_for?: string[] } | undefined)?.no_replacements_for ?? [];
  const seen = new Set(barred);
  return parts.flatMap(([group, part]) => rowsOf(part).flatMap((row): PoolItem[] => {
    const id = String(row.item);
    // The engine draws a name shared by both nations from the German chart, so it is offered once.
    if (seen.has(id)) return [];
    seen.add(id);
    const started = ((row.periods as Row[] | undefined) ?? [row]).filter((p) => state.turn >= Number(p.from_turn ?? 1));
    const now = started.find((p) => state.turn <= Number(p.to_turn ?? Infinity));
    if (!now) return [];
    const totals = typeof row.total === 'number' ? [row.total] : started.map((p) => p.total);
    const left = totals.every((t) => typeof t === 'number') ? totals.reduce((a, b) => a + b, 0) - Number(used[id] ?? 0) : null;
    const max = Math.min(Number(now.max ?? Infinity), left ?? Infinity);
    return max > 0 ? [{ id, label: group === 'Trucks' ? `${words(id)} trucks` : itemName(id), group, max, left, per: typeof now.max === 'number' ? `${now.max} a ${String(now.max_per ?? 'turn')}` : null }] : [];
  }));
}

export function ProductionOrders({ side, state }: { side: Side; state: GameState }) {
  return (
    <Order title="Order replacements" rule={side === 'cw' ? '20.78' : '20.66'} side={side} roles={['logistics', 'rear']} commands={['plan_production']} when="Organisation">
      <ProductionForm side={side} state={state} />
    </Order>
  );
}

function ProductionForm({ side, state }: { side: Side; state: GameState }) {
  const api = useStore((s) => s.api!);
  const busy = useStore((s) => !!s.busy);
  const [table, setTable] = useState<Record<string, Json> | string | null>(null);
  const [picked, setPicked] = useState('');
  const [count, setCount] = useState(1);
  useEffect(() => {
    let current = true;
    api.tableData(side === 'cw' ? 'cw-production' : 'axis-replacement-pool').then((data) => current && setTable(data.table), (error: Error) => current && setTable(error.message));
    return () => void (current = false);
  }, [side]);
  if (!table) return <p class="quiet">Loading the replacement chart…</p>;
  if (typeof table === 'string') return <p class="bad">{table}</p>;
  const items = poolItems(table, side, state);
  const item = items.find((x) => x.id === picked) ?? items[0];
  if (!item) return <p class="order-note">The chart offers nothing this turn.</p>;
  return (
    <form class="mission-form" onSubmit={(e) => { e.preventDefault(); void submit({ type: 'plan_production', side, orders: { [item.id]: count } }, 'Ordering replacements').then((done) => done && setCount(1)); }}>
      <label>Item
        <select value={item.id} onChange={(e) => { setPicked(e.currentTarget.value); setCount(1); }}>
          {[...new Set(items.map((x) => x.group))].map((group) => (
            <optgroup key={group} label={group}>{items.filter((x) => x.group === group).map((x) => <option key={x.id} value={x.id}>{x.label}</option>)}</optgroup>
          ))}
        </select>
      </label>
      <label>Quantity
        <input type="number" required min={1} max={Number.isFinite(item.max) ? item.max : undefined} step={1} value={count || ''} onInput={(e) => setCount(amount(e.currentTarget.value))} />
      </label>
      <button type="submit" class="primary" disabled={busy || !count || count > item.max}>Order</button>
      <p class="order-note">{[item.left !== null && `${num(item.left)} left for the campaign`, item.per && `the chart allows ${item.per}`, `arrives GT ${state.turn + (side === 'cw' ? 4 : 2)}`].filter(Boolean).join(', ')}.</p>
    </form>
  );
}

// ── Commonwealth fleet ────────────────────────────────────────────────────

export function FleetOrders({ state }: { state: GameState }) {
  const [mode, setMode] = useState<'bombard' | 'transport'>('bombard');
  return (
    <Order title="Fleet orders" rule="30" side="cw" roles={['rear', 'logistics']} commands={['cw_fleet_action']} when="Commonwealth Fleet or Truck Convoys">
      <Choice<'bombard' | 'transport'> label="Fleet order" value={mode} onChange={setMode} options={[{ id: 'bombard', label: 'Bombard the coast' }, { id: 'transport', label: 'Carry troops' }]} />
      {mode === 'bombard' ? <Bombard state={state} /> : <SeaTransport state={state} />}
    </Order>
  );
}

const toggled = (all: string[], id: string) => (all.includes(id) ? all.filter((x) => x !== id) : [...all, id]);

function Bombard({ state }: { state: GameState }) {
  const map = useStore((s) => s.map!);
  const busy = useStore((s) => !!s.busy);
  const place = usePlaceName();
  const [picked, setPicked] = useState<string[]>([]);
  const [target, setTarget] = useState('');
  const fleet = Object.entries((state.logistics.shipping.cw_fleet_status ?? {}) as Record<string, Row>).map(([id, ship]) => {
    const guns = Number(ship.guns ?? 0);
    const full = Number(ship.max_guns ?? 0);
    const unfit = ship.status === 'sunk' ? 'Sunk' : guns < full / 2 || !guns ? 'Too few guns' : Number(ship.stages_at_sea ?? 0) >= 3 ? 'Must return to port' : null;
    return { id, guns, full, unfit };
  });
  if (!fleet.length) return <p class="order-note">No ships have joined the fleet.</p>;
  const hex = map.byId.get(target);
  // The fleet sails no farther west than column 29 of Map B (R-019).
  const far = (id: string) => { const h = map.byId.get(id); return !h || h.sheet === 'A' || h.sheet === 'M' || (h.sheet === 'B' && h.col < 29); };
  const seen = [...new Set(Object.values(state.units).filter((u) => u.side === 'axis' && isOnMap(u) && !far(u.hex!) && map.byId.get(u.hex!)!.coastal).map((u) => u.hex!))].sort();
  // Inland only ships of four guns or more bear, at half strength.
  const inland = !!hex && !hex.coastal;
  const firing = fleet.filter((x) => picked.includes(x.id) && !x.unfit);
  const barrage = firing.reduce((sum, x) => sum + (!inland ? x.guns : x.full >= 4 ? Math.floor(x.guns / 2) : 0), 0);
  const problem = !target ? null : !hex ? 'Enter a map hex, such as C4321.' : far(target) ? 'The fleet cannot sail that far from Alexandria.' : firing.length && !barrage ? 'These ships cannot reach inland.' : null;
  return (
    <form class="mission-form" onSubmit={(e) => { e.preventDefault(); void submit({ type: 'cw_fleet_action', side: 'cw', mode: 'bombard', ships: firing.map((x) => x.id), target_hex: target }, 'Ordering bombardment').then((done) => done && setPicked([])); }}>
      <fieldset>
        <legend>Ships</legend>
        {fleet.map((x) => (
          <label key={x.id} class="check" title={x.unfit ?? undefined}><input type="checkbox" disabled={!!x.unfit} checked={picked.includes(x.id) && !x.unfit} onChange={() => setPicked((all) => toggled(all, x.id))} />{words(x.id)} <span class="quiet">{x.unfit ?? `${x.guns} ${x.guns === 1 ? 'gun' : 'guns'}`}</span></label>
        ))}
      </fieldset>
      <HexField label="Target" value={target} options={seen.map((id) => ({ hex: id, label: `Axis units${place(id) ? `, ${place(id)}` : ''}` }))} onChange={setTarget} />
      <button type="submit" class="primary" disabled={busy || !hex || !!problem || !barrage}>Bombard</button>
      <p class={`order-note${problem ? ' bad' : ''}`}>{problem ?? `${barrage} barrage ${barrage === 1 ? 'point' : 'points'}${inland ? ' at half strength inland' : ''}. Ships then return to Alexandria.`} <RuleRefs code="30.2" /></p>
    </form>
  );
}

function SeaTransport({ state }: { state: GameState }) {
  const busy = useStore((s) => !!s.busy);
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [picked, setPicked] = useState<string[]>([]);
  // Damaged ports below two-thirds of their full level take no troops.
  const ports = Object.values(state.logistics.ports).filter((p) => p.side === 'cw' && p.efficiency >= Math.ceil((p.max_level * 2) / 3));
  if (ports.length < 2) return <p class="order-note">Troops need two Commonwealth ports at two-thirds efficiency or better. <RuleRefs code="30.5" /></p>;
  const origin = ports.find((p) => p.place_id === from);
  const goal = ports.find((p) => p.place_id === to && p.place_id !== from);
  const units = origin ? Object.values(state.units).filter((u) => u.side === 'cw' && u.hex === origin.hex && isOnMap(u)) : [];
  const aboard = units.filter((u) => picked.includes(u.id) && u.cpa_used === 0);
  const limit = origin && goal ? Math.min(origin.sp_out ?? 5, goal.sp_in ?? 1) : null;
  const over = limit !== null && aboard.length > limit;
  const select = (label: string, value: string, onChange: (id: string) => void, list: typeof ports) => (
    <label>{label}
      <select required value={value} onChange={(e) => onChange(e.currentTarget.value)}><option value="">Choose a port</option>{list.map((p) => <option key={p.place_id} value={p.place_id}>{titled(p.place_id)}</option>)}</select>
    </label>
  );
  return (
    <form class="mission-form" onSubmit={(e) => { e.preventDefault(); void submit({ type: 'cw_fleet_action', side: 'cw', mode: 'transport', from_port: from, to_port: to, unit_ids: aboard.map((u) => u.id) }, 'Embarking troops').then((done) => done && setPicked([])); }}>
      {select('From', from, (id) => { setFrom(id); setPicked([]); if (id === to) setTo(''); }, ports)}
      {select('To', to, setTo, ports.filter((p) => p.place_id !== from))}
      {origin && (
        <fieldset>
          <legend>Units in port</legend>
          {!units.length && <p class="quiet">No units stand in this port.</p>}
          {units.map((u) => (
            <label key={u.id} class="check"><input type="checkbox" disabled={u.cpa_used !== 0} checked={picked.includes(u.id) && u.cpa_used === 0} onChange={() => setPicked((all) => toggled(all, u.id))} />{u.name}{u.cpa_used !== 0 && <span class="quiet"> already moved</span>}</label>
          ))}
        </fieldset>
      )}
      <button type="submit" class="primary" disabled={busy || !goal || !aboard.length || over}>Embark</button>
      <p class={`order-note${over ? ' bad' : ''}`}>{limit === null ? 'Units must not have moved this stage.' : `${aboard.length} of ${limit} units this route can take. Each landing cuts the port’s supply tonnage by 10%.`} <RuleRefs code="30.5" /></p>
    </form>
  );
}
