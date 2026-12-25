import { useEffect, useMemo, useRef, useState } from 'preact/hooks';
import { phaseLabel, roleLabel } from '../format';
import { formatHexId, parseHexId, type Hex, type HexMap } from '../map/HexGeometry';
import { MapCanvas, type MapScene, type OverlayId } from '../map/MapCanvas';
import { SIDE_NAME, TERRAIN } from '../map/Palette';
import {
  arm, fogSide, getStore, live, pickHex, rolePending, set, showHex, shownState, submit, subscribe, toggleOverlay, useStore, type Store,
} from '../store';
import type { Side } from '../types';
import { HoldingBoxes } from './HoldingBoxes';
import { Initiative } from './Initiative';

const OVERLAYS: { id: OverlayId; label: string; hint: string }[] = [
  { id: 'units', label: 'Units', hint: 'Counters, stacks and legal moves' },
  { id: 'labels', label: 'Place names', hint: 'Towns, oases and regions' },
  { id: 'grid', label: 'Hex grid', hint: '' },
  { id: 'coords', label: 'Coordinates', hint: 'Shown when zoomed in' },
  { id: 'sheets', label: 'Sheet boundaries', hint: 'A to E and Malta' },
  { id: 'supply', label: 'Dumps and convoys', hint: 'Supply dumps and truck convoys' },
  { id: 'ports', label: 'Ports, rail and pipeline', hint: 'Railheads and pipeline end' },
  { id: 'air', label: 'Airfields and missions', hint: 'Includes Malta status' },
  { id: 'works', label: 'Fortifications and mines', hint: '' },
];
const WAR_ROOM: typeof OVERLAYS = [
  { id: 'combats', label: 'Battle flashes', hint: 'Red for close assaults, ochre for barrages and anti-armour fire' },
  { id: 'sorties', label: 'Air arcs', hint: 'Blue-grey for the Axis, brown for the Commonwealth' },
  { id: 'supplyArrows', label: 'Supply arrows', hint: 'Convoys, from dump to destination' },
  { id: 'objectives', label: 'C-in-C objectives', hint: 'Each commander’s target and operation' },
];

/** What the canvas draws, taken from the store. */
function sceneOf(s: Store): MapScene {
  const { order, legal } = s;
  const sees = fogSide(s);
  const own = (r: { side: Side }) => !sees || r.side === sees;
  const ink = s.overlays.warroom ? (s.replay ? s.replay.stage : s.view)?.war_room_overlays : null;
  const targets = order && legal ? legal.targets.filter((t) => t.command === order.type) : legal?.targets ?? [];
  return {
    state: shownState(s),
    overlays: s.overlays,
    fogSide: sees,
    selectedHex: s.hex,
    selectedUnits: new Set(s.unitId ? [s.unitId, ...s.joined] : []),
    legal: legal && order?.type !== 'assign_air_mission' && !s.replay ? { ...legal, targets } : null,
    order: !order ? null : order.type === 'move_unit' ? 'move' : 'attack',
    warRoom: ink ? { combats: ink.combats, air_arcs: ink.air_arcs.filter(own), supply_arrows: ink.supply_arrows.filter(own), objectives: ink.objectives.filter(own) } : null,
  };
}

export function MapView({ map }: { map: HexMap }) {
  const canvas = useRef<HTMLCanvasElement>(null);
  const minimap = useRef<HTMLCanvasElement>(null);
  const [hover, setHover] = useState<Hex | null>(null);
  // The minimap folds away while a bottom drawer shortens the map, and each height keeps its own choice.
  const height = useStore((s) => (s.bottom ? 'short' : 'tall'));
  const [mini, setMini] = useState({ tall: true, short: false });
  const toggleMini = () => setMini({ ...mini, [height]: !mini[height] });

  useEffect(() => {
    let mini = 0;
    let last: Store | null = null;
    const redrawMinimap = () => {
      mini ||= requestAnimationFrame(() => {
        mini = 0;
        if (minimap.current) live.canvas?.drawMinimap(minimap.current);
      });
    };
    const view = new MapCanvas(canvas.current!, map, sceneOf(getStore()), {
      onPick: (hex) => pickHex(hex?.id ?? null),
      onHover: setHover,
      onView: redrawMinimap,
    });
    live.canvas = view;
    // The canvas follows only the parts of the store it draws.
    const follow = () => {
      const s = getStore();
      const same = last && s.view === last.view && s.replay?.state === last.replay?.state && s.replay?.stage === last.replay?.stage && s.overlays === last.overlays && s.viewAs === last.viewAs
        && s.hex === last.hex && s.unitId === last.unitId && s.joined === last.joined && s.legal === last.legal && s.order === last.order;
      if (same) return;
      const opened = last && s.view?.campaign.id !== last.view?.campaign.id;
      last = s;
      view.setScene(sceneOf(s));
      if (opened) view.fitForces();
      redrawMinimap();
    };
    follow();
    const unfollow = subscribe(follow);
    return () => {
      unfollow();
      cancelAnimationFrame(mini);
      view.destroy();
      live.canvas = null;
    };
  }, [map]);

  const panTo = (e: PointerEvent) => {
    if (!e.buttons) return;
    const box = minimap.current!.getBoundingClientRect();
    live.canvas?.centreOn(((e.clientX - box.left) / box.width) * map.world.w, ((e.clientY - box.top) / box.height) * map.world.h);
  };

  return (
    <section class="map" aria-label="Operations map">
      <canvas ref={canvas} class="map-canvas" tabIndex={0} aria-label="Hex map of North Africa. Drag or use the arrow keys to pan, plus and minus to zoom." />
      <div class="map-tools">
        <PlaceSearch map={map} />
        <Layers />
      </div>
      <OrdersBar />
      <HoldingBoxes map={map} />
      <div class="map-corner">
        <div class="zoom" role="group" aria-label="Zoom">
          <button type="button" aria-label="Zoom in" onClick={() => live.canvas?.zoomBy(1.5)}>+</button>
          <button type="button" aria-label="Zoom out" onClick={() => live.canvas?.zoomBy(1 / 1.5)}>−</button>
          <button type="button" title="Show all forces" onClick={() => live.canvas?.fitForces()}>Forces</button>
          <button type="button" title="Show the whole theatre (Home)" onClick={() => live.canvas?.fit()}>Theatre</button>
          {!mini[height] && <button type="button" title="Show the overview map" onClick={toggleMini}>Map</button>}
        </div>
        <div class="mini" hidden={!mini[height]}>
          <canvas
            ref={minimap} class="minimap" width={520} height={Math.round((520 * map.world.h) / map.world.w)} aria-hidden="true"
            onPointerDown={(e) => { e.currentTarget.setPointerCapture(e.pointerId); panTo(e); }} onPointerMove={panTo}
          />
          <button type="button" aria-label="Hide the overview map" title="Hide the overview map" onClick={toggleMini}>−</button>
        </div>
      </div>
      <Readout hex={hover} />
    </section>
  );
}

function Readout({ hex }: { hex: Hex | null }) {
  const fog = useStore(fogSide);
  return (
    <div class="readout">
      {fog && <span class="fog-note" title="Estimated from spotting ranges: one hex, two for reconnaissance units, one in storms.">Shroud: outside {SIDE_NAME[fog]} spotting range</span>}
      {hex && (
        <span><b class="mono">{hex.id}</b> {TERRAIN[hex.terrain].label}{hex.places[0] ? `, ${hex.places[0].name}` : ''}</span>
      )}
    </div>
  );
}

function PlaceSearch({ map }: { map: HexMap }) {
  const [query, setQuery] = useState('');
  const [at, setAt] = useState(0);
  const found = useMemo(() => {
    const text = query.trim().toLowerCase();
    if (!text) return [];
    const id = parseHexId(text.toUpperCase().replace(/\s/g, ''));
    const hex = id && map.byId.get(formatHexId(id.sheet, id.row, id.col));
    const places = map.places.filter((p) => p.name.toLowerCase().includes(text) && map.byId.has(p.hex))
      .sort((a, b) => Number(b.name.toLowerCase().startsWith(text)) - Number(a.name.toLowerCase().startsWith(text)) || a.name.localeCompare(b.name));
    return [...(hex ? [{ name: `Hex ${hex.id}`, hex: hex.id }] : []), ...places.slice(0, 8)];
  }, [query, map]);
  const go = (hex: string) => {
    setQuery('');
    showHex(hex);
  };
  return (
    <div class="search">
      <input
        type="search" list={undefined} placeholder="Go to place or hex" aria-label="Go to place or hex" value={query} role="combobox"
        aria-expanded={found.length > 0} aria-controls="places" autocomplete="off" spellcheck={false}
        onInput={(e) => { setQuery(e.currentTarget.value); setAt(0); }}
        onKeyDown={(e) => {
          if (e.key === 'ArrowDown') setAt(Math.min(at + 1, found.length - 1));
          else if (e.key === 'ArrowUp') setAt(Math.max(at - 1, 0));
          else if (e.key === 'Enter' && found[at]) go(found[at].hex);
          else if (e.key === 'Escape') setQuery('');
          else return;
          e.preventDefault();
        }}
      />
      {query.trim() && (
        <ul id="places" role="listbox">
          {found.map((p, i) => (
            <li key={`${p.name}${p.hex}`} role="option" aria-selected={i === at} onPointerDown={(e) => { e.preventDefault(); go(p.hex); }}>
              {p.name}<span class="mono">{p.hex}</span>
            </li>
          ))}
          {!found.length && <li class="quiet">No place or hex matches. Hex numbers look like C4708.</li>}
        </ul>
      )}
    </div>
  );
}

function Layers() {
  const overlays = useStore((s) => s.overlays);
  return (
    <details class="layers">
      <summary>Overlays</summary>
      <div>
        {OVERLAYS.map((o) => (
          <label key={o.id} title={o.hint}><input type="checkbox" checked={overlays[o.id]} onChange={() => toggleOverlay(o.id)} />{o.label}</label>
        ))}
        <div class="war-room" role="group" aria-label="War-Room Ops">
          <label title="Recent fighting, flights, convoys and aims, overprinted on the map"><input type="checkbox" checked={overlays.warroom} onChange={() => toggleOverlay('warroom')} /><b>War-Room Ops</b></label>
          {WAR_ROOM.map((o) => (
            <label key={o.id} title={o.hint}><input type="checkbox" checked={overlays[o.id]} disabled={!overlays.warroom} onChange={() => toggleOverlay(o.id)} />{o.label}</label>
          ))}
        </div>
      </div>
    </details>
  );
}

const ORDER_PROMPT: Record<string, string> = {
  move_unit: 'Choose a highlighted hex to move to',
  attack_barrage: 'Choose a red hex to barrage',
  attack_anti_armor: 'Choose a red hex for anti-armour fire',
  attack_close_assault: 'Choose a red hex to assault',
  patrol: 'Choose a red hex to patrol',
  assign_air_mission: 'Choose the target hex for this mission',
};

/** Tells the human that play is waiting on them, and prompts for a target while an order is armed. */
function OrdersBar() {
  const s = useStore((all) => all);
  if (s.order) {
    return (
      <div class="orders armed" role="status">
        <strong>{ORDER_PROMPT[s.order.type]}</strong>
        <button type="button" onClick={() => arm(null)}>Cancel order</button>
      </div>
    );
  }
  const role = rolePending(s);
  const phase = s.view?.state.phase;
  // The roll shows whoever commands, but does not flash past while the staffs play by themselves.
  const rolling = !s.replay && phase === 'op_initiative' && (role || !s.view!.campaign.auto_run);
  if (!role && !rolling) return null;
  return (
    <div class="orders" role="status">
      {rolling && <Initiative />}
      {role && <span><strong>{phaseLabel(phase!)}</strong> awaits your orders as {SIDE_NAME[s.view!.state.human_side!]} {roleLabel(role)}</span>}
      {role === 'air' && phase === 'op_air_allocation' && s.bottom !== 'ledgers' && <button type="button" onClick={() => set({ bottom: 'ledgers', ledger: 'air' })}>Assign squadrons</button>}
      {role && <button type="button" class="primary" disabled={!!s.busy} onClick={() => void submit({ type: 'end_phase' }, 'Ending phase')}>End phase</button>}
    </div>
  );
}
