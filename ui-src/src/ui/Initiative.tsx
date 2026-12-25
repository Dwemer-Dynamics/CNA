import { SIDE_NAME } from '../map/Palette';
import { canOrder, shownState, submit, useStore } from '../store';
import { Choice, RoleLock } from './parts';

/** This stage's initiative: the totals already rolled, the winner, and the winner's choice of move. */
export function Initiative() {
  const s = useStore((all) => all);
  const state = shownState(s)!;
  const { winner, first_side, stage_tag, declared, choice_made, fixed_side, fixed_through } = state.initiative;
  // An older tag means the figures belong to the last stage.
  if (!winner || (stage_tag && stage_tag !== `${state.turn}:${state.opstage}`)) return <p class="quiet">Initiative has not been rolled for this Operations Stage.</p>;
  const other = winner === 'axis' ? 'cw' : 'axis';
  const { game_turn = 0, opstage = 0 } = fixed_through ?? {};
  const fixed = fixed_side === winner && (state.turn < game_turn || (state.turn === game_turn && state.opstage <= opstage));
  const open = !s.replay && state.phase === 'op_initiative' && s.view!.legal_commands.includes('declare_initiative');
  const mayChoose = s.view!.campaign.mode === 'spectator' || canOrder(s, winner, 'cinc');
  return (
    <div class="initiative">
      <p><b class={winner}>{SIDE_NAME[winner]}</b> {fixed ? `holds the initiative by scenario rule until GT ${game_turn}/${opstage}` : 'won the initiative'}</p>
      {!fixed && typeof declared?.axis === 'number' && typeof declared.cw === 'number' && (
        <p class="rolls" title="Die roll plus initiative rating">
          {(['axis', 'cw'] as const).map((side) => <span key={side} class={side === winner ? 'won' : ''}>{SIDE_NAME[side]} <b class="mono">{declared[side]}</b></span>)}
        </p>
      )}
      {open && mayChoose && (
        <Choice<'first' | 'second'>
          label={`${SIDE_NAME[winner]} moves`} value={!choice_made ? null : first_side === winner ? 'first' : 'second'}
          options={[{ id: 'first', label: 'Move First', disabled: !!s.busy }, { id: 'second', label: 'Move Second', disabled: !!s.busy }]}
          onChange={(move) => void submit({ type: 'declare_initiative', side: winner, first_side: move === 'first' ? winner : other }, 'Declaring initiative')}
        />
      )}
      {open && <RoleLock side={winner} roles={['cinc']} />}
      <p class="quiet">{first_side && (choice_made || !open) ? `${SIDE_NAME[first_side]} moves first.`
        : open && mayChoose ? `Without a choice, ${SIDE_NAME[winner]} moves first.` : `${SIDE_NAME[winner]} chooses who moves first.`}</p>
    </div>
  );
}
