import type { HexsideFeature, Nation, Side, Terrain } from '../types';

/** The few printing inks shared by the map sheets and the counters. */
export const INK = { black: '#171411', cream: '#f6efe0', buff: '#efe4cb', red: '#a8281c', yellow: '#f7d443' };
/** Second printing over the map: fighting, flights, convoys and aims. */
export const WAR_INK = { assault: '#c2361f', fire: '#c98a2b', flight: { axis: '#3f5968', cw: '#85500f' }, supply: '#5c5326' };

export const TERRAIN: Record<Terrain, { fill: string; ink: string; label: string }> = {
  clear: { fill: '#f1e4c2', ink: '#b59a66', label: 'Clear' },
  desert: { fill: '#e7cb8b', ink: '#a67c35', label: 'Desert' },
  gravel: { fill: '#e2ce9f', ink: '#7d6539', label: 'Gravel' },
  'salt-marsh': { fill: '#d2dbd6', ink: '#5a7f8c', label: 'Salt marsh' },
  'heavy-vegetation': { fill: '#a2b882', ink: '#4c6a34', label: 'Heavy vegetation' },
  rough: { fill: '#ca9f68', ink: '#6b4420', label: 'Rough' },
  mountain: { fill: '#a46e46', ink: '#42240f', label: 'Mountain' },
  delta: { fill: '#91ac76', ink: '#496b3a', label: 'Delta' },
  'major-city': { fill: '#d9a183', ink: '#5e2417', label: 'Major city' },
  swamp: { fill: '#839f86', ink: '#35563f', label: 'Swamp' },
  sea: { fill: '#6d92aa', ink: '#4c7089', label: 'Sea' },
};

/** Sea depth bands, printed darkest offshore. */
export const SEA = { deep: '#6d92aa', shelf: '#8cb2c6', shallow: '#aac8d6', contour: '#557b94', shore: '#171411' };
export const TABLE = '#d6c49c';

export const FEATURE_LABEL: Record<HexsideFeature, string> = {
  road: 'Road',
  'unfinished-road': 'Unfinished road',
  railroad: 'Railroad',
  'unfinished-railroad': 'Unfinished railroad',
  track: 'Track',
  escarpment: 'Escarpment',
  ridge: 'Ridge',
  slope: 'Slope',
  wadi: 'Wadi',
  'major-river': 'Major river',
  'minor-river': 'Minor river',
  coast: 'Coast',
  lake: 'Lake',
};

export interface CounterColours { face: string; band: string; bandInk: string; ink: string; edge: string }
export const COUNTER: Record<Nation, CounterColours> = {
  de: { face: '#8fa6b4', band: '#f6efe0', bandInk: '#171411', ink: '#171411', edge: '#171411' },
  it: { face: '#95b06c', band: '#6e1f2e', bandInk: '#f6efe0', ink: '#171411', edge: '#171411' },
  cw: { face: '#edd289', band: '#a8281c', bandInk: '#f6efe0', ink: '#171411', edge: '#171411' },
};

export const SIDE_COLOUR: Record<Side, string> = { axis: '#3f5968', cw: '#b97c24' };
/** Ink that stays readable when printed over the side colour. */
export const SIDE_INK: Record<Side, string> = { axis: '#f6efe0', cw: '#171411' };
export const SIDE_NAME: Record<Side, string> = { axis: 'Axis', cw: 'Commonwealth' };
export const NATION_NAME: Record<Nation, string> = { de: 'German', it: 'Italian', cw: 'Commonwealth' };
