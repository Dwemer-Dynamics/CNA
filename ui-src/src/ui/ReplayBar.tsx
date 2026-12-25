import { useState } from 'preact/hooks';
import { dateLabel, phaseLabel } from '../format';
import { branchFrom, endReplay, fogSide, exportReplay, playReplay, REPLAY_MS, seek, set, stageLog, stepReplay, useStore, type ReplaySpeed } from '../store';
import type { Checkpoint, TurningPoint } from '../types';
import { Choice } from './parts';

export const checkpointName = (c: Checkpoint) =>
  c.label || ({ start: 'Campaign start', victory: 'Victory', branch: 'Branch point', pre_branch: 'Before branch', manual: 'Saved checkpoint' } as Record<string, string>)[c.kind] || phaseLabel(c.phase);

export const PINS: Record<TurningPoint['kind'], string> = {
  rommel: 'm8 .8 1.9 4.1 4.5.5-3.4 3 1 4.5L8 10.7l-4 2.2 1-4.5-3.4-3 4.5-.5z',
  port_flip: 'M3 1h10.5l-3 3.2 3 3.3H5V13H3z',
  major_battle: 'm8 0 1.5 3.5L13 1.8l-1.7 3.5L15.5 7l-4.2 1.5 1.7 3.5-3.5-1.5L8 14l-1.5-3.5L3 12l1.7-3.5L.5 7l4.2-1.7L3 1.8l3.5 1.7z',
  operation: 'm8 .8 5.7 6.2L8 13.2 2.3 7z',
};

/** Turning points by weight: a pin for a crowd shows the weightiest of them. */
const WEIGHT: [kind: TurningPoint['kind'], one: string, many: string][] = [
  ['rommel', 'Rommel event', 'Rommel events'], ['port_flip', 'port change', 'port changes'],
  ['operation', 'operation', 'operations'], ['major_battle', 'battle', 'battles'],
];
const weight = (p: TurningPoint) => WEIGHT.findIndex(([kind]) => kind === p.kind);
const MAX_PINS = 14;

/** Thins the points to a few well-spaced pins; each keeps the lesser points that stood too close to it. */
function spacePins<T extends { point: TurningPoint; place: number }>(placed: T[]): { lead: T; rest: T[] }[] {
  const ranked = [...placed].sort((a, b) => weight(a.point) - weight(b.point) || a.place - b.place);
  // Two pins this far apart do not touch, even on the narrowest track.
  for (let gap = 0.065; ; gap *= 1.2) {
    const pins: { lead: T; rest: T[] }[] = [];
    for (const p of ranked) {
      const off = (pin: { lead: T }) => Math.abs(pin.lead.place - p.place);
      const near = pins.filter((pin) => off(pin) < gap).sort((a, b) => off(a) - off(b))[0];
      if (near) near.rest.push(p);
      else pins.push({ lead: p, rest: [] });
    }
    if (pins.length <= MAX_PINS) return pins.sort((a, b) => a.lead.place - b.lead.place);
  }
}

/** The campaign's turning points, each pinned over its place on the track. */
function TurningPoints({ points, timeline, disabled }: { points: TurningPoint[]; timeline: Checkpoint[]; disabled: boolean }) {
  const last = timeline.length - 1;
  const placed = points.map((point) => {
    // The track is spaced by checkpoint, so a point between two of them is set in proportion.
    const after = timeline.findIndex((c) => c.seq >= point.seq);
    const to = after < 0 ? last : after;
    const from = Math.max(0, to - 1);
    const [a, b] = [timeline[from]!.seq, timeline[to]!.seq];
    const place = b > a ? from + Math.min(1, Math.max(0, (point.seq - a) / (b - a))) : to;
    return { point, place: place / last, nearest: b - point.seq < point.seq - a ? to : from };
  });
  return (
    <div class="scrub-pins">
      {spacePins(placed).map(({ lead: { point: p, place, nearest }, rest }) => {
        const others = WEIGHT.flatMap(([kind, one, many]) => {
          const n = rest.filter((r) => r.point.kind === kind).length;
          return n ? `${n} ${n > 1 ? many : one}` : [];
        }).join(', ');
        const title = `${rest.length ? `${rest.length + 1} events · ` : ''}GT ${p.turn}.${p.opstage}: ${p.label.replace(/.$/, '')}${others && ` (+${others})`}`;
        return (
          <button
            key={`${p.seq}:${p.kind}:${p.label}`} type="button" class={p.kind} title={title} aria-label={title} disabled={disabled}
            style={{ left: `calc((100% - 16px) * ${place})` }} onClick={() => void seek(nearest)}
          >
            <svg viewBox="0 0 16 14" aria-hidden="true"><path d={PINS[p.kind] ?? PINS.operation} /></svg>
          </button>
        );
      })}
    </div>
  );
}

/** Scrubs the campaign's recorded points. The far right is live play. */
export function ReplayBar() {
  const s = useStore((all) => all);
  const [forking, setForking] = useState(false);
  const [name, setName] = useState('');
  const { timeline, replay, view } = s;
  if (!view || timeline.length < 2) return null;
  const last = timeline.length - 1;
  const at = replay?.index ?? last;
  const point = timeline[at]!;
  const stage = stageLog(s);
  const sees = fogSide(s);
  // An operation is a plan, which the other side has not seen.
  const pins = s.turningPoints.filter((p) => p.kind !== 'operation' || !sees || !p.side || p.side === sees);
  // Where the last turn number was printed, so the next one stands clear of it.
  let labelled = -1;
  const logOpen = s.bottom === 'log';
  const where = replay?.loading ? 'Loading' : replay ? `${checkpointName(point)}, ${dateLabel(point.turn)}` : `${timeline.length} recorded points`;
  return (
    <section class={`replay${replay ? ' active' : ''}${replay && forking ? ' forking' : ''}`} aria-label="Replay">
      <div class="replay-keys" role="group" aria-label="Playback">
        <button type="button" aria-label="Step back" title="Step back one checkpoint" disabled={view.campaign.auto_run || at === 0} onClick={() => stepReplay(-1)}>
          <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 2h2.4v12H2.5zM13.5 1.8 6 8l7.5 6.2z" /></svg>
        </button>
        <button type="button" aria-label={replay?.playing ? 'Pause replay' : 'Play replay'} title={replay?.playing ? 'Pause replay' : 'Play back the campaign'} disabled={!!s.busy || view.campaign.auto_run} onClick={() => void playReplay()}>
          <svg viewBox="0 0 16 16" aria-hidden="true"><path d={replay?.playing ? 'M3 2h3.6v12H3zM9.4 2H13v12H9.4z' : 'M3.5 1.8 14 8 3.5 14.2z'} /></svg>
        </button>
        <button type="button" aria-label="Step forward" title="Step forward one checkpoint" disabled={view.campaign.auto_run || !replay || at === last} onClick={() => stepReplay(1)}>
          <svg viewBox="0 0 16 16" aria-hidden="true"><path d="M11.1 2h2.4v12h-2.4zM2.5 1.8 10 8l-7.5 6.2z" /></svg>
        </button>
      </div>
      <Choice<ReplaySpeed>
        label="Replay speed" value={s.replaySpeed} onChange={(replaySpeed) => set({ replaySpeed })}
        options={(Object.keys(REPLAY_MS) as ReplaySpeed[]).map((id) => ({ id, label: id, title: `One checkpoint every ${REPLAY_MS[id] / 1000} seconds` }))}
      />
      <div class={`scrub${pins.length ? ' pinned' : ''}`}>
        <div class="scrub-ticks" aria-hidden="true">
          {timeline.map((c, i) => {
            const turn = i === 0 || c.turn !== timeline[i - 1]!.turn;
            const named = turn && i / last - labelled >= 0.16 && i / last <= 0.86;
            if (named) labelled = i / last;
            return turn || !/^auto/.test(c.kind)
              ? <i key={c.id} class={`${named ? 'gt' : ''} ${c.kind}`} style={{ left: `${(i / last) * 100}%` }}>{named && <b>GT {c.turn}</b>}</i>
              : null;
          })}
        </div>
        {pins.length > 0 && <TurningPoints points={pins} timeline={timeline} disabled={view.campaign.auto_run} />}
        <input
          type="range" min={0} max={last} value={at} disabled={view.campaign.auto_run} aria-label="Point in the campaign"
          aria-valuetext={`Game-Turn ${point.turn}, Operations Stage ${point.opstage}, ${phaseLabel(point.phase)}`}
          onInput={(e) => void seek(Number(e.currentTarget.value))}
        />
      </div>
      <div class="scrub-at">
        {replay ? <span class="stamp">Replay</span> : <span class="live">Live</span>}
        <span title={`GT ${point.turn}/${point.opstage}, ${where}`}><b class="mono">GT {point.turn}/{point.opstage}</b>, {where}</span>
      </div>
      <button
        type="button" aria-pressed={logOpen} title={replay ? 'Everything recorded in this Operations Stage' : 'Everything recorded so far'}
        onClick={() => set(logOpen ? { bottom: null } : { bottom: 'log', logScope: 'stage' })}
      >
        Stage log<span class="stage-count" title="Entries in this Operations Stage">{stage.events.length}{!stage.complete && '+'}</span>
      </button>
      <button type="button" disabled={!!s.busy} title="Save the whole campaign record as a JSON file" onClick={() => void exportReplay()}>Export</button>
      <button type="button" title="Open the after-action report, to read, print or save" onClick={() => set({ modal: 'aar', aar: { id: view.campaign.id, back: null } })}>AAR diary</button>
      {replay && !forking && (
        <>
          {!s.api?.demo && <button type="button" onClick={() => { setName(`${view.campaign.name.slice(0, 80)} from GT ${point.turn}/${point.opstage}`); setForking(true); }} title="Start a new campaign from this point">Fork</button>}
          <button type="button" class="primary" onClick={endReplay}>Return to live</button>
        </>
      )}
      {replay && forking && (
        <form onSubmit={(e) => { e.preventDefault(); setForking(false); void branchFrom(point.id, name.trim()); }}>
          <input required maxLength={120} value={name} aria-label="Branch name" onInput={(e) => setName(e.currentTarget.value)} />
          <button type="submit" class="primary" disabled={!!s.busy || !name.trim()}>Open branch</button>
          <button type="button" onClick={() => setForking(false)}>Cancel</button>
        </form>
      )}
    </section>
  );
}
