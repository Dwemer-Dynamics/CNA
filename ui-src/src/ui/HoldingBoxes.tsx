import { useState } from 'preact/hooks';
import { words } from '../format';
import { isOnMap } from '../map/CounterRenderer';
import type { HexMap } from '../map/HexGeometry';
import { live, selectBox, shownState, showHex, useStore } from '../store';
import type { GameState } from '../types';

interface Box { id: string; name: string; hexes: string[] }

/** The printed map's holding boxes. A box with no map hex stands off the map. */
const GROUPS: { label: string; chain?: boolean; boxes: Box[] }[] = [
  {
    label: 'Overland to Map A', chain: true,
    boxes: [{ id: 'tunis', name: 'Tunis', hexes: ['tunisia'] }, { id: 'gabes', name: 'Gabes', hexes: [] }, { id: 'tripoli', name: 'Tripoli', hexes: [] }, { id: 'tripolitania', name: 'Tripolitania', hexes: [] }],
  },
  {
    label: 'Mediterranean',
    boxes: [{ id: 'sicily', name: 'Sicily', hexes: [] }, { id: 'italy', name: 'Italy', hexes: [] }, { id: 'crete', name: 'Crete', hexes: [] }, { id: 'malta', name: 'Malta', hexes: ['M0805'] }],
  },
  {
    label: 'Ports and Cairo',
    boxes: [
      { id: 'benghazi', name: 'Benghazi', hexes: ['A4827'] }, { id: 'derna', name: 'Derna', hexes: ['B5925'] }, { id: 'tobruk', name: 'Tobruk', hexes: ['C4807'] },
      { id: 'bardia', name: 'Bardia', hexes: ['C4321'] }, { id: 'alexandria', name: 'Alexandria', hexes: ['E3613', 'E3714'] },
      { id: 'cairo', name: 'Cairo', hexes: ['E1829', 'E1730', 'E1830', 'E1930', 'E1931'] },
    ],
  },
];

/** Everything known to stand in a box, whether it is placed by hex or by box name. */
export function boxContents(state: GameState, id: string) {
  const box = GROUPS.flatMap((g) => g.boxes).find((b) => b.id === id || b.hexes.includes(id)) ?? { id, name: words(id), hexes: [] };
  const inside = (hex: string | null) => hex !== null && (hex === box.id || box.hexes.includes(hex) || (box.id === 'malta' && /^M\d/.test(hex)));
  const { logistics, air } = state;
  const facilities = Object.values(air.facilities).filter((f) => f.box === box.id || inside(f.hex));
  return {
    box,
    units: Object.values(state.units).filter((u) => (isOnMap(u) && inside(u.hex)) || (u.status === 'active' && u.off_map_box === box.id)),
    facilities,
    squadrons: Object.values(air.squadrons).filter((q) => facilities.some((f) => f.id === q.facility_id)),
    ports: Object.values(logistics.ports).filter((p) => inside(p.hex)),
    dumps: Object.values(logistics.dumps).filter((d) => inside(d.hex)),
    convoys: Object.values(logistics.convoys).filter((c) => inside(c.hex)),
  };
}

/** The counts printed on the collapsed bar: port levels, air strength at Tripoli and stocks at Tobruk. */
function summary(state: GameState): [name: string, count: string][] {
  const port = (id: string) => {
    const { ports } = boxContents(state, id);
    return ports.length ? `${ports.reduce((sum, p) => sum + p.efficiency, 0)}/${ports.reduce((sum, p) => sum + p.max_level, 0)}` : 'no port';
  };
  const dumps = boxContents(state, 'tobruk').dumps.length;
  return [
    ['Malta', port('malta')], ['Tripoli', `${boxContents(state, 'tripoli').squadrons.length} sq`],
    ['Tobruk', `${dumps} dump${dumps === 1 ? '' : 's'}`], ['Alexandria', port('alexandria')],
  ];
}

/** Collapsible strip over the map: what waits off the map and in the main ports. */
export function HoldingBoxes({ map }: { map: HexMap }) {
  const state = useStore(shownState);
  const hex = useStore((s) => s.hex);
  const current = useStore((s) => s.box);
  const [open, setOpen] = useState(false);
  if (!state) return null;
  const go = ({ id, hexes }: Box) => {
    const at = hexes.filter((h) => map.byId.has(h));
    // Malta, Alexandria and Cairo spread over several hexes, so the Inspector lists the whole place.
    if (at.length === 1 && id !== 'malta') return showHex(at[0]!);
    if (at[0]) live.canvas?.flyToHex(at[0]);
    selectBox(id);
  };
  return (
    <details class="boxes" open={open} onToggle={(e) => setOpen(e.currentTarget.open)}>
      <summary><b>Holding boxes</b>{!open && summary(state).map(([name, count]) => <span key={name}>{name} <i>{count}</i></span>)}</summary>
      <div>
        {GROUPS.map((group) => (
          <div key={group.label} class={`box-row${group.chain ? ' chain' : ''}`} role="group" aria-label={group.label}>
            <span>{group.label}</span>
            {group.boxes.map((box) => {
              const { units, squadrons, dumps, convoys, ports } = boxContents(state, box.id);
              const sides = [...new Set([...units, ...squadrons, ...dumps, ...convoys, ...ports].map((x) => x.side))];
              const now = ports.reduce((sum, p) => sum + p.efficiency, 0);
              const full = ports.reduce((sum, p) => sum + p.max_level, 0);
              const held = ([[units.length, 'unit'], [squadrons.length, 'squadron'], [dumps.length, 'dump'], [convoys.length, 'convoy']] as const).filter(([n]) => n > 0);
              return (
                <button
                  type="button" key={box.id} class={sides.length === 1 ? sides[0]! : ''}
                  aria-pressed={current === box.id || (hex !== null && box.hexes.includes(hex))} onClick={() => go(box)}
                >
                  <b>{box.name}</b>
                  {held.map(([n, noun]) => <span key={noun}><i class="mono">{n}</i> {noun}{n === 1 ? '' : 's'}</span>)}
                  {full > 0 && <span class={now < full ? 'bad' : ''} title="Port efficiency now, of its maximum">port <i class="mono">{now}/{full}</i></span>}
                  {!held.length && !full && <span>Empty</span>}
                </button>
              );
            })}
          </div>
        ))}
      </div>
    </details>
  );
}
