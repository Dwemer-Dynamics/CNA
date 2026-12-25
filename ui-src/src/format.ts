import type { GameState, Mode, RoleId, Side } from './types';

export interface Phase { id: string; label: string; letter: string; ref: string }

export const TURN_PHASES: Phase[] = [
  { id: 'gt_stores_and_production', label: 'Stores & Production', letter: '1', ref: '20.6' },
  { id: 'gt_naval_convoy_planning', label: 'Naval Convoys', letter: '2', ref: '56' },
  { id: 'gt_reinforcements', label: 'Reinforcements', letter: '3', ref: '20.1' },
  { id: 'gt_weather', label: 'Weather', letter: '4', ref: '29' },
  { id: 'gt_fuel_evaporation', label: 'Fuel Evaporation', letter: '5', ref: '49.4' },
];
export const STAGE_PHASES: Phase[] = [
  { id: 'op_initiative', label: 'Initiative', letter: 'A', ref: '7.1' },
  { id: 'op_air_allocation', label: 'Air Allocation', letter: 'AIR', ref: '37' },
  { id: 'op_organisation', label: 'Organisation', letter: 'C', ref: '19' },
  { id: 'op_cw_fleet', label: 'Commonwealth Fleet', letter: 'E', ref: '30' },
  { id: 'op_reserve_designation', label: 'Reserve Designation', letter: 'F', ref: '18' },
  { id: 'op_movement_combat_first', label: 'Movement & Combat, first side', letter: 'G-A', ref: '8' },
  { id: 'op_movement_combat_second', label: 'Movement & Combat, second side', letter: 'G-B', ref: '8' },
  { id: 'op_truck_convoy', label: 'Truck Convoys', letter: 'H', ref: '53' },
  { id: 'op_rail_and_pipeline', label: 'Rail & Pipeline', letter: 'J', ref: '54.4' },
  { id: 'op_water_and_stores', label: 'Water & Stores', letter: 'LOG', ref: '52.6' },
  { id: 'op_repair_and_recovery', label: 'Repair & Recovery', letter: 'K', ref: '22' },
  { id: 'op_patrol', label: 'Patrols', letter: 'L', ref: '16' },
  { id: 'op_victory_check', label: 'Victory Check', letter: 'END', ref: '60' },
];
const PHASES = new Map([...TURN_PHASES, ...STAGE_PHASES].map((p) => [p.id, p]));

export const ROLES: { id: RoleId; label: string; duty: string }[] = [
  { id: 'cinc', label: 'Commander-in-Chief', duty: 'Objectives, initiative' },
  { id: 'logistics', label: 'Logistics', duty: 'Supply, convoys, rail' },
  { id: 'frontline', label: 'Frontline', duty: 'Movement, combat, patrols' },
  { id: 'air', label: 'Air', duty: 'Squadrons, missions, Malta' },
  { id: 'rear', label: 'Rear Area', duty: 'Building, dumps, training' },
];
export const MODE_LABEL: Record<Mode, string> = { spectator: 'Spectator', takeover: 'Takeover', player: 'Player' };

/** The staff role that gives orders in each phase; phases left out run automatically. */
const PHASE_ROLE: Record<string, RoleId> = {
  op_initiative: 'cinc',
  op_air_allocation: 'air',
  op_organisation: 'rear',
  op_cw_fleet: 'air',
  op_reserve_designation: 'frontline',
  op_movement_combat_first: 'frontline',
  op_movement_combat_second: 'frontline',
  op_truck_convoy: 'logistics',
  op_rail_and_pipeline: 'logistics',
  op_patrol: 'frontline',
};

export const phaseLabel = (id: string) => PHASES.get(id)?.label ?? words(id.replace(/^(gt|op)_/, ''));
export const roleLabel = (id: string) => ROLES.find((r) => r.id === id)?.label ?? words(id);

/** The side whose movement and combat phase this is; null in shared phases. */
export function movingSide(state: GameState): Side | null {
  if (state.phase === 'op_movement_combat_first') return state.initiative.first_side ?? state.active_side;
  if (state.phase === 'op_movement_combat_second') return state.initiative.second_side ?? state.active_side;
  return null;
}

/** The human's role in the current phase, or null when the staff or the engine handles it. */
export function humanRole(state: GameState, mode: Mode, side: Side | null, roles: RoleId[]): RoleId | null {
  const role = PHASE_ROLE[state.phase];
  if (mode === 'spectator' || !side || !role) return null;
  if (state.phase === 'op_cw_fleet') return side === 'cw' && (roles.includes('air') || roles.includes('cinc')) ? role : null;
  const mover = movingSide(state);
  return roles.includes(role) && (!mover || mover === side) ? role : null;
}

// ── Dates and numbers ─────────────────────────────────────────────────────

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

/** Game-Turn 1 is the third week of September 1940; every month has four turns. */
function calendar(turn: number) {
  const offset = turn - 1 + (1940 * 12 + 8) * 4 + 2;
  const month = Math.floor(offset / 4);
  return { week: ['I', 'II', 'III', 'IV'][offset % 4]!, month: MONTHS[month % 12]!, year: Math.floor(month / 12) };
}
export function dateLabel(turn: number): string {
  const { week, month, year } = calendar(turn);
  return `${week} ${month} ${year}`;
}
export function shortDate(turn: number): string {
  const { week, month, year } = calendar(turn);
  return `${week} ${month.slice(0, 3)} ${year}`;
}

/** Null is information hidden by fog of war, so it never shows as zero. */
export function num(value: number | null | undefined): string {
  if (value === null || value === undefined) return '?';
  return value.toLocaleString('en-GB', { maximumFractionDigits: 1 });
}
export const signed = (value: number | null) => (value === null ? '?' : value > 0 ? `+${value}` : String(value).replace('-', '−'));

export function clock(iso: string | null): string {
  if (!iso) return '';
  const date = new Date(iso);
  return Number.isNaN(date.getTime()) ? '' : date.toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
}

/** A share of a whole as a percentage, or a dash when there is no whole. */
export const percent = (part: number, whole: number) => (whole ? `${Math.round((part / whole) * 100)}%` : '–');

// ── Names ─────────────────────────────────────────────────────────────────

/** "stores_shortage" → "Stores shortage". */
export function words(id: string): string {
  const text = id.replace(/[_-]+/g, ' ').trim();
  return text.charAt(0).toUpperCase() + text.slice(1);
}

/** "mersa-matruh" → "Mersa Matruh". */
export const titled = (id: string) => words(id).replace(/\b[a-z]/g, (c) => c.toUpperCase());

/** "Operation Crusader" → "Op. Crusader". */
export const operationLabel = (name: string) => `Op. ${name.trim().replace(/^(operation|op\.?)\s+/i, '')}`;

/** "aircraft:cw:hurricane-mk-iia" → "Hurricane Mk IIA". */
export function aircraftName(type: string): string {
  return type.split(':').pop()!.split('-').map((part) =>
    /^(bf|ju|he|me|do|hs|fi)$/.test(part) ? words(part) : /^(i{1,3}|iv|vi{0,3})[a-z]?$/.test(part) || (/\d/.test(part) || part.length <= 2) && part !== 'mk'
      ? part.toUpperCase()
      : part.charAt(0).toUpperCase() + part.slice(1)).join(' ');
}

const CAUSES: Record<string, string> = { phase_advance: 'The previous phase ended', turn_fuel_evaporation: 'End-of-turn evaporation' };
export const causeLabel = (cause: string) => CAUSES[cause] ?? (/^[a-z0-9_]+$/.test(cause) ? words(cause) : cause);

/** Swaps the engine's internal ids in a sentence for the names a reader knows. */
export function readable(text: string, state: GameState | null): string {
  return text
    .replace(/\s*\((?:sq|unit|dump|convoy):[^)]*\)/g, '')
    .replace(/\b(?:Unit )?(unit:[a-z]+:[a-z0-9-]+)/g, (_, id: string) => state?.units[id]?.name ?? words(id.split(':')[2]!))
    .replace(/\bsq:[a-z]+:aircraft-(?:cw|de|it)-([a-z0-9-]+?):\d+/g, (_, type: string) => aircraftName(type))
    .replace(/\baircraft:[a-z]+:[a-z0-9-]+/g, aircraftName)
    .replace(/\b(dump|convoy):(axis|cw):[a-z0-9-]+/g, (_, kind: string, side: string) => `${side === 'cw' ? 'Commonwealth' : 'Axis'} ${kind}`)
    .replace(/\s*\((?:gt|op)_[a-z_]+\)/g, '')
    .replaceAll(' -> ', ' → ')
    .replace(/\(1 hexes/g, '(1 hex')
    .replace(/(^|[\s(])-(?=\d)/g, '$1−');
}

export function actorLabel(actor: string, state: GameState | null): string {
  if (actor === 'cw') return 'Commonwealth';
  if (actor === 'axis') return 'Axis';
  if (actor === 'engine' || actor === 'system') return 'Game engine';
  const role = /^(axis|cw):([a-z]+)$/.exec(actor);
  return role ? `${role[1] === 'cw' ? 'Commonwealth' : 'Axis'} ${roleLabel(role[2]!)}` : readable(actor, state);
}

/** "SPI 14.4, 14.6, E-003" → ["14.4", "14.6", "E-003"]. */
export const ruleRefs = (ref: string): string[] =>
  ref.replace(/^(SPI|CNA1979:|§)\s*/, '').split(/[,;/]\s*/).map((part) => part.replace(/^(SPI|§)\s*/, '').trim()).filter(Boolean);
