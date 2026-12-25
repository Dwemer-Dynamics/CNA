import { useState } from 'preact/hooks';
import { MODE_LABEL, dateLabel, num, operationLabel, readable, roleLabel, shortDate, words } from '../format';
import { SIDE_NAME } from '../map/Palette';
import { jumpTo, saveFile, set, shownState, slug, useStore } from '../store';
import type { CampaignAar, GameState, Mode, Side, TurningPoint } from '../types';
import { PINS } from './ReplayBar';
import { Modal, RommelCrest, SideTag, useRecord } from './parts';

const LEDGER: [key: keyof CampaignAar['stats'], label: string][] = [
  ['combats', 'Combats'], ['barrages', 'Barrages'], ['anti_armour', 'Anti-Armour'], ['close_assaults', 'Close Assaults'], ['dogfights', 'Dogfights'], ['eliminations', 'Eliminations'],
  ['surrenders', 'Surrenders'], ['port_flips', 'Port Flips'], ['dehydrated', 'Dehydrations'], ['pasta_short', '§52.6 Pasta Shortages'], ['convoy_moves', 'Convoy Moves'], ['rail_runs', 'Rail Runs'],
];
const MARKS: Record<string, string> = { rommel: '★', port_flip: '⚑', major_battle: '✸', operation: '◆' };
const ROUND: Record<number, string> = { 1: 'Reports', 2: 'Rebuttal', 3: 'Directive' };

/** The result in the words of the stamp, and the side whose ink it takes. */
function result({ victory: v, status, turn, opstage }: CampaignAar): { text: string; side: Side | null } {
  if (status !== 'finished' && (!v.status || v.status === 'ongoing')) return { text: `Ongoing — GT ${turn}/${opstage}`, side: null };
  const level = words(v.level ?? '');
  const named = `${words(v.status ?? '')} ${level}`;
  const side: Side | null = /draw/i.test(named) ? null
    : /\baxis\b/i.test(named) ? 'axis'
    : /\b(cw|commonwealth|allied)\b/i.test(named) ? 'cw'
    : v.axis_vp === v.cw_vp ? null : v.axis_vp > v.cw_vp ? 'axis' : 'cw';
  if (!side) return { text: level || 'Draw', side };
  const rest = level.replace(/\b(axis|cw|commonwealth|allied)\b/gi, '').trim();
  return { text: `${side === 'cw' ? 'CW' : 'Axis'} ${/victory/i.test(rest) ? rest : `${rest} victory`.trim()}`, side };
}

/** The victory point counts, ending with the present one. */
function vpCounts({ turn, opstage, victory: { axis_vp, cw_vp }, vp_timeline: kept }: CampaignAar): CampaignAar['vp_timeline'] {
  const last = kept.at(-1);
  return last?.turn === turn && last.opstage === opstage ? kept : [...kept, { turn, opstage, axis_vp, cw_vp }];
}

const ranked = (aar: CampaignAar) => [...aar.credibility_leaderboard].sort((a, b) => b.score - a.score);
/** A turning point's sentence without the mark some servers print before it. */
const pointText = (label: string, state: GameState | null) => readable(label.replace(/^[^\p{L}\p{N}("“]+/u, ''), state);
const dispatchNote = (q: CampaignAar['council_quotes'][number]) =>
  [q.operation_name && operationLabel(q.operation_name), q.archetype && q.archetype !== 'custom' && words(q.archetype), q.model].filter(Boolean).join(', ');

/** The whole report as a Markdown document. */
function toMarkdown(aar: CampaignAar, scenario: string, specimen: boolean, state: GameState | null): string {
  const table = (head: string[], rows: (string | number)[][]) =>
    [head, head.map(() => '---'), ...rows].map((row) => `| ${row.map((v) => String(v).replace(/\s*\n\s*/g, ' ').replaceAll('|', '\\|')).join(' | ')} |`).join('\n');
  const counts = vpCounts(aar);
  const ai = aar.ai_summary;
  return `${[
    `# After-Action Report: ${aar.campaign_name}`,
    specimen && '> Specimen from the demonstration. The figures and dispatches are written samples.',
    `**${result(aar).text.toUpperCase()}**`,
    [
      `- Scenario: ${scenario}`,
      `- Period: GT ${counts[0]!.turn}/${counts[0]!.opstage} to GT ${aar.turn}/${aar.opstage} (${dateLabel(counts[0]!.turn)} to ${dateLabel(aar.turn)})`,
      `- Command mode: ${MODE_LABEL[aar.mode as Mode] ?? words(aar.mode)}`,
      `- Victory points: Axis ${num(aar.victory.axis_vp)}, Commonwealth ${num(aar.victory.cw_vp)}`,
    ].join('\n'),
    '## [1.0] Victory Points by Game-Turn',
    table(['Game-Turn', 'Axis VP', 'Commonwealth VP'], counts.map((c) => [`GT ${c.turn}/${c.opstage}`, c.axis_vp, c.cw_vp])),
    '## [2.0] Combat, Air & Desert Logistics',
    table(['Entry', 'Count'], [...LEDGER.map(([key, label]) => [label, num(aar.stats[key])]), ['Air Missions', num(aar.stats.air_missions)], ['Rommel Events', num(aar.stats.rommel_events)]]),
    '## [3.0] Turning Points',
    aar.turning_points.map((p) => `- **GT ${p.turn}.${p.opstage}** ${MARKS[p.kind] ?? '•'} ${pointText(p.label, state)}`).join('\n') || 'None recorded.',
    '## [4.0] Staff Credibility',
    aar.credibility_leaderboard.length
      ? table(['Side', 'Officer', 'Score', 'Right', 'Wrong', 'Last reason'], ranked(aar).map((c) => [SIDE_NAME[c.side], roleLabel(c.role), Math.round(c.score), c.hits, c.misses, readable(c.last_reason ?? '', state)]))
      : 'No officer has been scored.',
    '## [5.0] Selected War Council Dispatches',
    aar.council_quotes.map((q) => [
      `### GT ${q.turn}, ${SIDE_NAME[q.side]} ${roleLabel(q.role)}, Round ${q.round}`,
      readable(q.quote, state).trim().split('\n').map((line) => `> ${line}`).join('\n'),
      dispatchNote(q) && `*${dispatchNote(q)}*`,
    ].filter(Boolean).join('\n\n')).join('\n\n') || 'No dispatches kept.',
    '## AI Staff',
    `- Live LLM calls: ${num(ai.real_llm_calls)} of ${num(ai.total_llm_calls)}\n- Rebuttals: ${num(ai.rebuttals)}\n- JEV decisions by provider: ${num(ai.jev_provider)}, overrides ${num(ai.jev_overrides)}, average confidence ${ai.avg_jev_confidence?.toFixed(2) ?? '?'}`,
  ].filter(Boolean).join('\n\n')}\n`;
}

/** A campaign's after-action report, set as a printed booklet. */
export function AarBooklet({ id, back }: { id: string; back: 'hq' | null }) {
  const s = useStore((all) => all);
  const open = s.view?.campaign.id === id ? s.view.campaign : null;
  const perspective = !open ? 'auto' : s.viewAs === 'spectator' ? 'both' : s.viewAs;
  const { data: aar, error, loading, reload } = useRecord((api) => api.campaignAar(id, perspective), `${id}:${perspective}`);
  const known = open ?? s.campaigns.find((c) => c.id === id);
  const state = open ? shownState(s) : null;
  const specimen = !!s.api?.demo;
  const stamp = aar && result(aar);
  const counts = aar ? vpCounts(aar) : [];
  const scenarioId = aar?.scenario_id ?? '';
  const scenario = s.scenarios.find((x) => x.id === scenarioId)?.name ?? words(scenarioId.replace(/^scenario:/, ''));
  const close = () => set({ modal: back, aar: null });
  return (
    <Modal
      title="After-Action Report" wide onClose={close}
      masthead={(
        <div class="aar-mast">
          <RommelCrest />
          <h2>{aar?.campaign_name ?? known?.name ?? 'Campaign'}<small>After-Action Report &amp; War Diary{aar && `, GT ${counts[0]!.turn}/${counts[0]!.opstage} to ${aar.turn}/${aar.opstage}`}</small></h2>
          {stamp && <strong class={`aar-result ${stamp.side ?? ''}`}>{stamp.text}</strong>}
        </div>
      )}
    >
      <div class="modal-body aar">
        {loading && !aar && <p class="quiet" role="status">Compiling the war diary…</p>}
        {error && (
          <div class="warning" role="alert">
            <p>The after-action report is not available. {error}</p>
            <button type="button" onClick={reload}>Try again</button>
          </div>
        )}
        {aar && (
          <>
            {specimen && <p class="specimen"><span class="stamp">Specimen</span> A written sample of a longer campaign, not this recording’s own result.</p>}
            <dl class="aar-front">
              <div><dt>Scenario</dt><dd>{scenario}</dd></div>
              <div><dt>Period</dt><dd>{shortDate(counts[0]!.turn)} to {shortDate(aar.turn)}</dd></div>
              <div><dt>Command mode</dt><dd>{MODE_LABEL[aar.mode as Mode] ?? words(aar.mode)}</dd></div>
              <div><dt>Victory points</dt><dd>Axis {num(aar.victory.axis_vp)}, CW {num(aar.victory.cw_vp)}</dd></div>
            </dl>
            <section>
              <h3><span class="case mono">[1.0]</span>Victory Points by Game-Turn</h3>
              <VpChart counts={counts} />
            </section>
            <section>
              <h3><span class="case mono">[2.0]</span>Combat, Air &amp; Desert Logistics</h3>
              <dl class="aar-ledger">{LEDGER.map(([key, label]) => <div key={key}><dt>{label}</dt><dd>{num(aar.stats[key])}</dd></div>)}</dl>
            </section>
            <div class="aar-pair">
              <section>
                <h3><span class="case mono">[3.0]</span>Turning Points</h3>
                {!aar.turning_points.length && <p class="quiet">None recorded.</p>}
                <ol class="aar-points">
                  {aar.turning_points.map((p, i) => {
                    const line = (
                      <>
                        <b class="mono">GT {p.turn}.{p.opstage}</b>
                        <svg class={p.kind} viewBox="0 0 16 14" aria-hidden="true"><path d={PINS[p.kind as TurningPoint['kind']] ?? PINS.operation} /></svg>
                        <span>{pointText(p.label, state)}</span>
                      </>
                    );
                    // Only the campaign on the map has checkpoints to go back to.
                    const reachable = open && !open.auto_run && s.timeline.length > 1 && p.seq <= open.seq;
                    return <li key={i}>{reachable ? <button type="button" title="Show the nearest checkpoint on the map" onClick={() => jumpTo(p)}>{line}</button> : <div>{line}</div>}</li>;
                  })}
                </ol>
              </section>
              <section>
                <h3><span class="case mono">[4.0]</span>Staff Credibility</h3>
                {!aar.credibility_leaderboard.length && <p class="quiet">No officer has been scored.</p>}
                <ol class="aar-staff">
                  {ranked(aar).map((c) => (
                    <li key={`${c.side}:${c.role}`} class={c.side}>
                      <div class="score">
                        <SideTag side={c.side} /><span>{c.role === 'cinc' ? 'C-in-C' : roleLabel(c.role)}</span>
                        <span class="gauge-bar"><i style={{ width: `${Math.max(0, Math.min(100, c.score))}%` }} /></span>
                        <span class="mono"><b>{Math.round(c.score)}</b> (+{c.hits}/-{c.misses})</span>
                      </div>
                      {c.last_reason && <small>{readable(c.last_reason, state)}</small>}
                    </li>
                  ))}
                </ol>
              </section>
            </div>
            <section>
              <h3><span class="case mono">[5.0]</span>Selected War Council Dispatches</h3>
              {!aar.council_quotes.length && <p class="quiet">No dispatches kept.</p>}
              <div class="aar-dispatches">
                {aar.council_quotes.map((q, i) => (
                  <article key={i} class={`signal ${q.side}`}>
                    <header>
                      <p>{q.side === 'cw' ? <><b>Army Form C.2121</b> Message form</> : <><b>Funkspruch</b> Signal form</>}</p>
                      <dl>
                        <div><dt>From</dt><dd>{roleLabel(q.role)}</dd></div>
                        <div><dt>Round</dt><dd>R{q.round} {ROUND[q.round]}</dd></div>
                        <div><dt>Turn</dt><dd title={shortDate(q.turn)}>GT {q.turn}</dd></div>
                      </dl>
                    </header>
                    <p>{readable(q.quote, state)}</p>
                    {dispatchNote(q) && <footer>{dispatchNote(q)}</footer>}
                  </article>
                ))}
              </div>
            </section>
            <p class="aar-colophon">
              AI staff: {num(aar.ai_summary.real_llm_calls)} live calls of {num(aar.ai_summary.total_llm_calls)}, {num(aar.ai_summary.rebuttals)} rebuttals.
              {' '}JEV: {num(aar.ai_summary.jev_provider)} decisions, {num(aar.ai_summary.jev_overrides)} overrides, average confidence {aar.ai_summary.avg_jev_confidence?.toFixed(2) ?? '?'}.
            </p>
          </>
        )}
      </div>
      <footer class="aar-actions">
        <button
          type="button" class="primary" disabled={!aar}
          onClick={() => saveFile(`cna-aar-${slug(aar!.campaign_name) || slug(id)}-gt${aar!.turn}.md`, toMarkdown(aar!, scenario, specimen, state), 'text/markdown')}
        >Export Markdown (.md)</button>
        <button type="button" disabled={!aar} onClick={() => print()}>Print / save PDF</button>
        <button type="button" onClick={close}>Close</button>
      </footer>
    </Modal>
  );
}

const W = 960;
const H = 250;
const PLOT = { left: 46, right: 868, top: 12, bottom: 216 };
const SIDES: { side: Side; key: 'axis_vp' | 'cw_vp'; name: string }[] = [{ side: 'axis', key: 'axis_vp', name: 'Axis' }, { side: 'cw', key: 'cw_vp', name: 'Commonwealth' }];
/** Axis counts are squares and Commonwealth counts diamonds, so the lines survive a black-and-white printer. */
const marker = (side: Side, x: number, y: number) => (side === 'axis' ? `M${x - 4} ${y - 4}h8v8h-8z` : `M${x} ${y - 5.5}l5.5 5.5-5.5 5.5-5.5-5.5z`);
const time = (c: { turn: number; opstage: number }) => c.turn + (c.opstage - 1) / 3;

/** Both sides' victory points over the campaign. Points are awarded at a stage, so the lines step. */
function VpChart({ counts }: { counts: CampaignAar['vp_timeline'] }) {
  const [at, setAt] = useState<number | null>(null);
  const first = time(counts[0]!);
  const end = counts.at(-1)!;
  const span = Math.max(time(end) - first, 1 / 3);
  const values = counts.flatMap((c) => [c.axis_vp, c.cw_vp]);
  const top = Math.max(4, ...values);
  const bottom = Math.min(0, ...values);
  const unit = 10 ** Math.floor(Math.log10((top - bottom) / 4));
  const step = Math.max(1, [1, 2, 5, 10].map((n) => n * unit).find((n) => (top - bottom) / n <= 5)!);
  const low = Math.floor(bottom / step) * step;
  const high = Math.ceil(top / step) * step;
  const x = (c: { turn: number; opstage: number }) => PLOT.left + ((time(c) - first) / span) * (PLOT.right - PLOT.left);
  const y = (v: number) => PLOT.bottom - ((v - low) / (high - low)) * (PLOT.bottom - PLOT.top);
  const firstTurn = Math.ceil(first - 0.01);
  const turns = Array.from({ length: Math.max(0, Math.floor(first + span + 0.01) - firstTurn + 1) }, (_, i) => firstTurn + i);
  const every = Math.ceil(turns.length / 14);
  const shown = counts[at ?? counts.length - 1]!;
  // The two end labels stand clear of each other when the scores are close.
  const gap = Math.max(0, 15 - Math.abs(y(end.axis_vp) - y(end.cw_vp))) / 2;
  const nudge = (side: Side) => ((side === 'axis') === (end.axis_vp >= end.cw_vp) ? -gap : gap);
  return (
    <figure class="vp-chart">
      <figcaption>
        {SIDES.map(({ side, name, key }) => <span key={side}><svg class={side} viewBox="0 0 26 12" aria-hidden="true"><path class="line" d="M0 6h26" /><path class="mark" d={marker(side, 13, 6)} /></svg>{name} <b class="mono">{num(shown[key])}</b></span>)}
        <span class="mono quiet">GT {shown.turn}/{shown.opstage}</span>
      </figcaption>
      <div>
        <svg
          viewBox={`0 0 ${W} ${H}`} role="img" aria-label={`Victory points from GT ${counts[0]!.turn}/${counts[0]!.opstage} to GT ${end.turn}/${end.opstage}. Axis ends on ${end.axis_vp}, Commonwealth on ${end.cw_vp}.`}
          onPointerLeave={() => setAt(null)}
          onPointerMove={(e) => {
            const box = e.currentTarget.getBoundingClientRect();
            const off = counts.map((c) => Math.abs(x(c) - ((e.clientX - box.left) / box.width) * W));
            setAt(off.indexOf(Math.min(...off)));
          }}
        >
          {Array.from({ length: Math.round((high - low) / step) + 1 }, (_, i) => low + i * step).map((v) => (
            <g key={v}><path class="grid" d={`M${PLOT.left} ${y(v)}H${PLOT.right}`} /><path d={`M${PLOT.left - 5} ${y(v)}h5`} /><text x={PLOT.left - 9} y={y(v) + 4} text-anchor="end">{num(v)}</text></g>
          ))}
          {turns.map((turn, i) => {
            const px = x({ turn, opstage: 1 });
            return <g key={turn}><path class="grid" d={`M${px} ${PLOT.top}V${PLOT.bottom}`} /><path d={`M${px} ${PLOT.bottom}v6`} />{i % every === 0 && <text x={px} y={PLOT.bottom + 20} text-anchor="middle">GT {turn}</text>}</g>;
          })}
          <path d={`M${PLOT.left} ${PLOT.top}V${PLOT.bottom}H${PLOT.right}`} />
          {at !== null && <path class="cross" d={`M${x(shown)} ${PLOT.top}V${PLOT.bottom}`} />}
          {SIDES.map(({ side, key }) => (
            <g key={side} class={side}>
              <path class="line" d={counts.map((c, i) => (i ? `H${x(c)}V${y(c[key])}` : `M${x(c)} ${y(c[key])}`)).join('')} />
              {counts.map((c, i) => (counts.length <= 30 || i === at || i === counts.length - 1) && <path key={i} class="mark" d={marker(side, x(c), y(c[key]))} />)}
              <text class="end" x={x(end) + 11} y={y(end[key]) + 5 + nudge(side)}>{side === 'cw' ? 'CW' : 'Axis'} {num(end[key])}</text>
            </g>
          ))}
        </svg>
      </div>
    </figure>
  );
}
