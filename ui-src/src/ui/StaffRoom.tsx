import { useEffect, useRef, useState } from 'preact/hooks';
import { ROLES, clock, num, operationLabel, phaseLabel, readable, roleLabel, shortDate, titled, words } from '../format';
import { SIDE_NAME } from '../map/Palette';
import { councilInSession, fogSide, sendDirective, set, shownState, useStore } from '../store';
import type { AiDecision, AiLearning, AiMemory, AppliedDirective, CouncilProgress, Json, RoleId, Side, StaffMessage } from '../types';
import { Choice, HexLink, SideTag } from './parts';

const FILTERS = [{ id: 'all', label: 'All' }, { id: 'reports', label: 'Reports' }, { id: 'disagreements', label: 'Disputes' }, { id: 'orders', label: 'Orders' }, { id: 'decisions', label: 'Decisions' }] as const;
type Filter = (typeof FILTERS)[number]['id'];

const kindOf = (m: StaffMessage): Filter =>
  m.kind === 'disagreement' ? 'disagreements' : /directive/.test(m.kind) && m.kind !== 'directive_reply' ? 'orders' : 'reports';

export function StaffRoom() {
  const s = useStore((all) => all);
  const [filter, setFilter] = useState<Filter>('all');
  const list = useRef<HTMLDivElement>(null);
  const sees = fogSide(s);
  const limit = s.replay ? s.timeline[s.replay.index]?.seq ?? Infinity : Infinity;
  const known = (r: { side: Side; seq: number }) => (!sees || r.side === sees) && r.seq <= limit;
  const messages = s.messages.filter((m) => known(m) && (filter === 'all' || kindOf(m) === filter));
  const decisions = filter === 'all' || filter === 'decisions' ? s.decisions.filter(known).sort((a, b) => Number(a.id) - Number(b.id)) : [];
  const shown = [
    ...messages.map((m) => ({ key: `m${m.id}`, seq: m.seq, card: <Signal key={`m${m.id}`} message={m} /> })),
    ...decisions.map((d) => ({ key: `d${d.id}`, seq: d.seq, card: <DecisionSlip key={`d${d.id}`} decision={d} /> })),
  ].sort((a, b) => a.seq - b.seq);
  const latest = shown.at(-1)?.key;
  useEffect(() => {
    if (list.current) list.current.scrollTop = list.current.scrollHeight;
  }, [latest]);
  if (!s.view) return null;
  const council = councilInSession(s);
  return (
    <div class="staff-room">
      {council && <CouncilStrip council={council} />}
      <Choice label="Show" value={filter} options={FILTERS} onChange={setFilter} />
      <MemoryLedger memories={s.memories.filter(known)} bothSides={!sees} />
      {!s.replay && s.learning && <Credibility learning={s.learning} sees={sees} />}
      <div class="signals" ref={list}>
        {!shown.length && (
          <p class="empty">
            {filter === 'all' ? 'No signals yet. Staff officers report as their phases are played.'
              : filter === 'decisions' ? 'No decision slips yet. The staff files one for each stage choice it makes.' : 'No signals of this kind yet.'}
          </p>
        )}
        {shown.map((entry) => entry.card)}
      </div>
      {!s.replay && s.applied && (!sees || s.applied.side === sees) && <BindingOrder {...s.applied} />}
      {!s.replay && <Composer />}
    </div>
  );
}

/** The lessons the staff remembers, folded away until they are wanted. */
function MemoryLedger({ memories, bothSides }: { memories: AiMemory[]; bothSides: boolean }) {
  const state = useStore(shownState);
  if (!memories.length) return null;
  return (
    <details class="memory">
      <summary>[AAR memory · {memories.length}]</summary>
      <ul>
        {memories.map((m) => (
          <li key={m.id}>
            <p>
              {bothSides && <SideTag side={m.side} />}
              <span class="mono" title={shortDate(m.turn)}>GT {m.turn}/{m.opstage}</span>
              <b title={words(m.kind)}>{words(m.kind)}</b>
              {m.sector_hex && <HexLink hex={m.sector_hex} />}
              <span class="mono weight" title="Importance, out of 100">Imp. {m.importance}</span>
            </p>
            <p>{readable(m.summary, state)}</p>
          </li>
        ))}
      </ul>
    </details>
  );
}

/** The council's place in its three rounds, as it happens. */
function CouncilStrip({ council: { side, round, label } }: { council: CouncilProgress }) {
  const step = label && /^R\d/i.test(label) ? label : [round && `R${round}`, label ?? (round && COUNCIL_ROUND[round])].filter(Boolean).join(' ');
  return (
    <div class="council-strip" role="status">
      <p>[{['Council live', side && (side === 'cw' ? 'CW' : SIDE_NAME[side]), step].filter(Boolean).join(' · ')}]</p>
      <ol aria-hidden="true">
        {[1, 2, 3].map((r) => <li key={r} class={r === round ? 'now' : r < (round ?? 0) ? 'done' : ''} title={COUNCIL_ROUND[r]}>R{r}</li>)}
      </ol>
    </div>
  );
}

/** How far each officer has been proved right, and the hexes that have cost the most. */
function Credibility({ learning, sees }: { learning: AiLearning; sees: Side | null }) {
  const own = (r: { side: Side }) => !sees || r.side === sees;
  const scores = learning.credibility.filter(own);
  const threats = learning.sector_threats.filter(own).sort((a, b) => b.threat_score - a.threat_score).slice(0, 6);
  const staffs = (['axis', 'cw'] as Side[]).filter((side) => own({ side }))
    .map((side) => ({ side, plan: learning.campaign_phases?.[side], officers: ROLES.flatMap((r) => scores.find((c) => c.side === side && c.role === r.id) ?? []) }))
    .filter(({ plan, officers }) => plan?.campaign_phase || officers.length);
  if (!staffs.length && !threats.length) return null;
  return (
    <details class="memory credibility">
      <summary>[Staff credibility &amp; threats]</summary>
      <div>
        {staffs.map(({ side, plan, officers }) => (
          <section key={side}>
            <h4>
              <SideTag side={side} />
              {plan?.campaign_phase && <span class={`phase-badge ${plan.campaign_phase}`} title={plan.phase_turns_remaining ? `${plan.phase_turns_remaining} more Game-Turns planned` : undefined}>{words(plan.campaign_phase)}</span>}
              {plan?.operation_name && <span class="operation" title={plan.operation_name}>{operationLabel(plan.operation_name)}</span>}
              {plan?.schwerpunkt_hex && <HexLink hex={plan.schwerpunkt_hex} />}
            </h4>
            {officers.map((c) => (
              <div key={c.role} class="score" title={[`${roleLabel(c.role)}: ${c.score} out of 100, right ${c.hits}, wrong ${c.misses}`, c.last_reason].filter(Boolean).join('. ')}>
                <span>{c.role === 'cinc' ? 'C-in-C' : roleLabel(c.role)}</span>
                <span class="gauge-bar"><i style={{ width: `${Math.max(0, Math.min(100, c.score))}%` }} /></span>
                <span class="mono"><b>{Math.round(c.score)}</b> (+{c.hits}/-{c.misses})</span>
              </div>
            ))}
          </section>
        ))}
        {threats.length > 0 && (
          <section>
            <h4>Sector threats</h4>
            <ul>
              {threats.map((t) => (
                <li key={`${t.side}:${t.hex}`} title={t.note || undefined}>
                  {!sees && <SideTag side={t.side} />}<HexLink hex={t.hex} />
                  <span class="mono">· Threat {Math.round(t.threat_score)} · {num(t.losses)} {t.losses === 1 ? 'loss' : 'losses'}</span>
                </li>
              ))}
            </ul>
          </section>
        )}
      </div>
    </details>
  );
}

/** What the server made of the last binding order. */
function BindingOrder({ side, order: o }: { side: Side; order: AppliedDirective }) {
  const target = o.schwerpunkt_hex || o.priority_hexes?.[0];
  const also = [
    o.operation_name && operationLabel(o.operation_name), o.air_priority && `${words(o.air_priority)} in the air`,
    o.assault_doctrine && words(o.assault_doctrine), o.min_attack_odds && `${o.min_attack_odds}:1 or better`, o.ration_policy && `${words(o.ration_policy)} rations`,
  ].filter(Boolean).join(' · ');
  return (
    <div class="binding" role="status" title={o.human_intent}>
      <SideTag side={side} />
      <p>
        <b>Applied: {words(o.campaign_phase || o.posture)}{target && <> → <HexLink hex={target} /></>}{o.supply_priority && ` · ${words(o.supply_priority)} priority`}</b>
        {also && <small>{also}</small>}
      </p>
      <button type="button" aria-label="Put the order away" onClick={() => set({ applied: null })}>×</button>
    </div>
  );
}

/** One stage choice, printed as a slip with the options that were on the table. */
function DecisionSlip({ decision: d }: { decision: AiDecision }) {
  const state = useStore(shownState);
  // A fallback is the baseline's choice, so it never carries the provider's name or confidence.
  const badge = d.source === 'baseline' ? 'Baseline'
    : [d.source === 'mock' ? 'Mock' : d.provider ?? 'Provider', d.confidence?.toFixed(2)].filter(Boolean).join(' · ');
  return (
    <article class={`signal slip ${d.side}`}>
      <header>
        <p><b>Decision slip</b><span title={shortDate(d.turn)}>· GT {d.turn}/{d.opstage}</span><span class="mono">No. {d.seq}</span></p>
        <dl>
          <div><dt>Decision</dt><dd>{titled(d.decision_key)}</dd></div>
          <div><dt>Officer</dt><dd>{roleLabel(d.role)}</dd></div>
          <div><dt>Side</dt><dd>{d.side === 'cw' ? 'CW' : SIDE_NAME[d.side]}</dd></div>
        </dl>
      </header>
      <div class="slip-verdict"><span class="signal-tag">{badge}</span><span class="signal-stamp">{d.candidates.find((c) => c.id === d.chosen_id)?.label ?? words(d.chosen_id)}</span></div>
      <ul>
        {d.candidates.map((c) => {
          const chosen = c.id === d.chosen_id;
          return (
            <li key={c.id}>
              <span>{chosen ? '[✓]' : '[ ]'}</span>
              <div>{chosen ? <b>{c.label}</b> : c.label}{c.cues && <small>{c.cues}</small>}</div>
            </li>
          );
        })}
      </ul>
      {d.rationale && <p>{readable(d.rationale, state)}</p>}
      <footer>
        {phaseLabel(d.phase)}
        {d.source === 'baseline' && d.reason && `. Baseline used: ${words(d.reason).toLowerCase()}`}
        {d.source === 'provider' && d.model && `. ${d.model}`}. {d.latency_ms} ms
        {d.created_at && <time dateTime={d.created_at}>, {clock(d.created_at)}</time>}
      </footer>
    </article>
  );
}

const COUNCIL_ROUND: Record<string, string> = { 1: 'brief', 2: 'rebuttal', 3: 'C-in-C order' };
const STRUCTURED: [key: string, label: string][] = [
  ['objective', 'Objective'], ['topic', 'Dispute over'], ['posture', 'Posture'], ['supply_priority', 'Supply priority'], ['air_priority', 'Air priority'], ['risk_tolerance', 'Risk'],
];

/** One dispatch, set out on its army's signal form. */
function Signal({ message: m }: { message: StaffMessage }) {
  const state = useStore(shownState);
  const human = m.provider === 'human';
  const field = (key: string) => {
    const value = m.structured[key];
    return typeof value === 'string' || typeof value === 'number' ? (typeof value === 'string' ? readable(words(value), state) : num(value)) : null;
  };
  const list = (value: Json | undefined) => (Array.isArray(value) ? value.filter((v): v is string => typeof v === 'string') : []);
  const hexes = list(m.structured.priority_hexes);
  const advice = list(m.structured.recommendations);
  const facts = STRUCTURED.map(([key, label]) => [label, field(key)] as const).filter(([, value]) => value && !m.content.includes(value));
  const round = String(m.structured.council_round);
  // Without a debate the order comes in round 1 or 2, so its kind names it.
  const roundName = COUNCIL_ROUND[round] && (m.kind === 'directive' ? COUNCIL_ROUND[3] : COUNCIL_ROUND[round]);
  const operation = m.structured.operation_name;
  const archetype = m.structured.commander_archetype;
  // One tag at most: the operation's name, or else the officer's personality.
  const inkTag = typeof operation === 'string' && operation.trim() ? operationLabel(operation)
    : typeof archetype === 'string' && archetype.trim() && archetype !== 'custom' ? words(archetype.replace(/\s*\(.*\)/, '')) : null;
  const stamp = m.kind === 'disagreement' ? 'Disagreement' : kindOf(m) === 'orders' ? 'Directive' : hexes.length > 0 ? 'Priority' : null;
  return (
    <article class={`signal ${m.side} ${kindOf(m)}${human ? ' human' : ''}`}>
      <header>
        <p>{m.side === 'cw' ? <><b>Army Form C.2121</b> Message form</> : <><b>Funkspruch</b> Signal form</>}{roundName && <span class="signal-tag">R{round} {roundName}</span>}{inkTag && <span class="signal-tag ink" title={inkTag}>{inkTag}</span>}<span class="mono">No. {m.seq}</span></p>
        <dl>
          <div><dt>From</dt><dd>{human ? 'You' : roleLabel(m.role)}</dd></div>
          <div><dt>To</dt><dd>{!m.recipient || m.recipient === 'all' ? 'All staff' : roleLabel(m.recipient)}</dd></div>
          <div><dt>Turn</dt><dd title={shortDate(m.turn)}>GT {m.turn}/{m.opstage}</dd></div>
        </dl>
      </header>
      {stamp && <span class="signal-stamp">{stamp}</span>}
      <p>{readable(m.content, state)}</p>
      {(facts.length > 0 || hexes.length > 0) && (
        <dl class="signal-facts">
          {facts.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}
          {hexes.length > 0 && <div><dt>Priority hexes</dt><dd>{hexes.map((h) => <HexLink key={h} hex={h} />)}</dd></div>}
        </dl>
      )}
      {advice.length > 0 && <ul>{advice.map((line) => <li key={line}>{readable(line, state)}</li>)}</ul>}
      <footer>
        {SIDE_NAME[m.side]}, {phaseLabel(m.phase)}
        {m.provider === 'sample' ? '. Written sample, not AI output' : m.provider && !human ? `. ${m.provider === 'mock' ? 'Built-in staff' : `${m.provider}${m.model ? `, ${m.model}` : ''}`}${m.latency_ms ? `, ${num(m.latency_ms / 1000)} s` : ''}` : ''}
        {m.created_at && <time dateTime={m.created_at}>, {clock(m.created_at)}</time>}
      </footer>
    </article>
  );
}

/** The order form. It folds to one line while the staffs run themselves, and opens when the human takes a command. */
function Composer() {
  const { mode, human_side } = useStore((s) => s.view!.campaign);
  const busy = useStore((s) => s.busy);
  const demo = useStore((s) => s.api!.demo);
  const [side, setSide] = useState<Side>(human_side ?? 'cw');
  const [role, setRole] = useState<RoleId>('cinc');
  const [text, setText] = useState('');
  const commanding = mode !== 'spectator';
  const [open, setOpen] = useState(commanding);
  // An order to the C-in-C binds the staff unless the human says otherwise.
  const [binding, setBinding] = useState(commanding);
  useEffect(() => {
    setOpen(commanding);
    setBinding(commanding && role === 'cinc');
  }, [commanding]);
  const to = mode === 'player' ? human_side! : side;
  const toggle = (
    <button type="button" class="composer-toggle" aria-expanded={open} onClick={() => setOpen(!open)}>Send staff signal <i aria-hidden="true">{open ? '▾' : '▸'}</i></button>
  );
  if (!open) return toggle;
  return (
    <>
    {toggle}
    <form
      class="composer"
      onSubmit={async (e) => {
        e.preventDefault();
        if (text.trim() && await sendDirective(to, role, text.trim(), binding)) setText('');
      }}
    >
      <div class="composer-to">
        {mode !== 'player' && (
          <select aria-label="Side" value={side} onChange={(e) => setSide(e.currentTarget.value as Side)}>
            <option value="axis">Axis</option><option value="cw">Commonwealth</option>
          </select>
        )}
        <select aria-label="Officer" value={role} onChange={(e) => {
          const next = e.currentTarget.value as RoleId;
          setRole(next);
          setBinding(commanding && next === 'cinc');
        }}>
          {ROLES.map((r) => <option key={r.id} value={r.id}>{r.label}</option>)}
        </select>
      </div>
      <textarea
        rows={3} maxLength={4000} value={text} aria-label="Order or question" placeholder="Give an order or ask a question"
        onInput={(e) => setText(e.currentTarget.value)}
        onKeyDown={(e) => {
          if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) e.currentTarget.form!.requestSubmit();
        }}
      />
      <label class="check">
        <input type="checkbox" checked={binding} onChange={(e) => setBinding(e.currentTarget.checked)} />
        <span>Issue as binding C-in-C operational order</span>
      </label>
      <div class="actions">
        <button type="submit" class="primary" disabled={!!busy || !text.trim()}>{binding ? 'Issue order' : 'Send signal'}</button>
        <span class="quiet">{demo ? 'No AI staff answer in the demonstration' : 'Ctrl+Enter sends'}</span>
      </div>
    </form>
    </>
  );
}
