import { useState } from 'preact/hooks';
import { MODE_LABEL, ROLES, clock, dateLabel, phaseLabel, shortDate } from '../format';
import { SIDE_NAME } from '../map/Palette';
import { branchFrom, createCampaign, endReplay, openCampaign, openDemo, saveCheckpoint, seek, set, useStore } from '../store';
import type { CampaignSummary, Mode, RoleId, Scenario, Side } from '../types';
import { RolePicker } from './CommandPanel';
import { checkpointName } from './ReplayBar';
import { Choice, Modal, RommelCrest, RuleRefs, Tabs } from './parts';

type Tab = 'campaigns' | 'new' | 'checkpoints';

export function CampaignHQ() {
  const s = useStore((all) => all);
  const [tab, setTab] = useState<Tab>(s.campaigns.length ? 'campaigns' : 'new');
  return (
    <Modal
      title="Campaign HQ" wide onClose={() => set({ modal: null })}
      masthead={<div class="booklet"><RommelCrest /><h2>The Campaign for North Africa: The Desert War 1940–43<small>Scenario booklet</small></h2></div>}
    >
      <Tabs<Tab>
        label="Campaign HQ" value={tab} onChange={setTab}
        tabs={[
          { id: 'campaigns', label: 'Campaigns', count: s.campaigns.length }, { id: 'new', label: 'New campaign' },
          ...(s.view ? [{ id: 'checkpoints' as const, label: 'Checkpoints', count: s.timeline.length }] : []),
        ]}
      />
      <div class="modal-body">
        {s.error && <p class="warning" role="alert">{s.error}</p>}
        {tab === 'campaigns' && <Campaigns onNew={() => setTab('new')} />}
        {tab === 'new' && <NewCampaign />}
        {tab === 'checkpoints' && <Checkpoints />}
      </div>
    </Modal>
  );
}

function Campaigns({ onNew }: { onNew: () => void }) {
  const s = useStore((all) => all);
  if (!s.campaigns.length) {
    return (
      <div class="empty">
        <p>No campaigns yet.</p>
        <button type="button" class="primary" onClick={onNew}>Create a campaign</button>
        <button type="button" onClick={() => void openDemo()}>Look around the demonstration</button>
      </div>
    );
  }
  // Branches sit under the campaign they came from.
  const rows: { campaign: CampaignSummary; depth: number }[] = [];
  const known = new Set(s.campaigns.map((c) => c.id));
  const add = (parent: string | null, depth: number) => {
    for (const campaign of s.campaigns.filter((c) => (known.has(c.parent_campaign_id ?? '') ? c.parent_campaign_id : null) === parent)) {
      rows.push({ campaign, depth });
      add(campaign.id, depth + 1);
    }
  };
  add(null, 0);
  return (
    <>
    <ul class="campaigns">
      {rows.map(({ campaign: c, depth }) => {
        const current = c.id === s.view?.campaign.id;
        return (
          <li key={c.id} class={current ? 'current' : ''} style={{ '--depth': depth }}>
            <div>
              <h3>{depth > 0 && <span class="stamp">Branch</span>}{c.name}</h3>
              <p>{s.scenarios.find((x) => x.id === c.scenario_id)?.name ?? c.scenario_id}, {dateLabel(c.turn)}</p>
              <p class="quiet">
                <span class="mono">GT {c.turn}/{c.opstage}</span> {phaseLabel(c.phase)}. {MODE_LABEL[c.mode]}{c.human_side ? `, ${SIDE_NAME[c.human_side]}` : ''}
                {c.auto_run ? '. Running' : c.status === 'finished' ? '. Finished' : ''}{c.updated_at ? `. Last played ${clock(c.updated_at)}` : ''}{c.has_roster || (current && s.view?.commander_roster) ? '. Own commander roster' : ''}
              </p>
            </div>
            <div class="actions">
              <button type="button" title="Open the after-action report" onClick={() => set({ modal: 'aar', aar: { id: c.id, back: 'hq' } })}>AAR</button>
              <button type="button" class={current ? '' : 'primary'} disabled={!!s.busy} onClick={() => (current ? set({ modal: null }) : void openCampaign(c.id))}>{current ? 'Return to map' : 'Open'}</button>
            </div>
          </li>
        );
      })}
    </ul>
    {s.campaigns.length <= 2 && (
      <button type="button" class="start-another" onClick={onNew}>Start another campaign <span aria-hidden="true">→</span></button>
    )}
    </>
  );
}

const MODES: { id: Mode; hint: string }[] = [
  { id: 'spectator', hint: 'AI staffs fight both sides and you see everything. You can take over later.' },
  { id: 'takeover', hint: 'You hold the roles you choose. AI officers fill the rest, and you may still look at either side.' },
  { id: 'player', hint: 'You command one side and see only what it knows.' },
];

const RULES: { id: string; label: string; hint: string; ref: string }[] = [
  { id: 'full_logistics', label: 'Full logistics', hint: 'Fuel, water, ammunition and stores are tracked for every unit.', ref: '48' },
  { id: 'full_air', label: 'Full air game', hint: 'Squadrons, pilots and missions, including Malta.', ref: '33' },
  { id: 'pasta_rule', label: 'Italian Pasta Rule', hint: 'Italian battalions need extra water to cook their pasta, or they lose cohesion.', ref: '52.6' },
];

/** The rules case that sets up a scenario: the five scenario groups are cases 60 to 64. */
function scenarioCase({ group }: Scenario): string | null {
  if (group === null) return null;
  const number = Math.floor(group);
  return number >= 1 && number <= 5 ? `[${59 + number}.0]` : number >= 60 && number <= 64 ? `[${number}.0]` : null;
}

/** One scenario's entry in the booklet: case number, title, dates and length. */
const Dossier = ({ scenario: x }: { scenario: Scenario }) => (
  <>
    <span class="case mono">{scenarioCase(x) ?? 'Scenario'}</span>
    <b>{x.name}</b>
    <small>{shortDate(x.start.turn)} to {shortDate(x.end.turn)}</small>
    <span class="turns"><span class="mono">GT {x.start.turn}–{x.end.turn}</span> {x.end.turn - x.start.turn + 1} {x.end.turn === x.start.turn ? 'turn' : 'turns'}</span>
  </>
);

function NewCampaign() {
  const s = useStore((all) => all);
  const [scenarioId, setScenarioId] = useState(s.scenarios[0]?.id ?? '');
  const [name, setName] = useState('');
  const [mode, setMode] = useState<Mode>('spectator');
  const [side, setSide] = useState<Side>('cw');
  const [roles, setRoles] = useState<RoleId[]>(ROLES.map((r) => r.id));
  const [seed, setSeed] = useState('');
  const [rules, setRules] = useState<Record<string, boolean>>({ full_logistics: true, full_air: true, pasta_rule: true });
  const [randomize, setRandomize] = useState(false);
  const scenario = s.scenarios.find((x) => x.id === scenarioId);
  const human = mode !== 'spectator';
  if (s.api?.demo) {
    return (
      <>
        <p class="lede">The demonstration replays one recorded engine run of Operation Crusader. Creating a campaign needs the campaign server.</p>
        {s.scenarios.length > 0 && <ul class="scenarios printed">{s.scenarios.map((x) => <li key={x.id}><Dossier scenario={x} /></li>)}</ul>}
      </>
    );
  }
  return (
    <form
      class="new-campaign"
      onSubmit={(e) => {
        e.preventDefault();
        void createCampaign({
          name: name.trim() || scenario!.name, scenario_id: scenarioId, mode, human_side: human ? side : null, human_roles: human ? roles : [],
          seed: seed ? Number(seed) : null, rules_options: rules, ai_config: {}, ...(randomize ? { randomize_commanders: true } : {}),
        });
      }}
    >
      <fieldset class="scenarios">
        <legend>Scenario</legend>
        {s.scenarios.map((x) => (
          <label key={x.id} class={x.id === scenarioId ? 'selected' : ''}>
            <input type="radio" name="scenario" value={x.id} checked={x.id === scenarioId} onChange={() => setScenarioId(x.id)} />
            <Dossier scenario={x} />
          </label>
        ))}
      </fieldset>
      <div class="new-options">
        {scenario?.description && <p class="quiet">Source note: {scenario.description}</p>}
        <label>Campaign name<input maxLength={120} value={name} placeholder={scenario?.name} onInput={(e) => setName(e.currentTarget.value)} /></label>
        <fieldset>
          <legend>Command mode</legend>
          <div class="modes">
            {MODES.map(({ id, hint }) => (
              <label key={id} class={id === mode ? 'selected' : ''}>
                <input type="radio" name="mode" value={id} checked={id === mode} onChange={() => setMode(id)} />
                <b>{MODE_LABEL[id]}</b><small>{hint}</small>
              </label>
            ))}
          </div>
          {human && <Choice<Side> label="Side" value={side} onChange={setSide} options={[{ id: 'axis', label: 'Axis' }, { id: 'cw', label: 'Commonwealth' }]} />}
        </fieldset>
        {human && <RolePicker roles={roles} onChange={setRoles} />}
        <fieldset>
          <legend>Rules in play</legend>
          {RULES.map((r) => (
            <label class="check" key={r.id}>
              <input
                type="checkbox" checked={rules[r.id] && (r.id !== 'pasta_rule' || rules.full_logistics)} disabled={r.id === 'pasta_rule' && !rules.full_logistics}
                onChange={(e) => setRules({ ...rules, [r.id]: e.currentTarget.checked })}
              />
              <span>{r.label} <RuleRefs code={r.ref} /><small>{r.hint}</small></span>
            </label>
          ))}
        </fieldset>
        <label class="check">
          <input type="checkbox" checked={randomize} onChange={(e) => setRandomize(e.currentTarget.checked)} />
          <span>Roll random commander personalities for this campaign<small>All ten AI officers. Otherwise they follow the saved settings.</small></span>
        </label>
        <label>Random seed<input type="number" min={1} max={2147483647} step={1} value={seed} placeholder="Chosen for you" onInput={(e) => setSeed(e.currentTarget.value)} />
          <small>The same seed and orders give the same dice.</small></label>
        <div class="actions">
          <button type="submit" class="primary" disabled={!!s.busy || !scenario || (human && !roles.length)}>{s.busy ?? 'Create campaign'}</button>
          {human && !roles.length && <span class="quiet">Choose at least one role.</span>}
        </div>
      </div>
    </form>
  );
}

function Checkpoints() {
  const s = useStore((all) => all);
  const [label, setLabel] = useState('');
  const [fork, setFork] = useState<string | null>(null);
  const [name, setName] = useState('');
  const { campaign } = s.view!;
  return (
    <>
      {!s.api?.demo && (
        <form class="inline-form" onSubmit={async (e) => { e.preventDefault(); if (await saveCheckpoint(label.trim())) setLabel(''); }}>
          <label>Save the position at GT {campaign.turn}/{campaign.opstage}<input required maxLength={120} value={label} placeholder="Name this checkpoint" onInput={(e) => setLabel(e.currentTarget.value)} /></label>
          <button type="submit" class="primary" disabled={!!s.busy || !label.trim()}>Save checkpoint</button>
        </form>
      )}
      <ul class="checkpoints">
        {s.timeline.map((c, i) => ({ c, i })).reverse().map(({ c, i }) => (
          <li key={c.id} class={/^auto/.test(c.kind) ? '' : 'kept'}>
            <span class="mono">GT {c.turn}/{c.opstage}</span>
            <span>{checkpointName(c)}<small>{[checkpointName(c) !== phaseLabel(c.phase) && phaseLabel(c.phase), c.created_at && clock(c.created_at)].filter(Boolean).join(', ')}</small></span>
            <span class="actions">
              <button type="button" onClick={() => { if (i === s.timeline.length - 1) endReplay(); else void seek(i); set({ modal: null }); }}>View</button>
              {!s.api?.demo && <button type="button" aria-expanded={fork === c.id} onClick={() => { setFork(fork === c.id ? null : c.id); setName(`${campaign.name.slice(0, 80)} from GT ${c.turn}/${c.opstage}`); }}>Fork</button>}
            </span>
            {fork === c.id && (
              <form class="inline-form" onSubmit={(e) => { e.preventDefault(); void branchFrom(c.id, name.trim()); }}>
                <label>Branch name<input required maxLength={120} value={name} onInput={(e) => setName(e.currentTarget.value)} /></label>
                <button type="submit" class="primary" disabled={!!s.busy || !name.trim()}>Open branch</button>
              </form>
            )}
          </li>
        ))}
      </ul>
    </>
  );
}
