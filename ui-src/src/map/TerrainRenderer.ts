import type { HexsideFeature, Terrain } from '../types';
import { corner, edgePoints, SIDES, type Edge, type Hex, type HexMap, type Rect } from './HexGeometry';
import { INK, SEA, TABLE, TERRAIN } from './Palette';

type Ctx = CanvasRenderingContext2D | OffscreenCanvasRenderingContext2D;
type RouteKind = 'track' | 'road' | 'unfinished-road' | 'railroad' | 'unfinished-railroad';

export interface TileOptions { coords: boolean; grid: boolean }

const TERRAIN_ORDER = Object.keys(TERRAIN) as Terrain[];
const LABEL = '"Barlow Condensed", "Arial Narrow", sans-serif';
/** Width of one hex in world units, which is 8 km on the ground. */
const HEX_WIDTH = Math.sqrt(3) * 20;
/** The widest sea band reaches this far from the coast. */
const SHELF_REACH = 22;
const ROUTES: RouteKind[] = ['track', 'unfinished-road', 'road', 'unfinished-railroad', 'railroad'];

/** Repeatable 0..1 noise from a hex and an index, so textures do not change between redraws. */
function noise(hex: Hex, i: number): number {
  const n = Math.sin(hex.gcol * 127.1 + hex.row * 311.7 + i * 74.7) * 43758.5453;
  return n - Math.floor(n);
}

function traceHex(ctx: Ctx, hex: Hex, scale = 1) {
  for (let i = 0; i < 6; i++) {
    const [x, y] = corner(hex, i, scale);
    if (i) ctx.lineTo(x, y);
    else ctx.moveTo(x, y);
  }
  ctx.closePath();
}

/** Draws one world rectangle. `scale` is device pixels per world unit and sets the level of detail. */
export function drawTile(ctx: Ctx, map: HexMap, rect: Rect, scale: number, options: TileOptions) {
  const hexes = map.hexesIn(rect);
  const world = map.world;
  const eastEdge = world.w - HEX_WIDTH;

  ctx.fillStyle = TABLE;
  ctx.fillRect(rect.x, rect.y, rect.w, rect.h);
  ctx.fillStyle = SEA.deep;
  // Open sea carries on above the printed sheets, so a tall window shows water rather than table.
  const top = Math.min(0, rect.y);
  ctx.fillRect(0, top, world.w, world.h - 40 - top);
  drawSeaRulings(ctx, map, rect);
  if (rect.x + rect.w > eastEdge) {
    ctx.fillStyle = TABLE;
    const coastRow = map.data.sheets.E?.rows[1] ?? 44;
    ctx.fillRect(eastEdge, world.h - 40 - (coastRow - 2) * 30, 40, world.h);
  }

  const strokeShore = (shores: Segment[], width: number, colour: string) => {
    ctx.beginPath();
    for (const [p, q] of shores) {
      ctx.moveTo(...p);
      ctx.lineTo(...q);
    }
    ctx.lineWidth = width;
    ctx.strokeStyle = colour;
    ctx.stroke();
  };
  ctx.lineCap = 'round';
  ctx.lineJoin = 'round';

  // Coast just outside the tile still throws its sea bands into it.
  const near = map.hexesIn({ x: rect.x - SHELF_REACH, y: rect.y - SHELF_REACH, w: rect.w + SHELF_REACH * 2, h: rect.h + SHELF_REACH * 2 });
  const mainland = near.filter((h) => h.sheet !== 'M').flatMap((h) => shoreSides(map, h));
  const malta = near.filter((h) => h.sheet === 'M').flatMap((h) => shoreSides(map, h));
  const contour = Math.max(0.8, 0.5 / scale);
  const drawShelf = (shores: Segment[]) => {
    for (const [reach, colour] of [[SHELF_REACH, SEA.shelf], [SHELF_REACH / 2, SEA.shallow]] as const) {
      strokeShore(shores, reach * 2, SEA.contour);
      strokeShore(shores, (reach - contour) * 2, colour);
    }
  };
  drawShelf(mainland);
  drawMaltaFrame(ctx, map, rect, () => drawShelf(malta));
  drawCartouche(ctx, map, rect);

  // Land goes over the inshore half of the sea bands.
  const byTerrain = new Map<Terrain, Hex[]>();
  for (const h of hexes) {
    const list = byTerrain.get(h.terrain);
    if (list) list.push(h);
    else byTerrain.set(h.terrain, [h]);
  }
  for (const terrain of TERRAIN_ORDER) {
    const list = byTerrain.get(terrain);
    if (!list || terrain === 'sea') continue;
    ctx.beginPath();
    for (const h of list) traceHex(ctx, h);
    ctx.fillStyle = TERRAIN[terrain].fill;
    ctx.strokeStyle = TERRAIN[terrain].fill;
    ctx.lineWidth = 0.7;
    ctx.fill();
    ctx.stroke();
  }
  if (scale >= 0.9) for (const [terrain, list] of byTerrain) drawTexture(ctx, terrain, list, scale);
  else for (const terrain of ['mountain', 'rough', 'major-city'] as Terrain[]) drawTexture(ctx, terrain, byTerrain.get(terrain) ?? [], scale);

  if (options.grid && scale >= 0.45) {
    ctx.beginPath();
    for (const h of hexes) traceHex(ctx, h);
    ctx.lineWidth = Math.max(0.55, 0.7 / scale);
    ctx.strokeStyle = scale < 0.9 ? 'rgba(64,48,28,0.22)' : 'rgba(64,48,28,0.36)';
    ctx.stroke();
  }

  strokeShore([...mainland, ...malta], Math.max(1.5, 0.9 / scale), SEA.shore);

  drawFrontier(ctx, map, hexes, scale);

  const edges = new Set<Edge>();
  for (const h of hexes) for (const e of map.edgesOf(h.id)) edges.add(e);
  drawBarriers(ctx, edges, scale);
  drawRoutes(ctx, map, hexes, scale);
  if (scale >= 0.45) for (const h of hexes) drawSettlement(ctx, h, scale);
  if (scale >= 1.4) drawCoords(ctx, hexes, scale, options.coords);
}

type Segment = [[number, number], [number, number]];

/** Land sides that face open sea: a sea hex, or the unprinted water north of a sheet's coast. */
function shoreSides(map: HexMap, h: Hex): Segment[] {
  if (h.terrain === 'sea') return [];
  const out: Segment[] = [];
  for (const side of SIDES) {
    const n = map.across(h, side);
    const offMap = !n && (
      side.startsWith('S') ||
      (h.gcol <= 1 && side.endsWith('W')) ||
      (h.gcol >= 165 && side.endsWith('E') && h.sheet !== 'M') ||
      (side.startsWith('N') && h.sheet === 'M')
    );
    if (n ? n.terrain === 'sea' : !offMap || h.sheet === 'M') out.push(edgePoints(h, side));
  }
  return out;
}

function drawSeaRulings(ctx: Ctx, map: HexMap, rect: Rect) {
  ctx.beginPath();
  for (let x = Math.ceil(rect.x / 240) * 240; x < rect.x + rect.w; x += 240) {
    ctx.moveTo(x, rect.y);
    ctx.lineTo(x, Math.min(rect.y + rect.h, map.world.h - 40));
  }
  for (let y = Math.ceil(rect.y / 240) * 240; y < Math.min(rect.y + rect.h, map.world.h - 40); y += 240) {
    ctx.moveTo(rect.x, y);
    ctx.lineTo(rect.x + rect.w, y);
  }
  ctx.lineWidth = 1;
  ctx.strokeStyle = 'rgba(246,239,224,0.22)';
  ctx.stroke();
}

/** The Malta inset: a cardstock mat round its own patch of sea. `drawSea` prints the depth bands inside it. */
function drawMaltaFrame(ctx: Ctx, map: HexMap, rect: Rect, drawSea: () => void) {
  const f = map.maltaFrame;
  if (!f.w || rect.x > f.x + f.w + 8 || rect.x + rect.w < f.x - 8 || rect.y > f.y + f.h + 8 || rect.y + rect.h < f.y - 8) return;
  const mat = 7;
  ctx.fillStyle = INK.cream;
  ctx.fillRect(f.x, f.y, f.w, f.h);
  ctx.save();
  ctx.beginPath();
  ctx.rect(f.x + mat, f.y + mat, f.w - mat * 2, f.h - mat * 2);
  ctx.clip();
  ctx.fillStyle = SEA.deep;
  ctx.fillRect(f.x, f.y, f.w, f.h);
  drawSea();
  ctx.fillStyle = INK.black;
  ctx.fillRect(f.x, f.y, f.w, 37);
  ctx.restore();
  ctx.strokeStyle = INK.black;
  ctx.lineWidth = 1;
  ctx.strokeRect(f.x + mat, f.y + mat, f.w - mat * 2, f.h - mat * 2);
  ctx.lineWidth = 3;
  ctx.strokeRect(f.x, f.y, f.w, f.h);
  ctx.fillStyle = INK.cream;
  ctx.font = `700 24px ${LABEL}`;
  ctx.textAlign = 'left';
  ctx.textBaseline = 'middle';
  ctx.fillText('MALTA', f.x + 16, f.y + 23);
  ctx.font = `600 12px ${LABEL}`;
  ctx.fillText('INSET, NOT TO SCALE', f.x + 86, f.y + 24, f.w - 100);
}

const CARTOUCHE = { w: 700, h: 226, margin: 50 };
const cartouches = new WeakMap<HexMap, Rect | null>();

/** The first patch of open sea east of the Malta inset that clears the land, so the title stands well inside the east edge. */
function cartoucheFrame(map: HexMap): Rect | null {
  const known = cartouches.get(map);
  if (known !== undefined) return known;
  const { w, h, margin } = CARTOUCHE;
  const m = map.maltaFrame;
  let found: Rect | null = null;
  for (let y = margin; !found && y < map.world.h / 2; y += 90) {
    for (let x = m.x + m.w + margin; !found && x <= map.world.w - HEX_WIDTH - margin - w; x += 90) {
      const clear = { x: x - 30, y: y - 30, w: w + 60, h: h + 60 };
      const onMalta = m.w > 0 && clear.x < m.x + m.w && m.x < clear.x + clear.w && clear.y < m.y + m.h && m.y < clear.y + clear.h;
      if (!onMalta && map.hexesIn(clear).every((hex) => hex.terrain === 'sea')) found = { x, y, w, h };
    }
  }
  cartouches.set(map, found);
  return found;
}

function drawCartouche(ctx: Ctx, map: HexMap, rect: Rect) {
  const f = cartoucheFrame(map);
  if (!f || rect.x > f.x + f.w + 12 || rect.x + rect.w < f.x - 4 || rect.y > f.y + f.h + 12 || rect.y + rect.h < f.y - 4) return;
  const mid = f.x + f.w / 2;
  ctx.fillStyle = 'rgba(23,20,17,0.28)';
  ctx.fillRect(f.x + 8, f.y + 8, f.w, f.h);
  ctx.fillStyle = INK.cream;
  ctx.fillRect(f.x, f.y, f.w, f.h);
  ctx.fillStyle = INK.black;
  ctx.fillRect(f.x + 9, f.y + 9, f.w - 18, 72);
  ctx.strokeStyle = INK.black;
  ctx.lineWidth = 4;
  ctx.strokeRect(f.x, f.y, f.w, f.h);
  ctx.lineWidth = 1.4;
  ctx.strokeRect(f.x + 9, f.y + 9, f.w - 18, f.h - 18);

  ctx.textAlign = 'center';
  ctx.textBaseline = 'middle';
  ctx.fillStyle = INK.cream;
  ctx.font = `700 50px ${LABEL}`;
  ctx.fillText('THE CAMPAIGN FOR NORTH AFRICA', mid, f.y + 47, f.w - 50);
  ctx.fillStyle = INK.black;
  ctx.font = `600 34px ${LABEL}`;
  ctx.fillText('1 HEX = 8 KM · SHEETS A–E', mid, f.y + 110, f.w - 50);

  // Scale bar of ten hexes, true to the map it is printed on.
  const left = mid - HEX_WIDTH * 5;
  for (let i = 0; i < 10; i++) {
    ctx.fillStyle = i % 2 ? INK.cream : INK.black;
    ctx.fillRect(left + i * HEX_WIDTH, f.y + 142, HEX_WIDTH, 13);
  }
  ctx.lineWidth = 2;
  ctx.strokeRect(left, f.y + 142, HEX_WIDTH * 10, 13);
  ctx.fillStyle = INK.black;
  ctx.font = `600 24px ${LABEL}`;
  for (const [hexes, text] of [[0, '0'], [5, '40'], [10, '80 KM']] as const) ctx.fillText(text, left + hexes * HEX_WIDTH, f.y + 178);
}

function drawTexture(ctx: Ctx, terrain: Terrain, hexes: Hex[], scale: number) {
  if (!hexes.length) return;
  ctx.strokeStyle = TERRAIN[terrain].ink;
  ctx.fillStyle = TERRAIN[terrain].ink;
  ctx.lineWidth = Math.max(0.7, 0.6 / scale);
  ctx.globalAlpha = 0.62;
  ctx.beginPath();
  for (const h of hexes) {
    const s = h.size;
    // Points in a disc inside the hex.
    const at = (i: number, r = 0.72): [number, number] => {
      const a = noise(h, i) * Math.PI * 2;
      const d = Math.sqrt(noise(h, i + 31)) * r * s;
      return [h.x + Math.cos(a) * d, h.y + Math.sin(a) * d];
    };
    switch (terrain) {
      case 'clear':
        for (let i = 0; i < 3; i++) {
          const [x, y] = at(i);
          ctx.rect(x, y, 0.9, 0.9);
        }
        break;
      case 'gravel':
        for (let i = 0; i < 16; i++) {
          const [x, y] = at(i, 0.8);
          ctx.rect(x, y, 1, 1);
        }
        break;
      case 'desert':
        for (let i = 0; i < 3; i++) {
          const [x, y] = at(i, 0.6);
          ctx.moveTo(x - 5, y + 1.5);
          ctx.quadraticCurveTo(x - 1, y - 3, x + 5, y + 1);
        }
        break;
      case 'rough':
        for (let i = 0; i < 5; i++) {
          const [x, y] = at(i, 0.68);
          ctx.moveTo(x - 2.6, y + 1.7);
          ctx.lineTo(x, y - 1.9);
          ctx.lineTo(x + 2.2, y + 1.3);
        }
        break;
      case 'mountain':
        for (let i = 0; i < 4; i++) {
          const x = h.x + [-7, 6, 0, -1][i]! + noise(h, i) * 2;
          const y = h.y + [-3, -5, 6, -11][i]! + noise(h, i + 9) * 2;
          ctx.moveTo(x - 5.5, y + 4.5);
          ctx.lineTo(x, y - 4.5);
          ctx.lineTo(x + 5.5, y + 4.5);
          for (let k = 1; k <= 3; k++) {
            ctx.moveTo(x + k * 1.2, y - 4.5 + k * 1.9);
            ctx.lineTo(x + k * 1.2, y + 4);
          }
        }
        break;
      case 'salt-marsh':
        // Diagonal hatching, each stroke cut to the circle inside the hex.
        for (let d = -0.72; d <= 0.73; d += 0.24) {
          const half = Math.sqrt(0.64 - d * d) * s * Math.SQRT1_2;
          const o = d * s * Math.SQRT1_2;
          ctx.moveTo(h.x + o - half, h.y + o + half);
          ctx.lineTo(h.x + o + half, h.y + o - half);
        }
        break;
      case 'swamp':
        for (let i = 0; i < 5; i++) {
          const [x, y] = at(i, 0.62);
          ctx.moveTo(x - 3.5, y + 2);
          ctx.lineTo(x + 3.5, y + 2);
          for (const dx of [-1.8, 0, 1.8]) {
            ctx.moveTo(x + dx * 0.5, y + 2);
            ctx.lineTo(x + dx, y - 2.6);
          }
        }
        break;
      case 'heavy-vegetation':
        for (let i = 0; i < 9; i++) {
          const [x, y] = at(i, 0.7);
          ctx.moveTo(x + 2.1, y);
          ctx.arc(x, y, 2.1, 0, Math.PI * 2);
        }
        break;
      case 'delta':
        for (let i = -2; i <= 2; i++) {
          const y = h.y + i * 5.6;
          const half = s * 0.62 - Math.abs(i) * 2.6;
          ctx.moveTo(h.x - half, y);
          ctx.lineTo(h.x + half, y);
          const x = h.x - half + noise(h, i + 5) * half * 1.8;
          ctx.moveTo(x, y);
          ctx.lineTo(x, y + 5.6);
        }
        break;
      case 'major-city':
        for (let i = -2; i <= 2; i++) {
          ctx.moveTo(h.x + i * 5.5 - 5, h.y - s * 0.55);
          ctx.lineTo(h.x + i * 5.5 + 3, h.y + s * 0.55);
          ctx.moveTo(h.x - s * 0.66, h.y + i * 4.6);
          ctx.lineTo(h.x + s * 0.66, h.y + i * 4.6 - 2);
        }
        break;
      case 'sea':
        if (noise(h, 1) > 0.55) {
          const [x, y] = at(2, 0.5);
          ctx.moveTo(x - 5, y);
          ctx.quadraticCurveTo(x - 2.5, y - 2.4, x, y);
          ctx.quadraticCurveTo(x + 2.5, y + 2.4, x + 5, y);
        }
        break;
    }
  }
  if (terrain === 'clear' || terrain === 'gravel') ctx.fill();
  else ctx.stroke();
  ctx.globalAlpha = 1;
}

/** The Libya–Egypt frontier wire printed on sheet C. */
function drawFrontier(ctx: Ctx, map: HexMap, hexes: Hex[], scale: number) {
  ctx.beginPath();
  for (const h of hexes) {
    if (h.sheet !== 'C' || h.country !== 'libya' || h.terrain === 'sea') continue;
    for (const side of SIDES) {
      const n = map.across(h, side);
      if (n && n.sheet === 'C' && n.country === 'egypt' && n.terrain !== 'sea') {
        const [p, q] = edgePoints(h, side);
        ctx.moveTo(...p);
        ctx.lineTo(...q);
      }
    }
  }
  ctx.lineCap = 'butt';
  ctx.setLineDash([7, 3, 1.5, 3]);
  ctx.lineWidth = Math.max(2.6, 1.4 / scale);
  ctx.strokeStyle = '#a81f4d';
  ctx.stroke();
  ctx.setLineDash([]);
  ctx.lineCap = 'round';
}

/** Features that lie along a hexside: water, wadis, ridges, slopes and escarpments. */
function drawBarriers(ctx: Ctx, edges: Iterable<Edge>, scale: number) {
  const groups = new Map<HexsideFeature, Edge[]>();
  for (const e of edges) {
    for (const f of e.features) {
      const list = groups.get(f);
      if (list) list.push(e);
      else groups.set(f, [e]);
    }
  }
  const line = (feature: HexsideFeature, width: number, colour: string, dash: number[] = []) => {
    const list = groups.get(feature);
    if (!list) return;
    ctx.beginPath();
    for (const e of list) {
      const [p, q] = edgePoints(e.a, e.side);
      ctx.moveTo(...p);
      ctx.lineTo(...q);
    }
    ctx.setLineDash(dash);
    ctx.lineWidth = Math.max(width, (width * 0.45) / scale);
    ctx.strokeStyle = colour;
    ctx.stroke();
    ctx.setLineDash([]);
  };

  line('wadi', 2.2, '#4d6470', [5, 2.6]);
  line('minor-river', 3.4, '#2c4c5e');
  line('minor-river', 2.2, '#8cb2c6');
  line('major-river', 6.6, '#2c4c5e');
  line('major-river', 5, '#6d92aa');
  line('lake', 4, '#6d92aa');
  line('coast', 1.5, SEA.shore);

  for (const e of groups.get('ridge') ?? []) hachure(ctx, e, scale, 'ridge');
  for (const e of groups.get('slope') ?? []) hachure(ctx, e, scale, 'slope');
  for (const e of groups.get('escarpment') ?? []) hachure(ctx, e, scale, 'escarpment');
}

/** Relief marks point into the lower hex; `up` names the higher one, so teeth fall away from it. */
function hachure(ctx: Ctx, e: Edge, scale: number, kind: 'ridge' | 'slope' | 'escarpment') {
  const [p, q] = edgePoints(e.a, e.side);
  const dx = (q[0] - p[0]) / e.a.size;
  const dy = (q[1] - p[1]) / e.a.size;
  // (dy, -dx) points out of hex a for a clockwise corner order on screen.
  const outward = e.up === null || e.up === e.a.id ? 1 : -1;
  const nx = dy * outward;
  const ny = -dx * outward;
  const len = e.a.size;
  const pt = (t: number, d: number): [number, number] => [p[0] + dx * t * len + nx * d, p[1] + dy * t * len + ny * d];

  const thick = Math.max(1, 0.5 / scale);
  if (kind === 'slope') {
    ctx.beginPath();
    for (let t = 0.08; t < 1; t += scale < 0.7 ? 0.28 : 0.14) {
      ctx.moveTo(...pt(t, 0.4));
      ctx.lineTo(...pt(t, 4.8));
    }
    ctx.lineWidth = thick;
    ctx.strokeStyle = 'rgba(70,46,24,0.85)';
    ctx.stroke();
    return;
  }
  ctx.beginPath();
  ctx.moveTo(...p);
  ctx.lineTo(...q);
  if (kind === 'ridge') {
    for (let t = 0.12; t < 1; t += 0.19) {
      ctx.moveTo(...pt(t, -3));
      ctx.lineTo(...pt(t, 3));
    }
    ctx.lineWidth = Math.max(1.4, 0.7 / scale);
    ctx.strokeStyle = '#57401f';
    ctx.stroke();
    return;
  }
  ctx.lineWidth = Math.max(2.4, 1.1 / scale);
  ctx.strokeStyle = INK.black;
  ctx.stroke();
  if (e.up === null) return;
  ctx.beginPath();
  for (let i = 0; i < 4; i++) {
    ctx.moveTo(...pt(i / 4 + 0.03, 0.6));
    ctx.lineTo(...pt(i / 4 + 0.125, 6));
    ctx.lineTo(...pt(i / 4 + 0.22, 0.6));
  }
  ctx.fillStyle = INK.black;
  ctx.fill();
}

/** Routes cross hexsides, so each hex joins the midpoints of the sides a route uses. */
function drawRoutes(ctx: Ctx, map: HexMap, hexes: Hex[], scale: number) {
  const paths = Object.fromEntries(ROUTES.map((r) => [r, new Path2D()])) as Record<RouteKind, Path2D>;
  for (const h of hexes) {
    for (const kind of ROUTES) {
      const mids: [number, number][] = [];
      for (const side of SIDES) {
        if (!map.edgeAt(h, side)?.features.includes(kind)) continue;
        const [p, q] = edgePoints(h, side);
        mids.push([(p[0] + q[0]) / 2, (p[1] + q[1]) / 2]);
      }
      if (!mids.length) continue;
      // Railways are set off so a road through the same hexes stays visible.
      const o = kind.endsWith('railroad') ? 2.6 : 0;
      const path = paths[kind];
      if (mids.length === 2) {
        path.moveTo(mids[0]![0] + o, mids[0]![1] + o);
        path.quadraticCurveTo(h.x + o, h.y + o, mids[1]![0] + o, mids[1]![1] + o);
      } else {
        for (const m of mids) {
          path.moveTo(m[0] + o, m[1] + o);
          path.lineTo(h.x + o, h.y + o);
        }
      }
    }
  }
  const stroke = (kind: RouteKind, width: number, colour: string, dash: number[] = []) => {
    ctx.setLineDash(dash);
    ctx.lineWidth = Math.max(width, (width * 0.5) / scale);
    ctx.strokeStyle = colour;
    ctx.stroke(paths[kind]);
    ctx.setLineDash([]);
  };
  ctx.lineCap = 'butt';
  stroke('track', 1.3, scale < 0.45 ? 'rgba(94,62,28,0.6)' : '#5e3e1c', scale < 0.45 ? [] : [4.4, 2.4]);
  stroke('unfinished-road', 3.6, INK.black);
  stroke('unfinished-road', 2.4, INK.cream);
  stroke('unfinished-road', 2.4, '#b82b1d', [4, 4]);
  stroke('road', 3.8, INK.black);
  stroke('road', 2.6, '#b82b1d');
  stroke('unfinished-railroad', 1.5, INK.black, [6, 4]);
  stroke('railroad', 1.5, INK.black);
  if (scale >= 0.45) {
    stroke('railroad', 5.2, INK.black, [1.1, 4.6]);
    stroke('unfinished-railroad', 5.2, INK.black, [1.1, 8.9]);
  }
  ctx.lineCap = 'round';
}

function drawSettlement(ctx: Ctx, h: Hex, scale: number) {
  if (!h.settlement || h.settlement === 'major-city') return;
  ctx.lineWidth = Math.max(0.9, 0.6 / scale);
  ctx.strokeStyle = INK.black;
  if (h.settlement === 'village') {
    ctx.fillStyle = INK.cream;
    ctx.beginPath();
    for (const [x, y, w] of [[-4.6, -3.4, 4], [0.6, -4.2, 3.6], [-2.6, 1.4, 4.4]] as const) ctx.rect(h.x + x, h.y + y, w, 3.4);
    ctx.fill();
    ctx.stroke();
    return;
  }
  ctx.beginPath();
  ctx.arc(h.x, h.y, 4.2, 0, Math.PI * 2);
  ctx.fillStyle = h.settlement === 'oasis' ? '#91ac76' : INK.cream;
  ctx.fill();
  ctx.stroke();
  ctx.beginPath();
  ctx.arc(h.x, h.y, 1.6, 0, Math.PI * 2);
  ctx.fillStyle = h.settlement === 'oasis' ? '#3f6f8a' : INK.black;
  ctx.fill();
}

/** Four-digit hex numbers as printed on each sheet; `full` adds the sheet letter. */
function drawCoords(ctx: Ctx, hexes: Hex[], scale: number, full: boolean) {
  ctx.font = `500 ${scale >= 3 ? 4.6 : 5.2}px "IBM Plex Mono", monospace`;
  ctx.textAlign = 'center';
  ctx.textBaseline = 'alphabetic';
  for (const h of hexes) {
    ctx.fillStyle = h.terrain === 'sea' ? 'rgba(20,40,54,0.8)' : 'rgba(40,28,14,0.86)';
    ctx.fillText(full ? h.id : h.id.slice(1), h.x, h.y - h.size * 0.63);
  }
}

// ── Tile cache ────────────────────────────────────────────────────────────

const LEVELS = [0.25, 0.5, 1, 2, 4];
const TILE = 512;
const MAX_TILES = 180;
const FRAME_BUDGET_MS = 7;

type Tile = { canvas: OffscreenCanvas; used: number };

/** Pre-rendered map tiles at five scales; missing tiles draw from the coarser level until ready. */
export class TerrainTiles {
  private tiles = new Map<string, Tile>();
  private queue: { level: number; tx: number; ty: number }[] = [];
  private frame = 0;
  private options: TileOptions = { coords: false, grid: true };

  constructor(private readonly map: HexMap) {}

  setOptions(options: TileOptions) {
    if (options.coords === this.options.coords && options.grid === this.options.grid) return;
    this.options = options;
    this.clear();
  }

  clear() {
    this.tiles.clear();
  }

  private render(level: number, tx: number, ty: number): Tile {
    const scale = LEVELS[level]!;
    const span = TILE / scale;
    const canvas = new OffscreenCanvas(TILE, TILE);
    const ctx = canvas.getContext('2d')!;
    ctx.setTransform(scale, 0, 0, scale, -tx * TILE, -ty * TILE);
    drawTile(ctx, this.map, { x: tx * span, y: ty * span, w: span, h: span }, scale, this.options);
    const tile = { canvas, used: this.frame };
    this.tiles.set(`${level}:${tx}:${ty}`, tile);
    return tile;
  }

  /** Paints the view in device pixels. Returns true while finer tiles are still to come. */
  paint(ctx: CanvasRenderingContext2D, view: Rect, scale: number): boolean {
    this.frame++;
    this.queue.length = 0;
    // Always finer than the view, so hex numbers join once a hex is 20 pixels to a side.
    const target = LEVELS.findIndex((l) => l > scale);
    const top = target < 0 ? LEVELS.length - 1 : target;
    const world = this.map.world;
    const drawLevel = (level: number, only?: Rect) => {
      const span = TILE / LEVELS[level]!;
      const area = only ?? view;
      const x0 = Math.max(0, Math.floor(area.x / span));
      const y0 = Math.floor(area.y / span);
      const x1 = Math.min(Math.ceil(world.w / span) - 1, Math.floor((area.x + area.w - 1e-6) / span));
      const y1 = Math.min(Math.ceil(world.h / span) - 1, Math.floor((area.y + area.h - 1e-6) / span));
      for (let ty = y0; ty <= y1; ty++) {
        for (let tx = x0; tx <= x1; tx++) {
          let tile = this.tiles.get(`${level}:${tx}:${ty}`);
          if (!tile && level === 0) tile = this.render(level, tx, ty);
          if (!tile) {
            this.queue.push({ level, tx, ty });
            drawLevelUnder(level, { x: tx * span, y: ty * span, w: span, h: span });
            continue;
          }
          tile.used = this.frame;
          // Snap to device pixels so neighbouring tiles leave no hairline.
          const px = Math.round((tx * span - view.x) * scale);
          const py = Math.round((ty * span - view.y) * scale);
          const pw = Math.round(((tx + 1) * span - view.x) * scale) - px;
          const ph = Math.round(((ty + 1) * span - view.y) * scale) - py;
          ctx.drawImage(tile.canvas, px, py, pw, ph);
        }
      }
    };
    // Coarser stand-in for one missing tile, cut to that tile's area.
    const drawLevelUnder = (level: number, area: Rect) => {
      for (let l = level - 1; l >= 0; l--) {
        const span = TILE / LEVELS[l]!;
        const tx = Math.floor(area.x / span + 1e-9);
        const ty = Math.floor(area.y / span + 1e-9);
        const tile = this.tiles.get(`${l}:${tx}:${ty}`) ?? (l === 0 ? this.render(0, tx, ty) : null);
        if (!tile) continue;
        tile.used = this.frame;
        const k = LEVELS[l]!;
        ctx.drawImage(
          tile.canvas,
          (area.x - tx * span) * k, (area.y - ty * span) * k, area.w * k, area.h * k,
          Math.round((area.x - view.x) * scale), Math.round((area.y - view.y) * scale),
          Math.ceil(area.w * scale) + 1, Math.ceil(area.h * scale) + 1,
        );
        return;
      }
    };
    drawLevel(top);
    return this.queue.length > 0;
  }

  /** Renders queued tiles nearest the view centre, within a per-frame time budget. */
  work(view: Rect) {
    const start = performance.now();
    const cx = view.x + view.w / 2;
    const cy = view.y + view.h / 2;
    const far = (q: { level: number; tx: number; ty: number }) => {
      const span = TILE / LEVELS[q.level]!;
      return Math.hypot((q.tx + 0.5) * span - cx, (q.ty + 0.5) * span - cy);
    };
    this.queue.sort((a, b) => far(a) - far(b));
    for (const q of this.queue) {
      this.render(q.level, q.tx, q.ty);
      if (performance.now() - start > FRAME_BUDGET_MS) break;
    }
    if (this.tiles.size > MAX_TILES) {
      const old = [...this.tiles].filter(([k]) => !k.startsWith('0:')).sort((a, b) => a[1].used - b[1].used);
      for (const [k] of old.slice(0, this.tiles.size - MAX_TILES)) this.tiles.delete(k);
    }
  }

  /** The whole map at the coarsest level, for the minimap. */
  overview(): { canvas: OffscreenCanvas; x: number; y: number; span: number }[] {
    const span = TILE / LEVELS[0]!;
    const out = [];
    for (let ty = 0; ty * span < this.map.world.h; ty++) {
      for (let tx = 0; tx * span < this.map.world.w; tx++) {
        const tile = this.tiles.get(`0:${tx}:${ty}`) ?? this.render(0, tx, ty);
        out.push({ canvas: tile.canvas, x: tx * span, y: ty * span, span });
      }
    }
    return out;
  }
}
