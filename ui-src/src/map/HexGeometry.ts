import type { HexsideFeature, MapStatic, Place, RawHex, SideName } from '../types';

// TypeScript port of tools/map_geom.py, extended to one world plane: sheets A–E are
// stitched west to east by the same column offsets as map_geom.doubled(), and Malta
// (which joins nothing) sits in a framed inset over the open Mediterranean.

export const SIZE = 20;
const SQRT3 = Math.sqrt(3);
const HEX_W = SQRT3 * SIZE;
const PITCH = 1.5 * SIZE;
const MARGIN = 2 * SIZE;

/** Corner i to corner i+1 is the hexside named SIDE_BY_EDGE[i] (screen y grows south). */
const SIDE_BY_EDGE: SideName[] = ['E', 'SE', 'SW', 'W', 'NW', 'NE'];
const EDGE_OF: Record<SideName, number> = { E: 0, SE: 1, SW: 2, W: 3, NW: 4, NE: 5 };
export const SIDES = SIDE_BY_EDGE;

const UNIT_CORNERS = Array.from({ length: 6 }, (_, i) => {
  const angle = ((60 * i - 30) * Math.PI) / 180;
  return [Math.cos(angle), Math.sin(angle)] as const;
});

export interface Hex extends RawHex {
  row: number;
  col: number;
  /** Column across the stitched A–E map, 1..166; Malta keeps its own column. */
  gcol: number;
  x: number;
  y: number;
  size: number;
  country: string | null;
  places: Place[];
}

export interface Edge {
  a: Hex;
  b: Hex | null;
  side: SideName;
  features: HexsideFeature[];
  up: string | null;
}

export interface Neighbour { side: SideName; hex: Hex; features: HexsideFeature[]; up: string | null }
export interface Rect { x: number; y: number; w: number; h: number }

export function parseHexId(id: string): { sheet: string; row: number; col: number } | null {
  const m = /^([A-EM])(\d{2})(\d{2})$/.exec(id);
  return m ? { sheet: m[1]!, row: Number(m[2]), col: Number(m[3]) } : null;
}

export function formatHexId(sheet: string, row: number, col: number): string {
  return `${sheet}${String(row).padStart(2, '0')}${String(col).padStart(2, '0')}`;
}

export function corner(hex: { x: number; y: number; size: number }, i: number, scale = 1): [number, number] {
  const c = UNIT_CORNERS[((i % 6) + 6) % 6]!;
  return [hex.x + c[0] * hex.size * scale, hex.y + c[1] * hex.size * scale];
}

export function edgePoints(hex: Hex, side: SideName): [[number, number], [number, number]] {
  const e = EDGE_OF[side];
  return [corner(hex, e), corner(hex, e + 1)];
}

export function oppositeSide(side: SideName): SideName {
  return SIDE_BY_EDGE[(EDGE_OF[side] + 3) % 6]!;
}

export class HexMap {
  readonly hexes: Hex[] = [];
  readonly byId = new Map<string, Hex>();
  readonly edges: Edge[] = [];
  readonly places: Place[];
  readonly world: Rect;
  readonly maltaFrame: Rect;
  readonly sheetBounds: { id: string; x0: number; x1: number; top: number; bottom: number }[] = [];
  private readonly edgeByKey = new Map<string, Edge>();
  /** Hexes in stitched rows, so a tile or a pointer can find its hexes without a scan. */
  private readonly rows = new Map<number, Hex[]>();
  private readonly malta: Hex[] = [];
  private readonly edgesByHex = new Map<string, Edge[]>();
  private readonly maxRow: number;

  constructor(readonly data: MapStatic) {
    const order = ['A', 'B', 'C', 'D', 'E'].filter((s) => data.sheets[s]);
    const offset = new Map<string, number>();
    let acc = 0;
    this.maxRow = Math.max(...order.map((s) => data.sheets[s]!.rows[1]));
    for (const s of order) {
      offset.set(s, acc);
      acc += data.sheets[s]!.cols[1];
    }

    this.world = { x: 0, y: 0, w: acc * HEX_W, h: (this.maxRow - 1) * PITCH + 2 * MARGIN };

    // The inset goes above sheet D, whose printed area stops 19 rows below the top of sheet B.
    const malta = data.sheets.M;
    const mSize = SIZE * 1.35;
    const mw = SQRT3 * mSize;
    const dLeft = (offset.get('D') ?? 0) * HEX_W;
    const insetW = malta ? (malta.cols[1] - malta.cols[0] + 1.5) * mw + 2 * mSize : 0;
    const insetH = malta ? (malta.rows[1] - malta.rows[0]) * 1.5 * mSize + 5.2 * mSize : 0;
    this.maltaFrame = { x: dLeft + HEX_W * 12, y: MARGIN * 0.9, w: insetW, h: insetH };

    const placesByHex = new Map<string, Place[]>();
    this.places = data.places;
    for (const p of data.places) {
      for (const h of p.hexes ?? [p.hex]) placesByHex.set(h, [...(placesByHex.get(h) ?? []), p]);
    }

    for (const raw of data.hexes) {
      const id = parseHexId(raw.id);
      const sheet = id && data.sheets[id.sheet];
      if (!id || !sheet) continue;
      const shiftedEast = (id.row % 2 === 1) === (sheet.odd_rows_shift === 'east');
      const isMalta = id.sheet === 'M';
      const gcol = id.col + (offset.get(id.sheet) ?? 0);
      const hex: Hex = {
        ...raw, row: id.row, col: id.col, gcol,
        size: isMalta ? mSize : SIZE,
        x: isMalta
          ? this.maltaFrame.x + mSize + (id.col - sheet.cols[0] + 0.5) * mw + (shiftedEast ? mw / 2 : 0)
          : (gcol - 1) * HEX_W + (shiftedEast ? HEX_W / 2 : 0) + HEX_W / 2,
        y: isMalta
          ? this.maltaFrame.y + mSize * 3.1 + (sheet.rows[1] - id.row) * 1.5 * mSize
          : (this.maxRow - id.row) * PITCH + MARGIN,
        country: this.countryOf(id.sheet, id.row, id.col),
        places: placesByHex.get(raw.id) ?? [],
      };
      this.hexes.push(hex);
      this.byId.set(hex.id, hex);
      if (isMalta) this.malta.push(hex);
      else {
        const row = this.rows.get(id.row) ?? [];
        row[gcol] = hex;
        this.rows.set(id.row, row);
      }
    }

    for (const s of order) {
      const sheet = data.sheets[s]!;
      this.sheetBounds.push({
        id: s,
        x0: offset.get(s)! * HEX_W,
        x1: (offset.get(s)! + sheet.cols[1]) * HEX_W,
        top: (this.maxRow - sheet.rows[1]) * PITCH + MARGIN - SIZE,
        bottom: this.world.h - MARGIN + SIZE,
      });
    }

    this.buildEdges(data);
  }

  private countryOf(sheet: string, row: number, col: number): string | null {
    const r = this.data.regions;
    if (!r) return null;
    if (r.whole_sheets[sheet]) return r.whole_sheets[sheet]!;
    const split = r.split_sheet;
    if (split?.sheet !== sheet) return null;
    const first = split.first_east_col[String(row)];
    return first !== undefined && col >= first ? split.east : split.west;
  }

  private buildEdges(data: MapStatic) {
    const add = (a: Hex, b: Hex | null, side: SideName, features: HexsideFeature[], up: string | null) => {
      if (!features.length) return;
      const edge: Edge = { a, b, side, features, up };
      this.edges.push(edge);
      this.edgeByKey.set(`${a.id}|${side}`, edge);
      if (b) this.edgeByKey.set(`${b.id}|${oppositeSide(side)}`, edge);
      for (const h of b ? [a, b] : [a]) {
        const list = this.edgesByHex.get(h.id);
        if (list) list.push(edge);
        else this.edgesByHex.set(h.id, [edge]);
      }
    };
    // seams.json already joins the two sheets' edge records, so those are read from there once.
    const seamSides = new Set<string>();
    for (const seam of data.seams) {
      for (const p of seam.pairs) {
        seamSides.add(`${p.west}|${p.west_side}`);
        seamSides.add(`${p.east}|${p.east_side}`);
        const a = this.byId.get(p.west);
        const b = this.byId.get(p.east);
        if (a && b) add(a, b, p.west_side, p.features, p.up ?? null);
      }
    }
    for (const h of data.hexsides) {
      const a = this.byId.get(h.a);
      if (!a) continue;
      if (h.b === null) {
        if (h.side && !seamSides.has(`${h.a}|${h.side}`)) add(a, null, h.side, h.features, h.up);
        continue;
      }
      const b = this.byId.get(h.b);
      const side = b && this.sideBetween(a, b);
      if (b && side) add(a, b, side, h.features, h.up);
    }
  }

  /** The hex across a side, crossing sheet seams; null at the edge of the printed map. */
  across(hex: Hex, side: SideName): Hex | null {
    const east = hex.sheet === 'M' ? hex.row % 2 === 0 : this.isShiftedEast(hex.row);
    const dRow = side === 'NE' || side === 'NW' ? 1 : side === 'SE' || side === 'SW' ? -1 : 0;
    const dCol = dRow === 0 ? (side === 'E' ? 1 : -1) : side.endsWith('E') ? (east ? 1 : 0) : east ? 0 : -1;
    if (hex.sheet === 'M') return this.byId.get(formatHexId('M', hex.row + dRow, hex.col + dCol)) ?? null;
    return this.rows.get(hex.row + dRow)?.[hex.gcol + dCol] ?? null;
  }

  private isShiftedEast(row: number): boolean {
    return (row % 2 === 1) === (this.data.sheets.A!.odd_rows_shift === 'east');
  }

  sideBetween(a: Hex, b: Hex): SideName | null {
    return SIDES.find((s) => this.across(a, s) === b) ?? null;
  }

  edgeAt(hex: Hex, side: SideName): Edge | null {
    return this.edgeByKey.get(`${hex.id}|${side}`) ?? null;
  }

  edgesOf(id: string): Edge[] {
    return this.edgesByHex.get(id) ?? [];
  }

  neighbours(hex: Hex): Neighbour[] {
    const out: Neighbour[] = [];
    for (const side of SIDES) {
      const n = this.across(hex, side);
      if (!n) continue;
      const edge = this.edgeAt(hex, side);
      out.push({ side, hex: n, features: edge?.features ?? [], up: edge?.up ?? null });
    }
    return out;
  }

  /** Hexes between two, across seams, as map_geom.distance; 9999 between Malta and the mainland. */
  distance(a: Hex, b: Hex): number {
    if ((a.sheet === 'M') !== (b.sheet === 'M')) return 9999;
    const doubled = (h: Hex) => 2 * h.gcol + (this.isShiftedEast(h.row) ? 1 : 0);
    const dx = Math.abs(doubled(a) - doubled(b));
    const dy = Math.abs(a.row - b.row);
    return dy + Math.max(0, (dx - dy) / 2);
  }

  /** Every hex whose centre is within `r` hexes of `hex`. */
  within(hex: Hex, r: number): Hex[] {
    if (hex.sheet === 'M') return this.malta.filter((h) => this.distance(hex, h) <= r);
    const out: Hex[] = [];
    for (let row = hex.row - r; row <= hex.row + r; row++) {
      const line = this.rows.get(row);
      if (!line) continue;
      for (let c = hex.gcol - r - 1; c <= hex.gcol + r + 1; c++) {
        const h = line[c];
        if (h && this.distance(hex, h) <= r) out.push(h);
      }
    }
    return out;
  }

  hexAt(x: number, y: number): Hex | null {
    const f = this.maltaFrame;
    const nearest = (list: Iterable<Hex | undefined>) => {
      let best: Hex | null = null;
      let bestD = Infinity;
      for (const h of list) {
        if (!h) continue;
        const d = (h.x - x) ** 2 + (h.y - y) ** 2;
        if (d < bestD && d <= h.size ** 2) {
          best = h;
          bestD = d;
        }
      }
      return best;
    };
    if (x >= f.x && x <= f.x + f.w && y >= f.y && y <= f.y + f.h) return nearest(this.malta);
    const row = Math.round(this.maxRow - (y - MARGIN) / PITCH);
    const col = Math.round(x / HEX_W);
    const near: (Hex | undefined)[] = [];
    for (let r = row - 1; r <= row + 1; r++) {
      for (let c = col - 1; c <= col + 2; c++) near.push(this.rows.get(r)?.[c]);
    }
    return nearest(near);
  }

  /** Hexes touching a world rectangle, padded by one hex so shared borders are complete. */
  hexesIn(rect: Rect): Hex[] {
    const out: Hex[] = [];
    const rowTop = Math.ceil(this.maxRow - (rect.y - MARGIN - 2 * SIZE) / PITCH);
    const rowBottom = Math.floor(this.maxRow - (rect.y + rect.h - MARGIN + 2 * SIZE) / PITCH);
    const c0 = Math.floor(rect.x / HEX_W) - 1;
    const c1 = Math.ceil((rect.x + rect.w) / HEX_W) + 2;
    for (let r = Math.max(1, rowBottom); r <= Math.min(this.maxRow, rowTop); r++) {
      const line = this.rows.get(r);
      if (!line) continue;
      for (let c = Math.max(1, c0); c <= c1; c++) if (line[c]) out.push(line[c]!);
    }
    const f = this.maltaFrame;
    if (rect.x < f.x + f.w && rect.x + rect.w > f.x && rect.y < f.y + f.h && rect.y + rect.h > f.y) out.push(...this.malta);
    return out;
  }
}
