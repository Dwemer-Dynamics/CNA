import type { ComponentChildren } from 'preact';
import { useEffect, useState } from 'preact/hooks';
import { aircraftName, words } from '../format';
import { TERRAIN } from '../map/Palette';
import { set, useStore } from '../store';
import type { Json, TableData, TableGroup } from '../types';
import { Modal, Tabs } from './parts';

const Folder = () => <h2>Charts &amp; Tables<small>Fold-out folder</small></h2>;

/** Every rule chart the engine reads, grouped as on the game's control sheets. */
export function Charts() {
  const api = useStore((s) => s.api!);
  const [groups, setGroups] = useState<TableGroup[] | string | null>(null);
  const [group, setGroup] = useState('land_crt');
  const [open, setOpen] = useState<string | null>(null);
  const [query, setQuery] = useState('');

  useEffect(() => {
    if (!api.demo) api.tablesList().then(setGroups, (error: Error) => setGroups(error.message));
  }, []);

  const close = () => set({ modal: null });
  if (api.demo || !Array.isArray(groups)) {
    return (
      <Modal title="Reference charts" masthead={<Folder />} onClose={close} wide>
        <div class="modal-body">
          {api.demo ? <p class="lede">The charts are read from the campaign server, so this demonstration does not include them. Install the mod in DwemerDistro to look them up.</p>
            : typeof groups === 'string' ? <p class="bad">{groups}</p>
              : <p class="quiet">Loading charts…</p>}
        </div>
      </Modal>
    );
  }
  const text = query.trim().toLowerCase();
  const found = groups.map((g) => ({ ...g, tables: g.tables.filter((t) => `${t.name} ${t.id}`.toLowerCase().includes(text)) }));
  // A search that misses the open category moves to the first one it hits.
  const shown = found.find((g) => g.id === group && g.tables.length) ?? found.find((g) => g.tables.length);
  const chart = shown?.tables.find((t) => t.id === open) ?? shown?.tables[0];
  return (
    <Modal title="Reference charts" masthead={<Folder />} onClose={close} wide>
      <Tabs label="Chart categories" value={shown?.id ?? group} onChange={setGroup} tabs={found.map((g) => ({ id: g.id, label: g.label, count: g.tables.length }))} />
      <div class="charts">
        <div class="chart-list">
          <input type="search" placeholder="Find a chart" aria-label="Find a chart" value={query} onInput={(e) => setQuery(e.currentTarget.value)} />
          {shown ? (
            <ul>{shown.tables.map((t) => <li key={t.id}><button type="button" aria-current={t.id === chart?.id} onClick={() => { setGroup(shown.id); setOpen(t.id); }}>{t.name}</button></li>)}</ul>
          ) : <p class="quiet">No chart matches “{query.trim()}”.</p>}
        </div>
        {chart && <Chart key={chart.id} id={chart.id} />}
      </div>
    </Modal>
  );
}

function Chart({ id }: { id: string }) {
  const api = useStore((s) => s.api!);
  const [data, setData] = useState<TableData | string | null>(null);
  useEffect(() => {
    let current = true;
    api.tableData(id).then((table) => current && setData(table), (error: Error) => current && setData(error.message));
    return () => void (current = false);
  }, []);
  if (!data) return <div class="chart"><p class="quiet">Loading chart…</p></div>;
  if (typeof data === 'string') return <div class="chart"><p class="bad">{data}</p></div>;
  const { table: _, sources, notes, ...body } = data.table;
  const columns = Array.isArray(body.columns) ? body.columns.filter(isObject) : [];
  // Column headings are already printed over the results.
  if (columns.length && columns.every((c) => Object.keys(c).every((k) => ['id', 'min', 'max', 'from', 'to'].includes(k)))) delete body.columns;
  const parts = Object.entries(body);
  const facts = parts.filter(([, v]) => !v || typeof v !== 'object');
  // The case number is printed in the chart's name or, failing that, its source.
  const number = [data.name, ...strings(sources)].map((x) => /\b\d{1,2}\.\d{1,3}\b/.exec(String(x))?.[0]).find(Boolean);
  return (
    <div class="chart">
      <header>
        <h3>{number && <span class="case mono">[{number}]</span>}{data.name}</h3>
        {data.errata_applied
          ? <span class="stamp errata" title="Where the official errata correct this chart, the corrected value is shown.">[Errata]</span>
          : <span class="source-tag" title="This campaign plays the charts as first printed.">As printed</span>}
        {strings(sources).map((x) => <span key={x} class="source-tag mono">{x}</span>)}
      </header>
      {facts.length > 0 && <dl class="facts">{facts.map(([k, v]) => <div key={k}><dt>{words(k)}</dt><dd><Value value={v} /></dd></div>)}</dl>}
      {parts.filter(([, v]) => v && typeof v === 'object').map(([k, v]) => (
        <section key={k}>{k !== 'rows' && <h4>{words(k)}</h4>}<Block value={v} columns={columns} /></section>
      ))}
      {strings(notes).length > 0 && <details class="chart-notes"><summary>Notes on this chart</summary><ul>{strings(notes).map((n) => <li key={n}>{n}</li>)}</ul></details>}
    </div>
  );
}

// ── Any table shape ───────────────────────────────────────────────────────

type Obj = Record<string, Json>;
const isObject = (v: Json | undefined): v is Obj => !!v && typeof v === 'object' && !Array.isArray(v);
const only = (v: Obj, a: string, b: string) => { const keys = Object.keys(v); return keys.length > 0 && keys.every((k) => k === a || k === b); };
const isRange = (v: Obj) => only(v, 'from', 'to') || only(v, 'min', 'max');
const isGroup = (v: Json | undefined): v is Obj => isObject(v) && !isRange(v);
const strings = (v: Json | undefined) => (Array.isArray(v) ? v.filter((x) => typeof x === 'string') : []);

function rangeText(v: Obj): string {
  const from = v.from ?? v.min ?? null;
  const to = v.to ?? v.max ?? null;
  if (from === null) return to === null ? 'Any' : `${to} or less`;
  if (to === null) return `${from}+`;
  return from === to ? String(from) : `${from} to ${to}`;
}

/** Engine ids read as words; anything already written for a reader stays as it is. */
function label(text: string): string {
  if (text.startsWith('aircraft:')) return aircraftName(text);
  return /^[a-z][a-z0-9]*([-_:][a-z0-9]+)*$/.test(text) ? words(text.replace(/^(unit|weapon):([a-z]+:)?/, '')) : text;
}

/** Terrain ids carry their map colour. */
const Swatch = ({ value }: { value: Json | undefined }) => {
  const terrain = typeof value === 'string' && Object.hasOwn(TERRAIN, value) ? TERRAIN[value as keyof typeof TERRAIN] : null;
  return terrain && <i class="swatch" style={{ background: terrain.fill }} />;
};

/** One cell: a number, a dice range, a list or a short set of named values. */
function Value({ value }: { value: Json | undefined }): ComponentChildren {
  if (value === null || value === undefined || (Array.isArray(value) && !value.length)) return <span class="quiet">–</span>;
  if (typeof value === 'boolean') return value ? 'Yes' : 'No';
  if (typeof value === 'number') return String(Math.round(value * 1000) / 1000).replace('-', '−');
  if (typeof value === 'string') return label(value);
  if (Array.isArray(value)) return value.map((v, i) => <>{i > 0 && (isGroup(v) ? <br /> : ', ')}<Value value={v} /></>);
  if (isRange(value)) return rangeText(value);
  return Object.entries(value).filter(([k]) => k !== 'sources').map(([k, v], i) => <>{i > 0 && '; '}<span class="quiet">{words(k)}</span> <Value value={v} /></>);
}

/** Lists of records and keyed records become tables; mixed objects become headed parts. */
function Block({ value, columns }: { value: Json; columns: Obj[] }): ComponentChildren {
  if (Array.isArray(value)) {
    if (!value.length || !value.every(isGroup)) return <p><Value value={value} /></p>;
    if (!value.some((r) => Array.isArray(r.rows))) return <Grid rows={value} columns={columns} />;
    return value.map(({ rows, sources: _, ...head }, i) => <div key={i} class="chart-part"><h5><Value value={head} /></h5>{rows && <Block value={rows} columns={columns} />}</div>);
  }
  if (!isGroup(value)) return <p><Value value={value} /></p>;
  const entries = Object.entries(value);
  const flat = (v: Json) => isGroup(v) && !Object.values(v).some((x) => isGroup(x) || (Array.isArray(x) && x.some(isGroup)));
  if (entries.length > 1 && entries.every(([, v]) => flat(v))) {
    return <Grid rows={entries.map(([k, v]) => ({ ' ': k, ...(v as Obj) }))} columns={columns} />;
  }
  const plain = entries.filter(([, v]) => !v || typeof v !== 'object' || (isObject(v) && isRange(v)));
  return (
    <>
      {plain.length > 0 && <dl class="facts">{plain.map(([k, v]) => <div key={k}><dt>{label(k)}</dt><dd><Value value={v} /></dd></div>)}</dl>}
      {entries.filter((e) => !plain.includes(e)).map(([k, v]) => <div key={k} class="chart-part"><h5>{label(k)}</h5><Block value={v} columns={columns} /></div>)}
    </>
  );
}

/** Folds "one record per result" into the printed grid: strength across, result down, dice inside. */
function pivot(rows: Obj[]): Obj[] {
  const out = new Map<string, Obj>();
  for (const { column, dice, sources: _, ...head } of rows) {
    const key = JSON.stringify(head);
    const row = out.get(key) ?? { ...head, dice: {} };
    (row.dice as Obj)[String(column)] = dice ?? null;
    out.set(key, row);
  }
  return [...out.values()];
}

interface Heading { group: string; label: string; key: string; read: (row: Obj) => Json | undefined }

function Grid({ rows: raw, columns }: { rows: Obj[]; columns: Obj[] }) {
  const rows = raw.every((r) => 'column' in r && 'dice' in r) ? pivot(raw) : raw;
  const ids = columns.map((c) => (typeof c.id === 'string' ? c.id : isRange(c) ? rangeText(c) : Object.values(c).map((v) => (isObject(v) ? rangeText(v) : String(v))).join(' / ')));
  const rank = (key: string) => (ids.includes(key) ? ids.indexOf(key) : ids.length);
  const keys = [...new Set(rows.flatMap((r) => Object.keys(r)))]
    // A source is worth a column only when the rows come from different pages.
    .filter((k) => k !== 'sources' || new Set(rows.map((r) => JSON.stringify(r.sources))).size > 1);
  const headings = keys.flatMap((k): Heading[] => {
    const values = rows.map((r) => r[k]).filter((v) => v !== null && v !== undefined);
    // Results listed in column order spread across the chart's own headings.
    if (ids.length > 1 && values.length && values.every((v) => Array.isArray(v) && v.length === ids.length)) {
      return ids.map((id, i) => ({ group: k, label: id, key: id, read: (row) => (row[k] as Json[] | null | undefined)?.[i] }));
    }
    const inner = values.length && values.every(isGroup) ? [...new Set(values.flatMap((v) => Object.keys(v)))] : [];
    if (inner.length && inner.length <= 24) {
      return inner.sort((a, b) => rank(a) - rank(b)).map((x) => ({ group: k, label: label(x), key: x, read: (row) => (row[k] as Obj | null | undefined)?.[x] }));
    }
    return [{ group: '', label: k === ' ' ? '' : label(k), key: k, read: (row) => row[k] }];
  });
  // Rows keyed by column id read left to right in the chart's order; JavaScript lists numeric keys first.
  if (headings.every((h) => !h.group)) headings.sort((a, b) => (ids.includes(a.key) ? rank(a.key) : -1) - (ids.includes(b.key) ? rank(b.key) : -1));
  const groups = headings.reduce<{ name: string; span: number }[]>((all, h) => {
    const last = all.at(-1);
    if (last && last.name === h.group) last.span++;
    else all.push({ name: h.group, span: 1 });
    return all;
  }, []);
  const numeric = headings.map((h) => rows.every((r) => { const v = h.read(r); return v === null || v === undefined || typeof v === 'number' || (isObject(v) && isRange(v)); }));
  return (
    <div class="sheet">
      <table>
        <thead>
          {groups.some((g) => g.name) && <tr class="groups">{groups.map((g, i) => <th key={i} colSpan={g.span}>{g.name && label(g.name)}</th>)}</tr>}
          <tr>{headings.map((h, i) => <th key={i} class={numeric[i] ? 'n' : ''}>{h.label}</th>)}</tr>
        </thead>
        <tbody>{rows.map((r, i) => <tr key={i}>{headings.map((h, j) => <td key={j} class={numeric[j] ? 'n' : ''}><Swatch value={h.read(r)} /><Value value={h.read(r)} /></td>)}</tr>)}</tbody>
      </table>
    </div>
  );
}
