import type { ComponentChildren } from 'preact';
import { useEffect, useLayoutEffect, useRef, useState } from 'preact/hooks';
import type { Api } from '../api/client';
import { num, roleLabel, ruleRefs, words } from '../format';
import { armOf, drawCounter, drawSymbol, echelonMark, loadPortrait } from '../map/CounterRenderer';
import { COUNTER, SIDE_NAME } from '../map/Palette';
import { Markdown } from '../markdown';
import { canOrder, commandsSide, getStore, set, showHex, useStore } from '../store';
import type { RoleId, RuleEntry, Side, Unit } from '../types';

export function HexLink({ hex, children }: { hex: string | null; children?: ComponentChildren }) {
  const onMap = useStore((s) => !!hex && !!s.map?.byId.has(hex));
  if (!hex) return <span class="quiet">Off map</span>;
  return (
    <button type="button" class={`link${onMap ? ' mono' : ''}`} title={onMap ? `Show ${hex} on the map` : `Open the ${words(hex)} box`} onClick={(e) => { e.stopPropagation(); showHex(hex); }}>
      {children ?? (onMap ? hex : words(hex))}
    </button>
  );
}

export const SideTag = ({ side }: { side: Side }) => <span class={`side-tag ${side}`}>{side === 'cw' ? 'CW' : SIDE_NAME[side]}</span>;

/** Says which posts give an order when the human commands the side but holds none of them. */
export function RoleLock({ side, roles }: { side: Side; roles: RoleId[] }) {
  const locked = useStore((s) => commandsSide(s, side) && !canOrder(s, side, ...roles));
  if (!locked) return null;
  return (
    <p class="role-lock">
      <svg viewBox="0 0 16 16" aria-hidden="true"><path fill-rule="evenodd" d="M4 7V5a4 4 0 0 1 8 0v2h1v7H3V7zm2 0h4V5a2 2 0 0 0-4 0z" /></svg>
      <span>Needs {roles.map(roleLabel).join(' or ')}. <button type="button" class="link" onClick={() => set({ side: 'command' })}>Change roles</button></span>
    </p>
  );
}

/** Place name for a hex, or an empty string in open desert. */
export function usePlaceName() {
  const map = useStore((s) => s.map);
  return (hex: string | null) => (hex && map?.byId.get(hex)?.places[0]?.name.replace(/\s*\(.*\)$/, '')) || '';
}

/** Loads one record for a panel. The last answer stays on screen while `reload` fetches a newer one. */
export function useRecord<T>(load: (api: Api) => Promise<T>, key: string) {
  const [found, setFound] = useState<{ key: string; data: T | null; error: string | null; loading: boolean }>({ key, data: null, error: null, loading: true });
  const [tries, setTries] = useState(0);
  useEffect(() => {
    let current = true;
    setFound((was) => ({ key, data: was.key === key ? was.data : null, error: null, loading: true }));
    load(getStore().api!).then(
      (data) => current && setFound({ key, data, error: null, loading: false }),
      (error: Error) => current && setFound((was) => ({ ...was, error: error.message, loading: false })),
    );
    return () => void (current = false);
  }, [key, tries]);
  return { ...found, reload: () => setTries((n) => n + 1) };
}

/** Segmented choice; `value` null shows no current choice. */
export function Choice<T extends string>({ label, options, value, onChange }: {
  label: string; options: readonly { id: T; label: string; disabled?: boolean; title?: string }[]; value: T | null; onChange: (id: T) => void;
}) {
  return (
    <div class="choice" role="group" aria-label={label}>
      {options.map((o) => (
        <button type="button" key={o.id} class={o.id} aria-pressed={o.id === value} disabled={o.disabled} title={o.title} onClick={() => onChange(o.id)}>{o.label}</button>
      ))}
    </div>
  );
}

export function Tabs<T extends string>({ label, tabs, value, onChange }: {
  label: string; tabs: readonly { id: T; label: string; count?: number }[]; value: T; onChange: (id: T) => void;
}) {
  return (
    <div class="tabs" role="tablist" aria-label={label}>
      {tabs.map((t) => (
        <button type="button" role="tab" key={t.id} aria-selected={t.id === value} onClick={() => onChange(t.id)}>
          {t.label}{t.count !== undefined && <span class="count">{t.count}</span>}
        </button>
      ))}
    </div>
  );
}

/** A stock level against its limit. Null is hidden information and shows as a hatched bar. */
export function Gauge({ label, value, max, low = 0.25 }: { label: string; value: number | null | undefined; max: number | null | undefined; low?: number }) {
  const known = typeof value === 'number';
  const share = known && max ? Math.min(1, value / max) : 0;
  return (
    <div class={`gauge${known && max && share <= low ? ' low' : ''}${known ? '' : ' unknown'}`}>
      <span class="gauge-label">{label}</span>
      <span class="gauge-bar"><i style={{ width: `${share * 100}%` }} /></span>
      <span class="mono">{num(value)}{max !== undefined && <span class="quiet">/{num(max)}</span>}</span>
    </div>
  );
}

/** The unit's map symbol in its counter colours. */
export function UnitSymbol({ unit }: { unit: Unit }) {
  const canvas = useRef<HTMLCanvasElement>(null);
  const arm = armOf(unit);
  useLayoutEffect(() => {
    const g = canvas.current!.getContext('2d')!;
    const colours = COUNTER[unit.nation];
    g.setTransform(2, 0, 0, 2, 0, 0);
    g.fillStyle = colours.face;
    g.fillRect(0, 0, 30, 24);
    g.strokeStyle = g.fillStyle = colours.ink;
    g.lineWidth = 1.2;
    drawSymbol(g, arm, 5, 7.5, 20, 13, unit.unit_type === 'hq', unit.motorized);
    g.font = '600 7px "Barlow Condensed", sans-serif';
    g.textAlign = 'center';
    g.textBaseline = 'middle';
    g.fillText(echelonMark(unit.echelon), 15, 4);
  }, [unit.nation, arm, unit.unit_type, unit.motorized, unit.echelon]);
  return <canvas ref={canvas} class="symbol" width={60} height={48} aria-hidden="true" />;
}

/** The unit's own map counter, enlarged; Rommel shows his portrait. */
export function CounterPreview({ unit }: { unit: Unit }) {
  const canvas = useRef<HTMLCanvasElement>(null);
  useLayoutEffect(() => {
    const g = canvas.current!.getContext('2d')!;
    const draw = () => {
      g.clearRect(0, 0, 192, 192);
      drawCounter(g, { hexId: unit.hex ?? '', side: unit.side, units: [unit], top: unit, strength: unit.strength_points }, 90, 90, 168);
    };
    draw();
    if (unit.id === 'unit:de:rommel') loadPortrait(draw);
  }, [unit]);
  return <canvas ref={canvas} class="counter-preview" width={192} height={192} aria-hidden="true" />;
}

/** Rommel's portrait as the game's crest, in a square die-cut frame. */
export function RommelCrest() {
  const boot = (window as unknown as { __CNA_BOOT__?: { rommelIconUrl?: string } }).__CNA_BOOT__;
  return <img class="crest" src={boot?.rommelIconUrl || 'images/rommel.png'} alt="" width={30} height={30} />;
}

/** Rule numbers that open the rule text in place. */
export function RuleRefs({ code }: { code: string | null }) {
  if (!code) return null;
  return <span class="rule-refs">{ruleRefs(code).map((r) => <RuleRef key={r} code={r} />)}</span>;
}

function RuleRef({ code }: { code: string }) {
  const [anchor, setAnchor] = useState<DOMRect | null>(null);
  return (
    <>
      <button
        type="button" class="rule-ref mono" aria-haspopup="dialog" title={`Look up rule ${code}`}
        onClick={(e) => { e.stopPropagation(); setAnchor(anchor ? null : e.currentTarget.getBoundingClientRect()); }}
      >§{code}</button>
      {anchor && <RulePopover code={code} anchor={anchor} onClose={() => setAnchor(null)} />}
    </>
  );
}

function RulePopover({ code, anchor, onClose }: { code: string; anchor: DOMRect; onClose: () => void }) {
  const box = useRef<HTMLDivElement>(null);
  const [result, setResult] = useState<RuleEntry[] | string | null>(null);
  useEffect(() => {
    let current = true;
    getStore().api?.rule(code).then(
      (entries) => current && setResult(entries),
      (error: Error) => current && setResult(error.message),
    );
    return () => void (current = false);
  }, [code]);
  useLayoutEffect(() => {
    const el = box.current!;
    if (!el.matches(':popover-open')) el.showPopover();
    const { width, height } = el.getBoundingClientRect();
    el.style.left = `${Math.max(8, Math.min(anchor.left, innerWidth - width - 8))}px`;
    const below = anchor.bottom + 6;
    el.style.top = `${below + height < innerHeight - 8 ? below : Math.max(8, anchor.top - height - 6)}px`;
  }, [result]);
  return (
    <div
      ref={box} class="rule-pop" popover="auto" role="dialog" aria-label={`Rule ${code}`}
      onClick={(e) => e.stopPropagation()}
      onToggle={(e) => (e as unknown as ToggleEvent).newState === 'closed' && onClose()}
    >
      {result === null ? <p class="quiet">Looking up §{code}…</p>
        : typeof result === 'string' ? <p class="bad">{result}</p>
          : !result.length ? <p>No text is stored for §{code}.</p>
            : result.map((entry) => (
              <article key={entry.ref}>
                <h3><span class="mono">§{entry.ref.includes('/') ? code : entry.ref}</span> {entry.title}</h3>
                <Markdown source={entry.body} />
                {entry.source && <p class="source mono">{entry.source}</p>}
              </article>
            ))}
    </div>
  );
}

/** A modal that follows the store: it closes through `onClose` for Escape, the button and the backdrop. `masthead` prints in place of the plain title. */
export function Modal({ title, masthead, children, onClose, wide }: { title: string; masthead?: ComponentChildren; children: ComponentChildren; onClose: () => void; wide?: boolean }) {
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(() => dialog.current!.showModal(), []);
  return (
    <dialog
      ref={dialog} class={wide ? 'wide' : ''} aria-label={title}
      onCancel={(e) => { e.preventDefault(); onClose(); }}
      onMouseDown={(e) => e.target === dialog.current && onClose()}
    >
      <div class="modal">
        <header>{masthead ?? <h2>{title}</h2>}<button type="button" class="close" aria-label="Close" onClick={onClose}>×</button></header>
        {children}
      </div>
    </dialog>
  );
}
