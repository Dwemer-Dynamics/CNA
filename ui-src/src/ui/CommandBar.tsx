import { useRef } from 'preact/hooks';
import { MODE_LABEL, STAGE_PHASES, TURN_PHASES, dateLabel, phaseLabel, shortDate, words } from '../format';
import { SIDE_NAME } from '../map/Palette';
import { control, councilInSession, fogSide, openCampaign, set, setViewAs, shownState, step, useStore, type SidePanel } from '../store';
import type { GameState, Mode, Perspective, Side } from '../types';
import { Choice, RommelCrest, RuleRefs } from './parts';

const SPEEDS: [ms: number, label: string][] = [[5000, 'Slow'], [1500, 'Normal'], [500, 'Fast'], [100, 'Maximum']];

export function CommandBar() {
  const s = useStore((all) => all);
  const campaign = s.view?.campaign;
  const state = shownState(s);
  const council = councilInSession(s);
  // The panel reopens on the tab it was closed on.
  const lastPanel = useRef<SidePanel>('inspector');
  if (s.side) lastPanel.current = s.side;
  const drawer = (id: 'ledgers' | 'log', label: string, title: string) => (
    <button type="button" title={title} aria-pressed={s.bottom === id} onClick={() => set({ bottom: s.bottom === id ? null : id })}>{label}</button>
  );
  return (
    <header class="bar">
      <div class="bar-main">
        <div class="campaign-pick">
          <RommelCrest />
          <div>
            <h1>CNA 1940–43{s.api?.demo && <span class="stamp">Demonstration</span>}</h1>
            <select
              aria-label="Campaign" title={campaign?.name} value={campaign?.id ?? ''}
              onChange={(e) => {
                const { value } = e.currentTarget;
                if (value) void openCampaign(value);
                else set({ modal: 'hq' });
                e.currentTarget.value = campaign?.id ?? '';
              }}
            >
              {!campaign && <option value="">No campaign open</option>}
              {s.campaigns.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </div>
        </div>
        {state && campaign && (
          <>
            <div class="turn">
              <strong><span>GT</span>{state.turn}</strong>
              <span title={dateLabel(state.turn)}>
                <b>{TURN_PHASES.some((p) => p.id === state.phase) ? 'Turn start' : `Stage ${state.opstage}/3`}</b>{shortDate(state.turn)}
              </span>
            </div>
            <Transport />
            <div class="labelled">
              <span>Command</span>
              <Choice
                label="Command mode" value={campaign.mode}
                options={(['spectator', 'takeover', 'player'] as Mode[]).map((id) => ({ id, label: MODE_LABEL[id], disabled: !!s.replay }))}
                onChange={(mode) => mode !== campaign.mode && set({
                  side: 'command',
                  proposal: { mode, side: campaign.human_side ?? 'cw', roles: campaign.human_roles.length ? campaign.human_roles : ['cinc', 'logistics', 'frontline', 'air', 'rear'] },
                })}
              />
            </div>
          </>
        )}
        <nav aria-label="Screens">
          <button type="button" title="Campaign HQ" aria-pressed={s.modal === 'hq'} onClick={() => set({ modal: 'hq' })}>HQ</button>
          {drawer('ledgers', 'Log Sheets', 'Logistical control sheets')}
          {drawer('log', 'Audit', 'Audit Log')}
          <button type="button" aria-pressed={s.modal === 'charts'} onClick={() => set({ modal: 'charts' })}>Charts</button>
          <button type="button" aria-pressed={s.modal === 'settings'} onClick={() => set({ modal: 'settings' })}>Settings</button>
          <button
            type="button" class="panel-toggle" aria-pressed={!!s.side} title={`${s.side ? 'Close' : 'Open'} the side panel: Inspector, Command and Staff Room`}
            onClick={() => set({ side: s.side ? null : lastPanel.current })}
          >Panel <i aria-hidden="true">{s.side ? '▸' : '◂'}</i></button>
        </nav>
      </div>
      {state && campaign && (
        <div class="bar-sub">
          <Ribbon state={state} />
          <div class="badges">
            <Weather state={state} />
            <span class="badge" title={`${state.initiative.first_side ? `${SIDE_NAME[state.initiative.first_side]} moves first. ` : ''}Initiative ratings: Axis ${state.initiative.axis_rating}, Commonwealth ${state.initiative.cw_rating}`}>
              <span>Initiative</span>
              {state.initiative.winner
                ? <b class={state.initiative.winner}>{SIDE_NAME[state.initiative.winner]}</b>
                : <b>Not rolled</b>}
              {state.initiative.first_side && <small>{state.initiative.first_side === state.initiative.winner ? '' : `${SIDE_NAME[state.initiative.first_side]} `}moves first</small>}
            </span>
            {council && (
              <button type="button" class="badge council-badge" title={`Staff council in session${council.label ? `: ${council.label}` : ''}`} onClick={() => set({ side: 'staff' })}>
                <span>Council</span><b class={council.side ?? ''}>{council.side === 'cw' ? 'CW ' : council.side ? 'Axis ' : ''}{council.round ? `R${council.round}` : 'Live'}</b>
              </button>
            )}
            <label class="badge view-as">
              <span>View as</span>
              <select
                value={fogSide(s) ?? 'spectator'} disabled={campaign.mode === 'player'}
                title={campaign.mode === 'player' ? 'Player command always sees only its own side’s intelligence.' : 'Whose intelligence the map shows'}
                onChange={(e) => void setViewAs(e.currentTarget.value as Perspective)}
              >
                <option value="spectator">Both sides, no fog</option>
                {(['axis', 'cw'] as Side[]).map((side) => <option key={side} value={side}>{SIDE_NAME[side]}</option>)}
              </select>
            </label>
          </div>
        </div>
      )}
    </header>
  );
}

function Transport() {
  const campaign = useStore((s) => s.view!.campaign);
  const busy = useStore((s) => s.busy);
  const replay = useStore((s) => s.replay);
  const inStage = STAGE_PHASES.findIndex((p) => p.id === campaign.phase);
  const inTurn = TURN_PHASES.findIndex((p) => p.id === campaign.phase);
  const left = inStage >= 0 ? STAGE_PHASES.length - inStage : STAGE_PHASES.length + TURN_PHASES.length - Math.max(0, inTurn);
  const off = !!busy || !!replay || campaign.status === 'finished';
  return (
    <div class="transport" role="group" aria-label="Simulation">
      <button
        type="button" class="play" disabled={off} aria-label={campaign.auto_run ? 'Pause' : 'Play'} title={campaign.auto_run ? 'Pause (space)' : 'Run phases one after another (space)'}
        onClick={() => void control({ running: !campaign.auto_run, speed_ms: campaign.speed_ms })}
      >
        <svg viewBox="0 0 16 16" aria-hidden="true"><path d={campaign.auto_run ? 'M3 2h3.6v12H3zM9.4 2H13v12H9.4z' : 'M3.5 1.8 14 8 3.5 14.2z'} /></svg>
      </button>
      <button type="button" disabled={off || campaign.auto_run} title="Run one phase" onClick={() => void step()}>Step</button>
      <button type="button" disabled={off || campaign.auto_run} title="Run the phases left in this Operations Stage" onClick={() => void step(left)}>Stage end</button>
      <select
        aria-label="Speed" title="Pause between phases while playing" value={SPEEDS.reduce((a, b) => (Math.abs(b[0] - campaign.speed_ms) < Math.abs(a[0] - campaign.speed_ms) ? b : a))[0]}
        onChange={(e) => void control({ running: campaign.auto_run, speed_ms: Number(e.currentTarget.value) })}
      >
        {SPEEDS.map(([ms, label]) => <option key={ms} value={ms}>{label}</option>)}
      </select>
    </div>
  );
}

function Weather({ state }: { state: GameState }) {
  const { condition, season, affected_sheets, water_mult } = state.weather;
  const calm = condition === 'normal';
  // Hot weather covers the whole map; storms strike only the sheets listed.
  const over = (sheet: string) => (condition === 'hot' || affected_sheets.includes(sheet) ? condition : 'normal');
  return (
    <span class={`badge${calm ? '' : ' alert'}`} title={`${words(season)}: ${words(condition).toLowerCase()} weather.${water_mult > 1 ? ` Water use is multiplied by ${water_mult}.` : ''}`}>
      <span>Weather</span><b>{words(condition)}</b>
      <small>{words(season)}{water_mult > 1 ? `, water ×${water_mult}` : ''}</small>
      <span class="sheets" role="img" aria-label={['A', 'B', 'C', 'D', 'E'].map((sheet) => `Sheet ${sheet} ${words(over(sheet)).toLowerCase()}`).join(', ')}>
        {['A', 'B', 'C', 'D', 'E'].map((sheet) => <i key={sheet} class={over(sheet)} title={`Sheet ${sheet}: ${words(over(sheet)).toLowerCase()}`}>{sheet}</i>)}
      </span>
    </span>
  );
}

/** The sequence of play: which part of the Game-Turn this is, then a box for each phase of that part. */
function Ribbon({ state }: { state: GameState }) {
  const inTurn = TURN_PHASES.some((p) => p.id === state.phase);
  const phases = inTurn ? TURN_PHASES : STAGE_PHASES;
  const at = phases.findIndex((p) => p.id === state.phase);
  const part = inTurn ? 0 : state.opstage;
  const progress = (i: number, now: number) => (i === now ? 'now' : i < now ? 'done' : '');
  return (
    <div class="ribbon">
      <div class="phase"><strong title={phaseLabel(state.phase)}>{phaseLabel(state.phase)}</strong>{phases[at] && <RuleRefs code={phases[at].ref} />}</div>
      <ol class="stages" aria-label="Parts of the Game-Turn">
        {['Start', 'Stg 1', 'Stg 2', 'Stg 3'].map((label, i) => (
          <li key={label} class={progress(i, part)} aria-current={i === part ? 'step' : undefined} title={i ? `Operations Stage ${i}: ${STAGE_PHASES.length} phases` : `Turn start: ${TURN_PHASES.length} phases`}>{label}</li>
        ))}
      </ol>
      <ol class="phases" aria-label={inTurn ? 'Phases of the turn start' : `Phases of Operations Stage ${state.opstage}`}>
        {phases.map((p, i) => (
          <li key={p.id} class={progress(i, at)} aria-current={i === at ? 'step' : undefined} title={`${p.letter}. ${p.label} · §${p.ref}`}>{p.letter}</li>
        ))}
      </ol>
    </div>
  );
}
