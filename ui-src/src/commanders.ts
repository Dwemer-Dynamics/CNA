import type { CommanderArchetype, CommanderProfile, RoleId, Side, SideCommanders } from './types';

/** Used when the server does not send its own list. */
export const ARCHETYPES: CommanderArchetype[] = [
  { id: 'desert_fox', label: 'Desert Fox (Bold Flanker)', aggression: 88, logistics_caution: 30, air_doctrine: 'close_support', friction: 75, blurb: 'Hooks round the open flank and lets supply catch up.' },
  { id: 'set_piece', label: 'Set-Piece Grinder', aggression: 45, logistics_caution: 85, air_doctrine: 'cap_supremacy', friction: 60, blurb: 'Attacks only when the guns, the dumps and the plan are ready.' },
  { id: 'quartermaster', label: 'Strict Quartermaster', aggression: 20, logistics_caution: 95, air_doctrine: 'interdiction', friction: 70, blurb: 'Counts every gallon, and refuses any move that cannot be paid for.' },
  { id: 'gambler', label: 'Reckless Gambler', aggression: 96, logistics_caution: 10, air_doctrine: 'close_support', friction: 85, blurb: 'Stakes the army on one throw and argues with anyone who objects.' },
  { id: 'air_supremacist', label: 'Air Supremacist', aggression: 65, logistics_caution: 50, air_doctrine: 'cap_supremacy', friction: 65, blurb: 'Wins the sky first. The ground battle waits for it.' },
  { id: 'fortress_fanatic', label: 'Fortress Fanatic', aggression: 25, logistics_caution: 70, air_doctrine: 'balanced', friction: 55, blurb: 'Digs in, lays mines and gives up nothing.' },
  { id: 'attrition_grinder', label: 'Attrition Grinder', aggression: 70, logistics_caution: 60, air_doctrine: 'close_support', friction: 45, blurb: 'Trades strength for strength until the enemy runs out.' },
  { id: 'by_the_book', label: 'By-the-Book', aggression: 50, logistics_caution: 55, air_doctrine: 'balanced', friction: 20, blurb: 'Follows doctrine and the chain of command.' },
];

const HISTORICAL: Record<Side, Record<RoleId, string>> = {
  axis: { cinc: 'desert_fox', logistics: 'quartermaster', frontline: 'gambler', air: 'air_supremacist', rear: 'by_the_book' },
  cw: { cinc: 'set_piece', logistics: 'quartermaster', frontline: 'attrition_grinder', air: 'air_supremacist', rear: 'fortress_fanatic' },
};
/** How readily each post draws an archetype. Anything unlisted weighs 1. */
const ODDS: Record<RoleId, Record<string, number>> = {
  cinc: { desert_fox: 4, set_piece: 4, gambler: 3, attrition_grinder: 2, quartermaster: 0.3 },
  logistics: { quartermaster: 5, by_the_book: 3, set_piece: 2, fortress_fanatic: 2, desert_fox: 0.3, air_supremacist: 0 },
  frontline: { gambler: 4, desert_fox: 4, attrition_grinder: 4, fortress_fanatic: 2, quartermaster: 0.2, air_supremacist: 0.3 },
  air: { air_supremacist: 5, gambler: 2, desert_fox: 2, quartermaster: 0.3, fortress_fanatic: 0.3 },
  rear: { fortress_fanatic: 4, by_the_book: 3, quartermaster: 3, gambler: 0.5 },
};
/** Smallest gap in aggression between the logistics and frontline archetypes of one roll. */
const CONTRAST = 25;

export const traitsOf = (a: CommanderArchetype) =>
  ({ archetype: a.id, aggression: a.aggression, logistics_caution: a.logistics_caution, air_doctrine: a.air_doctrine, friction: a.friction });

export function historicalStaff(side: Side, archetypes: CommanderArchetype[]): SideCommanders {
  const profile = (role: RoleId): CommanderProfile => {
    const id = HISTORICAL[side][role];
    return { ...traitsOf((archetypes.find((a) => a.id === id) ?? ARCHETYPES.find((a) => a.id === id))!), standing_orders: '' };
  };
  return { cinc: profile('cinc'), logistics: profile('logistics'), frontline: profile('frontline'), air: profile('air'), rear: profile('rear') };
}

/** Rolls five different personalities for one side. Standing orders are the player's own words, so they stay. */
export function rollStaff(staff: SideCommanders, archetypes: CommanderArchetype[]): SideCommanders {
  const next = { ...staff };
  const drawn: Partial<Record<RoleId, CommanderArchetype>> = {};
  const jitter = (value: number) => Math.max(0, Math.min(100, value + Math.floor(Math.random() * 17) - 8));
  for (const role of ['logistics', 'frontline', 'cinc', 'air', 'rear'] as const) {
    const fresh = archetypes.filter((a) => !Object.values(drawn).includes(a));
    const contrasting = role === 'frontline' ? fresh.filter((a) => Math.abs(a.aggression - drawn.logistics!.aggression) >= CONTRAST) : fresh;
    const pool = [contrasting, fresh, archetypes].find((list) => list.length)!;
    const weight = (a: CommanderArchetype) => ODDS[role][a.id] ?? 1;
    let left = Math.random() * pool.reduce((sum, a) => sum + weight(a), 0);
    const pick = pool.find((a) => (left -= weight(a)) < 0) ?? pool.at(-1)!;
    drawn[role] = pick;
    next[role] = {
      ...staff[role], ...traitsOf(pick),
      aggression: jitter(pick.aggression), logistics_caution: jitter(pick.logistics_caution), friction: jitter(pick.friction),
    };
  }
  return next;
}
