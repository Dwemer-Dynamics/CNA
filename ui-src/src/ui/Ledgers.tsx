import type { ComponentChildren } from 'preact';
import { useState } from 'preact/hooks';
import { aircraftName, num, shortDate, words } from '../format';
import { SIDE_NAME } from '../map/Palette';
import { arm, canOrder, commandsSide, fogSide, selectUnit, set, showHex, shownState, submit, useStore, type LedgerTab } from '../store';
import type { GameState, Json, Side, Squadron } from '../types';
import { Formations } from './Formations';
import { SUPPLIES, dumpKind } from './Inspector';
import { ConvoyOrders, FleetOrders, FormConvoy, ProductionOrders, RailOrders } from './Orders';
import { Choice, HexLink, RoleLock, RuleRefs, SideTag, Tabs, usePlaceName } from './parts';

type SideFilter = Side | 'both';

export function Ledgers() {
  const s = useStore((all) => all);
  const state = shownState(s);
  const [side, setSide] = useState<SideFilter>('both');
  if (!state) return null;
  const { logistics, air } = state;
  const alerts = findAlerts(state).filter((a) => side === 'both' || a.side === side);
  const on = <T extends { side: Side }>(items: Record<string, T>) => Object.values(items).filter((item) => side === 'both' || item.side === side);
  const dumps = on(logistics.dumps);
  const convoys = on(logistics.convoys);
  const ports = on(logistics.ports);
  // Order forms show only for the side the human commands.
  const mine = (['axis', 'cw'] as Side[]).find((x) => commandsSide(s, x) && (side === 'both' || side === x));
  return (
    <>
      <div class="drawer-head">
        <Tabs<LedgerTab>
          label="Ledgers" value={s.ledger} onChange={(ledger) => set({ ledger })}
          tabs={[
            { id: 'dumps', label: 'Supply Dumps', count: dumps.length }, { id: 'convoys', label: 'Truck Convoys', count: convoys.length },
            { id: 'ports', label: 'Ports & Shipping' }, { id: 'production', label: 'Production' }, { id: 'air', label: 'Air' },
            { id: 'formations', label: 'Formations' }, { id: 'alerts', label: 'Alerts', count: alerts.length },
          ]}
        />
        <Choice<SideFilter> label="Side" value={side} onChange={setSide} options={[{ id: 'both', label: 'Both' }, { id: 'axis', label: 'Axis' }, { id: 'cw', label: 'CW' }]} />
      </div>
      <div class="drawer-body" key={s.ledger}>
        {s.ledger === 'dumps' && <Dumps dumps={dumps} />}
        {s.ledger === 'convoys' && <><Convoys convoys={convoys} />{mine && <><ConvoyOrders key={mine} side={mine} state={state} /><FormConvoy key={`${mine}:form`} side={mine} /></>}</>}
        {s.ledger === 'ports' && <Ports state={state} ports={ports} side={side} mine={mine} />}
        {s.ledger === 'production' && (['axis', 'cw'] as Side[]).filter((x) => side === 'both' || x === side).map((x) => <><Production key={x} side={x} state={state} />{x === mine && <ProductionOrders key={`${x}:orders`} side={x} state={state} />}</>)}
        {s.ledger === 'air' && <Air state={state} side={side} squadrons={on(air.squadrons)} />}
        {s.ledger === 'formations' && <Formations units={on(state.units)} alerts={alerts} />}
        {s.ledger === 'alerts' && <Alerts alerts={alerts} />}
      </div>
    </>
  );
}

/** A table whose rows fly the map to their hex. */
export function Sheet({ head, children, empty }: { head: (string | [string, 'n'])[]; children: ComponentChildren[]; empty: string }) {
  if (!children.length) return <p class="empty">{empty}</p>;
  return (
    <div class="sheet">
      <table>
        <thead><tr>{head.map((h) => (typeof h === 'string' ? <th key={h}>{h}</th> : <th key={h[0]} class="n">{h[0]}</th>))}</tr></thead>
        <tbody>{children}</tbody>
      </table>
    </div>
  );
}
const Row = ({ hex, children }: { hex: string | null; children: ComponentChildren }) => (
  <tr class={hex ? 'goes' : ''} onClick={() => hex && showHex(hex)}>{children}</tr>
);

export function Where({ hex }: { hex: string | null }) {
  const place = usePlaceName();
  return <td><HexLink hex={hex} /> {place(hex)}</td>;
}

function Dumps({ dumps }: { dumps: GameState['logistics']['dumps'][string][] }) {
  return (
    <Sheet head={['Side', 'Location', 'Kind', ...SUPPLIES.map((x) => [x.label, 'n'] as [string, 'n']), ['Capacity', 'n']]} empty="No supply dumps are known.">
      {dumps.sort((a, b) => a.side.localeCompare(b.side) || a.hex.localeCompare(b.hex)).map((d) => (
        <Row key={d.id} hex={d.hex}>
          <td><SideTag side={d.side} /></td><Where hex={d.hex} /><td>{dumpKind(d)}</td>
          {SUPPLIES.map(({ id }) => <td key={id} class={`n${d[id] === 0 && d.type !== 'dummy' ? ' bad' : ''}`}>{num(d[id])}</td>)}
          <td class="n">{(d.max_capacity === null && d.type !== 'unknown') || (d.max_capacity ?? 0) >= 9999999 ? 'No limit' : num(d.max_capacity)}</td>
        </Row>
      ))}
    </Sheet>
  );
}

function Convoys({ convoys }: { convoys: GameState['logistics']['convoys'][string][] }) {
  return (
    <Sheet
      head={['Side', 'Location', ['Light', 'n'], ['Medium', 'n'], ['Heavy', 'n'], ...SUPPLIES.map((x) => [x.label, 'n'] as [string, 'n']), ['CP left', 'n'], 'Status']}
      empty="No truck convoys are on the road. Trucks assigned to units are listed with each unit in the Inspector."
    >
      {convoys.map((c) => (
        <Row key={c.id} hex={c.hex}>
          <td><SideTag side={c.side} /></td><Where hex={c.hex} />
          <td class="n">{num(c.trucks?.light)}</td><td class="n">{num(c.trucks?.medium)}</td><td class="n">{num(c.trucks?.heavy)}</td>
          {SUPPLIES.map(({ id }) => <td key={id} class="n">{num(c.cargo?.[id])}</td>)}
          <td class="n">{num(c.cpa_base == null || c.cpa_used == null ? null : c.cpa_base - c.cpa_used)}</td>
          <td>{!c.trucks ? 'Not known' : c.leapfrog_locked ? 'Relay complete' : c.route?.length ? `${c.route.length} ${c.route.length === 1 ? 'hex' : 'hexes'} travelled` : 'Halted'}</td>
        </Row>
      ))}
    </Sheet>
  );
}

const number = (value: Json | undefined) => (typeof value === 'number' ? value : null);

function Ports({ state, ports, side, mine }: { state: GameState; ports: GameState['logistics']['ports'][string][]; side: SideFilter; mine?: Side }) {
  const place = usePlaceName();
  const { shipping, railroad, pipeline } = state.logistics;
  const { malta } = state.air;
  const tobruk = Object.values(state.logistics.ports).find((p) => place(p.hex) === 'Tobruk');
  const fleet = Object.entries((shipping.cw_fleet_status ?? {}) as Record<string, Record<string, Json>>);
  const planned = number(shipping.axis_planned_tons);
  const sunk = number(shipping.axis_sunk_tons);
  return (
    <>
      <div class="ledger-cols">
        {side !== 'cw' && (
          <section>
            <h3>Axis sea convoys <RuleRefs code="56" /></h3>
            <dl class="facts">
              <div><dt>Convoy level</dt><dd>{typeof shipping.axis_convoy_level_letter === 'string' ? shipping.axis_convoy_level_letter : num(number(shipping.axis_convoy_level))}</dd></div>
              <div><dt>Tons planned</dt><dd>{num(planned)}</dd></div>
              <div><dt>Tons landed</dt><dd>{num(number(shipping.axis_arrived_tons))}</dd></div>
              <div class={sunk ? 'bad' : ''}><dt>Tons sunk</dt><dd>{num(sunk)}{planned && sunk ? ` (${Math.round((sunk / planned) * 100)}%)` : ''}</dd></div>
            </dl>
          </section>
        )}
        <section>
          <h3>Malta <RuleRefs code="44" /></h3>
          <dl class="facts">
            <div><dt>Status</dt><dd>{words(malta.status ?? 'unknown')}</dd></div>
            <div><dt>Airfield damage</dt><dd>{num(malta.airfield_damage)}</dd></div>
            <div><dt>Raids this turn</dt><dd>{num(malta.raids_this_turn)}</dd></div>
            <div><dt>Axis commitment</dt><dd>{num(malta.axis_commitment_level)}</dd></div>
            <div><dt>CW availability</dt><dd>{num(malta.cw_availability)}</dd></div>
          </dl>
        </section>
        <section>
          <h3>Tobruk <RuleRefs code="55" /></h3>
          {tobruk ? (
            <dl class="facts">
              <div><dt>Held by</dt><dd><SideTag side={tobruk.side} /></dd></div>
              <div class={tobruk.efficiency < tobruk.max_level ? 'bad' : ''}><dt>Efficiency</dt><dd>{num(tobruk.efficiency)} of {num(tobruk.max_level)}</dd></div>
              <div><dt>Tons landed this turn</dt><dd>{num(tobruk.tonnage_used_this_turn)}</dd></div>
            </dl>
          ) : <p class="quiet">Tobruk is not a port in this scenario.</p>}
        </section>
        <section>
          <h3>Rail and pipeline <RuleRefs code="54.4" /></h3>
          <dl class="facts">
            <div><dt>CW railhead</dt><dd><HexLink hex={railroad.cw_railhead} /></dd></div>
            <div><dt>Axis railhead</dt><dd>{railroad.axis_railhead ? <HexLink hex={railroad.axis_railhead} /> : 'None'}</dd></div>
            <div><dt>Pipeline end</dt><dd>{pipeline.end_hex ? <HexLink hex={pipeline.end_hex} /> : 'None'}</dd></div>
            {railroad.damaged_hexes.length > 0 && <div class="bad"><dt>Rail cut at</dt><dd>{railroad.damaged_hexes.map((h) => <HexLink key={h} hex={h} />)}</dd></div>}
            {pipeline.damaged_hexes.length > 0 && <div class="bad"><dt>Pipeline cut at</dt><dd>{pipeline.damaged_hexes.map((h) => <HexLink key={h} hex={h} />)}</dd></div>}
          </dl>
        </section>
      </div>
      <Sheet head={['Side', 'Port', ['Efficiency', 'n'], ['Maximum', 'n'], ['Damage', 'n'], ['Tons this turn', 'n'], 'Obstruction']} empty="No ports are listed for this side.">
        {ports.map((p) => (
          <Row key={p.place_id} hex={p.hex}>
            <td><SideTag side={p.side} /></td><Where hex={p.hex} />
            <td class={`n${p.efficiency < p.max_level ? ' bad' : ''}`}>{num(p.efficiency)}</td><td class="n">{num(p.max_level)}</td><td class="n">{num(p.damage)}</td>
            <td class="n">{num(p.tonnage_used_this_turn)}</td>
            <td>{[p.mined && 'Mined', p.blockship_penalty > 0 && `Blockship −${p.blockship_penalty}`].filter(Boolean).join(', ') || 'Clear'}</td>
          </Row>
        ))}
      </Sheet>
      {mine && <RailOrders key={mine} side={mine} state={state} />}
      {side !== 'axis' && fleet.length > 0 && (
        <>
          <h3>Commonwealth fleet <RuleRefs code="30" /></h3>
          <Sheet head={['Ship', 'Type', ['Guns', 'n'], ['AA', 'n'], 'Position', 'Status']} empty="">
            {fleet.map(([id, ship]) => (
              <Row key={id} hex={typeof ship.hex === 'string' ? ship.hex : null}>
                <td>{String(ship.ship ?? id).replace(/-/g, ' ').replace(/\b[a-z]/g, (c) => c.toUpperCase())}</td><td>{words(String(ship.type ?? ''))}</td><td class="n">{num(number(ship.guns))}/{num(number(ship.max_guns))}</td>
                <td class="n">{num(number(ship.aa))}/{num(number(ship.max_aa))}</td>
                <td>{typeof ship.hex === 'string' && ship.hex ? <HexLink hex={ship.hex} /> : words(String(ship.location ?? 'unknown'))}</td><td>{words(String(ship.status ?? ''))}</td>
              </Row>
            ))}
          </Sheet>
        </>
      )}
      {mine === 'cw' && <FleetOrders state={state} />}
    </>
  );
}

export const itemName = (id: string) => (id.startsWith('aircraft:') ? aircraftName(id) : words(id.replace(/^truck:(.*)/, '$1 trucks').replace(/^[a-z]+:/, '')));

function Production({ side, state }: { side: Side; state: GameState }) {
  const { pools, in_transit, lifetime_used, redacted } = state.logistics.production[side];
  if (redacted) return <section class="ledger-pair"><div><h3><SideTag side={side} /> Replacements</h3><p class="quiet">Enemy production is not known.</p></div></section>;
  const items = [...new Set([...Object.keys(pools), ...Object.keys(lifetime_used)])].sort();
  const cargo = in_transit.filter((x): x is Record<string, Json> => !!x && typeof x === 'object' && !Array.isArray(x));
  return (
    <section class="ledger-pair">
      <div>
        <h3><SideTag side={side} /> Replacement pool <RuleRefs code="20" /></h3>
        <Sheet head={['Item', ['Available', 'n'], ['Used so far', 'n']]} empty="Nothing is waiting in the pool.">
          {items.map((id) => <tr key={id}><td>{itemName(id)}</td><td class="n">{num(number(pools[id]) ?? 0)}</td><td class="n">{num(number(lifetime_used[id]) ?? 0)}</td></tr>)}
        </Sheet>
      </div>
      <div>
        <h3>On the way</h3>
        <Sheet head={['Item', ['Number', 'n'], 'Arrives']} empty="Nothing is in transit.">
          {cargo.map((x, i) => (
            <tr key={i}><td>{itemName(String(x.item ?? 'Unknown'))}</td><td class="n">{num(number(x.count))}</td><td>{number(x.arrive_turn) === null ? 'Unknown' : `GT ${x.arrive_turn}, ${shortDate(Number(x.arrive_turn))}`}</td></tr>
          ))}
        </Sheet>
      </div>
    </section>
  );
}

// ── Air ───────────────────────────────────────────────────────────────────

/** Missions a squadron can be given. `free` missions take no target hex; `to` flies to another base. */
const MISSIONS: { id: string; label: string; side?: Side; night?: boolean; free?: boolean; to?: boolean }[] = [
  { id: 'cap', label: 'Combat air patrol' }, { id: 'scramble', label: 'Scramble', free: true }, { id: 'land-recon', label: 'Reconnaissance' },
  { id: 'strafe-infantry', label: 'Strafe infantry' }, { id: 'strafe-tanks', label: 'Strafe tanks', side: 'cw' },
  { id: 'strafe-first-line-trucks', label: 'Strafe first-line trucks' }, { id: 'strafe-convoy-trucks', label: 'Strafe truck convoys' },
  { id: 'strafe-grounded-aircraft', label: 'Strafe grounded aircraft' }, { id: 'strafe-flak-suppression', label: 'Suppress flak' },
  { id: 'strafe-ports', label: 'Strafe port' }, { id: 'strafe-water-pipeline', label: 'Strafe water pipeline' },
  { id: 'bomb-personnel', label: 'Bomb troops' }, { id: 'bomb-supply-dumps', label: 'Bomb supply dumps' }, { id: 'bomb-air-facilities', label: 'Bomb airfield' },
  { id: 'bomb-fortifications-cities', label: 'Bomb fortifications or city' }, { id: 'bomb-flak-destruction', label: 'Bomb flak' },
  { id: 'bomb-ports', label: 'Bomb port' }, { id: 'bomb-mining-harbours', label: 'Mine harbour' }, { id: 'bomb-rail-road', label: 'Bomb railroad or road' },
  { id: 'bomb-cw-ships', label: 'Bomb Commonwealth ships', side: 'axis' },
  { id: 'cw-convoy-recon', label: 'Find Axis convoys', side: 'cw', free: true }, { id: 'cw-convoy-bombing', label: 'Bomb Axis convoys', side: 'cw', free: true },
  { id: 'cw-convoy-flak-suppression', label: 'Suppress convoy flak', side: 'cw', free: true }, { id: 'cw-convoy-defensive-cap', label: 'Escort over convoys', side: 'cw', free: true },
  { id: 'cw-malta-cap', label: 'Defend Malta', side: 'cw' }, { id: 'axis-malta-bombing', label: 'Bomb Malta', side: 'axis' },
  { id: 'axis-malta-cap', label: 'Escort over Malta', side: 'axis' }, { id: 'axis-malta-flak-suppression', label: 'Suppress Malta flak', side: 'axis' },
  { id: 'axis-convoy-offensive-cap', label: 'Protect Axis convoys', side: 'axis', free: true },
  { id: 'airdrop', label: 'Airdrop' }, { id: 'transport', label: 'Transport' }, { id: 'transfer', label: 'Transfer to another base', to: true },
];
const missionLabel = (id: string) => MISSIONS.find((m) => m.id === id)?.label ?? words(id);

function Air({ state, side, squadrons }: { state: GameState; side: SideFilter; squadrons: Squadron[] }) {
  const s = useStore((all) => all);
  const [assigning, setAssigning] = useState<string | null>(null);
  const { facilities, active_missions } = state.air;
  const mayAssign = (squadron: Squadron) => canOrder(s, squadron.side, 'air') && !!s.view?.legal_commands.includes('assign_air_mission');
  const bases = [...new Set(squadrons.map((q) => q.facility_id))].sort((a, b) => (facilities[a]?.name ?? a).localeCompare(facilities[b]?.name ?? b));
  const idle = Object.values(facilities).filter((f) => (side === 'both' || f.side === side) && !bases.includes(f.id));
  const missions = active_missions.filter((m) => side === 'both' || m.side === side);
  return (
    <>
      {(['axis', 'cw'] as Side[]).filter((x) => side === 'both' || side === x).map((x) => <RoleLock key={x} side={x} roles={['air']} />)}
      {missions.length > 0 && (
        <>
          <h3>Missions flying</h3>
          <Sheet head={['Side', 'Mission', 'Aircraft', ['Planes', 'n'], 'Target', 'Result']} empty="">
            {missions.map((m) => {
              // A target is a hex, an air base, a convoy lane ("lane:2") or Malta.
              const target = String(m.target_hex ?? '');
              const base = facilities[target];
              const hex = s.map?.byId.has(target) ? target : base?.hex ?? null;
              return <Row key={String(m.id)} hex={hex}>
                <td><SideTag side={m.side as Side} /></td><td>{missionLabel(String(m.mission_id))}{m.night === true ? ' at night' : ''}</td>
                <td>{aircraftName(String(m.aircraft_type ?? ''))}</td><td class="n">{num(number(m.planes))}</td>
                {hex && !base ? <Where hex={hex} /> : <td>{base?.name ?? (target ? words(target.replace(/^lane:/, 'convoy_lane_')) : <span class="quiet">None</span>)}</td>}
                <td>{m.resolved === true ? 'Flown' : 'Awaiting'}</td>
              </Row>;
            })}
          </Sheet>
        </>
      )}
      <Sheet head={['Base', 'Squadron', ['Ready', 'n'], ['Damaged', 'n'], ['Refitting', 'n'], ['Pilots', 'n'], 'Mission']} empty="No squadrons are known.">
        {bases.flatMap((id) => {
          const base = facilities[id];
          return squadrons.filter((q) => q.facility_id === id).map((q, i) => (
            <>
              <Row key={q.id} hex={base?.hex ?? null}>
                <td>{i === 0 && <><SideTag side={q.side} /> {base?.name ?? words(id)} {base?.hex ? <HexLink hex={base.hex} /> : null}</>}</td>
                <td>{aircraftName(q.aircraft_type)}</td>
                <td class="n">{num(q.ready)}</td><td class={`n${q.damaged ? ' bad' : ''}`}>{num(q.damaged)}</td><td class="n">{num(q.refitting)}</td><td class="n">{num(q.pilots)}</td>
                <td>
                  {q.mission ? missionLabel(q.mission) : mayAssign(q) && q.ready > 0
                    ? <button type="button" onClick={(e) => { e.stopPropagation(); setAssigning(assigning === q.id ? null : q.id); }} aria-expanded={assigning === q.id}>Assign</button>
                    : <span class="quiet">At base</span>}
                </td>
              </Row>
              {assigning === q.id && <tr key={`${q.id}:form`} class="form-row"><td colSpan={7}><MissionForm squadron={q} state={state} onDone={() => setAssigning(null)} /></td></tr>}
            </>
          ));
        })}
      </Sheet>
      {idle.length > 0 && <p class="quiet idle">Empty air facilities: {idle.map((f) => <>{f.hex ? <HexLink hex={f.hex}>{f.name}</HexLink> : f.name}{' '}</>)}</p>}
    </>
  );
}

function MissionForm({ squadron, state, onDone }: { squadron: Squadron; state: GameState; onDone: () => void }) {
  const choices = MISSIONS.filter((m) => !m.side || m.side === squadron.side);
  const [id, setId] = useState(choices[0]!.id);
  const [base, setBase] = useState('');
  const mission = choices.find((m) => m.id === id)!;
  const bases = Object.values(state.air.facilities).filter((f) => f.side === squadron.side && f.id !== squadron.facility_id);
  const order = { type: 'assign_air_mission' as const, squadron_id: squadron.id, mission_id: id };
  return (
    <form
      class="mission-form"
      onSubmit={(e) => {
        e.preventDefault();
        if (mission.free || mission.to) void submit({ ...order, target_hex: base }, 'Assigning mission');
        else arm(order);
        onDone();
      }}
    >
      <label>Mission for {squadron.ready} {aircraftName(squadron.aircraft_type)}
        <select value={id} onChange={(e) => { setId(e.currentTarget.value); setBase(''); }}>{choices.map((m) => <option key={m.id} value={m.id}>{m.label}</option>)}</select>
      </label>
      {mission.to && (
        <label>New base
          <select required value={base} onChange={(e) => setBase(e.currentTarget.value)}><option value="">Choose a base</option>{bases.map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}</select>
        </label>
      )}
      <button type="submit" class="primary">{mission.free || mission.to ? 'Assign mission' : 'Choose target on map'}</button>
      <button type="button" onClick={onDone}>Cancel</button>
    </form>
  );
}

// ── Alerts ────────────────────────────────────────────────────────────────

export interface Alert { side: Side; kind: string; name: string; detail: string; hex: string | null; unit?: string; rule: string }

/** Shortages and damage that need a decision, read from the state on screen. */
function findAlerts(state: GameState): Alert[] {
  const out: Alert[] = [];
  for (const u of Object.values(state.units)) {
    if (u.status !== 'active' || !u.hex) continue;
    const add = (kind: string, detail: string, rule: string) => out.push({ side: u.side, kind, name: u.name, detail, hex: u.hex, unit: u.id, rule });
    if (u.water_shortage_stages) add('Water', `Short for ${u.water_shortage_stages} ${u.water_shortage_stages === 1 ? 'stage' : 'stages'}`, '52.6');
    if (u.motorized && u.supplies?.fuel === 0 && (u.supply_caps?.fuel ?? 0) > 0) add('Fuel', 'Tanks are empty', '49');
    if (u.supplies?.ammo === 0 && (u.supply_caps?.ammo ?? 0) > 0) add('Ammo', 'No ammunition held', '50');
    if (state.rules_options.pasta_rule && u.nation === 'it' && u.pasta_fed === false) add('Pasta', 'No water to cook the pasta ration', '52.6');
  }
  for (const p of Object.values(state.logistics.ports)) {
    if (p.mined || p.damage > 0) out.push({ side: p.side, kind: 'Port', name: 'Port', detail: p.mined ? 'Harbour is mined' : `Damaged, efficiency ${p.efficiency} of ${p.max_level}`, hex: p.hex, rule: '55' });
  }
  return out;
}

function Alerts({ alerts }: { alerts: Alert[] }) {
  const sees = useStore(fogSide);
  return (
    <Sheet head={['Side', 'Shortage', 'Unit or place', 'Detail', 'Location', 'Rule']} empty={sees ? `No shortages reported in the ${SIDE_NAME[sees]} command.` : 'No shortages reported.'}>
      {alerts.sort((a, b) => a.kind.localeCompare(b.kind) || a.name.localeCompare(b.name)).map((a) => (
        <tr key={`${a.kind}${a.unit ?? a.hex}`} class="goes" onClick={() => (a.unit ? selectUnit(a.unit, true) : a.hex && showHex(a.hex))}>
          <td><SideTag side={a.side} /></td><td class="bad">{a.kind}</td><td>{a.name}</td><td>{a.detail}</td><Where hex={a.hex} /><td><RuleRefs code={a.rule} /></td>
        </tr>
      ))}
    </Sheet>
  );
}
