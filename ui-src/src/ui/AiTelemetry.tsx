import type { ComponentChildren } from 'preact';
import { num, percent, words } from '../format';
import { SIDE_NAME } from '../map/Palette';
import { fogSide, useStore } from '../store';
import type { AiTelemetry as Telemetry, Side } from '../types';
import { SideTag, useRecord } from './parts';

/** The stage decisions in the order the staff takes them; any others follow. */
const KEYS = ['operational_axis', 'logistics_focus', 'air_focus', 'initiative_order'];

/** Small sums keep enough places to tell two models apart. */
const dollars = (value: number | undefined, estimated: boolean) =>
  value === undefined ? '?' : `${estimated && value ? '~' : ''}$${value.toFixed(value >= 1 || !value ? 2 : value >= 0.01 ? 3 : 4)}`;
const count = (value: number) => (value >= 10000 ? `${num(Math.round(value / 1000))}k` : num(value));
const ms = (value: number | undefined) => (value ? `${num(Math.round(value))} ms` : '–');

/** What the AI staff has done and cost over the whole campaign. */
export function AiTelemetry({ tabs }: { tabs: ComponentChildren }) {
  const id = useStore((s) => s.view!.campaign.id);
  const side = useStore(fogSide);
  const demo = useStore((s) => s.api?.demo);
  const { data, error, loading, reload } = useRecord((api) => api.aiTelemetry(id, side ?? undefined), `${id}:${side}`);
  return (
    <>
      <div class="drawer-head">
        {tabs}
        <span class="quiet" role="status">{loading ? 'Reading the record' : side ? `${SIDE_NAME[side]} staff, whole campaign` : 'Both staffs, whole campaign'}</span>
        <button type="button" class="log-export" disabled={loading} onClick={reload}>Refresh</button>
      </div>
      <div class="drawer-body telemetry">
        {demo && <p class="specimen"><span class="stamp">Specimen</span> Sample figures. The demonstration calls no AI model.</p>}
        {error && <p class="warning" role="alert">AI telemetry is not available. {error}{data && ' The figures below are from the last reading.'}</p>}
        {data && <Figures data={data} />}
      </div>
    </>
  );
}

function Figures({ data: t }: { data: Telemetry }) {
  const { jev, by_side } = t;
  const sides = (['axis', 'cw'] as Side[]).flatMap((side) => (by_side[side] ? [{ side, ...by_side[side] }] : []));
  const keys = Object.entries(jev.by_key ?? {}).sort(([a], [b]) => (KEYS.indexOf(a) + 1 || 99) - (KEYS.indexOf(b) + 1 || 99));
  return (
    <>
      <dl class="telemetry-strip">
        <div><dt>Live LLM calls</dt><dd>{num(t.real_llm_calls)}<small>of {num(t.total_calls)}. Fallback {percent(t.fallback_calls, t.total_calls)}</small></dd></div>
        <div><dt>Rebuttals (R2)</dt><dd>{num(t.rebuttals_count)}<small>in {num(t.councils_count)} {t.councils_count === 1 ? 'council' : 'councils'}</small></dd></div>
        <div><dt>Avg latency</dt><dd>{ms(t.avg_latency_ms)}<small>each staff call</small></dd></div>
        <div title="Times the decision model chose something other than the built-in baseline">
          <dt>JEV overrides</dt>
          <dd>{num(jev.override_count)}<small>Provider {num(jev.provider)} / {num(jev.total)}. Conf. {jev.avg_confidence?.toFixed(2) ?? '–'}, {ms(jev.avg_latency_ms)}</small></dd>
        </div>
        <div title={`${num(t.est_prompt_tokens)} prompt tokens and ${num(t.est_completion_tokens)} completion tokens`}>
          <dt>Est. tokens &amp; cost</dt>
          <dd>{dollars(t.est_cost_usd, t.estimated)}{t.estimated && <i>est.</i>}<small>{count(t.est_prompt_tokens)} in, {count(t.est_completion_tokens)} out</small></dd>
        </div>
      </dl>
      {sides.length > 1 && (
        <div class="versus">
          {sides.map((r) => (
            <section key={r.side} class={r.side}>
              <SideTag side={r.side} />
              <dl>
                <div><dt>Calls</dt><dd>{num(r.calls)}</dd></div>
                <div><dt>Avg ms</dt><dd>{num(Math.round(r.avg_latency_ms))}</dd></div>
                <div><dt>Rebuttals</dt><dd>{num(r.rebuttals)}</dd></div>
                <div><dt>Models</dt><dd class="models">{r.models?.join(', ') || 'None'}</dd></div>
              </dl>
            </section>
          ))}
        </div>
      )}
      <div class="ledger-pair">
        <section>
          <h3>By model</h3>
          <div class="sheet">
            <table>
              <thead><tr><th>Model</th><th class="n">Calls</th><th class="n">Real</th><th class="n">Fallback</th><th class="n">Avg ms</th><th class="n">Est. cost</th></tr></thead>
              <tbody>
                {t.by_model.map((m) => (
                  <tr key={m.model}>
                    <td class="models mono">{m.model || 'Not recorded'}</td><td class="n">{num(m.calls)}</td><td class="n">{num(m.real_calls)}</td><td class="n">{num(m.fallbacks)}</td>
                    <td class="n">{num(Math.round(m.avg_latency_ms))}</td><td class="n">{dollars(m.est_cost_usd, t.estimated)}</td>
                  </tr>
                ))}
                {!t.by_model.length && <tr><td colSpan={6}>No staff calls yet.</td></tr>}
              </tbody>
            </table>
          </div>
        </section>
        <section>
          <h3>JEV by decision</h3>
          <div class="sheet">
            <table>
              <thead><tr><th>Decision</th><th class="n">Total</th><th class="n">Provider</th><th class="n">Overrides</th><th class="n">Avg conf.</th></tr></thead>
              <tbody>
                {keys.map(([key, k]) => (
                  <tr key={key}><td>{words(key)}</td><td class="n">{num(k.total)}</td><td class="n">{num(k.provider)}</td><td class="n">{num(k.overrides)}</td><td class="n">{k.avg_confidence?.toFixed(2) ?? '–'}</td></tr>
                ))}
                {!keys.length && <tr><td colSpan={5}>No stage decisions yet.</td></tr>}
              </tbody>
            </table>
          </div>
        </section>
      </div>
    </>
  );
}
