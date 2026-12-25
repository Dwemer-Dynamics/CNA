import { operationLabel, words } from '../format';
import type { GameState, LegalActions, Side, WarRoomOverlays } from '../types';
import { buildStacks, clearSprites, drawCounter, isOnMap, loadPortrait, type Stack } from './CounterRenderer';
import { corner, type Hex, type HexMap, type Rect } from './HexGeometry';
import { INK, SIDE_COLOUR, SIDE_INK, TABLE, WAR_INK } from './Palette';
import { TerrainTiles } from './TerrainRenderer';

export type OverlayId = 'units' | 'labels' | 'grid' | 'coords' | 'sheets' | 'supply' | 'ports' | 'air' | 'works' | 'fog'
  | 'warroom' | 'combats' | 'sorties' | 'supplyArrows' | 'objectives';
export type Overlays = Record<OverlayId, boolean>;

export interface MapScene {
  state: GameState | null;
  overlays: Overlays;
  /** The side whose sight limits the fog shroud; null draws no shroud. */
  fogSide: Side | null;
  selectedHex: string | null;
  selectedUnits: ReadonlySet<string>;
  legal: LegalActions | null;
  /** With an order armed, legal hexes are drawn strongly and picked instead of selected. */
  order: 'move' | 'attack' | null;
  /** Null when the server does not send it, or the overlay is off. */
  warRoom: WarRoomOverlays | null;
}

export interface MapHandlers {
  onPick(hex: Hex | null): void;
  onHover(hex: Hex | null): void;
  onView(): void;
}

interface Cluster { stack: Stack; hexIds: string[]; x: number; y: number }
interface Pt { x: number; y: number }

const COUNTER_WORLD = 24;
const COUNTER_MIN_PX = 18;
const MAX_ZOOM = 4.5;
const MOVE_MS = 450;
const CONDENSED = '"Barlow Condensed", "Arial Narrow", sans-serif';
const REGION_NAMES: { text: string; hex: string; dy: number; size: number; water: boolean }[] = [
  { text: 'Mediterranean Sea', hex: 'C4924', dy: -330, size: 62, water: true },
  { text: 'Gulf of Sirte', hex: 'A2812', dy: -300, size: 44, water: true },
  { text: 'Cyrenaica', hex: 'B4112', dy: 0, size: 40, water: false },
  { text: 'Western Desert', hex: 'D2712', dy: 0, size: 40, water: false },
  { text: 'Libyan Desert', hex: 'C1418', dy: 0, size: 40, water: false },
];

const reducedMotion = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
const isTyping = (t: EventTarget | null) =>
  t instanceof HTMLElement && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));

/** Interactive map: cached terrain tiles below, and live layers redrawn only when something changes. */
export class MapCanvas {
  readonly tiles: TerrainTiles;
  /** World point at the view centre, and CSS pixels per world unit. */
  private cx: number;
  private cy: number;
  private zoom = 0.4;
  private width = 1;
  private height = 1;
  /** Page position of the view centre. */
  private middle: Pt = { x: 0, y: 0 };
  private dpr = 1;
  private readonly ctx: CanvasRenderingContext2D;
  private readonly abort = new AbortController();
  private readonly resizer: ResizeObserver;
  private raf = 0;
  private dirty = true;
  private fitted = false;
  /** The framing on show, kept through resizes until the user moves the map. */
  private framed: 'theatre' | 'forces' | null = null;

  private scene: MapScene;
  private stacks: Stack[] = [];
  private clusters: { zoom: number; list: Cluster[] } | null = null;
  private visible: Hex[] = [];
  private fogCanvas = new OffscreenCanvas(1, 1);
  private readonly moving = new Map<string, { from: Hex; start: number }>();
  private readonly labels: { text: string; hex: Hex; tier: number }[] = [];

  private hover: Hex | null = null;
  private readonly pointers = new Map<number, Pt>();
  private readonly held = new Set<string>();
  private dragged = 0;
  private velocity: Pt = { x: 0, y: 0 };
  private lastMove = 0;
  private lastFrame = 0;
  private flight: { from: [number, number, number]; to: [number, number, number]; start: number; ms: number } | null = null;

  constructor(
    private readonly canvas: HTMLCanvasElement,
    readonly map: HexMap,
    scene: MapScene,
    private readonly handlers: MapHandlers,
  ) {
    this.ctx = canvas.getContext('2d', { alpha: false })!;
    this.tiles = new TerrainTiles(map);
    this.scene = scene;
    this.cx = map.world.w / 2;
    this.cy = map.world.h / 2;
    this.buildLabels();
    this.setScene(scene);
    this.resizer = new ResizeObserver(() => this.resize());
    this.resizer.observe(canvas);
    this.listen();
    void document.fonts?.ready.then(() => {
      clearSprites();
      this.tiles.clear();
      this.invalidate();
      this.handlers.onView();
    });
    loadPortrait(() => {
      clearSprites();
      this.invalidate();
    });
  }

  destroy() {
    this.abort.abort();
    this.resizer.disconnect();
    cancelAnimationFrame(this.raf);
  }

  // ── Scene ───────────────────────────────────────────────────────────────

  setScene(scene: MapScene) {
    const before = this.scene;
    this.scene = scene;
    this.tiles.setOptions({ coords: scene.overlays.coords, grid: scene.overlays.grid });
    if (scene.state !== before.state || !this.stacks.length) {
      this.trackMoves(before.state, scene.state);
      this.stacks = scene.state ? [...buildStacks(Object.values(scene.state.units)).values()].flat() : [];
      this.clusters = null;
    }
    if (scene.state !== before.state || scene.fogSide !== before.fogSide || !this.visible.length) this.visible = this.sightOf(scene);
    this.invalidate();
  }

  /** Counters slide from their old hex when a new state of the same campaign arrives. */
  private trackMoves(before: GameState | null, after: GameState | null) {
    if (!before || !after || before.campaign_id !== after.campaign_id || reducedMotion()) return this.moving.clear();
    for (const u of Object.values(after.units)) {
      const old = before.units[u.id]?.hex;
      const from = old && old !== u.hex ? this.map.byId.get(old) : undefined;
      if (from && isOnMap(u)) this.moving.set(u.id, { from, start: performance.now() });
    }
  }

  /** Hexes the fog side can see: the server's list, or its spotting ranges (1 hex, 2 for recce). */
  private sightOf({ state, fogSide }: MapScene): Hex[] {
    if (!state || !fogSide) return [];
    if (state.visible_hexes) return state.visible_hexes.flatMap((id) => this.map.byId.get(id) ?? []);
    const seen = new Set<Hex>();
    const storm = /storm/.test(state.weather.condition) ? state.weather.affected_sheets : [];
    for (const u of Object.values(state.units)) {
      if (u.side !== fogSide || !isOnMap(u)) continue;
      const hex = this.map.byId.get(u.hex!);
      if (hex) for (const h of this.map.within(hex, u.unit_type === 'recce' && !storm.includes(hex.sheet) ? 2 : 1)) seen.add(h);
    }
    return [...seen];
  }

  private buildLabels() {
    const seen = new Set<string>();
    for (const p of this.map.places) {
      const hex = this.map.byId.get(p.hex);
      const text = p.name.replace(/\s*\(.*\)$/, '').toUpperCase();
      if (!hex || seen.has(text)) continue;
      seen.add(text);
      const tier = p.kind === 'major-city' || [
        'mersa-matruh', 'derna', 'el-agheila', 'siwa', 'sollum', 'agedabia', 'tobruk', 'bardia', 'sidi-barrani', 'el-alamein', 'benghazi',
      ].includes(p.id) ? 0
        : p.kind === 'village' ? 1 : 2;
      this.labels.push({ text, hex, tier });
    }
    this.labels.sort((a, b) => a.tier - b.tier);
  }

  // ── View ────────────────────────────────────────────────────────────────

  get view(): Rect {
    return { x: this.cx - this.width / 2 / this.zoom, y: this.cy - this.height / 2 / this.zoom, w: this.width / this.zoom, h: this.height / this.zoom };
  }

  get zoomLevel() {
    return this.zoom;
  }

  private get minZoom() {
    const { w, h } = this.map.world;
    return Math.min(this.width / w, this.height / h);
  }

  /** Screen pixels kept clear below the map for the floating controls. A tall overview map may overlap the empty southern desert. */
  private get footer() {
    return Math.min(82, (this.canvas.parentElement?.querySelector<HTMLElement>('.map-corner')?.offsetHeight ?? 0) + 18);
  }

  fit() {
    const { w, h } = this.map.world;
    const zoom = this.minZoom;
    // Spare height goes to the sea above, less a strip that keeps the coast clear of the bottom controls.
    const below = Math.min(this.footer, this.height - h * zoom);
    this.fly(w / 2, h + (below - this.height / 2) / zoom, zoom);
    this.framed = 'theatre';
  }

  /** Centres on the area holding most of the forces, which is where play is. */
  fitForces() {
    const pts = this.stacks.flatMap((s) => this.map.byId.get(s.hexId) ?? []).filter((h) => h.sheet !== 'M');
    if (!pts.length) return this.fit();
    const xs = pts.map((p) => p.x).sort((a, b) => a - b);
    const ys = pts.map((p) => p.y).sort((a, b) => a - b);
    const q = (list: number[], t: number) => list[Math.round((list.length - 1) * t)]!;
    const [x0, x1, y0, y1] = [q(xs, 0.08), q(xs, 0.92), q(ys, 0.08), q(ys, 0.92)];
    const zoom = Math.max(this.minZoom, Math.min(this.width / (x1 - x0 + 260), this.height / (y1 - y0 + 260), 1.6));
    // No table shows below the southern map edge; the sea fills any height left over.
    this.fly((x0 + x1) / 2, Math.min((y0 + y1) / 2, this.map.world.h - 40 - this.height / 2 / zoom), zoom);
    this.framed = 'forces';
  }

  flyToHex(id: string, zoom = Math.max(this.zoom, 1.5)) {
    const hex = this.map.byId.get(id);
    if (hex) this.fly(hex.x, hex.y, zoom);
  }

  centreOn(x: number, y: number) {
    this.flight = null;
    this.framed = null;
    this.cx = x;
    this.cy = y;
    this.moved();
  }

  zoomBy(factor: number) {
    this.fly(this.cx, this.cy, this.zoom * factor, 180);
  }

  private fly(x: number, y: number, zoom: number, ms = 520) {
    this.velocity = { x: 0, y: 0 };
    this.framed = null;
    const to = Math.min(MAX_ZOOM, Math.max(this.minZoom, zoom));
    this.flight = { from: [this.cx, this.cy, this.zoom], to: [x, y, to], start: performance.now(), ms: reducedMotion() ? 0 : ms };
    this.invalidate();
  }

  private zoomAt(px: number, py: number, factor: number) {
    this.flight = null;
    this.framed = null;
    const wx = this.cx + (px - this.width / 2) / this.zoom;
    const wy = this.cy + (py - this.height / 2) / this.zoom;
    this.zoom = Math.min(MAX_ZOOM, Math.max(this.minZoom, this.zoom * factor));
    this.cx = wx - (px - this.width / 2) / this.zoom;
    this.cy = wy - (py - this.height / 2) / this.zoom;
    this.moved();
  }

  private moved() {
    const { w, h } = this.map.world;
    this.cx = Math.min(w, Math.max(0, this.cx));
    // A view taller than the map may centre on the open sea above it.
    this.cy = Math.min(h, Math.max(Math.min(0, h - this.height / 2 / this.zoom), this.cy));
    this.handlers.onView();
    this.invalidate();
  }

  private resize() {
    const r = this.canvas.getBoundingClientRect();
    if (!r.width || !r.height) return;
    const picked = this.scene.selectedHex && this.map.byId.get(this.scene.selectedHex);
    const shows = (h: Hex) => Math.abs(h.x - this.cx) * this.zoom < this.width / 2 - 40 && Math.abs(h.y - this.cy) * this.zoom < this.height / 2 - 40;
    const wasShown = picked && shows(picked);
    const middle = { x: r.left + r.width / 2, y: r.top + r.height / 2 };
    // Hexes stay where they are on screen when a drawer opens or closes.
    if (this.fitted && !this.flight) {
      this.cx += (middle.x - this.middle.x) / this.zoom;
      this.cy += (middle.y - this.middle.y) / this.zoom;
    }
    this.middle = middle;
    this.width = r.width;
    this.height = r.height;
    this.dpr = Math.min(2, devicePixelRatio || 1);
    this.canvas.width = Math.round(r.width * this.dpr);
    this.canvas.height = Math.round(r.height * this.dpr);
    if (!this.fitted) {
      this.fitted = true;
      this.zoom = this.minZoom;
      if (this.stacks.length) this.fitForces();
    }
    this.zoom = Math.max(this.zoom, this.minZoom);
    const { framed } = this;
    if (framed && !this.flight) {
      if (framed === 'theatre') this.fit();
      else this.fitForces();
      this.flight!.ms = 0;
    }
    if (wasShown && !this.flight && !shows(picked)) this.fly(picked.x, picked.y, this.zoom);
    this.dirty = true;
    this.frame(performance.now());
    this.handlers.onView();
  }

  invalidate() {
    this.dirty = true;
    if (!this.raf) this.raf = requestAnimationFrame((t) => this.frame(t));
  }

  // ── Input ───────────────────────────────────────────────────────────────

  private listen() {
    const { canvas } = this;
    const opts = { signal: this.abort.signal };
    const at = (e: PointerEvent | WheelEvent): Pt => {
      const r = canvas.getBoundingClientRect();
      return { x: e.clientX - r.left, y: e.clientY - r.top };
    };
    const hexAt = (p: Pt) =>
      this.map.hexAt(this.cx + (p.x - this.width / 2) / this.zoom, this.cy + (p.y - this.height / 2) / this.zoom);

    canvas.addEventListener('wheel', (e) => {
      e.preventDefault();
      const p = at(e);
      const delta = e.deltaMode === 1 ? e.deltaY * 24 : e.deltaY;
      this.zoomAt(p.x, p.y, Math.exp(-delta * (e.ctrlKey ? 0.01 : 0.0016)));
    }, { ...opts, passive: false });

    canvas.addEventListener('pointerdown', (e) => {
      if (e.button > 1) return;
      canvas.setPointerCapture(e.pointerId);
      this.pointers.set(e.pointerId, at(e));
      this.dragged = this.pointers.size > 1 ? 99 : 0;
      this.velocity = { x: 0, y: 0 };
      this.flight = null;
    }, opts);

    canvas.addEventListener('pointermove', (e) => {
      const p = at(e);
      const old = this.pointers.get(e.pointerId);
      if (!old) {
        this.setHover(hexAt(p));
        return;
      }
      const others = [...this.pointers].filter(([id]) => id !== e.pointerId).map(([, q]) => q);
      this.pointers.set(e.pointerId, p);
      if (others.length) {
        const o = others[0]!;
        const before = Math.hypot(old.x - o.x, old.y - o.y);
        const now = Math.hypot(p.x - o.x, p.y - o.y);
        this.cx -= (p.x - old.x) / 2 / this.zoom;
        this.cy -= (p.y - old.y) / 2 / this.zoom;
        if (before > 0) this.zoomAt((p.x + o.x) / 2, (p.y + o.y) / 2, now / before);
        return;
      }
      const dx = p.x - old.x;
      const dy = p.y - old.y;
      this.dragged += Math.hypot(dx, dy);
      if (this.dragged < 5) return;
      canvas.style.cursor = 'grabbing';
      this.framed = null;
      const dt = Math.max(1, e.timeStamp - this.lastMove);
      this.lastMove = e.timeStamp;
      this.velocity = { x: 0.7 * this.velocity.x + (0.3 * dx) / dt, y: 0.7 * this.velocity.y + (0.3 * dy) / dt };
      this.cx -= dx / this.zoom;
      this.cy -= dy / this.zoom;
      this.moved();
    }, opts);

    const release = (e: PointerEvent) => {
      if (!this.pointers.delete(e.pointerId)) return;
      canvas.style.cursor = '';
      if (this.pointers.size) return;
      if (e.type === 'pointerup' && this.dragged < 5) {
        this.velocity = { x: 0, y: 0 };
        this.click(at(e), hexAt(at(e)));
      } else if (e.timeStamp - this.lastMove > 60 || reducedMotion()) this.velocity = { x: 0, y: 0 };
      this.invalidate();
    };
    canvas.addEventListener('pointerup', release, opts);
    canvas.addEventListener('pointercancel', release, opts);
    canvas.addEventListener('pointerleave', () => this.setHover(null), opts);

    addEventListener('keydown', (e) => {
      if (isTyping(e.target) || e.ctrlKey || e.metaKey || e.altKey || document.querySelector('dialog[open]')) return;
      const key = e.key.toLowerCase();
      const onMap = document.activeElement === canvas || document.activeElement === document.body;
      if (/^[wasd]$/.test(key) || (onMap && key.startsWith('arrow'))) {
        this.held.add(key);
        this.flight = null;
        this.framed = null;
        this.invalidate();
      } else if (key === '+' || key === '=') this.zoomBy(1.4);
      else if (key === '-') this.zoomBy(1 / 1.4);
      else if (key === 'home') this.fit();
      else return;
      e.preventDefault();
    }, opts);
    addEventListener('keyup', (e) => this.held.delete(e.key.toLowerCase()), opts);
    addEventListener('blur', () => this.held.clear(), opts);
  }

  private setHover(hex: Hex | null) {
    if (hex === this.hover) return;
    this.hover = hex;
    this.canvas.style.cursor = hex ? 'pointer' : '';
    this.handlers.onHover(hex);
    this.invalidate();
  }

  /** A click on several merged stacks zooms in on them; otherwise it picks the hex under the pointer. */
  private click(p: Pt, hex: Hex | null) {
    if (this.scene.overlays.units && !this.scene.order) {
      const reach = Math.max(COUNTER_MIN_PX, COUNTER_WORLD * this.zoom) / 2;
      const hit = this.clusterList().find((c) =>
        Math.abs((c.x - this.cx) * this.zoom + this.width / 2 - p.x) <= reach &&
        Math.abs((c.y - this.cy) * this.zoom + this.height / 2 - p.y) <= reach);
      if (hit && hit.hexIds.length > 1) return this.fly(hit.x, hit.y, Math.max(this.zoom * 2, 0.8));
      if (hit) hex = this.map.byId.get(hit.stack.hexId) ?? hex;
    }
    this.handlers.onPick(hex);
  }

  // ── Frame ───────────────────────────────────────────────────────────────

  private frame(now: number) {
    this.raf = 0;
    const dt = Math.min(50, now - this.lastFrame || 16);
    this.lastFrame = now;
    let again = false;

    if (this.flight) {
      const { from, to, start, ms } = this.flight;
      const t = ms ? Math.min(1, Math.max(0, (now - start) / ms)) : 1;
      const k = 1 - (1 - t) ** 3;
      // Zoom is eased geometrically so the speed looks even.
      this.zoom = from[2] * (to[2] / from[2]) ** k;
      this.cx = from[0] + (to[0] - from[0]) * k;
      this.cy = from[1] + (to[1] - from[1]) * k;
      if (t >= 1) this.flight = null;
      this.moved();
    }
    if (this.held.size) {
      const step = (dt * 0.9) / this.zoom;
      const has = (...keys: string[]) => (keys.some((k) => this.held.has(k)) ? step : 0);
      this.cx += has('d', 'arrowright') - has('a', 'arrowleft');
      this.cy += has('s', 'arrowdown') - has('w', 'arrowup');
      this.moved();
    }
    if (!this.pointers.size && Math.hypot(this.velocity.x, this.velocity.y) > 0.02) {
      this.cx -= (this.velocity.x * dt) / this.zoom;
      this.cy -= (this.velocity.y * dt) / this.zoom;
      const decay = Math.exp(-dt / 180);
      this.velocity = { x: this.velocity.x * decay, y: this.velocity.y * decay };
      this.moved();
    }
    for (const [id, m] of this.moving) if (now - m.start > MOVE_MS) this.moving.delete(id);
    if (this.moving.size) again = true;

    if (this.dirty || again) {
      this.dirty = false;
      if (this.draw(now)) {
        this.tiles.work(this.view);
        again = true;
      }
    }
    if (again || this.flight || this.held.size) this.invalidate();
  }

  /** Returns true while sharper terrain tiles are still to be rendered. */
  private draw(now: number): boolean {
    const { ctx, scene } = this;
    const scale = this.zoom * this.dpr;
    const view = this.view;
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.fillStyle = TABLE;
    ctx.fillRect(0, 0, this.canvas.width, this.canvas.height);
    const pending = this.tiles.paint(ctx, view, scale);

    // World-space layers.
    ctx.setTransform(scale, 0, 0, scale, -view.x * scale, -view.y * scale);
    ctx.lineJoin = 'round';
    ctx.lineCap = 'round';
    if (scene.overlays.labels) this.drawRegions();
    if (scene.overlays.sheets) this.drawSheets();
    if (scene.overlays.works) this.drawWorks();
    if (scene.overlays.fog && scene.fogSide) this.drawFog(view);
    this.drawLegal();
    if (scene.overlays.air) this.drawMissions();
    if (scene.warRoom) this.drawWarRoom(scene.warRoom);

    // Device-pixel layers: counters and text keep readable sizes at any zoom.
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    const toPx = (x: number, y: number): Pt => ({ x: (x - view.x) * scale, y: (y - view.y) * scale });
    if (scene.overlays.units) this.drawUnits(toPx, now);
    this.drawMarkers(toPx);
    this.drawSelection(toPx);
    const tags = scene.warRoom && scene.overlays.objectives ? this.drawObjectiveTags(scene.warRoom, toPx) : [];
    if (scene.overlays.labels) this.drawPlaceNames(toPx, tags);
    return pending;
  }

  private trace(h: Hex, scale = 1) {
    for (let i = 0; i < 6; i++) {
      const [x, y] = corner(h, i, scale);
      if (i) this.ctx.lineTo(x, y);
      else this.ctx.moveTo(x, y);
    }
    this.ctx.closePath();
  }

  private drawRegions() {
    const { ctx } = this;
    const fade = Math.min(1, Math.max(0, (1.5 - this.zoom) / 0.6));
    if (!fade) return;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    for (const r of REGION_NAMES) {
      const h = this.map.byId.get(r.hex);
      if (!h) continue;
      ctx.font = r.water ? `italic ${r.size}px Georgia, serif` : `600 ${r.size}px ${CONDENSED}`;
      ctx.letterSpacing = r.water ? '5px' : '16px';
      ctx.fillStyle = r.water ? `rgba(24,50,66,${0.72 * fade})` : `rgba(74,48,20,${0.5 * fade})`;
      ctx.fillText(r.water ? r.text : r.text.toUpperCase(), h.x, h.y + r.dy);
    }
    ctx.letterSpacing = '0px';
  }

  private drawSheets() {
    const { ctx } = this;
    const px = 1 / this.zoom;
    for (const s of this.map.sheetBounds) {
      ctx.setLineDash([10 * px, 5 * px]);
      ctx.lineWidth = 1.4 * px;
      ctx.strokeStyle = 'rgba(23,20,17,0.8)';
      ctx.strokeRect(s.x0, s.top, s.x1 - s.x0, s.bottom - s.top);
      ctx.setLineDash([]);
      ctx.font = `700 ${26 * px}px ${CONDENSED}`;
      ctx.textAlign = 'left';
      ctx.textBaseline = 'top';
      ctx.lineWidth = 4 * px;
      ctx.strokeStyle = 'rgba(246,239,224,0.9)';
      const text = `SHEET ${s.id}`;
      ctx.strokeText(text, s.x0 + 10 * px, s.top + 8 * px);
      ctx.fillStyle = INK.black;
      ctx.fillText(text, s.x0 + 10 * px, s.top + 8 * px);
    }
  }

  /** Minefields, fortifications and pipeline or rail heads, which belong to the ground. */
  private drawWorks() {
    const { ctx } = this;
    const state = this.scene.state;
    if (!state) return;
    for (const [id, m] of Object.entries(state.markers.minefields)) {
      const h = this.map.byId.get(id);
      if (!h) continue;
      ctx.fillStyle = SIDE_COLOUR[m.side];
      ctx.strokeStyle = INK.black;
      ctx.lineWidth = 0.8;
      ctx.beginPath();
      for (const [dx, dy] of [[-9, 8], [-3, 11], [3, 11], [9, 8]] as const) {
        ctx.moveTo(h.x + dx + 2, h.y + dy);
        ctx.arc(h.x + dx, h.y + dy, 2, 0, Math.PI * 2);
      }
      ctx.fill();
      ctx.stroke();
    }
    for (const [id, f] of Object.entries(state.markers.fortifications)) {
      const h = this.map.byId.get(id);
      if (!h) continue;
      for (const [scale, width, colour] of [[0.88, 4, INK.black], [0.88, 2.2, SIDE_COLOUR[f.side]]] as const) {
        ctx.beginPath();
        this.trace(h, scale);
        ctx.setLineDash(f.level > 1 ? [] : [6, 3]);
        ctx.lineWidth = width;
        ctx.strokeStyle = colour;
        ctx.stroke();
      }
      ctx.setLineDash([]);
    }
  }

  /** The shroud is drawn at quarter resolution, which also softens its edge. */
  private drawFog(view: Rect) {
    const w = Math.max(1, Math.ceil(this.width / 4));
    const h = Math.max(1, Math.ceil(this.height / 4));
    if (this.fogCanvas.width !== w || this.fogCanvas.height !== h) this.fogCanvas = new OffscreenCanvas(w, h);
    const g = this.fogCanvas.getContext('2d')!;
    g.setTransform(1, 0, 0, 1, 0, 0);
    g.globalCompositeOperation = 'source-over';
    g.clearRect(0, 0, w, h);
    g.fillStyle = 'rgba(84,74,58,0.42)';
    g.fillRect(0, 0, w, h);
    const k = this.zoom / 4;
    g.setTransform(k, 0, 0, k, -view.x * k, -view.y * k);
    g.globalCompositeOperation = 'destination-out';
    g.fillStyle = '#000';
    g.beginPath();
    for (const hex of this.visible) {
      if (hex.x < view.x - 40 || hex.x > view.x + view.w + 40 || hex.y < view.y - 40 || hex.y > view.y + view.h + 40) continue;
      for (let i = 0; i < 6; i++) {
        const [x, y] = corner(hex, i, 1.12);
        if (i) g.lineTo(x, y);
        else g.moveTo(x, y);
      }
      g.closePath();
    }
    g.fill();
    this.ctx.imageSmoothingEnabled = true;
    this.ctx.drawImage(this.fogCanvas, view.x, view.y, (w * 4) / this.zoom, (h * 4) / this.zoom);
  }

  private drawLegal() {
    const { ctx, scene } = this;
    if (!scene.legal || !scene.overlays.units) return;
    const { legal, order } = scene;
    if (order !== 'attack') {
      const costs = legal.destinations.map((d) => d.cost);
      const max = Math.max(1, ...costs);
      for (const d of legal.destinations) {
        const h = this.map.byId.get(d.hex);
        if (!h) continue;
        ctx.beginPath();
        this.trace(h, 0.94);
        ctx.fillStyle = `rgba(247,212,67,${(order ? 0.62 : 0.34) * (1 - 0.55 * (d.cost / max))})`;
        ctx.fill();
        ctx.lineWidth = order ? 1.6 : 1;
        ctx.strokeStyle = order ? INK.red : 'rgba(168,40,28,0.5)';
        ctx.stroke();
        if (order && this.zoom >= 1.1) {
          // The capability-point cost, stamped on its own small tab.
          const text = String(d.cost);
          ctx.font = `700 7.5px ${CONDENSED}`;
          ctx.textAlign = 'center';
          ctx.textBaseline = 'middle';
          const w = Math.max(9, ctx.measureText(text).width + 4);
          ctx.fillStyle = INK.cream;
          ctx.fillRect(h.x - w / 2, h.y + 6.5, w, 8.5);
          ctx.lineWidth = 0.8;
          ctx.strokeStyle = INK.black;
          ctx.strokeRect(h.x - w / 2, h.y + 6.5, w, 8.5);
          ctx.fillStyle = INK.red;
          ctx.fillText(text, h.x, h.y + 11);
        }
      }
      const path = order && this.hover && legal.destinations.find((d) => d.hex === this.hover!.id)?.path;
      if (path) {
        ctx.beginPath();
        path.forEach((id, i) => {
          const h = this.map.byId.get(id);
          if (h) (i ? ctx.lineTo(h.x, h.y) : ctx.moveTo(h.x, h.y));
        });
        ctx.lineWidth = 5;
        ctx.strokeStyle = INK.black;
        ctx.stroke();
        ctx.lineWidth = 2.8;
        ctx.strokeStyle = INK.yellow;
        ctx.stroke();
      }
    }
    if (order === 'move') return;
    for (const t of legal.targets) {
      const h = this.map.byId.get(t.hex);
      if (!h) continue;
      ctx.beginPath();
      this.trace(h, 0.94);
      ctx.fillStyle = order ? 'rgba(168,40,28,0.42)' : 'rgba(168,40,28,0.18)';
      ctx.fill();
      ctx.lineWidth = order ? 2.6 : 1.4;
      ctx.strokeStyle = INK.red;
      ctx.stroke();
    }
  }

  private drawMissions() {
    const { ctx } = this;
    const state = this.scene.state;
    if (!state) return;
    for (const q of Object.values(state.air.squadrons)) {
      const target = q.target_hex && this.map.byId.get(q.target_hex);
      if (!target) continue;
      const base = state.air.facilities[q.facility_id]?.hex;
      const from = base ? this.map.byId.get(base) : undefined;
      const casing = Math.max(1.6, 1.2 / this.zoom);
      // Each mission is a black line with the side's colour laid inside it.
      const cased = () => {
        for (const [width, colour] of [[casing * 2, INK.black], [casing, SIDE_COLOUR[q.side]]] as const) {
          ctx.lineWidth = width;
          ctx.strokeStyle = colour;
          ctx.stroke();
        }
      };
      if (from) {
        ctx.beginPath();
        ctx.moveTo(from.x, from.y);
        ctx.quadraticCurveTo((from.x + target.x) / 2, Math.min(from.y, target.y) - 60, target.x, target.y);
        ctx.setLineDash([8, 6]);
        cased();
        ctx.setLineDash([]);
      }
      ctx.beginPath();
      ctx.arc(target.x, target.y, 15, 0, Math.PI * 2);
      ctx.moveTo(target.x - 19, target.y);
      ctx.lineTo(target.x - 11, target.y);
      ctx.moveTo(target.x + 11, target.y);
      ctx.lineTo(target.x + 19, target.y);
      cased();
    }
  }

  // ── War room ────────────────────────────────────────────────────────────

  /** Convoys, flights, aims and fighting, overprinted on the map beneath the counters. */
  private drawWarRoom(ink: WarRoomOverlays) {
    const { ctx } = this;
    const { overlays } = this.scene;
    const line = Math.max(1.7, 1.4 / this.zoom);
    const ends = (a: { from_hex: string; to_hex: string }) => {
      const from = this.map.byId.get(a.from_hex);
      const to = this.map.byId.get(a.to_hex);
      return from && to && from !== to ? { from, to } : null;
    };
    ctx.lineCap = 'butt';
    if (overlays.supplyArrows) {
      for (const a of ink.supply_arrows) {
        const on = ends(a);
        if (on) this.drawConvoyLine(on.from, on.to, line);
      }
    }
    if (overlays.sorties) {
      // Flights between much the same places share one arc, and only the busiest few are drawn.
      const corridors: { side: Side; from: Hex; to: Hex; count: number }[] = [];
      for (const a of ink.air_arcs) {
        const on = ends(a);
        if (!on) continue;
        const same = corridors.find((c) => c.side === a.side && this.map.distance(c.from, on.from) <= 4 && this.map.distance(c.to, on.to) <= 2);
        if (same) same.count++;
        else corridors.push({ side: a.side, ...on, count: 1 });
      }
      const flights = corridors.sort((a, b) => b.count - a.count).slice(0, 8)
        .map((c) => ({ ...c, apex: this.drawFlight(c.from, c.to, line, WAR_INK.flight[c.side]) }));
      for (const f of flights) if (f.count > 1) this.drawSortieCount(f.apex, f.count, WAR_INK.flight[f.side]);
    }
    if (overlays.objectives) {
      for (const o of ink.objectives) {
        const h = this.map.byId.get(o.hex);
        if (!h) continue;
        const r = Math.max(30, 23 / this.zoom);
        for (const [radius, dash] of [[r, 6], [r + line * 2.6, 9]] as const) {
          for (const [width, colour] of [[line * 2.2, INK.cream], [line * 1.2, SIDE_COLOUR[o.side]]] as const) {
            ctx.beginPath();
            ctx.arc(h.x, h.y, radius, 0, Math.PI * 2);
            ctx.lineWidth = width;
            ctx.strokeStyle = colour;
            ctx.setLineDash([dash * line * 0.6, dash * line * 0.36]);
            ctx.stroke();
          }
        }
        ctx.setLineDash([]);
      }
    }
    if (overlays.combats) {
      // One burst a hex: a close assault prints over the fire that came before it.
      const bursts = new Map<string, boolean>();
      for (const c of ink.combats) bursts.set(c.hex, bursts.get(c.hex) || c.kind === 'close_assault');
      for (const [hex, assault] of bursts) {
        const h = this.map.byId.get(hex);
        if (h) this.drawBurst(h, Math.max(28, 18 / this.zoom), line, assault);
      }
    }
    ctx.lineCap = 'round';
  }

  /** An eight-pointed burst: solid red for a close assault, cross-hatched ochre for fire. */
  private drawBurst(h: Hex, r: number, line: number, assault: boolean) {
    const { ctx } = this;
    ctx.save();
    ctx.lineJoin = 'miter';
    ctx.beginPath();
    for (let i = 0; i < 16; i++) {
      const reach = i % 2 ? r * 0.56 : i % 4 ? r * 0.84 : r;
      const a = (i * Math.PI) / 8;
      ctx.lineTo(h.x + Math.sin(a) * reach, h.y - Math.cos(a) * reach);
    }
    ctx.closePath();
    ctx.lineWidth = line * 2.2;
    ctx.strokeStyle = INK.cream;
    ctx.stroke();
    ctx.fillStyle = assault ? WAR_INK.assault : WAR_INK.fire;
    ctx.fill();
    ctx.lineWidth = line * 0.8;
    ctx.strokeStyle = INK.black;
    ctx.stroke();
    if (!assault) {
      ctx.clip();
      ctx.beginPath();
      for (let d = -2 * r; d <= 2 * r; d += r / 4) {
        ctx.moveTo(h.x + d - r, h.y - r);
        ctx.lineTo(h.x + d + r, h.y + r);
        ctx.moveTo(h.x + d + r, h.y - r);
        ctx.lineTo(h.x + d - r, h.y + r);
      }
      ctx.lineWidth = line * 0.45;
      ctx.stroke();
    }
    ctx.restore();
  }

  /** A solid arrowhead with its tip at one point, facing along an angle. */
  private drawArrowhead(tip: Pt, angle: number, size: number, colour: string) {
    const { ctx } = this;
    ctx.beginPath();
    ctx.moveTo(tip.x, tip.y);
    for (const side of [-1, 1]) ctx.lineTo(tip.x - Math.cos(angle + side * 0.42) * size, tip.y - Math.sin(angle + side * 0.42) * size);
    ctx.closePath();
    ctx.fillStyle = colour;
    ctx.fill();
  }

  /** How many flights share an arc, printed on a tab over it. */
  private drawSortieCount(at: Pt, count: number, colour: string) {
    const { ctx } = this;
    const size = Math.max(12, 12 / this.zoom);
    const text = `×${count}`;
    ctx.font = `700 ${size}px ${CONDENSED}`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    const w = ctx.measureText(text).width + size * 0.6;
    const h = size * 1.2;
    ctx.fillStyle = INK.cream;
    ctx.fillRect(at.x - w / 2, at.y - h / 2, w, h);
    ctx.lineWidth = size * 0.1;
    ctx.strokeStyle = colour;
    ctx.strokeRect(at.x - w / 2, at.y - h / 2, w, h);
    ctx.fillStyle = INK.black;
    ctx.fillText(text, at.x, at.y + size * 0.06);
  }

  /** One dashed arc with an arrowhead. Returns the top of the arc. */
  private drawFlight(from: Hex, to: Hex, line: number, colour: string): Pt {
    const { ctx } = this;
    const dx = to.x - from.x;
    const dy = to.y - from.y;
    const span = Math.hypot(dx, dy);
    // The arc bows to the north, whichever way the aircraft fly.
    const bow = (dx < 0 ? -1 : 1) * Math.min(0.22, 260 / span);
    const bend = { x: (from.x + to.x) / 2 + dy * bow, y: (from.y + to.y) / 2 - dx * bow };
    const angle = Math.atan2(to.y - bend.y, to.x - bend.x);
    // The head stops short of the target's counter.
    const gap = Math.min(span * 0.3, Math.max(24, 15 / this.zoom));
    const head = line * 7;
    const tip = { x: to.x - Math.cos(angle) * gap, y: to.y - Math.sin(angle) * gap };
    const end = { x: tip.x - Math.cos(angle) * head * 0.8, y: tip.y - Math.sin(angle) * head * 0.8 };
    ctx.beginPath();
    ctx.moveTo(from.x, from.y);
    ctx.quadraticCurveTo(bend.x, bend.y, end.x, end.y);
    ctx.lineWidth = line * 2.4;
    ctx.strokeStyle = 'rgba(246,239,224,0.75)';
    ctx.stroke();
    ctx.lineWidth = line;
    ctx.strokeStyle = colour;
    ctx.setLineDash([line * 5, line * 3]);
    ctx.stroke();
    ctx.setLineDash([]);
    this.drawArrowhead(tip, angle, head, colour);
    return { x: (from.x + 2 * bend.x + end.x) / 4, y: (from.y + 2 * bend.y + end.y) / 4 };
  }

  /** A supply route: one line crossed by pairs of ticks. */
  private drawConvoyLine(from: Hex, to: Hex, line: number) {
    const { ctx } = this;
    const span = Math.hypot(to.x - from.x, to.y - from.y);
    const ux = (to.x - from.x) / span;
    const uy = (to.y - from.y) / span;
    const end = span - Math.min(span * 0.3, Math.max(20, 13 / this.zoom));
    const head = line * 7;
    const tick = line * 3.2;
    const at = (d: number, off = 0): [number, number] => [from.x + ux * d - uy * off, from.y + uy * d + ux * off];
    ctx.beginPath();
    ctx.moveTo(from.x, from.y);
    ctx.lineTo(...at(end - head * 0.8));
    const step = line * 20;
    for (let d = step; d < end - head * 1.6; d += step) {
      for (const pair of [-line * 1.6, line * 1.6]) {
        ctx.moveTo(...at(d + pair, -tick));
        ctx.lineTo(...at(d + pair, tick));
      }
    }
    for (const [width, colour] of [[line * 2.6, 'rgba(246,239,224,0.75)'], [line, WAR_INK.supply]] as const) {
      ctx.lineWidth = width;
      ctx.strokeStyle = colour;
      ctx.stroke();
    }
    const [x, y] = at(end);
    this.drawArrowhead({ x, y }, Math.atan2(uy, ux), head, WAR_INK.supply);
  }

  /** The card beside each target ring, set where it covers no counter. Returns the boxes it fills. */
  private drawObjectiveTags({ objectives }: WarRoomOverlays, toPx: (x: number, y: number) => Pt): Rect[] {
    const { ctx, dpr } = this;
    const half = (Math.max(COUNTER_MIN_PX, COUNTER_WORLD * this.zoom) * dpr) / 2 + 3 * dpr;
    const meets = (a: Rect, b: Rect) => a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;
    const counters = this.scene.overlays.units
      ? this.clusterList().map((c) => toPx(c.x, c.y)).map((p): Rect => ({ x: p.x - half, y: p.y - half, w: half * 2, h: half * 2 })) : [];
    const taken: Rect[] = [];
    ctx.font = `700 ${12 * dpr}px ${CONDENSED}`;
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    for (const o of objectives) {
      const hex = this.map.byId.get(o.hex);
      if (!hex) continue;
      const p = toPx(hex.x, hex.y);
      if (p.x < 0 || p.y < 0 || p.x > this.canvas.width || p.y > this.canvas.height) continue;
      const name = o.operation_name ? operationLabel(o.operation_name) : o.side === 'cw' ? 'CW' : 'Axis';
      const aim = o.campaign_phase || o.posture;
      const text = `★ ${name.length > 26 ? `${name.slice(0, 25)}…` : name}${aim ? ` · ${words(aim)}` : ''}`.toUpperCase();
      const w = ctx.measureText(text).width + 12 * dpr;
      const h = 18 * dpr;
      const r = (Math.max(30, 23 / this.zoom) * this.zoom + 8) * dpr;
      const spots: Rect[] = [[-w / 2, r], [r, -h / 2], [-r - w, -h / 2], [r * 0.7, r * 0.7], [-r * 0.7 - w, r * 0.7], [-w / 2, r + h * 1.4], [-w / 2, -r - h * 2.2], [r, h], [-r - w, h]]
        .map(([x, y]) => ({ x: Math.round(p.x + x!), y: Math.round(p.y + y!), w, h }));
      const box = spots.find((b) => ![...taken, ...counters].some((t) => meets(b, t))) ?? spots.find((b) => !taken.some((t) => meets(b, t))) ?? spots[0]!;
      taken.push(box);
      ctx.fillStyle = 'rgba(23,20,17,0.3)';
      ctx.fillRect(box.x + 2 * dpr, box.y + 2 * dpr, w, h);
      ctx.fillStyle = INK.cream;
      ctx.fillRect(box.x, box.y, w, h);
      ctx.fillStyle = SIDE_COLOUR[o.side];
      ctx.fillRect(box.x, box.y, w, 3 * dpr);
      ctx.lineJoin = 'miter';
      ctx.lineWidth = dpr;
      ctx.strokeStyle = INK.black;
      ctx.strokeRect(box.x, box.y, w, h);
      ctx.fillStyle = INK.black;
      ctx.fillText(text, box.x + 6 * dpr, box.y + h / 2 + 2 * dpr);
    }
    return taken;
  }

  // ── Counters ────────────────────────────────────────────────────────────

  /** Merges same-side stacks whose counters would overlap at this zoom. */
  private clusterList(): Cluster[] {
    if (this.clusters?.zoom === this.zoom) return this.clusters.list;
    const reach = (Math.max(COUNTER_MIN_PX, COUNTER_WORLD * this.zoom) / this.zoom) * 0.92;
    const list: Cluster[] = [];
    const order = [...this.stacks].sort((a, b) => b.units.length - a.units.length || a.hexId.localeCompare(b.hexId));
    const contested = new Map<string, number>();
    for (const s of this.stacks) contested.set(s.hexId, (contested.get(s.hexId) ?? 0) + 1);
    for (const s of order) {
      const h = this.map.byId.get(s.hexId);
      if (!h) continue;
      const near = list.find((c) => c.stack.side === s.side && Math.abs(c.x - h.x) < reach && Math.abs(c.y - h.y) < reach);
      if (near) {
        near.hexIds.push(s.hexId);
        const units = [...near.stack.units, ...s.units];
        const strength = near.stack.strength === null && s.strength === null ? null : (near.stack.strength ?? 0) + (s.strength ?? 0);
        near.stack = { ...near.stack, units, strength };
      } else {
        const shift = contested.get(s.hexId)! > 1 ? (s.side === 'axis' ? -5 : 5) : 0;
        list.push({ stack: s, hexIds: [s.hexId], x: h.x + shift, y: h.y + shift * 0.6 });
      }
    }
    // Northern counters first, so stacks overlap downwards like cardboard.
    list.sort((a, b) => a.y - b.y);
    this.clusters = { zoom: this.zoom, list };
    return list;
  }

  private drawUnits(toPx: (x: number, y: number) => Pt, now: number) {
    const { scene } = this;
    const size = Math.max(COUNTER_MIN_PX, COUNTER_WORLD * this.zoom) * this.dpr;
    const picked = (c: Cluster) =>
      c.hexIds.includes(scene.selectedHex ?? '') || c.stack.units.some((u) => scene.selectedUnits.has(u.id));
    const list = this.clusterList();
    for (const c of [...list.filter((c) => !picked(c)), ...list.filter(picked)]) {
      let { x, y } = c;
      const move = this.moving.get(c.stack.top.id);
      if (move) {
        const t = Math.min(1, (now - move.start) / MOVE_MS);
        const k = t * t * (3 - 2 * t);
        x = move.from.x + (x - move.from.x) * k;
        y = move.from.y + (y - move.from.y) * k;
      }
      const p = toPx(x, y);
      if (p.x < -size || p.y < -size || p.x > this.canvas.width + size || p.y > this.canvas.height + size) continue;
      drawCounter(this.ctx, c.stack, p.x, p.y, size, { selected: picked(c) });
    }
  }

  // ── Markers ─────────────────────────────────────────────────────────────

  private drawMarkers(toPx: (x: number, y: number) => Pt) {
    const { ctx, scene } = this;
    const state = scene.state;
    if (!state) return;
    const r = Math.min(13, Math.max(4.2, 5.2 * this.zoom)) * this.dpr;
    const used = new Set<string>();
    /** Puts a marker at a hex corner, and skips repeats that would cover each other. */
    const place = (hexId: string | null, dx: number, dy: number, side: Side | null, draw: (x: number, y: number) => void) => {
      const h = hexId ? this.map.byId.get(hexId) : undefined;
      if (!h) return;
      const p = toPx(h.x + dx * h.size, h.y + dy * h.size);
      if (p.x < -r || p.y < -r || p.x > this.canvas.width + r || p.y > this.canvas.height + r) return;
      const cell = `${dx},${dy},${Math.round(p.x / (r * 1.6))},${Math.round(p.y / (r * 1.6))}`;
      if (used.has(cell)) return;
      used.add(cell);
      ctx.beginPath();
      ctx.arc(p.x, p.y, r, 0, Math.PI * 2);
      ctx.fillStyle = side ? SIDE_COLOUR[side] : INK.cream;
      ctx.fill();
      ctx.lineWidth = Math.max(1, r * 0.16);
      ctx.strokeStyle = INK.black;
      ctx.stroke();
      ctx.beginPath();
      ctx.strokeStyle = ctx.fillStyle = side ? SIDE_INK[side] : INK.black;
      draw(p.x, p.y);
    };

    if (scene.overlays.supply) {
      for (const d of Object.values(state.logistics.dumps)) {
        place(d.hex, -0.62, 0.66, d.side, (x, y) => {
          // Three drums; a dummy or unidentified dump is drawn hollow.
          for (const [dx, dy] of [[-0.36, 0.22], [0.36, 0.22], [0, -0.36]] as const) {
            ctx.moveTo(x + (dx + 0.27) * r, y + dy * r);
            ctx.arc(x + dx * r, y + dy * r, 0.27 * r, 0, Math.PI * 2);
          }
          if (d.type === 'dummy' || d.type === 'unknown') ctx.stroke();
          else ctx.fill();
        });
      }
      for (const c of Object.values(state.logistics.convoys)) {
        place(c.hex, -0.62, -0.62, c.side, (x, y) => {
          ctx.rect(x - r * 0.6, y - r * 0.36, r * 0.74, r * 0.52);
          ctx.rect(x + r * 0.22, y - r * 0.14, r * 0.36, r * 0.3);
          ctx.moveTo(x - r * 0.14, y + r * 0.34);
          ctx.arc(x - r * 0.3, y + r * 0.34, r * 0.16, 0, Math.PI * 2);
          ctx.moveTo(x + r * 0.52, y + r * 0.34);
          ctx.arc(x + r * 0.36, y + r * 0.34, r * 0.16, 0, Math.PI * 2);
          ctx.fill();
        });
      }
    }
    if (scene.overlays.ports) {
      for (const p of Object.values(state.logistics.ports)) {
        place(p.hex, 0.62, 0.66, p.side, (x, y) => {
          ctx.moveTo(x, y - r * 0.4);
          ctx.lineTo(x, y + r * 0.55);
          ctx.moveTo(x - r * 0.3, y - r * 0.16);
          ctx.lineTo(x + r * 0.3, y - r * 0.16);
          ctx.moveTo(x + r * 0.5, y + r * 0.12);
          ctx.arc(x, y + r * 0.08, r * 0.5, 0.05, Math.PI - 0.05);
          ctx.stroke();
          ctx.beginPath();
          ctx.arc(x, y - r * 0.54, r * 0.15, 0, Math.PI * 2);
          ctx.stroke();
        });
      }
      const rail = state.logistics.railroad;
      const head = (hex: string | null, side: Side, letter: string, dx: number) =>
        place(hex, dx, -1, side, (x, y) => {
          ctx.font = `700 ${r * 1.4}px ${CONDENSED}`;
          ctx.textAlign = 'center';
          ctx.textBaseline = 'middle';
          ctx.fillText(letter, x, y + r * 0.08);
        });
      head(rail.cw_railhead, 'cw', 'R', -0.25);
      head(rail.axis_railhead, 'axis', 'R', -0.25);
      head(state.logistics.pipeline.end_hex, 'cw', 'P', 0.25);
    }
    if (scene.overlays.air) {
      for (const f of Object.values(state.air.facilities)) {
        place(f.hex, 0.62, -0.62, f.side, (x, y) => {
          ctx.moveTo(x, y - r * 0.62);
          ctx.lineTo(x, y + r * 0.6);
          ctx.moveTo(x - r * 0.62, y + r * 0.02);
          ctx.lineTo(x + r * 0.62, y + r * 0.02);
          ctx.moveTo(x - r * 0.26, y + r * 0.52);
          ctx.lineTo(x + r * 0.26, y + r * 0.52);
          ctx.lineWidth = r * 0.24;
          ctx.stroke();
        });
      }
    }
    for (const c of state.pending_combats) {
      const hex = c.hex ?? c.target_hex ?? c.defender_hex;
      if (typeof hex !== 'string') continue;
      place(hex, 0, 0.95, null, (x, y) => {
        for (let i = 0; i < 16; i++) {
          const k = r * (i % 2 ? 0.34 : 0.8);
          const a = (Math.PI * i) / 8;
          if (i) ctx.lineTo(x + Math.cos(a) * k, y + Math.sin(a) * k);
          else ctx.moveTo(x + k, y);
        }
        ctx.fillStyle = INK.red;
        ctx.fill();
      });
    }
  }

  private drawSelection(toPx: (x: number, y: number) => Pt) {
    const { ctx } = this;
    const outline = (h: Hex, width: number, colour: string) => {
      ctx.beginPath();
      for (let i = 0; i < 6; i++) {
        const p = toPx(...corner(h, i));
        if (i) ctx.lineTo(p.x, p.y);
        else ctx.moveTo(p.x, p.y);
      }
      ctx.closePath();
      ctx.lineWidth = width * this.dpr;
      ctx.strokeStyle = colour;
      ctx.stroke();
    };
    if (this.hover && this.zoom > 0.35) outline(this.hover, 1.5, 'rgba(23,20,17,0.75)');
    const picked = this.scene.selectedHex && this.map.byId.get(this.scene.selectedHex);
    if (picked) {
      outline(picked, 5.4, INK.black);
      outline(picked, 2.6, INK.yellow);
    }
  }

  /** Names keep clear of each other and of the boxes already `taken`. */
  private drawPlaceNames(toPx: (x: number, y: number) => Pt, taken: Rect[]) {
    const { ctx } = this;
    const maxTier = this.zoom >= 0.95 ? 2 : this.zoom >= 0.5 ? 1 : 0;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'alphabetic';
    for (const l of this.labels) {
      if (l.tier > maxTier && l.hex.sheet !== 'M') continue;
      if (l.hex.sheet === 'M' && this.zoom < 0.75) continue;
      const size = (l.tier === 0 ? 15 : l.tier === 1 ? 12.5 : 11.5) * this.dpr;
      ctx.font = `700 ${size}px ${CONDENSED}`;
      const p = toPx(l.hex.x, l.hex.y);
      const y = p.y - Math.max(COUNTER_MIN_PX * 0.62, l.hex.size * this.zoom * 0.66) * this.dpr - 3 * this.dpr;
      if (p.x < -100 || p.y < -40 || p.x > this.canvas.width + 100 || y > this.canvas.height + 40) continue;
      const w = ctx.measureText(l.text).width + 6 * this.dpr;
      const box = { x: p.x - w / 2, y: y - size, w, h: size * 1.2 };
      if (taken.some((t) => t.x < box.x + box.w && box.x < t.x + t.w && t.y < box.y + box.h && box.y < t.y + t.h)) continue;
      taken.push(box);
      ctx.lineWidth = 3.6 * this.dpr;
      ctx.strokeStyle = 'rgba(246,239,224,0.92)';
      ctx.strokeText(l.text, p.x, y);
      ctx.fillStyle = INK.black;
      ctx.fillText(l.text, p.x, y);
    }
  }

  // ── Minimap ─────────────────────────────────────────────────────────────

  drawMinimap(target: HTMLCanvasElement) {
    const g = target.getContext('2d')!;
    const k = target.width / this.map.world.w;
    g.setTransform(1, 0, 0, 1, 0, 0);
    g.fillStyle = TABLE;
    g.fillRect(0, 0, target.width, target.height);
    g.setTransform(k, 0, 0, k, 0, 0);
    for (const t of this.tiles.overview()) g.drawImage(t.canvas, t.x, t.y, t.span, t.span);
    if (this.scene.overlays.units) {
      const r = 2.6 / k;
      for (const s of this.stacks) {
        const h = this.map.byId.get(s.hexId);
        if (!h) continue;
        g.fillStyle = INK.black;
        g.fillRect(h.x - r, h.y - r, r * 2, r * 2);
        g.fillStyle = SIDE_COLOUR[s.side];
        g.fillRect(h.x - r * 0.62, h.y - r * 0.62, r * 1.24, r * 1.24);
      }
    }
    const v = this.view;
    g.lineWidth = 2.4 / k;
    g.strokeStyle = INK.red;
    const x0 = Math.max(1 / k, v.x);
    const y0 = Math.max(1 / k, v.y);
    g.strokeRect(x0, y0, Math.min(this.map.world.w - 1 / k, v.x + v.w) - x0, Math.min(this.map.world.h - 1 / k, v.y + v.h) - y0);
  }
}

