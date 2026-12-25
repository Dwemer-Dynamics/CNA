import { useEffect, useState } from 'preact/hooks';
import type { DecisionInput, ModelInput } from '../api/client';
import { ARCHETYPES, historicalStaff, rollStaff, traitsOf } from '../commanders';
import { ROLES, num, words } from '../format';
import { getStore, set } from '../store';
import type {
  AirDoctrine, AiSettings, CommanderArchetype, CommanderProfile, CouncilSettings, DecisionSettings, Health, LlmTest, RoleModel, Side,
} from '../types';
import { Modal } from './parts';

const PROVIDERS: { id: string; label: string; hint: string; key: boolean }[] = [
  { id: 'mock', label: 'Built-in staff (no AI)', hint: 'Fixed command logic. Needs no model and no connection.', key: false },
  { id: 'dwemerllm', label: 'DwemerDistro LLM', hint: 'The local model served by DwemerDistro. Leave the address empty for its default.', key: false },
  { id: 'openrouter', label: 'OpenRouter', hint: 'Paid service. Needs an API key.', key: true },
  { id: 'openai', label: 'OpenAI', hint: 'Paid service. Needs an API key.', key: true },
  { id: 'local', label: 'Other local server', hint: 'Any OpenAI-compatible server. Enter its address.', key: true },
];
const provider = (id: string) => PROVIDERS.find((p) => p.id === id);

/** One connection as edited; `saved` says whether the server already holds a key for it. */
interface Draft { provider: string; base_url: string; model: string; api_key: string; clear: boolean; saved: boolean }
const draftOf = (m: { provider: string; base_url: string; model: string; api_key_saved: boolean }): Draft =>
  ({ provider: m.provider, base_url: m.base_url, model: m.model, api_key: '', clear: false, saved: m.api_key_saved });
const inputOf = (d: Draft): ModelInput => ({
  provider: d.provider, base_url: d.base_url.trim(), model: d.model.trim(),
  ...(d.api_key ? { api_key: d.api_key } : d.clear ? { clear_api_key: true } : {}),
});
const NO_OVERRIDE: Draft = { provider: '', base_url: '', model: '', api_key: '', clear: false, saved: false };

const DISTRO_KEY_HINT = 'DwemerDistro global OpenRouter key active (optional override)';

const NO_MODEL: RoleModel = { provider: '', model: '', base_url: '', api_key_saved: false };

const DECISION_PROVIDERS: Record<DecisionSettings['provider'], { label: string; hint: string; model: string; url: string }> = {
  mock: { label: 'Built-in scored baseline (mock)', hint: 'Fixed scoring. Needs no model and no connection.', model: '', url: '' },
  jev: {
    label: 'OpenRouter JEV Decisions (typesafe/jev-1.13)', hint: 'Paid service. Needs an OpenRouter API key.',
    model: 'typesafe/jev-1.13', url: 'https://openrouter.ai/api/alpha/decisions',
  },
  llm: { label: 'Fast OpenAI-compatible LLM (DwemerLLM / local)', hint: 'Leave the address empty for the DwemerDistro model.', model: 'local-model', url: 'Connector default' },
};
/** Ready-made connections. Every one keeps the saved API keys. */
const PRESETS: { label: string; hint: string; models: { staff: string; cinc: string } | null }[] = [
  {
    label: 'Brisk OpenRouter', models: { staff: 'deepseek/deepseek-v4.1-flash', cinc: 'anthropic/claude-haiku-5.5' },
    hint: 'Specialists: DeepSeek V4.1 Flash ($0.05/$0.24) · C-in-C: Claude Haiku 5.5 ($0.10/$0.50) · Stage Decisions: JEV 1.13',
  },
  {
    label: 'Ultra-budget', models: { staff: 'qwen/qwen3.7-flash', cinc: 'deepseek/deepseek-v4.1-flash' },
    hint: 'Specialists: Qwen 3.7 Flash ($0.03/$0.13) · C-in-C: DeepSeek V4.1 Flash ($0.05/$0.24) · Stage Decisions: JEV 1.13',
  },
  {
    label: 'Deep strategist', models: { staff: 'deepseek/deepseek-v4.1-flash', cinc: 'deepseek/deepseek-v3.2' },
    hint: 'Specialists: DeepSeek V4.1 Flash · C-in-C: DeepSeek V3.2 · Stage Decisions: JEV 1.13',
  },
  { label: 'Offline mock', models: null, hint: 'Built-in staff and scored baseline for every officer. No connection' },
];
const OPENROUTER_URL = 'https://openrouter.ai/api/v1/chat/completions';
type DecisionDraft = DecisionSettings & Pick<Draft, 'api_key' | 'clear'>;
const decisionInput = ({ api_key, clear, api_key_saved: _, ...d }: DecisionDraft): DecisionInput => ({
  ...d, url: d.url.trim(), model: d.model.trim(),
  ...(api_key ? { api_key } : clear ? { clear_api_key: true } : {}),
});

const TABS = [{ id: 'connection', label: 'Connection & council' }, { id: 'axis', label: 'Axis staff (5)' }, { id: 'cw', label: 'Commonwealth staff (5)' }] as const;
const DOCTRINES: Record<AirDoctrine, string> = {
  balanced: 'Balanced', cap_supremacy: 'CAP Supremacy', close_support: 'Close Air Support', interdiction: 'Convoy & Malta Interdiction',
};
const DIALS = [
  { key: 'aggression', label: 'Aggression / Risk', low: 'Cautious', high: 'Bold Gambit' },
  { key: 'logistics_caution', label: 'Logistics Caution', low: 'Push on Fumes', high: 'Stockpile First' },
  { key: 'friction', label: 'Council Friction', low: 'Deferential', high: 'Fierce Pushback' },
] as const;
/** One side's own connection for each officer. Only the model is edited here; the rest goes back as it came. */
type SideModels = Record<string, Omit<RoleModel, 'api_key_saved'>>;
const bySide = <T,>(make: (side: Side) => T): Record<Side, T> => ({ axis: make('axis'), cw: make('cw') });
const shortLabel = (a: CommanderArchetype) => a.label.replace(/\s*\(.*\)/, '');

export function Settings() {
  const api = getStore().api!;
  const [settings, setSettings] = useState<AiSettings | null>(null);
  const [health, setHealth] = useState<Health | null>(null);
  const [main, setMain] = useState<Draft>(NO_OVERRIDE);
  const [roles, setRoles] = useState<Record<string, Draft>>({});
  const [limits, setLimits] = useState({ timeout_seconds: 30, max_tokens: 800, temperature: 0.4 });
  const [council, setCouncil] = useState<CouncilSettings | null>(null);
  const [decision, setDecision] = useState<DecisionDraft | null>(null);
  const [tab, setTab] = useState<(typeof TABS)[number]['id']>('connection');
  const [archetypes, setArchetypes] = useState(ARCHETYPES);
  const [commanders, setCommanders] = useState(() => bySide((side) => historicalStaff(side, ARCHETYPES)));
  const [sides, setSides] = useState<Record<Side, SideModels>>({ axis: {}, cw: {} });
  const [status, setStatus] = useState<{ ok: boolean; text: string } | null>(null);
  const [test, setTest] = useState<{ role: string; result: LlmTest | null } | null>(null);
  const [saving, setSaving] = useState(false);
  /** The form as the server last sent it, to tell whether anything is unsaved. */
  const [adopted, setAdopted] = useState('');

  const adopt = (next: AiSettings) => {
    const drafts = Object.fromEntries(ROLES.map((r) => [r.id, next.roles[r.id] ? draftOf(next.roles[r.id]!) : NO_OVERRIDE]));
    const bounds = { timeout_seconds: next.timeout_seconds, max_tokens: next.max_tokens, temperature: next.temperature };
    const choice = next.decision && { ...next.decision, api_key: '', clear: false };
    const types = next.commander_archetypes?.length ? next.commander_archetypes.filter((a) => a.id !== 'custom') : ARCHETYPES;
    const staffs = bySide((side) => {
      const staff = historicalStaff(side, types);
      for (const r of ROLES) staff[r.id] = { ...staff[r.id], ...next.commanders?.[side]?.[r.id] };
      return staff;
    });
    const models = bySide((side): SideModels => Object.fromEntries(ROLES.map((r) => {
      const { api_key_saved: _, ...own } = { ...NO_MODEL, ...next.sides?.[side]?.[r.id] };
      return [r.id, own];
    })));
    setSettings(next);
    setArchetypes(types);
    setCommanders(staffs);
    setSides(models);
    setMain(draftOf(next));
    setRoles(drafts);
    setLimits(bounds);
    setCouncil(next.council);
    setDecision(choice);
    setAdopted(JSON.stringify([draftOf(next), drafts, bounds, next.council, choice, staffs, models]));
  };
  const applyPreset = (models: (typeof PRESETS)[number]['models']) => {
    const choice = models ? 'jev' : 'mock';
    const own = { provider: models ? 'openrouter' : 'mock', base_url: models ? OPENROUTER_URL : '' };
    setMain({ ...main, ...own, model: models?.staff ?? '' });
    // Offline means every officer, so no officer keeps a connection of their own.
    setRoles(Object.fromEntries(Object.entries(roles).map(([id, d]) =>
      [id, !models ? { ...d, provider: '', model: '', base_url: '' } : id === 'cinc' ? { ...d, ...own, model: models.cinc } : d])));
    if (!models) setSides(bySide((side) => Object.fromEntries(Object.entries(sides[side]).map(([id, m]) => [id, { ...m, provider: '', model: '', base_url: '' }]))));
    if (decision) {
      setDecision({
        ...decision, provider: choice, model: DECISION_PROVIDERS[choice].model, url: DECISION_PROVIDERS[choice].url, enabled: true,
        ...(models && { timeout_ms: 3500, min_confidence: 0.45 }),
      });
    }
  };
  const fail = (error: Error) => setStatus({ ok: false, text: error.message });
  useEffect(() => {
    api.settings().then(adopt, fail);
    api.health().then(setHealth, () => setHealth({ ok: false, entries: [{ key: 'server', ok: false, detail: 'No answer' }] }));
  }, []);

  const runTest = async (role: string) => {
    setTest({ role, result: null });
    const own = role ? roles[role]! : main;
    try {
      setTest({ role, result: await api.testLlm({ ...inputOf(own.provider ? own : main), ...(role ? { role } : {}) }) });
    } catch (error) {
      setTest({ role, result: { ok: false, message: (error as Error).message, latency_ms: null } });
    }
  };
  const distroKey = !!settings?.distro_openrouter_key_available;
  const locked = !!settings?.write_problems.length;
  const unsaved = !!settings && JSON.stringify([main, roles, limits, council, decision, commanders, sides]) !== adopted;
  const outcome = (role: string) => test?.role === role && (
    test.result
      ? <p class={test.result.ok ? 'ok' : 'bad'} role="status">{test.result.ok ? 'Connected' : 'No connection'}{test.result.latency_ms !== null ? ` in ${num(test.result.latency_ms)} ms` : ''}. {test.result.message}</p>
      : <p class="quiet" role="status">Testing…</p>
  );

  return (
    <Modal title="AI and system settings" wide onClose={() => set({ modal: null })}>
      <form
        class="settings-form"
        onInvalidCapture={(e) => {
          // Only the connection tab has fields that can be refused, so show it and point at the field.
          if (tab === 'connection') return;
          const field = e.target as HTMLInputElement;
          setTab('connection');
          setTimeout(() => field.reportValidity());
        }}
        onSubmit={async (e) => {
          e.preventDefault();
          setSaving(true);
          setStatus(null);
          try {
            adopt(await api.saveSettings({
              ...inputOf(main), ...limits, roles: Object.fromEntries(ROLES.map((r) => [r.id, inputOf(roles[r.id]!)])),
              ...(decision && { decision: decisionInput(decision) }), ...(council && { council }),
              commanders, sides,
            }));
            setStatus({ ok: true, text: 'Settings saved. They apply from the next AI decision.' });
          } catch (error) {
            fail(error as Error);
          }
          setSaving(false);
        }}
      >
        <div class="settings-top">
          <ul class="health" aria-label="System health">
            {!health ? <li class="unknown"><b>System</b><span>Checking…</span></li> : health.entries.map((e) => (
              <li key={e.key} class={e.ok === null ? 'unknown' : e.ok ? 'ok' : 'bad'} title={e.detail}><b>{words(e.key)}</b><span>{e.detail}</span></li>
            ))}
          </ul>
          <div class="tabs" role="tablist" aria-label="Settings pages">
            {TABS.map((t) => <button key={t.id} type="button" role="tab" aria-selected={tab === t.id} onClick={() => setTab(t.id)}>{t.label}</button>)}
          </div>
        </div>
        <div class="modal-body settings">
          {locked && <p class="warning">Settings cannot be saved: {settings!.write_problems.join('; ')}</p>}
          {!settings ? !status && <p class="quiet">Loading settings…</p> : (
            <>
            <fieldset class="plain" disabled={locked || saving} hidden={tab !== 'connection'}>
              <div>
                <fieldset>
                  <legend>AI staff connection</legend>
                  <div class="presets" role="group" aria-label="Quick presets">
                    <span>Quick presets</span>
                    {PRESETS.map((p) => <button key={p.label} type="button" title={p.hint} onClick={() => applyPreset(p.models)}>{p.label}</button>)}
                  </div>
                  <Connection value={main} onChange={setMain} distroKey={distroKey} />
                  <div class="limits">
                    <label>Reply time limit (seconds)<input type="number" min={2} max={300} value={limits.timeout_seconds} onInput={(e) => setLimits({ ...limits, timeout_seconds: Number(e.currentTarget.value) })} /></label>
                    <label>Longest reply (tokens)<input type="number" min={64} max={4096} value={limits.max_tokens} onInput={(e) => setLimits({ ...limits, max_tokens: Number(e.currentTarget.value) })} /></label>
                    <label>Temperature<input type="number" min={0} max={1.5} step={0.05} value={limits.temperature} onInput={(e) => setLimits({ ...limits, temperature: Number(e.currentTarget.value) })} /></label>
                  </div>
                  <button type="button" disabled={test?.result === null} onClick={() => void runTest('')}>Test connection</button>
                  {outcome('')}
                </fieldset>
                <fieldset>
                  <legend>Officers with their own model</legend>
                  <p class="quiet">These apply to both sides. Others use the connection above.</p>
                  {ROLES.map((r) => {
                    const draft = roles[r.id]!;
                    return (
                      <details key={r.id} class="override">
                        <summary><b>{r.label}</b><span>{draft.provider ? `${provider(draft.provider)?.label}${draft.model ? `, ${draft.model}` : ''}` : 'Same as above'}</span></summary>
                        <Connection value={draft} onChange={(next) => setRoles({ ...roles, [r.id]: next })} distroKey={distroKey} inherit />
                        <button type="button" disabled={test?.result === null} onClick={() => void runTest(r.id)}>Test this officer</button>
                        {outcome(r.id)}
                      </details>
                    );
                  })}
                </fieldset>
              </div>
              <div>
                {council && <CouncilFields value={council} onChange={setCouncil} />}
                {decision && <DecisionFields value={decision} onChange={setDecision} distroKey={distroKey} />}
              </div>
            </fieldset>
            {tab !== 'connection' && (
              <fieldset class="plain staff-page" disabled={locked || saving}>
                <div class="actions staff-tools">
                  <button type="button" class="primary" onClick={() => setCommanders({ ...commanders, [tab]: rollStaff(commanders[tab], archetypes) })}>Randomize staff</button>
                  <button type="button" onClick={() => setCommanders({ ...commanders, [tab]: historicalStaff(tab, archetypes) })}>Historical defaults</button>
                  <button type="button" onClick={() => setCommanders(bySide((side) => rollStaff(commanders[side], archetypes)))}>Randomize both sides</button>
                </div>
                {!settings.commanders && <p class="warning">This server does not store officer personalities yet. Update it to use this page.</p>}
                {ROLES.map((r) => (
                  <Officer
                    key={`${tab}-${r.id}`} title={r.label} profile={commanders[tab][r.id]} archetypes={archetypes} model={sides[tab][r.id]!.model}
                    onChange={(next) => setCommanders({ ...commanders, [tab]: { ...commanders[tab], [r.id]: next } })}
                    onModel={(model) => setSides({ ...sides, [tab]: { ...sides[tab], [r.id]: { ...sides[tab][r.id]!, model } } })}
                  />
                ))}
              </fieldset>
            )}
            </>
          )}
        </div>
        <footer class="actions">
          <button type="submit" class="primary" disabled={!settings || locked || saving}>{saving ? 'Saving…' : 'Save settings'}</button>
          {unsaved && <span class="stamp">Unsaved changes</span>}
          {status && !(status.ok && unsaved) && <p class={status.ok ? 'ok' : 'bad'} role="status">{status.text}</p>}
          <button type="button" onClick={() => set({ modal: null })}>Close</button>
        </footer>
      </form>
    </Modal>
  );
}

/** One officer's personality, folded under a header that sums it up. */
function Officer({ title, profile: p, archetypes, model, onChange, onModel }: {
  title: string; profile: CommanderProfile; archetypes: CommanderArchetype[]; model: string;
  onChange: (next: CommanderProfile) => void; onModel: (model: string) => void;
}) {
  const chosen = archetypes.find((a) => a.id === p.archetype);
  return (
    <details class="officer" open>
      <summary>
        <b>{title}</b>
        <span class="stamp" title={chosen?.blurb}>{chosen ? shortLabel(chosen) : 'Custom'}</span>
        <span class="mono">AGG {p.aggression} · LOG {p.logistics_caution} · FRI {p.friction}</span>
      </summary>
      <div>
        <div>
          <label>Archetype
            <select
              value={chosen ? chosen.id : 'custom'}
              onChange={(e) => {
                const next = archetypes.find((a) => a.id === e.currentTarget.value);
                onChange({ ...p, ...(next ? traitsOf(next) : { archetype: 'custom' }) });
              }}
            >
              {archetypes.map((a) => <option key={a.id} value={a.id}>{shortLabel(a)}</option>)}
              <option value="custom">Custom</option>
            </select>
          </label>
          <label>Air / support doctrine
            <select value={p.air_doctrine} onChange={(e) => onChange({ ...p, air_doctrine: e.currentTarget.value as AirDoctrine })}>
              {Object.entries(DOCTRINES).map(([id, label]) => <option key={id} value={id}>{label}</option>)}
            </select>
          </label>
        </div>
        <div>
          {DIALS.map((d) => (
            <label key={d.key} class="dial">
              <span>{d.label}</span>
              <input type="range" min={0} max={100} value={p[d.key]} onInput={(e) => onChange({ ...p, archetype: 'custom', [d.key]: Number(e.currentTarget.value) })} />
              <output class="mono">{p[d.key]}</output>
              <small aria-hidden="true"><span>{d.low}</span><span>{d.high}</span></small>
            </label>
          ))}
        </div>
        <div>
          <label>Model for this side<input value={model} placeholder="Inherit default model" spellcheck={false} onInput={(e) => onModel(e.currentTarget.value)} /></label>
          <label>Standing orders<input value={p.standing_orders} maxLength={300} placeholder="Hold Tobruk at all costs" title={p.standing_orders} onInput={(e) => onChange({ ...p, standing_orders: e.currentTarget.value })} /></label>
        </div>
      </div>
    </details>
  );
}

function Connection({ value: d, onChange, distroKey, inherit }: { value: Draft; onChange: (next: Draft) => void; distroKey: boolean; inherit?: boolean }) {
  const chosen = provider(d.provider);
  const inherited = distroKey && d.provider === 'openrouter' && !d.saved;
  return (
    <div class="connection">
      <label>Connector
        <select value={d.provider} onChange={(e) => onChange({ ...d, provider: e.currentTarget.value })}>
          {inherit && <option value="">Same as the main connection</option>}
          {PROVIDERS.map((p) => <option key={p.id} value={p.id}>{p.label}</option>)}
        </select>
        {chosen && <small>{inherited ? DISTRO_KEY_HINT : chosen.hint}</small>}
      </label>
      {chosen && chosen.id !== 'mock' && (
        <>
          <label>Model<input value={d.model} placeholder="Connector default" spellcheck={false} onInput={(e) => onChange({ ...d, model: e.currentTarget.value })} /></label>
          <label>Server address<input type="url" required={d.provider === 'local'} value={d.base_url} placeholder={d.provider === 'local' ? 'http://127.0.0.1:8080/v1' : 'Connector default'} onInput={(e) => onChange({ ...d, base_url: e.currentTarget.value })} /></label>
          {chosen.key && <KeyField value={d} saved={d.saved} inherited={inherited} optional={d.provider === 'local'} onChange={(key) => onChange({ ...d, ...key })} />}
        </>
      )}
    </div>
  );
}

type Key = Pick<Draft, 'api_key' | 'clear'>;
/** A key that is never shown again once saved: it can only be replaced or removed. */
function KeyField({ value: k, saved, inherited, optional, onChange }: { value: Key; saved: boolean; inherited: boolean; optional: boolean; onChange: (next: Key) => void }) {
  return (
    <>
      <label>API key
        <input type="password" autocomplete="off" value={k.api_key} disabled={k.clear} placeholder={k.clear ? 'Removed when you save' : saved ? 'Saved. Type to replace it' : inherited ? 'Inherited from DwemerDistro' : optional ? 'Only if the server needs one' : 'Required'} onInput={(e) => onChange({ clear: k.clear, api_key: e.currentTarget.value })} />
      </label>
      {saved && !k.api_key && <label class="check"><input type="checkbox" checked={k.clear} onChange={(e) => onChange({ api_key: k.api_key, clear: e.currentTarget.checked })} />Remove the saved key</label>}
    </>
  );
}

function CouncilFields({ value: c, onChange }: { value: CouncilSettings; onChange: (next: CouncilSettings) => void }) {
  return (
    <fieldset>
      <legend>War council debate</legend>
      <label class="check"><input type="checkbox" checked={c.enabled} onChange={(e) => onChange({ ...c, enabled: e.currentTarget.checked })} />Enable multi-round staff council</label>
      <div class="connection">
        <label>Mode
          <select value={c.mode} onChange={(e) => onChange({ ...c, mode: e.currentTarget.value as CouncilSettings['mode'] })}>
            <option value="council">3-Round Council Debate (Parallel Briefs → Rebuttals → C-in-C)</option>
            <option value="single">Single-Round Briefs</option>
          </select>
        </label>
      </div>
      <label class="check"><input type="checkbox" checked={c.rebuttal_enabled} onChange={(e) => onChange({ ...c, rebuttal_enabled: e.currentTarget.checked })} />Allow inter-staff rebuttals</label>
      <div class="limits">
        <label>Memory lessons per turn<input type="number" min={0} max={25} value={c.memory_limit} onInput={(e) => onChange({ ...c, memory_limit: Number(e.currentTarget.value) })} /></label>
        <label>SQL event digest turns<input type="number" min={1} max={10} value={c.digest_turns} onInput={(e) => onChange({ ...c, digest_turns: Number(e.currentTarget.value) })} /></label>
      </div>
    </fieldset>
  );
}

function DecisionFields({ value: d, onChange, distroKey }: { value: DecisionDraft; onChange: (next: DecisionDraft) => void; distroKey: boolean }) {
  const chosen = DECISION_PROVIDERS[d.provider];
  const inherited = distroKey && d.provider === 'jev' && !d.api_key_saved;
  return (
    <fieldset>
      <legend>Stage decision model (fast OpStage choices)</legend>
      <label class="check"><input type="checkbox" checked={d.enabled} onChange={(e) => onChange({ ...d, enabled: e.currentTarget.checked })} />Enable stage decision model</label>
      <div class="connection">
        <label>Provider
          <select value={d.provider} onChange={(e) => onChange({ ...d, provider: e.currentTarget.value as DecisionSettings['provider'] })}>
            {Object.entries(DECISION_PROVIDERS).map(([id, p]) => <option key={id} value={id}>{p.label}</option>)}
          </select>
          <small>{inherited ? DISTRO_KEY_HINT : chosen.hint}</small>
        </label>
        {d.provider !== 'mock' && (
          <>
            <label>Model (optional)<input value={d.model} placeholder={chosen.model} spellcheck={false} onInput={(e) => onChange({ ...d, model: e.currentTarget.value })} /></label>
            <label>Endpoint URL<input type="url" value={d.url} placeholder={chosen.url} onInput={(e) => onChange({ ...d, url: e.currentTarget.value })} /></label>
            <KeyField value={d} saved={d.api_key_saved} inherited={inherited} optional={d.provider === 'llm'} onChange={(key) => onChange({ ...d, ...key })} />
          </>
        )}
      </div>
      <div class="limits">
        <label>Timeout (ms)<input type="number" min={500} max={8000} value={d.timeout_ms} onInput={(e) => onChange({ ...d, timeout_ms: Number(e.currentTarget.value) })} /></label>
        <label>Min confidence<input type="number" min={0} max={1} step={0.01} value={d.min_confidence} onInput={(e) => onChange({ ...d, min_confidence: Number(e.currentTarget.value) })} /></label>
      </div>
    </fieldset>
  );
}
