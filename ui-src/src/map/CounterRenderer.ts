import type { Side, Unit } from '../types';
import { COUNTER, INK } from './Palette';

export interface Stack { hexId: string; side: Side; units: Unit[]; top: Unit; strength: number | null }

type Ctx = CanvasRenderingContext2D | OffscreenCanvasRenderingContext2D;

const ECHELONS: Record<string, string> = {
  company: 'I', battery: 'I', squadron: 'I', battalion: 'II', regiment: 'III', brigade: 'X',
  'super-brigade': 'X+', division: 'XX', corps: 'XXX', army: 'XXXX',
};
const ECHELON_RANK = Object.keys(ECHELONS);
const HIDDEN = new Set(['eliminated', 'surrendered', 'withdrawn', 'reinforcement', 'broken_down']);
const CONDENSED = '"Barlow Condensed", "Arial Narrow", sans-serif';
const ROMMEL = 'unit:de:rommel';

let portrait: HTMLImageElement | null = null;

/** Loads Rommel's counter portrait once; until then, or if it is missing, he keeps the commander's star. */
export function loadPortrait(onReady: () => void) {
  if (portrait) {
    if (!portrait.complete) portrait.addEventListener('load', onReady, { once: true });
    return;
  }
  const boot = (window as unknown as { __CNA_BOOT__?: { rommelIconUrl?: string } }).__CNA_BOOT__;
  portrait = new Image();
  portrait.addEventListener('load', onReady, { once: true });
  portrait.src = boot?.rommelIconUrl || 'images/rommel.png';
}

export function isOnMap(u: Unit): boolean {
  return u.hex !== null && !HIDDEN.has(u.status);
}

export function echelonMark(echelon: string): string {
  return ECHELONS[echelon] ?? '';
}

/** An HQ's own type is just "hq", so its symbol follows the arm its name declares. */
export function armOf(u: Unit): string {
  if (u.unit_type !== 'hq') return u.unit_type;
  if (/panzer(?!j)|armou?r|\btank|ariete|centauro|littorio|corazz/i.test(u.name)) return 'tank';
  if (/artiller|\barty|\bagra\b/i.test(u.name)) return 'artillery';
  if (/recce|aufkl/i.test(u.name)) return 'recce';
  return 'infantry';
}

/** One stack per hex and side, led by its largest formation. */
export function buildStacks(units: Iterable<Unit>): Map<string, Stack[]> {
  const byHex = new Map<string, Stack[]>();
  for (const u of units) {
    if (!isOnMap(u)) continue;
    let list = byHex.get(u.hex!);
    if (!list) byHex.set(u.hex!, (list = []));
    const stack = list.find((s) => s.side === u.side);
    if (stack) stack.units.push(u);
    else list.push({ hexId: u.hex!, side: u.side, units: [u], top: u, strength: null });
  }
  const rank = (u: Unit) => ECHELON_RANK.indexOf(u.echelon);
  for (const list of byHex.values()) {
    for (const s of list) {
      s.units.sort((a, b) =>
        rank(b) - rank(a) || (b.strength_points ?? 0) - (a.strength_points ?? 0) || a.name.localeCompare(b.name));
      s.top = s.units[0]!;
      const known = s.units.filter((u) => u.strength_points !== null);
      s.strength = known.length ? known.reduce((sum, u) => sum + u.strength_points!, 0) : null;
    }
  }
  return byHex;
}

/** NATO arm-of-service symbol inside a box at x, y. Uses the context's current stroke and fill. */
export function drawSymbol(ctx: Ctx, arm: string, x: number, y: number, w: number, h: number, hq: boolean, motorized: boolean) {
  const cx = x + w / 2;
  const cy = y + h / 2;
  const line = (...pts: [number, number][]) =>
    pts.forEach(([px, py], i) => (i ? ctx.lineTo(x + px * w, y + py * h) : ctx.moveTo(x + px * w, y + py * h)));
  ctx.beginPath();
  ctx.rect(x, y, w, h);
  switch (arm) {
    case 'infantry':
      line([0, 0], [1, 1]);
      line([1, 0], [0, 1]);
      break;
    case 'tank':
      ctx.moveTo(x + w * 0.44, y + h * 0.22);
      ctx.roundRect(x + w * 0.16, y + h * 0.22, w * 0.68, h * 0.56, h * 0.28);
      break;
    case 'recce':
      line([0, 1], [1, 0]);
      break;
    case 'raider':
      line([0, 1], [1, 0]);
      line([0, 0.5], [0.5, 0]);
      break;
    case 'anti-tank':
      line([0, 1], [0.5, 0], [1, 1]);
      break;
    case 'anti-aircraft':
      ctx.moveTo(x, y + h);
      ctx.bezierCurveTo(x + w * 0.1, y + h * 0.2, x + w * 0.9, y + h * 0.2, x + w, y + h);
      break;
    case 'engineer':
      line([0.24, 0.74], [0.24, 0.3], [0.76, 0.3], [0.76, 0.74]);
      line([0.5, 0.3], [0.5, 0.64]);
      break;
    case 'truck':
      line([0, 0.5], [1, 0.5]);
      break;
    case 'recovery':
      line([0.24, 0.5], [0.76, 0.5]);
      line([0.14, 0.26], [0.24, 0.5], [0.14, 0.74]);
      line([0.86, 0.26], [0.76, 0.5], [0.86, 0.74]);
      break;
    case 'sgsu':
      line([0.5, 0.5], [0.16, 0.2], [0.16, 0.8], [0.5, 0.5], [0.84, 0.2], [0.84, 0.8], [0.5, 0.5]);
      break;
    case 'commander':
      for (let i = 0; i <= 10; i++) {
        const r = h * (i % 2 ? 0.17 : 0.4);
        const a = (Math.PI * i) / 5 - Math.PI / 2;
        if (i) ctx.lineTo(cx + Math.cos(a) * r, cy + Math.sin(a) * r);
        else ctx.moveTo(cx + Math.cos(a) * r, cy + Math.sin(a) * r);
      }
      break;
  }
  if (hq) line([0, 1], [0, 1.36]);
  // Wheels under the box show motorised infantry and trucks.
  if (arm === 'truck' || (motorized && arm === 'infantry')) {
    for (const t of [0.3, 0.7]) {
      ctx.moveTo(x + w * t + h * 0.1, y + h * 1.13);
      ctx.arc(x + w * t, y + h * 1.13, h * 0.1, 0, Math.PI * 2);
    }
  }
  ctx.stroke();
  if (arm === 'artillery') {
    ctx.beginPath();
    ctx.arc(cx, cy, h * 0.17, 0, Math.PI * 2);
    ctx.fill();
  } else if (arm === 'unknown') {
    ctx.font = `700 ${h * 0.86}px ${CONDENSED}`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText('?', cx, cy + h * 0.05);
  }
}

/** One blank die-cut chit: flat card, a lit top-left edge, a shaded bottom-right edge and a black cut line. */
function drawChit(ctx: Ctx, at: number, s: number, face: string, edge: string) {
  const cut = Math.max(1.25, s * 0.028);
  const bevel = Math.max(1, s * 0.03);
  ctx.fillStyle = face;
  ctx.fillRect(at, at, s, s);
  ctx.fillStyle = 'rgba(255,255,255,0.5)';
  ctx.fillRect(at + cut, at + cut, s - cut * 2, bevel);
  ctx.fillRect(at + cut, at + cut, bevel, s - cut * 2);
  ctx.fillStyle = 'rgba(23,20,17,0.2)';
  ctx.fillRect(at + cut, at + s - cut - bevel, s - cut * 2, bevel);
  ctx.fillRect(at + s - cut - bevel, at + cut, bevel, s - cut * 2);
  ctx.strokeStyle = edge;
  ctx.lineWidth = cut;
  ctx.strokeRect(at + cut / 2, at + cut / 2, s - cut, s - cut);
}

/** Rommel's own counter: his portrait in a crimson and black Field Marshal's frame. */
function drawRommel(ctx: Ctx, s: number) {
  const cut = Math.max(1.25, s * 0.028);
  const frame = Math.max(2, s * 0.07);
  const named = s >= 30;
  const foot = named ? s * 0.25 : 0;
  ctx.fillStyle = INK.red;
  ctx.fillRect(cut, cut, s - cut * 2, s - cut * 2);
  const w = s - frame * 2;
  const h = s - frame * 2 - foot;
  ctx.fillStyle = COUNTER.de.face;
  ctx.fillRect(frame, frame, w, h);
  if (portrait?.complete && portrait.naturalWidth) {
    // The picture fills its window; the crop comes off the bottom so the cap stays in view.
    const k = Math.max(w / portrait.naturalWidth, h / portrait.naturalHeight);
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(portrait, (portrait.naturalWidth - w / k) / 2, 0, w / k, h / k, frame, frame, w, h);
  } else {
    ctx.strokeStyle = ctx.fillStyle = INK.black;
    ctx.lineWidth = Math.max(1, s * 0.034);
    const box = w * 0.7;
    drawSymbol(ctx, 'commander', (s - box) / 2, frame + (h - box * 0.6) / 2, box, box * 0.6, false, false);
  }
  ctx.strokeStyle = INK.black;
  ctx.lineWidth = Math.max(1, s * 0.022);
  ctx.strokeRect(frame, frame, w, h);
  if (!named) return;
  const top = s - frame - foot;
  const split = s * 0.7;
  ctx.fillStyle = INK.black;
  ctx.fillRect(frame, top, w, foot);
  ctx.fillStyle = INK.cream;
  ctx.fillRect(split, top + ctx.lineWidth, s - frame - split, foot - ctx.lineWidth);
  ctx.textBaseline = 'middle';
  ctx.textAlign = 'center';
  ctx.font = `700 ${s * 0.2}px ${CONDENSED}`;
  ctx.fillText('ROMMEL', (frame + split) / 2, top + foot * 0.55, split - frame - s * 0.04);
  ctx.fillStyle = INK.red;
  ctx.font = `700 ${s * 0.25}px ${CONDENSED}`;
  ctx.fillText('6', (split + s - frame) / 2, top + foot * 0.57);
}

function drawFace(ctx: Ctx, u: Unit, s: number, strength: number | null) {
  const c = COUNTER[u.nation];
  // Small counters keep only the symbol; numbers and names join as they become readable.
  const named = s >= 38;
  const numbered = s >= 27;
  const cut = Math.max(1.25, s * 0.028);
  const band = s * (named ? 0.2 : 0.1);
  ctx.fillStyle = c.band;
  ctx.fillRect(cut, cut, s - cut * 2, band);
  ctx.fillStyle = u.nation === 'de' ? '#b97c24' : INK.black;
  ctx.fillRect(cut, cut + band, s - cut * 2, Math.max(1, s * (u.nation === 'de' ? 0.035 : 0.018)));
  if (named) {
    ctx.fillStyle = c.bandInk;
    ctx.font = `700 ${s * 0.19}px ${CONDENSED}`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(u.abbreviation, s / 2, cut + band * 0.56, s * 0.9);
  }
  const w = s * (numbered ? 0.52 : 0.64);
  const h = w * 0.6;
  const y = named ? s * 0.385 : numbered ? s * 0.29 : (s - h) / 2 + s * 0.04;
  ctx.fillStyle = 'rgba(246,239,224,0.6)';
  ctx.fillRect((s - w) / 2, y, w, h);
  ctx.strokeStyle = c.ink;
  ctx.fillStyle = c.ink;
  ctx.lineWidth = Math.max(1, s * 0.032);
  drawSymbol(ctx, armOf(u), (s - w) / 2, y, w, h, u.unit_type === 'hq', u.motorized);

  const danger = u.cohesion !== null && u.cohesion <= -10;
  if (numbered) {
    ctx.textBaseline = 'alphabetic';
    ctx.textAlign = 'center';
    ctx.font = `700 ${s * 0.14}px ${CONDENSED}`;
    ctx.fillText(echelonMark(u.echelon), s / 2, y - s * 0.025);
    ctx.font = `700 ${s * 0.25}px ${CONDENSED}`;
    ctx.textAlign = 'left';
    ctx.fillText(strength === null ? '?' : String(Math.round(strength)), s * 0.09, s * 0.93);
    ctx.textAlign = 'right';
    ctx.fillText(u.cpa_base === null ? '?' : String(Math.max(0, Math.round(u.cpa_base - (u.cpa_used ?? 0)))), s * 0.91, s * 0.93);
  } else if (!danger) return;
  if (u.cohesion === null || u.cohesion >= 0) return;

  // Disorganised units carry a red pip that shows at any size; lesser losses are a plain ochre tab.
  const r = s * (numbered ? 0.115 : 0.15);
  const px = s - cut - r;
  const py = numbered ? s * 0.5 : s - cut - r;
  ctx.beginPath();
  if (danger) ctx.arc(px, py, r, 0, Math.PI * 2);
  else ctx.rect(px - r, py - r, r * 2, r * 2);
  ctx.fillStyle = danger ? INK.red : '#e0a94b';
  ctx.fill();
  ctx.lineWidth = Math.max(1, s * 0.018);
  ctx.strokeStyle = INK.black;
  ctx.stroke();
  if (!numbered) return;
  ctx.fillStyle = danger ? INK.cream : INK.black;
  ctx.font = `700 ${s * 0.16}px ${CONDENSED}`;
  ctx.textAlign = 'center';
  ctx.textBaseline = 'middle';
  ctx.fillText(String(u.cohesion), px, py + s * 0.01, r * 1.7);
}

const sprites = new Map<string, { canvas: OffscreenCanvas; pad: number }>();

/** Counter art is cached by what is printed on it, so a frame only blits. Coordinates are device pixels. */
export function drawCounter(
  ctx: CanvasRenderingContext2D,
  stack: Stack,
  cx: number,
  cy: number,
  size: number,
  options: { selected?: boolean; dimmed?: boolean } = {},
) {
  const s = Math.round(size);
  // Rommel is always laid on top of the stack he is with.
  const rommel = stack.units.some((v) => v.id === ROMMEL);
  const u = stack.top;
  const count = stack.units.length;
  const under = Math.min(2, count - 1);
  const key = rommel ? `rommel|${s}|${under}` : [
    s, u.nation, u.abbreviation, armOf(u), u.unit_type === 'hq', u.motorized, u.echelon,
    stack.strength, u.cpa_base, u.cpa_used, u.cohesion, under,
  ].join('|');
  let sprite = sprites.get(key);
  if (!sprite) {
    const lift = Math.max(1.5, s * 0.06);
    const drop = Math.max(1.5, s * 0.07);
    const pad = Math.ceil(lift * 2 + drop) + 2;
    const canvas = new OffscreenCanvas(s + pad * 2, s + pad * 2);
    const g = canvas.getContext('2d')!;
    g.translate(pad, pad);
    g.fillStyle = 'rgba(23,20,17,0.36)';
    g.fillRect(under * lift + drop, under * lift + drop, s, s);
    const c = COUNTER[rommel ? 'de' : u.nation];
    for (let i = under; i >= 0; i--) drawChit(g, i * lift, s, c.face, c.edge);
    if (rommel) drawRommel(g, s);
    else drawFace(g, u, s, stack.strength);
    if (sprites.size > 1500) sprites.clear();
    sprite = { canvas, pad };
    sprites.set(key, sprite);
  }
  const x = Math.round(cx - s / 2);
  const y = Math.round(cy - s / 2);
  ctx.globalAlpha = options.dimmed ? 0.45 : 1;
  ctx.drawImage(sprite.canvas, x - sprite.pad, y - sprite.pad);
  if (count > 1) {
    const h = Math.max(11, s * 0.32);
    ctx.font = `700 ${h * 0.86}px ${CONDENSED}`;
    const text = count > 99 ? '99+' : String(count);
    const w = Math.max(h, ctx.measureText(text).width + h * 0.4);
    const bx = Math.round(x + s - w * 0.62);
    const by = Math.round(y - h * 0.38);
    ctx.fillStyle = INK.black;
    ctx.fillRect(bx, by, w, h);
    const rim = Math.max(1, h * 0.09);
    ctx.fillStyle = INK.red;
    ctx.fillRect(bx + rim, by + rim, w - rim * 2, h - rim * 2);
    ctx.fillStyle = INK.cream;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(text, bx + w / 2, by + h * 0.55);
  }
  if (options.selected) {
    const line = Math.max(2, s * 0.06);
    for (const [gap, colour] of [[line * 1.5, INK.black], [line * 0.5, INK.yellow]] as const) {
      ctx.lineWidth = line;
      ctx.strokeStyle = colour;
      ctx.strokeRect(x - gap, y - gap, s + gap * 2, s + gap * 2);
    }
  }
  ctx.globalAlpha = 1;
}

/** Drops counter art drawn before the web fonts or the portrait loaded. */
export function clearSprites() {
  sprites.clear();
}
