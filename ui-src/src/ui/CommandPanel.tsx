import { useState } from 'preact/hooks';
import { MODE_LABEL, ROLES, readable, roleLabel } from '../format';
import { SIDE_NAME } from '../map/Palette';
import { fogSide, set, takeover, useStore, type Store } from '../store';
import type { RoleId, Side } from '../types';
import { Initiative } from './Initiative';
import { Choice, HexLink, RuleRefs } from './parts';

export function CommandPanel() {
  const s = useStore((all) => all);
  if (!s.view) return null;
  const { mode, human_side, human_roles, fow_tainted } = s.view.campaign;
  if (s.proposal) return <Proposal key={`${s.proposal.mode}${s.proposal.side}`} proposal={s.proposal} />;
  const sees = fogSide(s);

  /** Changes roles on the side already commanded; the last role back to the AI means spectating. */
  const toggle = (role: RoleId) => {
    const roles = human_roles.includes(role) ? human_roles.filter((r) => r !== role) : [...human_roles, role];
    if (roles.length) void takeover({ mode, human_side, human_roles: roles });
    else set({ proposal: { mode: 'spectator', side: human_side!, roles: [] } });
  };

  return (
    <>
      <p class="lede">
        {mode === 'spectator' ? 'AI staffs command both sides. Take any role to give its orders yourself.'
          : mode === 'takeover' ? human_roles.length === 5 ? `You hold every ${SIDE_NAME[human_side!]} role.` : `You hold ${human_roles.length} of 5 ${SIDE_NAME[human_side!]} roles. AI officers fill the rest.`
            : `You command the ${SIDE_NAME[human_side!]} under fog of war.`}
      </p>
      {fow_tainted && <p class="warning">This campaign was watched with both sides visible before you took command, so its fog of war is not a fair test.</p>}
      <section>
        <h3>Initiative <RuleRefs code="7" /></h3>
        <Initiative />
      </section>
      {(['axis', 'cw'] as Side[]).map((side) => (
        <section class={`staff-table ${side}`} key={side}>
          <h3>{SIDE_NAME[side]} staff</h3>
          <ul>
            {ROLES.map((role) => {
              const human = mode !== 'spectator' && human_side === side && human_roles.includes(role.id);
              const directive = sees && sees !== side ? undefined
                : s.view!.directives.filter((d) => d.active && d.side === side && d.role === role.id).at(-1);
              return (
                <li key={role.id} class={human ? 'human' : ''}>
                  <div class="role">
                    <b>{role.label}</b><small>{role.duty}</small>
                  </div>
                  <span class="holder">{human ? 'You' : 'AI'}</span>
                  {mode === 'player' && human_side !== side ? null : (
                    <button
                      type="button" disabled={!!s.busy || !!s.replay}
                      onClick={() => (human_side === side && mode !== 'spectator' ? toggle(role.id) : set({ proposal: { mode: 'takeover', side, roles: [role.id] } }))}
                    >{human ? 'Hand back' : 'Take over'}</button>
                  )}
                  {directive && (
                    <p class="directive">
                      {readable(directive.objective, s.view!.state)}
                      {directive.target_hexes.length > 0 && <> {directive.target_hexes.slice(0, 4).map((h) => <><HexLink hex={h} />{' '}</>)}</>}
                    </p>
                  )}
                </li>
              );
            })}
          </ul>
          {mode !== 'player' && human_side !== side && (
            <button type="button" class="wide-button" disabled={!!s.busy || !!s.replay} onClick={() => set({ proposal: { mode: 'takeover', side, roles: ROLES.map((r) => r.id) } })}>
              Take the whole {SIDE_NAME[side]} command
            </button>
          )}
        </section>
      ))}
    </>
  );
}

/** Confirms a change of command, and warns when it would mix what each side knows. */
function Proposal({ proposal }: { proposal: NonNullable<Store['proposal']> }) {
  const campaign = useStore((s) => s.view!.campaign);
  const busy = useStore((s) => s.busy);
  const demo = useStore((s) => s.api!.demo);
  const [side, setSide] = useState(proposal.side);
  const [roles, setRoles] = useState<RoleId[]>(proposal.roles);
  const [branch, setBranch] = useState(true);
  const [name, setName] = useState(`${campaign.name.slice(0, 90)} (${SIDE_NAME[proposal.side]} command)`);
  const { mode } = proposal;
  const cancel = () => set({ proposal: null });
  const leavingSpectator = campaign.mode === 'spectator';
  const changesSide = !leavingSpectator && campaign.human_side !== side;
  // Watching both sides, or having commanded the other one, reveals what this side should not know.
  const exposed = mode !== 'spectator' && (leavingSpectator || changesSide);

  if (mode === 'spectator') {
    return (
      <form class="proposal" onSubmit={(e) => { e.preventDefault(); void takeover({ mode, human_side: null, human_roles: [] }); }}>
        <h2>Return to Spectator?</h2>
        <p>AI officers take over all of your roles, and the map shows both sides. If you take command again later, you will already have seen the enemy.</p>
        <div class="actions">
          <button type="submit" class="primary" disabled={!!busy}>Hand over and spectate</button>
          <button type="button" onClick={cancel}>Keep command</button>
        </div>
      </form>
    );
  }
  return (
    <form
      class="proposal"
      onSubmit={(e) => {
        e.preventDefault();
        void takeover({
          mode, human_side: side, human_roles: ROLES.map((r) => r.id).filter((r) => roles.includes(r)),
          ...(exposed ? { create_branch: branch, ...(branch ? { branch_name: name.trim() } : {}) } : {}),
        });
      }}
    >
      <h2>{mode === 'player' ? 'Take player command' : 'Take over from the AI'}</h2>
      <p>{mode === 'player'
        ? 'The map, ledgers and staff show only what your side knows. You cannot look at the enemy until you leave this mode.'
        : 'You give orders for the roles you choose. AI officers keep the rest, and you can still change whose view the map shows.'}</p>
      <fieldset>
        <legend>Side</legend>
        <Choice label="Side" value={side} options={[{ id: 'axis', label: 'Axis' }, { id: 'cw', label: 'Commonwealth' }]} onChange={(next) => { setSide(next); setName(name.replace(/\((Axis|Commonwealth) command\)$/, `(${SIDE_NAME[next]} command)`)); }} />
      </fieldset>
      <RolePicker roles={roles} onChange={setRoles} />
      {exposed && !demo && (
        <fieldset class="branching">
          <legend>What you have already seen</legend>
          <p class="warning">{leavingSpectator ? 'Spectator mode has shown you both sides.' : `You have been commanding the ${SIDE_NAME[campaign.human_side!]}.`} You would take command knowing enemy positions, so the campaign you command is marked as having mixed intelligence.</p>
          <label class="check"><input type="checkbox" checked={branch} onChange={(e) => setBranch(e.currentTarget.checked)} />Open a new branch and leave the original campaign as it is</label>
          {branch && <label>Branch name<input required maxLength={120} value={name} onInput={(e) => setName(e.currentTarget.value)} /></label>}
        </fieldset>
      )}
      <div class="actions">
        <button type="submit" class="primary" disabled={!!busy || !roles.length}>{exposed && branch && !demo ? 'Branch and take command' : 'Take command'}</button>
        <button type="button" onClick={cancel}>Cancel</button>
      </div>
      {!roles.length && <p class="quiet">Choose at least one role.</p>}
      {campaign.mode !== mode && <p class="quiet">Now in {MODE_LABEL[campaign.mode]} mode{campaign.human_roles.length ? ` as ${campaign.human_roles.map(roleLabel).join(', ')}` : ''}.</p>}
    </form>
  );
}

export function RolePicker({ roles, onChange }: { roles: RoleId[]; onChange: (roles: RoleId[]) => void }) {
  return (
    <fieldset class="roles">
      <legend>Your roles</legend>
      {ROLES.map((r) => (
        <label class="check" key={r.id}>
          <input
            type="checkbox" checked={roles.includes(r.id)}
            onChange={(e) => onChange(e.currentTarget.checked ? [...roles, r.id] : roles.filter((x) => x !== r.id))}
          />
          <span>{r.label}<small>{r.duty}</small></span>
        </label>
      ))}
    </fieldset>
  );
}
