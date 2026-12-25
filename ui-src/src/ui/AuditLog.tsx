import { Fragment, type ComponentChildren } from 'preact';
import { useMemo, useState } from 'preact/hooks';
import { actorLabel, causeLabel, clock, dateLabel, phaseLabel, readable, words } from '../format';
import {
  exportReplay, fogSide, historyComplete, loadEarlierEvents, loadFullHistory, set, shownState, stageLog, useStore, type LogScope,
} from '../store';
import type { GameEvent, GameState, Json, StaffMessage } from '../types';
import { AiTelemetry } from './AiTelemetry';
import { Choice, HexLink, RuleRefs, Tabs } from './parts';

const CATEGORIES = ['all', 'combat', 'movement', 'logistics', 'air', 'ai', 'system'] as const;
type Category = (typeof CATEGORIES)[number];
const LABEL = (c: Category) => (c === 'ai' ? 'AI' : words(c));
const PAGE = 120;

type LogTab = 'events' | 'telemetry';

export function AuditLog() {
  const [tab, setTab] = useState<LogTab>('events');
  const tabs = <Tabs<LogTab> label="Audit Log" value={tab} onChange={setTab} tabs={[{ id: 'events', label: 'Event log' }, { id: 'telemetry', label: 'AI telemetry' }]} />;
  return tab === 'events' ? <EventLog tabs={tabs} /> : <AiTelemetry tabs={tabs} />;
}

function EventLog({ tabs }: { tabs: ComponentChildren }) {
  const s = useStore((all) => all);
  const [category, setCategory] = useState<Category>('all');
  const [shown, setShown] = useState(PAGE);
  const [open, setOpen] = useState<string | null>(null);
  const [query, setQuery] = useState('');
  const state = shownState(s);
  const point = s.replay ? s.timeline[s.replay.index] : undefined;
  const stage = stageLog(s);
  const scope = point ? s.logScope : 'all';
  const side = fogSide(s);
  const events = useMemo(() => {
    if (!point) return s.events;
    if (scope === 'stage') return stage.events;
    // The stage's own record is complete even where the loaded history does not reach it.
    const known = new Set(stage.events.map((e) => e.seq));
    return [...s.events.filter((e) => e.seq <= point.seq && !known.has(e.seq)), ...stage.events].sort((a, b) => a.seq - b.seq);
  }, [s.events, s.replay, s.timeline, scope]);
  const terms = query.toLowerCase().split(/\s+/).filter(Boolean);
  const found = (text: string) => terms.every((t) => text.includes(t));
  const matching = useMemo(
    () => events.filter((e) => (category === 'all' || e.category === category) && (!terms.length || found(searchText(e, state)))).reverse(),
    [events, category, query, state],
  );
  const dispatches = !point || (category !== 'all' && category !== 'ai') ? [] : (scope === 'stage'
    ? stage.messages
    : s.messages.filter((m) => m.seq <= point.seq && (!side || m.side === side))
  ).filter((m) => found(`${m.side} ${m.role} ${m.recipient} ${words(m.kind)} ${m.content}`.toLowerCase()));
  const complete = scope === 'stage' ? stage.complete : historyComplete(s);
  const reset = () => setShown(PAGE);
  let heading = '';
  return (
    <>
      <div class="drawer-head">
        {tabs}
        <Choice<Category> label="Category" value={category} options={CATEGORIES.map((id) => ({ id, label: LABEL(id) }))} onChange={(id) => { setCategory(id); reset(); }} />
        <input class="log-search" type="search" value={query} placeholder="Search the log" aria-label="Search the log" onInput={(e) => { setQuery(e.currentTarget.value); reset(); }} />
        <span class="quiet mono" role="status">{matching.length === events.length ? events.length : `${matching.length} of ${events.length}`} entries</span>
        <button type="button" class="log-export" disabled={!!s.busy} onClick={() => void exportReplay()}>Export full log (JSON)</button>
      </div>
      {point && (
        <div class="replay-banner">
          <b>[Replay log · GT {point.turn}/{point.opstage} · Opstage {point.opstage}]</b>
          <Choice<LogScope>
            label="Entries shown" value={scope} onChange={(logScope) => { set({ logScope }); reset(); }}
            options={[{ id: 'stage', label: 'This stage' }, { id: 'all', label: 'All up to here' }]}
          />
          <span>{s.replay?.loading ? 'Loading' : scope === 'stage' && stage.prevSeq !== null ? `Nos. ${stage.prevSeq + 1} to ${point.seq}` : `Up to No. ${point.seq}`}</span>
        </div>
      )}
      <div class="drawer-body">
        {!complete && (
          <div class="log-gap">
            <span>{events.length ? `Entries before No. ${events[0]!.seq} are not all loaded` : 'The entries for this part of the campaign are not loaded'}{terms.length > 0 && ', so the search does not cover them'}.</span>
            {!point && <button type="button" disabled={!!s.busy} onClick={() => void loadEarlierEvents()}>Load earlier entries</button>}
            <button type="button" class="primary" disabled={!!s.busy} onClick={() => void loadFullHistory()}>Load full history</button>
          </div>
        )}
        {dispatches.length > 0 && (
          <details class="dispatches" open={terms.length > 0}>
            <summary>Staff dispatches<span class="count">{dispatches.length}</span></summary>
            <ol>{[...dispatches].reverse().map((m) => <Dispatch key={m.id} message={m} />)}</ol>
          </details>
        )}
        {!matching.length && complete && (
          <p class="empty">{terms.length ? `No ${category === 'all' ? '' : `${LABEL(category)} `}entries match “${query.trim()}”.`
            : category !== 'all' ? `No ${LABEL(category)} entries ${scope === 'stage' ? 'in this Operations Stage' : 'in the record'}.`
              : point ? 'Nothing was recorded in this Operations Stage.' : 'Nothing has happened yet. Step or play the campaign to begin the record.'}</p>
        )}
        <ol class="log">
          {matching.slice(0, shown).map((e) => {
            const key = `${e.seq}:${e.id}`;
            const at = `${e.turn}/${e.opstage}/${e.phase}`;
            const first = at !== heading;
            heading = at;
            return (
              <Fragment key={key}>
                {first && <li class="log-phase"><b class="mono">GT {e.turn}/{e.opstage}</b> {phaseLabel(e.phase)} <span>{dateLabel(e.turn)}</span></li>}
                <Entry event={e} state={state} open={open === key} onToggle={() => setOpen(open === key ? null : key)} />
              </Fragment>
            );
          })}
        </ol>
        {matching.length > shown && <button type="button" class="wide-button" onClick={() => setShown(shown + PAGE)}>Show {Math.min(PAGE, matching.length - shown)} more</button>}
      </div>
    </>
  );
}

/** An entry's fixed text, kept because long records are searched on every keystroke. */
const rawText = new WeakMap<GameEvent, string>();
/** Everything an entry can be found by: what the row shows, and the full record behind it. */
function searchText(e: GameEvent, state: GameState | null): string {
  let raw = rawText.get(e);
  if (!raw) rawText.set(e, raw = JSON.stringify([e.seq, e.category, e.actor, phaseLabel(e.phase), e.rule_ref, e.cause, e.prev, e.next, e.payload]));
  return `${raw} ${readable(e.summary, state)} ${actorLabel(e.actor, state)} ${e.cause ? causeLabel(e.cause) : ''}`.toLowerCase();
}

function Dispatch({ message: m }: { message: StaffMessage }) {
  return (
    <li>
      <p><b class={m.side}>{m.side === 'axis' ? 'Axis' : 'CW'}</b> {words(m.role)}{m.recipient && <> to {words(m.recipient)}</>} <span>{words(m.kind)}, GT {m.turn}/{m.opstage}, {phaseLabel(m.phase)}</span></p>
      <blockquote>{m.content}</blockquote>
    </li>
  );
}

function Entry({ event: e, state, open, onToggle }: { event: GameEvent; state: GameState | null; open: boolean; onToggle: () => void }) {
  return (
    <li class={`entry ${e.category}`}>
      <button type="button" aria-expanded={open} onClick={onToggle}>
        <span class="mono seq">{e.seq}</span>
        <span class="cat">{e.category === 'ai' ? 'AI' : words(e.category)}</span>
        <span class="summary">{readable(e.summary, state)}</span>
        <span class="who">{actorLabel(e.actor, state)}</span>
      </button>
      {open && (
        <dl class="entry-detail">
          <div><dt>Actor</dt><dd>{actorLabel(e.actor, state)}</dd></div>
          <div><dt>Cause</dt><dd>{e.cause ? readable(causeLabel(e.cause), state) : 'None recorded beyond the summary'}</dd></div>
          <div><dt>Rule ref</dt><dd>{e.rule_ref ? <RuleRefs code={e.rule_ref} /> : 'None cited'}</dd></div>
          <div><dt>Prev → next</dt><dd><Change prev={e.prev} next={e.next} state={state} /></dd></div>
          <div><dt>Payload</dt><dd>{Object.keys(e.payload).length ? <Value value={e.payload} state={state} /> : 'None recorded'}</dd></div>
          {e.created_at && <div><dt>Recorded</dt><dd>{clock(e.created_at)}</dd></div>}
          <div><dt>JSON</dt><dd><details><summary>Full record</summary><pre>{JSON.stringify(e, null, 2)}</pre></details></dd></div>
        </dl>
      )}
    </li>
  );
}

const isMap = (v: Json): v is Record<string, Json> => !!v && typeof v === 'object' && !Array.isArray(v);

/** Before and after, field by field where both are records, leaving out fields that did not change. */
function Change({ prev, next, state }: { prev: Json; next: Json; state: GameState | null }) {
  if (prev === null && next === null) return <>No state value recorded</>;
  if (!isMap(prev) && !isMap(next)) return <span class="delta"><Value value={prev} state={state} /><i>→</i><Value value={next} state={state} /></span>;
  const from = isMap(prev) ? prev : {};
  const to = isMap(next) ? next : {};
  const keys = [...new Set([...Object.keys(from), ...Object.keys(to)])].filter((k) => JSON.stringify(from[k]) !== JSON.stringify(to[k]));
  if (!keys.length) return <>No difference</>;
  return (
    <ul class="deltas">
      {keys.map((k) => (
        <li key={k}><span>{readable(/[:]/.test(k) ? k : words(k), state)}</span><span class="delta"><Value value={from[k] ?? null} state={state} /><i>→</i><Value value={to[k] ?? null} state={state} /></span></li>
      ))}
    </ul>
  );
}

function Value({ value, state }: { value: Json; state: GameState | null }) {
  if (value === null || value === '') return <span class="quiet">none</span>;
  if (typeof value === 'boolean') return <>{value ? 'Yes' : 'No'}</>;
  if (typeof value === 'string') return /^[A-EM]\d{4}$/.test(value) ? <HexLink hex={value} /> : <>{readable(/^(turn|op)_[a-z_]+$/.test(value) ? phaseLabel(value) : /^[a-z_]+$/.test(value) ? words(value) : value, state)}</>;
  if (typeof value === 'number') return <span class="mono">{String(value).replace('-', '−')}</span>;
  if (Array.isArray(value)) {
    if (!value.length) return <span class="quiet">none</span>;
    return <span class="values">{value.map((v, i) => <span key={i}><Value value={v} state={state} /></span>)}</span>;
  }
  return <dl class="nested">{Object.entries(value).map(([k, v]) => <div key={k}><dt>{readable(k.includes(':') ? k : words(k), state)}</dt><dd><Value value={v} state={state} /></dd></div>)}</dl>;
}
