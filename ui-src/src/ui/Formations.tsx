import { useState } from 'preact/hooks';
import { num, signed, titled, words } from '../format';
import { selectUnit } from '../store';
import type { Unit } from '../types';
import { Sheet, Where, type Alert } from './Ledgers';
import { RuleRefs, SideTag, UnitSymbol } from './parts';

/** Each division or brigade with its headquarters, strength and shortages, as on the printed Control Sheets. */
export function Formations({ units, alerts }: { units: Unit[]; alerts: Alert[] }) {
  const [open, setOpen] = useState<ReadonlySet<string>>(new Set());
  const groups = new Map<string, Unit[]>();
  for (const u of units) {
    if (u.status !== 'active') continue;
    const key = `${u.side}:${u.formation_id ?? ''}`;
    groups.set(key, [...(groups.get(key) ?? []), u]);
  }
  const short = new Map<string, string[]>();
  for (const a of alerts) if (a.unit) short.set(a.unit, [...(short.get(a.unit) ?? []), a.kind]);
  const rows = [...groups].map(([key, members]) => {
    const { side, formation_id } = members[0]!;
    const tree = inOrder(members);
    const heads = tree.filter(({ unit, depth }) => depth === 0 && unit.unit_type === 'hq').map(({ unit }) => unit);
    const hq = formation_id && heads.length === 1 ? heads[0]! : null;
    // A lone brigade's HQ must not lend its name to the division it is listed under.
    const named = hq && (!formation_id!.endsWith('-div') || hq.echelon === 'division') ? hq.name.replace(/\s*HQ(\^\w+)?$/, '') : null;
    return { key, side, hq, tree, name: named ?? (formation_id ? titled(formation_id) : 'Formation unknown') };
  }).sort((a, b) => a.side.localeCompare(b.side) || a.name.localeCompare(b.name, undefined, { numeric: true }));

  return (
    <Sheet head={['Formation', 'Headquarters', ['Units', 'n'], ['TOE strength', 'n'], ['Cohesion', 'n'], 'Shortages', 'Location']} empty="No active formations are known.">
      {rows.flatMap(({ key, side, hq, tree, name }) => {
        const shown = open.has(key);
        const members = tree.map(({ unit }) => unit);
        const strengths = members.map((u) => u.strength_points).filter((x) => x !== null);
        const cohesion = members.map((u) => u.cohesion).filter((x) => x !== null);
        const lowest = cohesion.length ? Math.min(...cohesion) : null;
        const kinds = members.flatMap((u) => short.get(u.id) ?? []);
        const toggle = () => {
          const next = new Set(open);
          if (!next.delete(key)) next.add(key);
          setOpen(next);
        };
        return [
          <tr key={key} class="formation goes" onClick={toggle}>
            <td><button type="button" class="expand" aria-expanded={shown} onClick={(e) => { e.stopPropagation(); toggle(); }}>{name}</button> <SideTag side={side} /></td>
            <td>{hq ? <button type="button" class="link" onClick={(e) => { e.stopPropagation(); selectUnit(hq.id, true); }}>{hq.name}</button> : <span class="quiet">None known</span>}</td>
            <td class="n">{members.length}</td>
            <td class="n" title={strengths.length < members.length ? 'Some strengths are not known.' : undefined}>{strengths.length ? num(strengths.reduce((a, b) => a + b, 0)) : '?'}{strengths.length > 0 && strengths.length < members.length && '+'}</td>
            <td class={`n${(lowest ?? 0) < 0 ? ' bad' : ''}`} title="Lowest cohesion in the formation">{signed(lowest)}</td>
            <td class="bad">{[...new Set(kinds)].map((kind) => `${kind} ${kinds.filter((k) => k === kind).length}`).join(', ')}</td>
            <Where hex={(hq ?? members[0]!).hex} />
          </tr>,
          ...(shown ? tree.map(({ unit: u, depth }) => (
            <tr key={u.id} class="goes member" onClick={() => selectUnit(u.id, true)}>
              <td colSpan={3}><span style={{ paddingLeft: `${(depth + 1) * 16}px` }}><UnitSymbol unit={u} />{u.name}<small>{words(u.echelon).toLowerCase()}</small></span></td>
              <td class="n">{num(u.strength_points)}</td><td class={`n${(u.cohesion ?? 0) < 0 ? ' bad' : ''}`}>{signed(u.cohesion)}</td>
              <td class="bad">{(short.get(u.id) ?? []).join(', ')}{short.get(u.id)?.some((k) => k === 'Water' || k === 'Pasta') && <> <RuleRefs code="52.6" /></>}</td><Where hex={u.hex ?? u.off_map_box} />
            </tr>
          )) : []),
        ];
      })}
    </Sheet>
  );
}

/** The chain of command from the top down; a unit whose parent is elsewhere starts its own branch. */
function inOrder(members: Unit[]): { unit: Unit; depth: number }[] {
  const ids = new Set(members.map((u) => u.id));
  const sorted = [...members].sort((a, b) => Number(b.unit_type === 'hq') - Number(a.unit_type === 'hq') || a.name.localeCompare(b.name, undefined, { numeric: true }));
  const under = (parent: string | null, depth: number): { unit: Unit; depth: number }[] => sorted
    .filter((u) => (u.parent_id !== null && u.parent_id !== u.id && ids.has(u.parent_id) ? u.parent_id : null) === parent)
    .flatMap((unit) => [{ unit, depth }, ...under(unit.id, depth + 1)]);
  return under(null, 0);
}
