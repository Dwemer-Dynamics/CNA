import { useEffect } from 'preact/hooks';
import type { Boot } from '../api/client';
import { SIDE_NAME } from '../map/Palette';
import { arm, control, getStore, openDemo, set, start, useStore, type SidePanel } from '../store';
import { AarBooklet } from './AarBooklet';
import { AuditLog } from './AuditLog';
import { CampaignHQ } from './CampaignHQ';
import { Charts } from './Charts';
import { CommandBar } from './CommandBar';
import { CommandPanel } from './CommandPanel';
import { Inspector } from './Inspector';
import { Ledgers } from './Ledgers';
import { MapView } from './MapView';
import { ReplayBar } from './ReplayBar';
import { Settings } from './Settings';
import { StaffRoom } from './StaffRoom';
import { Tabs } from './parts';

export function App({ boot }: { boot: Boot }) {
  const s = useStore((all) => all);

  useEffect(() => {
    void start(boot);
    const onKey = (e: KeyboardEvent) => {
      const { order, view, busy, replay } = getStore();
      if (e.defaultPrevented || document.querySelector('dialog[open]')) return;
      if (e.key === 'Escape' && order) return arm(null);
      // Space already activates a focused control.
      if (e.key !== ' ' || (e.target as Element).closest('button, a, input, select, textarea, summary')) return;
      e.preventDefault();
      if (view && !busy && !replay && view.campaign.status !== 'finished') void control({ running: !view.campaign.auto_run, speed_ms: view.campaign.speed_ms });
    };
    addEventListener('keydown', onKey);
    return () => removeEventListener('keydown', onKey);
  }, []);

  if (s.boot.stage !== 'ready' || !s.map) {
    const failed = s.boot.stage === 'failed';
    return (
      <main class="boot">
        <h1>The Campaign for North Africa</h1>
        <p role="status" class={failed ? '' : 'waiting'}>{s.boot.message}</p>
        {failed && (
          <div class="actions">
            <button type="button" class="primary" onClick={() => void start(boot)}>Retry</button>
            <button type="button" onClick={() => void openDemo()}>Open demonstration</button>
          </div>
        )}
      </main>
    );
  }
  const victory = s.view?.state.victory;
  return (
    <div class={`room${s.side && s.view ? ' with-side' : ''}${s.bottom && s.view ? ' with-bottom' : ''}`}>
      <CommandBar />
      <div class="notices" aria-live="polite">
        {s.error && <p class="notice error" role="alert"><span>{s.error}</span><button type="button" onClick={() => set({ error: null })}>Dismiss</button></p>}
        {s.notice && <p class="notice"><span>{s.notice}</span><button type="button" onClick={() => set({ notice: null })}>Dismiss</button></p>}
        {s.view?.campaign.status === 'finished' && victory && (
          <p class="notice"><span>The campaign has ended{victory.level ? `: ${victory.level}` : ''}. {SIDE_NAME.axis} {victory.axis_vp} VP, {SIDE_NAME.cw} {victory.cw_vp} VP.</span></p>
        )}
        {s.busy && <p class="busy">{s.busy}</p>}
      </div>
      <MapView map={s.map} />
      <ReplayBar />
      {s.bottom && s.view && (
        <section class="drawer bottom" aria-label={s.bottom === 'ledgers' ? 'Ledgers' : 'Audit Log'}>
          {s.bottom === 'ledgers' ? <Ledgers /> : <AuditLog />}
          <button type="button" class="close" aria-label="Close drawer" onClick={() => set({ bottom: null })}>×</button>
        </section>
      )}
      {s.side && s.view && (
        <aside class="drawer side">
          <Tabs<SidePanel>
            label="Panels" value={s.side} onChange={(side) => set({ side })}
            tabs={[{ id: 'inspector', label: 'Inspector' }, { id: 'command', label: 'Command' }, { id: 'staff', label: 'Staff Room' }]}
          />
          <button type="button" class="close" aria-label="Close panel" onClick={() => set({ side: null })}>×</button>
          <div class={`side-body ${s.side}`} key={s.side}>
            {s.side === 'inspector' ? <Inspector /> : s.side === 'command' ? <CommandPanel /> : <StaffRoom />}
          </div>
        </aside>
      )}
      {s.modal === 'hq' && <CampaignHQ />}
      {s.modal === 'settings' && <Settings />}
      {s.modal === 'charts' && <Charts />}
      {s.modal === 'aar' && s.aar && <AarBooklet key={s.aar.id} {...s.aar} />}
    </div>
  );
}
