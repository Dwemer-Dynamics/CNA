import { useState } from 'preact/hooks';
import { aircraftName, num, phaseLabel, shortDate, signed, words } from '../format';
import { isOnMap } from '../map/CounterRenderer';
import { oppositeSide, type Hex, type HexMap } from '../map/HexGeometry';
import { FEATURE_LABEL, NATION_NAME, SIDE_NAME, TERRAIN } from '../map/Palette';
import { arm, canOrder, fogSide, live, selectBox, selectUnit, set, showHex, shownState, submit, toggleJoined, useStore, type ArmedOrder } from '../store';
import type { Convoy, Dump, GameState, HexsideFeature, Port, Side, SideName, Supplies, Unit } from '../types';
import { boxContents } from './HoldingBoxes';
import { CounterPreview, Gauge, HexLink, RoleLock, RuleRefs, SideTag, UnitSymbol } from './parts';

export const SUPPLIES: { id: keyof Supplies; label: string }[] = [
  { id: 'fuel', label: 'Fuel' }, { id: 'water', label: 'Water' }, { id: 'ammo', label: 'Ammo' }, { id: 'stores', label: 'Stores' },
];

export function Inspector() {
  const s = useStore((all) => all);
  const state = shownState(s);
  const hex = s.hex ? s.map?.byId.get(s.hex) : undefined;
  const unit = s.unitId ? state?.units[s.unitId] : undefined;
  if (state && s.box) return <BoxFile state={state} id={s.box} />;
  if (!state || !s.map) return <p class="empty">Open a campaign to read the theater situation.</p>;
  if (!hex && !unit) return <Sitrep state={state} map={s.map} />;
  const stack = hex ? Object.values(state.units).filter((u) => u.hex === hex.id && isOnMap(u)) : [];
  const mine = s.view!.campaign.human_side;
  stack.sort((a, b) => Number(b.side === mine) - Number(a.side === mine) || a.side.localeCompare(b.side)
    || (b.strength_points ?? -1) - (a.strength_points ?? -1) || a.name.localeCompare(b.name));
  return (
    <>
      {hex && <HexFile map={s.map} hex={hex} state={state} />}
      {unit && <UnitFile unit={unit} />}
      {hex && (
        <section>
          <h3>Forces in hex <span class="count">{stack.length}</span></h3>
          {!stack.length && <p class="quiet">No known units.</p>}
          <ul class="stack">
            {stack.map((u) => (
              <li key={u.id} class={u.id === unit?.id ? 'selected' : ''}>
                <StackUnit unit={u} onClick={() => selectUnit(u.id)} />
                {unit && u.id !== unit.id && u.side === unit.side && canOrder(s, u.side, 'frontline') && !!s.legal?.targets.length && (
                  <label class="join"><input type="checkbox" checked={s.joined.has(u.id)} onChange={() => toggleJoined(u.id)} />Join attack</label>
                )}
              </li>
            ))}
          </ul>
        </section>
      )}
    </>
  );
}

const JUMPS = ['Tobruk', 'Bardia', 'Sollum', 'Sidi Barrani', 'Mersa Matruh', 'El Alamein'];

/** The whole theater on one sheet, shown while nothing is selected. */
function Sitrep({ state, map }: { state: GameState; map: HexMap }) {
  const fog = useStore(fogSide);
  const { logistics, air, victory, rules_options } = state;
  const active = Object.values(state.units).filter((u) => isOnMap(u) || (u.status === 'active' && u.off_map_box));
  const of = <T extends { side: Side }>(items: T[], side: Side) => items.filter((x) => x.side === side);
  // Strengths hidden by fog are left out of the sum, which then reads as a minimum.
  const strength = (side: Side) => {
    const units = of(active, side);
    const known = units.filter((u) => u.strength_points !== null);
    if (units.length && !known.length) return '?';
    return num(known.reduce((sum, u) => sum + u.strength_points!, 0)) + (known.length < units.length ? '+' : '');
  };
  const squadrons = Object.values(air.squadrons);
  const ledger: [label: string, value: (side: Side) => string][] = [
    ['Active units', (side) => num(of(active, side).length)],
    ['Total TOE SP', strength],
    ['Ready air squadrons', (side) => num(of(squadrons, side).filter((q) => q.ready > 0).length)],
    ['Supply dumps', (side) => num(of(Object.values(logistics.dumps), side).length)],
    ['Truck convoys', (side) => num(of(Object.values(logistics.convoys), side).length)],
    ['Victory points', (side) => num(side === 'axis' ? victory.axis_vp : victory.cw_vp)],
  ];
  const alerts: [label: string, hint: string, units: Unit[]][] = [
    ['Low fuel', 'Motorised units at a quarter of their fuel or less', active.filter((u) => u.motorized && u.supplies && (u.supply_caps?.fuel ?? 0) > 0 && u.supplies.fuel <= u.supply_caps!.fuel * 0.25)],
    ['Dehydrated', 'Units short of water for a stage or more', active.filter((u) => (u.water_shortage_stages ?? 0) > 0)],
    ['Disorganized ≤ −10', 'Units at cohesion −10 or worse', active.filter((u) => (u.cohesion ?? 0) <= -10)],
    ...(rules_options.pasta_rule ? [['§52.6 Pasta water', 'Italian units without water to cook their pasta', active.filter((u) => u.nation === 'it' && u.pasta_fed === false)] as [string, string, Unit[]]] : []),
  ];
  const place = (name: string) => map.places.find((p) => p.name === name) ?? map.places.find((p) => p.name.toLowerCase().includes(name.toLowerCase()));
  const rommel = state.units['unit:de:rommel'];
  return (
    <section class="sitrep">
      <header>
        <h2><span>[SITREP]</span> Theater Situation Summary</h2>
        <p>GT {state.turn}/{state.opstage} · {shortDate(state.turn)} · {phaseLabel(state.phase)}</p>
      </header>
      <table class="force-ledger">
        <thead><tr><th>Force ledger</th><th class="n axis">Axis</th><th class="n cw">Commonwealth</th></tr></thead>
        <tbody>
          {ledger.map(([label, value]) => <tr key={label}><th scope="row">{label}</th><td class="n">{value('axis')}</td><td class="n">{value('cw')}</td></tr>)}
          <tr><th scope="row">Victory track</th><td class="track" colSpan={2}>{victory.level ?? words(victory.status)}</td></tr>
        </tbody>
      </table>
      <div>
        <h3>Logistics &amp; supply alerts</h3>
        <dl class="alert-strip">
          {alerts.map(([label, hint, units]) => (
            <div key={label} class={units.length ? 'short' : ''} title={hint}>
              <dt>{label}</dt><dd>{units.length}</dd>
              <small>Axis {of(units, 'axis').length} · CW {of(units, 'cw').length}</small>
            </div>
          ))}
        </dl>
      </div>
      <div>
        <h3>Go to</h3>
        <div class="jumps">
          {JUMPS.map((name) => {
            const at = place(name)?.hex;
            return <button type="button" key={name} disabled={!at} title={at ? `Show ${at} on the map` : 'Not named on this map'} onClick={() => showHex(at!)}>{name}</button>;
          })}
          <button type="button" title="Open the Malta holding box" onClick={() => { const at = place('Malta')?.hex; if (at) live.canvas?.flyToHex(at); selectBox('malta'); }}>Malta</button>
          {rommel && isOnMap(rommel) && <button type="button" class="primary" onClick={() => selectUnit(rommel.id, true)}>Rommel HQ</button>}
        </div>
      </div>
      {fog && <p class="quiet">{SIDE_NAME[fog]} view. Enemy figures count only what is known.</p>}
      <p class="quiet">Select a hex or counter to open its dossier. Drag to pan, scroll to zoom, and press Home for the whole theater.</p>
    </section>
  );
}

const StackUnit = ({ unit: u, onClick }: { unit: Unit; onClick: () => void }) => (
  <button type="button" onClick={onClick}>
    <UnitSymbol unit={u} />
    <span class="stack-name">{u.name}<small>{NATION_NAME[u.nation]} {words(u.echelon).toLowerCase()}</small></span>
    <span class="mono">{num(u.strength_points)}<small>TOE</small></span>
  </button>
);

/** A holding box: the bases, supplies and forces of a place with no single hex of its own. */
function BoxFile({ state, id }: { state: GameState; id: string }) {
  const { box, units, facilities, squadrons, ports, dumps, convoys } = boxContents(state, id);
  const map = useStore((s) => s.map!);
  units.sort((a, b) => a.side.localeCompare(b.side) || (b.strength_points ?? -1) - (a.strength_points ?? -1) || a.name.localeCompare(b.name));
  return (
    <>
      <section class="hex-file">
        <header>
          <h2>{box.name}</h2>
          <p>{box.hexes.some((h) => map.byId.has(h)) ? 'Holding box on the map' : 'Off-map holding box'}</p>
        </header>
        <ul class="works">
          {ports.map((p) => <PortLine key={p.place_id} port={p} name={`${words(p.place_id)} port`} />)}
          {facilities.map((f) => (
            <li key={f.id}>
              <SideTag side={f.side} /><b>{f.name}</b> {words(f.kind).toLowerCase()}, capacity {num(f.max_capacity)}{f.damage ? `, damage ${f.damage}` : ''}
              {squadrons.filter((q) => q.facility_id === f.id).map((q) => (
                <span key={q.id} class="squadron">{aircraftName(q.aircraft_type)}<span class="mono">{num(q.ready)} ready{q.damaged ? `, ${q.damaged} damaged` : ''}</span></span>
              ))}
            </li>
          ))}
        </ul>
        <Depots dumps={dumps} convoys={convoys} />
      </section>
      <section>
        <h3>Forces here <span class="count">{units.length}</span></h3>
        {!units.length && <p class="quiet">No known units.</p>}
        <ul class="stack">{units.map((u) => <li key={u.id}><StackUnit unit={u} onClick={() => selectUnit(u.id, true)} /></li>)}</ul>
      </section>
    </>
  );
}

const PortLine = ({ port: p, name }: { port: Port; name: string }) => (
  <li><SideTag side={p.side} /><b>{name}</b> efficiency {p.efficiency} of {p.max_level}{p.damage ? `, damage ${p.damage}` : ''}{p.mined ? ', mined' : ''}</li>
);

const COMPASS: SideName[] = ['NW', 'NE', 'E', 'SE', 'SW', 'W'];

function HexFile({ map, hex, state }: { map: HexMap; hex: Hex; state: GameState }) {
  const features = new Map<HexsideFeature, string[]>();
  for (const edge of map.edgesOf(hex.id)) {
    const side = edge.a === hex ? edge.side : oppositeSide(edge.side);
    for (const f of edge.features) {
      const uphill = /escarpment|slope/.test(f) && edge.up ? (edge.up === hex.id ? ' (down)' : ' (up)') : '';
      features.set(f, [...(features.get(f) ?? []), side + uphill]);
    }
  }
  const { logistics, air, markers } = state;
  const at = <T extends { hex: string | null }>(items: Record<string, T>) => Object.values(items).filter((item) => item.hex === hex.id);
  const fort = markers.fortifications[hex.id];
  const mines = markers.minefields[hex.id];
  const { cw_railhead, axis_railhead } = logistics.railroad;
  return (
    <section class="hex-file">
      <header>
        <h2><span class="mono">{hex.id}</span>{hex.places[0]?.name ?? TERRAIN[hex.terrain].label}</h2>
        <p>{[
          hex.places.length ? TERRAIN[hex.terrain].label : null, hex.settlement && hex.settlement !== hex.terrain && words(hex.settlement), hex.coastal ? 'Coastal' : null, hex.country && words(hex.country),
        ].filter(Boolean).join(' · ')}</p>
      </header>
      {features.size > 0 && (
        <dl class="hexsides">
          {[...features].map(([f, sides]) => (
            <div key={f}><dt class={f}>{FEATURE_LABEL[f]}</dt><dd class="mono">{sides.sort((a, b) => COMPASS.indexOf(a.split(' ')[0] as SideName) - COMPASS.indexOf(b.split(' ')[0] as SideName)).join('  ')}</dd></div>
          ))}
        </dl>
      )}
      <ul class="works">
        {at(logistics.ports).map((p) => <PortLine key={p.place_id} port={p} name="Port" />)}
        {at(air.facilities).map((f) => (
          <li key={f.id}><SideTag side={f.side} /><b>{f.name}</b> {words(f.kind).toLowerCase()}, capacity {num(f.max_capacity)}{f.damage ? `, damage ${f.damage}` : ''}</li>
        ))}
        {fort && <li><SideTag side={fort.side} /><b>Fortification</b> level {fort.level}</li>}
        {mines && <li><SideTag side={mines.side} /><b>Minefield</b> {mines.dummy ? 'dummy' : `${num(mines.points)} ${mines.points === 1 ? 'point' : 'points'}`}</li>}
        {cw_railhead === hex.id && <li><SideTag side="cw" /><b>Railhead</b></li>}
        {axis_railhead === hex.id && <li><SideTag side="axis" /><b>Railhead</b></li>}
        {logistics.railroad.damaged_hexes.includes(hex.id) && <li><b class="bad">Railroad cut</b></li>}
        {logistics.pipeline.end_hex === hex.id && <li><SideTag side="cw" /><b>Water pipeline ends here</b></li>}
        {logistics.wells[hex.id] && <li><b>Well</b> {words(logistics.wells[hex.id]!.status).toLowerCase()}</li>}
      </ul>
      <Depots dumps={at(logistics.dumps)} convoys={at(logistics.convoys)} />
    </section>
  );
}

function Depots({ dumps, convoys }: { dumps: Dump[]; convoys: Convoy[] }) {
  return (
    <>
      {dumps.map((d) => (
        <div class="depot" key={d.id}>
          <h4><SideTag side={d.side} /> {dumpKind(d)}</h4>
          {d.type !== 'dummy' && SUPPLIES.map(({ id, label }) => <Gauge key={id} label={label} value={d[id]} max={undefined} />)}
        </div>
      ))}
      {convoys.map((c) => (
        <div class="depot" key={c.id}>
          <h4><SideTag side={c.side} /> Truck convoy</h4>
          <p class="mono">{c.trucks ? `${c.trucks.light} light, ${c.trucks.medium} medium, ${c.trucks.heavy} heavy` : 'Trucks unknown'}</p>
          {c.cargo && SUPPLIES.map(({ id, label }) => <Gauge key={id} label={label} value={c.cargo![id]} max={undefined} />)}
        </div>
      ))}
    </>
  );
}

export const dumpKind = (d: Dump) =>
  d.type === 'unknown' ? 'Dump, contents unknown' : d.type === 'dummy' ? 'Dummy dump' : d.type === 'loose' ? 'Loose supplies' : d.constructed ? 'Supply dump' : 'Dump under construction';

/** Cohesion from 0 to −26, marked where the unit surrenders if assaulted and where it surrenders outright. */
function CohesionTrack({ value }: { value: number | null }) {
  const level = value === null ? 0 : Math.min(26, Math.max(0, -value));
  const state = value === null ? 'Not known' : level >= 26 ? 'Surrenders when approached' : level >= 17 ? 'Surrenders if assaulted' : level >= 10 ? 'Badly disorganized' : level > 0 ? 'Disorganized' : 'In good order';
  return (
    <div class={`cohesion${value === null ? ' unknown' : level >= 17 ? ' broken' : level >= 10 ? ' shaken' : ''}`}>
      <p><b>Cohesion</b> <span class="mono">{signed(value)}</span> <span>{state}</span> <RuleRefs code="6.26, 15.88" /></p>
      <div class="cohesion-bar" role="img" aria-label={`Cohesion ${value ?? 'not known'}. Surrender thresholds at −17 and −26.`}>
        <i style={{ width: `${(level / 26) * 100}%` }} />
        <span class="mark" style={{ left: `${(17 / 26) * 100}%` }} /><span class="mark" style={{ left: '100%' }} />
      </div>
      <div class="cohesion-scale mono" aria-hidden="true"><span>0</span><span style={{ left: `${(17 / 26) * 100}%` }}>−17</span><span>−26</span></div>
    </div>
  );
}

function UnitFile({ unit: u }: { unit: Unit }) {
  const pasta = useStore((s) => shownState(s)?.rules_options.pasta_rule ?? false);
  const remaining = u.cpa_base === null || u.cpa_used === null ? null : u.cpa_base - u.cpa_used;
  const status = [
    !isOnMap(u) && u.status !== 'active' && words(u.status),
    u.off_map_box && words(u.off_map_box),
    u.arrives && u.hex === null && `Arrives GT ${u.arrives.game_turn}/${u.arrives.opstage} (${shortDate(u.arrives.game_turn)})`,
    u.moved_this_stage && 'Moved this stage', u.fought_this_stage && 'Fought this stage',
    (u.entrenchment ?? 0) > 0 && `Entrenched, level ${u.entrenchment}`,
  ].filter(Boolean);
  return (
    <section class={`unit-file ${u.nation}`}>
      <header>
        <CounterPreview unit={u} />
        <div>
          <span class="dossier">Unit dossier</span>
          <h2>{u.name}</h2>
          <p>{NATION_NAME[u.nation]} {words(u.unit_type).toLowerCase().replace(/^hq$/, 'HQ')} {words(u.echelon).toLowerCase()}, {u.motorized ? 'motorised' : 'on foot'}{u.hex && <> at <HexLink hex={u.hex} /></>}</p>
        </div>
      </header>
      {status.length > 0 && <p class="status">{status.join(' · ')}</p>}
      {u.intel_level && u.strength_points === null && <p class="status">Enemy unit. Only its presence is known.</p>}
      <dl class="figures">
        <div><dt>TOE strength</dt><dd>{num(u.strength_points)}</dd></div>
        <div title="Capability Points left this Operations Stage"><dt>CP left</dt><dd>{num(remaining)}<small>/{num(u.cpa_base)}</small></dd></div>
        <div><dt>Morale</dt><dd>{signed(u.basic_morale)}</dd></div>
        <div title="Breakdown Adjustment Rating"><dt>BAR</dt><dd>{u.bar ?? '?'}</dd></div>
      </dl>
      {(u.cpa_excess ?? 0) > 0 && <p class="status bad">{num(u.cpa_excess)} CP over the allowance; cohesion suffers. <RuleRefs code="6.2" /></p>}
      <CohesionTrack value={u.cohesion} />
      <UnitOrders unit={u} />
      {u.supplies && (
        <div class="gauges">
          <h4>Supplies held</h4>
          {SUPPLIES.map(({ id, label }) => <Gauge key={id} label={label} value={u.supplies![id]} max={u.supply_caps?.[id]} />)}
        </div>
      )}
      {pasta && u.nation === 'it' && (
        <p class={`pasta ${u.pasta_fed === null ? '' : u.pasta_fed ? 'met' : 'short'}`}>
          <RuleRefs code="52.6" /><b>Pasta water</b><span>{u.pasta_fed === null ? 'Not recorded' : u.pasta_fed ? 'Ration cooked' : 'No water to cook'}</span>
        </p>
      )}
      <ul class="needs">
        {(u.water_shortage_stages ?? 0) > 0 && <li class="bad">Short of water for {u.water_shortage_stages} {u.water_shortage_stages === 1 ? 'stage' : 'stages'} <RuleRefs code="52.6" /></li>}
      </ul>
      {u.toe.length > 0 && (
        <table class="toe">
          <thead><tr><th>Equipment (TOE)</th><th class="n">Now</th><th class="n">Full</th></tr></thead>
          <tbody>{u.toe.map((line) => (
            <tr key={line.weapon}><td>{words(line.weapon.split(':').pop()!)}</td><td class={`n${line.current < line.max ? ' bad' : ''}`}>{line.current}</td><td class="n">{line.max}</td></tr>
          ))}</tbody>
        </table>
      )}
      <Ratings unit={u} />
      {u.trucks_assigned && (
        <p class="trucks">Trucks <span class="mono">{u.trucks_assigned.light}</span> light, <span class="mono">{u.trucks_assigned.medium}</span> medium, <span class="mono">{u.trucks_assigned.heavy}</span> heavy</p>
      )}
    </section>
  );
}

const RATINGS: [id: string, label: string][] = [
  ['barrage', 'Barrage'], ['anti_armour', 'Anti-armour'], ['close_assault_offence', 'Assault'], ['close_assault_defence', 'Defence'],
  ['armour_protection', 'Armour'], ['vulnerability', 'Vulnerability'], ['fuel_rate', 'Fuel rate'],
];

function Ratings({ unit }: { unit: Unit }) {
  if (unit.strength_points === null || !unit.ratings) return null;
  return (
    <dl class="ratings">
      {RATINGS.map(([id, label]) => {
        const value = unit.ratings[id];
        return typeof value === 'number' ? <div key={id}><dt>{label}</dt><dd>{num(value)}</dd></div> : null;
      })}
    </dl>
  );
}

const MAP_ORDERS: { type: Exclude<ArmedOrder['type'], 'assign_air_mission'>; label: string }[] = [
  { type: 'move_unit', label: 'Move' },
  { type: 'attack_barrage', label: 'Barrage' },
  { type: 'attack_anti_armor', label: 'Anti-armour' },
  { type: 'attack_close_assault', label: 'Close assault' },
  { type: 'patrol', label: 'Patrol' },
];

/** Buttons for the orders this unit can take now, with the reason when it can take none. */
function UnitOrders({ unit: u }: { unit: Unit }) {
  const s = useStore((all) => all);
  const [dumping, setDumping] = useState(false);
  const { campaign, legal_commands, state } = s.view!;
  if (s.replay) return <p class="quiet">Return to live play to give orders.</p>;
  if (campaign.mode === 'spectator' || campaign.human_side !== u.side) {
    if (campaign.mode === 'player' || (campaign.human_side && campaign.human_side !== u.side)) return null;
    return (
      <p class="order-note">AI staff commands this unit.{' '}
        <button type="button" class="link" onClick={() => set({ side: 'command', proposal: { mode: 'takeover', side: u.side, roles: ['frontline'] } })}>Take over {SIDE_NAME[u.side]} Frontline</button>
      </p>
    );
  }
  const front = canOrder(s, u.side, 'frontline');
  const supply = canOrder(s, u.side, 'logistics');
  if (!front && !supply) return <RoleLock side={u.side} roles={['frontline', 'logistics']} />;
  const { legal } = s;
  if (!legal) return <p class="quiet">Checking legal orders…</p>;
  const allowed = (type: string) => (legal.commands ?? legal_commands).includes(type) && legal_commands.includes(type);
  const open = front ? MAP_ORDERS.filter(({ type }) => allowed(type) || (type !== 'patrol' && legal_commands.includes(type))) : [];
  const count = (type: string) => (type === 'move_unit' ? legal.destinations.length : legal.targets.filter((t) => t.command === type).length);
  const reserve = front && allowed('designate_reserve');
  const dump = supply && allowed('create_dump') && u.hex;
  return (
    <div class="unit-orders">
      {!open.length && !reserve && !dump && <p class="order-note">{phaseLabel(state.phase)} offers this unit no orders.</p>}
      <div class="order-buttons">
        {open.map(({ type, label }) => (
          <button
            type="button" key={type} aria-pressed={s.order?.type === type} disabled={!!s.busy || !allowed(type) || !count(type)}
            title={count(type) ? undefined : type === 'move_unit' ? 'No hex can be reached' : 'No target in range'}
            onClick={() => arm(s.order?.type === type ? null : { type })}
          >{label}{count(type) > 0 && <span class="count">{count(type)}</span>}</button>
        ))}
        {reserve && <button type="button" disabled={!!s.busy || !!u.fought_this_stage} onClick={() => void submit({ type: 'designate_reserve', unit_id: u.id }, 'Designating reserve')}>Hold in reserve</button>}
        {dump && <button type="button" aria-expanded={dumping} disabled={!!s.busy} onClick={() => setDumping(!dumping)}>Build dump</button>}
      </div>
      {dump && dumping && (
        <div class="dump-form">
          <p>Build at <span class="mono">{u.hex}</span>. A real dump costs 10 Stores.</p>
          <button type="button" class="primary" disabled={!!s.busy} onClick={() => void submit({ type: 'create_dump', unit_id: u.id, hex: u.hex }, 'Building dump')}>Real dump</button>
          <button type="button" disabled={!!s.busy} onClick={() => void submit({ type: 'create_dump', unit_id: u.id, hex: u.hex, dummy: true }, 'Building dummy dump')}>Dummy dump</button>
        </div>
      )}
      {s.order && s.order.type !== 'move_unit' && s.joined.size > 0 && <p class="order-note">{s.joined.size + 1} units take part.</p>}
      {legal.notes.map((note) => <p class="order-note" key={note}>{note}</p>)}
    </div>
  );
}
