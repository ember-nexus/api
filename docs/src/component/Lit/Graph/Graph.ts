import { Graph, GraphEvent } from "@antv/g6";
import type {
  EdgeData,
  EdgeOptions,
  ElementDatum,
  GraphOptions,
  IElementEvent,
  NodeData,
  NodeOptions,
} from "@antv/g6";
import {
  LitElement,
  type PropertyValues,
  type TemplateResult,
  css,
  html,
} from "lit";

import { ViewController, viewControlStyles } from "../viewControls.ts";
import {
  type EdgeDatum,
  type ElementsPayload,
  type HlStyle,
  type LayoutKind,
  type NodeDatum,
  type Scheme,
  type StyleMode,
  type Theme,
  elementsToGraphData,
  typeStyle,
} from "./graphTypes.ts";
import { iconNodeGeometry } from "./IconNode.ts";
import { selection, selectionKey } from "./selection.ts";
import { escapeHtml } from "../../../util/htmlUtil.ts";

const PAD = 48; // padding around content, both sides
const DOT_STEP = 16; // distance of the dots behind a framed graph
const ZOOM_RANGE: [number, number] = [0.05, 4.0]; // shared by zoomRange + zoomView
const CLICK_DISTANCE = 5; // a pointer which moves further drags the graph
const MAX_FIT_ZOOM = 1.6; // small graphs do not fill the whole full screen view

/* ------------------------------------------------------------------ *
 *  Color scheme tokens
 *  Hex values mirror --c-graph-* vars in colors.css. If you change a
 *  color here, update colors.css too (and vice-versa). The G6 API
 *  requires resolved hex/rgba strings, so CSS vars cannot be used here
 *  directly — the CSS file is the single source of truth for the values.
 * ------------------------------------------------------------------ */
const THEMES: Record<Scheme, Theme> = {
  light: {
    nodeLabelFill: "#ffffff",
    edgeStroke: "#8b949e", // --c-graph-edge (light)
    edgeLabelFill: "#3f3f46", // --c-graph-edge-label (light)       zinc-700
    edgeLabelBg: "rgba(255, 255, 255, 0.9)", // --c-graph-edge-label-bg (light)
    tooltipBg: "#1f2430", // --c-graph-tooltip-bg (light)
    tooltipFill: "#ffffff", // --c-graph-tooltip-fg (light)
    outline: "#18181b", // --c-selected (light)
  },
  dark: {
    nodeLabelFill: "#ffffff",
    edgeStroke: "#6e7681", // --c-graph-edge (dark)
    edgeLabelFill: "#e6edf3", // --c-graph-edge-label (dark)
    edgeLabelBg: "rgba(9, 9, 11, 0.9)", // --c-graph-edge-label-bg (dark)
    tooltipBg: "#0d1117", // --c-graph-tooltip-bg (dark)
    tooltipFill: "#e6edf3", // --c-graph-tooltip-fg (dark)
    outline: "#f4f4f5", // --c-selected (dark)
  },
};

/* ------------------------------------------------------------------ *
 *  Manual ("filter") mode highlight registry
 *
 *  In `mode="manual"` every element is muted by default, and an element
 *  with `data.hl` set adopts the matching color below. Keep these hex
 *  values in sync with:
 *    - highlight.css  (.hl-1 / .hl-2 / .hl-m)
 *    - colors.css     (--c-hl-graph-*-light / --c-hl-graph-*-dark)
 *
 *  hl-1 -> blue-600   (light)  / blue-500   (dark)   --c-hl-graph-1-*
 *  hl-2 -> orange-600 (light)  / orange-500 (dark)   --c-hl-graph-2-*
 *  hl-m -> zinc-700   (light)  / zinc-400   (dark)   --c-hl-graph-m-*  (muted fallback)
 *
 *  `hl` is a simple int|string key (e.g. 1, "1", 2, "m"). Unknown or
 *  absent keys fall back to muted.
 * ------------------------------------------------------------------ */
const HL_MUTED = "m";

const HIGHLIGHTS: Record<string, HlStyle> = {
  m: { light: "#3f3f46", dark: "#a1a1aa" }, // --c-hl-graph-m-*  zinc-700  / zinc-400
  1: { light: "#ff073a", dark: "#ff073a" }, // --c-hl-graph-2-*  orange-600 / orange-500
  2: { light: "#2563eb", dark: "#3b82f6" }, // --c-hl-graph-1-*  blue-600  / blue-500
};

/** Resolve an `hl` key to a fill color for the active scheme. */
function hlColor(hl: unknown, scheme: Scheme): string {
  const key =
    hl === null || hl === undefined || hl === "" ? HL_MUTED : String(hl);
  return (HIGHLIGHTS[key] ?? HIGHLIGHTS[HL_MUTED])[scheme];
}

/** WCAG relative luminance of a #rrggbb color. */
function luminance(hex: string): number {
  const h = hex.replace("#", "");
  const toLin = (c: number): number =>
    c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  const r = toLin(parseInt(h.slice(0, 2), 16) / 255);
  const g = toLin(parseInt(h.slice(2, 4), 16) / 255);
  const b = toLin(parseInt(h.slice(4, 6), 16) / 255);
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/**
 * Pick a label/icon color that stays legible on `bg`. White on the
 * saturated/dark fills, near-black only on genuinely light fills (i.e.
 * the muted gray in dark mode). Threshold sits between orange-500 and
 * zinc-400 so only the light gray flips to dark text.
 *
 * Return values mirror --c-node-label-dark / --c-node-label-light in colors.css.
 */
function readableOn(bg: string): string {
  return luminance(bg) > 0.34 ? "#18181b" : "#ffffff"; // zinc-900 vs white
}

const nodeDatum = (d: NodeData): NodeDatum => (d.data ?? {}) as NodeDatum;
const edgeDatum = (d: EdgeData): EdgeDatum => (d.data ?? {}) as EdgeDatum;
/**
 * Label of a node. Without `labelProperty`, the name, label or id is shown. With `labelProperty`, only that property of
 * the element is shown (`name` also falls back to `label`), never the id: ids are long, blow up the nodes and tell the
 * reader nothing.
 */
const nodeLabel = (d: NodeData, labelProperty?: string): string => {
  const x = nodeDatum(d) as NodeDatum & Record<string, unknown>;
  if (!labelProperty) return String(x.name ?? x.label ?? d.id);
  const value =
    x[labelProperty] ?? (labelProperty === "name" ? x.label : undefined);
  return value === undefined || value === null ? "" : String(value);
};

export class G6Graph extends LitElement {
  static styles = [
    viewControlStyles,
    css`
      :host {
        display: block;
        position: relative;
        width: 100%;
        min-height: 80px;
      }
      :host([data-fullscreen]) {
        background: #ffffff;
      }

      .wrapper {
        position: relative;
        width: 100%;
        height: 100%;
        overflow: hidden;
      }

      .canvas {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        /* one finger scrolls the page, two fingers move and zoom the graph */
        touch-action: pan-x pan-y;
      }
      /* G6 sets "none" on its canvas, which would keep the page from scrolling */
      .canvas * {
        touch-action: inherit !important;
      }
      :host([data-fullscreen]) .canvas {
        touch-action: none;
      }
      .canvas canvas {
        cursor: grab !important;
      }
      .canvas.over-node canvas {
        cursor: pointer !important;
      }
      .canvas:active canvas {
        cursor: grabbing !important;
      }

      /* Frame: two corners and a grid of dots, which moves along with the graph. The first dot is half a step away
         from the middle of the corner lines. */
      .dots {
        position: absolute;
        inset: 1px;
        display: none;
        background: radial-gradient(
          circle,
          var(--c-graph-dot, #e6e6ea) 1px,
          transparent 1.2px
        );
        pointer-events: none;
      }
      .corner {
        position: absolute;
        z-index: 1;
        display: none;
        box-sizing: border-box;
        width: 16px;
        height: 16px;
        border: 0 solid var(--c-graph-corner, #71717a);
        pointer-events: none;
      }
      .corner.start {
        top: 0;
        left: 0;
        border-width: 2px 0 0 2px;
        border-top-left-radius: 4px;
      }
      .corner.end {
        right: 0;
        bottom: 0;
        border-width: 0 2px 2px 0;
        border-bottom-right-radius: 4px;
      }
      :host([data-framed]) .dots,
      :host([data-framed]) .corner {
        display: block;
      }
      :host([data-fullscreen]) .corner {
        display: none;
      }

      :host([variant="good"]) .wrapper {
        background-color: color-mix(in oklab, var(--color-green-50) 50%, white);
      }
      :host([variant="bad"]) .wrapper {
        background-color: color-mix(in oklab, var(--color-red-50) 50%, white);
      }
      @media (prefers-color-scheme: dark) {
        :host([data-fullscreen]) {
          background: #09090b; /* zinc-950, the page */
        }
        .dots {
          background: radial-gradient(
            circle,
            var(--c-graph-dot, #27272a) 1px,
            transparent 1.2px
          );
        }
        .corner {
          border-color: var(--c-graph-corner, #a1a1aa);
        }
        :host([variant="good"]) .wrapper {
          background-color: color-mix(
            in oklab,
            var(--color-green-950) 62.5%,
            black
          );
        }
        :host([variant="bad"]) .wrapper {
          background-color: color-mix(
            in oklab,
            var(--color-red-950) 62.5%,
            black
          );
        }
      }
    `,
  ];

  static properties = {
    layout: { type: String, reflect: true },
    scheme: { type: String, reflect: true },
    variant: { type: String, reflect: true },
    mode: { type: String, reflect: true },
    labelProperty: { type: String, attribute: "label-property", reflect: true },
  };

  /** Layout variant. */
  declare layout: LayoutKind;
  /** 'light' (default) | 'dark' | 'auto' (follow prefers-color-scheme). */
  declare scheme: "light" | "dark" | "auto";
  declare variant?: "good" | "bad";
  /**
   * 'auto' (default): type-driven colors + icons (original behavior).
   * 'manual': everything muted; `data.hl` drives the highlight color.
   */
  declare mode: StyleMode;
  /**
   * Property of the elements which is shown as node label, e.g. `name` or `title`. If set, ids are never shown;
   * nodes without the property have no label.
   */
  declare labelProperty?: string;

  constructor() {
    super();
    this.layout = "antv-dagre-LR";
    this.scheme = "auto";
    this.mode = "auto";
  }

  private _graph: Graph;
  private _tips = new Map<string, string>();
  private _ro: ResizeObserver | null = null;
  private _lastWidth = 0;
  private _mql: MediaQueryList | null = null;
  private _firstPaintDone = false;

  // --- Cross-instance height sync (for side-by-side comparison cards) ---
  // Each instance computes its own "ideal" height from its own content at
  // zoom 1. When sitting inside a `.two-column` group on a wide viewport,
  // instances agree on the tallest ideal height among the group and all
  // resize/refit to that shared height, so a smaller graph grows to match
  // its sibling instead of leaving (or causing) mismatched card heights.
  private _idealH = 0;
  private _appliedH = 0;

  // --- View: buttons, full screen, moving and zooming ---
  private readonly _view = new ViewController(this, "graph");
  /** Zoom and origin of the graph after it was fitted, i.e. the view which "Reset view" restores. */
  private _home: { origin: [number, number]; zoom: number } | null = null;
  /** The graph is being fitted, so that changes of the view do not come from the reader. */
  private _fitting = 0;

  // --- Two fingers on a touch screen (scoped to THIS component's own canvas) ---
  // We deliberately do NOT use G6's `trigger: ['pinch']` behavior: its touch
  // gesture isn't cleanly scoped per-canvas, so with several graphs mounted a
  // single pinch drives only the first graph and they appear linked. Handling
  // the events on our own shadow-root canvas keeps each instance isolated.
  // Touch events, not pointer events: only they can keep the browser from
  // scrolling the page with two fingers.
  private _canvasEl: HTMLElement | null = null;
  /** Pointer which drags the graph, and its last position. */
  private _drag: { id: number; x: number; y: number } | null = null;
  private _pinch: { center: [number, number]; distance: number } | null = null;

  // Stable reference so we can add/remove the same listener.
  private _onSchemeChange = (): void => {
    if (this.scheme === "auto") this._applyTheme();
  };

  /** Resolve the effective scheme, honoring OS preference when 'auto'. */
  private get _scheme(): Scheme {
    const prefersDark = this._mql
      ? this._mql.matches
      : typeof window !== "undefined" &&
        Boolean(window.matchMedia?.("(prefers-color-scheme: dark)").matches);
    return this.scheme === "auto"
      ? prefersDark
        ? "dark"
        : "light"
      : this.scheme;
  }

  private get _theme(): Theme {
    return THEMES[this._scheme];
  }

  render(): TemplateResult {
    return html` <div class="wrapper">
        <div class="dots"></div>
        <div class="canvas"></div>
        <span class="corner start"></span><span class="corner end"></span>
      </div>
      ${this._view.render()}`;
  }

  connectedCallback(): void {
    super.connectedCallback();
    // graphs in a card have the frame of the card, others can switch it off with the attribute `unframed`
    this.toggleAttribute(
      "data-framed",
      !this.variant &&
        !this.hasAttribute("unframed") &&
        !this.closest(".comparison-card, .search-response-card-body"),
    );
    if (typeof window !== "undefined" && window.matchMedia) {
      this._mql = window.matchMedia("(prefers-color-scheme: dark)");
      this._mql.addEventListener("change", this._onSchemeChange);
    }
  }

  /** Build the layout spec for the current `layout` variant. */
  private _layoutOptions(): GraphOptions["layout"] {
    switch (this.layout) {
      case "antv-dagre-LR":
        return {
          type: "antv-dagre",
          rankdir: "LR",
          nodesep: 30,
          ranksep: 80,
          controlPoints: true,
          nodeSize: 120,
        };
      case "antv-dagre-TB":
        return {
          type: "antv-dagre",
          rankdir: "TB",
          nodesep: 30,
          ranksep: 80,
          controlPoints: true,
          nodeSize: 120,
        };
      case "force":
        return {
          type: "force",
          preventOverlap: true,
          nodeSize: 100,
        };
      case "grid":
      default:
        return {
          type: "grid",
          preventOverlap: true,
          nodeSize: 100,
          condense: false,
        };
    }
  }

  /**
   * Per-node fill. In manual mode this is the `hl` color (muted fallback);
   * in auto mode it's the type color. Shared by `fill` and `haloStroke`.
   */
  private _nodeFill(d: NodeData, scheme: Scheme): string {
    return this.mode === "manual"
      ? hlColor(nodeDatum(d).hl, scheme)
      : typeStyle(nodeDatum(d).type).color;
  }

  /** Build the node spec. Reused for initial render and theme swaps. */
  private _nodeOptions(): NodeOptions {
    const t = this._theme;
    const scheme = this._scheme;
    const manual = this.mode === "manual";

    return {
      type: "icon-node",
      animation: false,
      style: {
        fill: (d: NodeData) => this._nodeFill(d, scheme),
        // Icon shape always reflects the type; only its color is themed below.
        iconType: (d: NodeData) => typeStyle(nodeDatum(d).type).icon,
        iconSize: 24,
        labelText: (d: NodeData) => nodeLabel(d, this.labelProperty),
        // Auto mode keeps the original white label; manual mode auto-contrasts
        // against the resolved fill (so the light muted gray gets dark text).
        labelFill: (d: NodeData) =>
          manual ? readableOn(this._nodeFill(d, scheme)) : t.nodeLabelFill,
        labelFontSize: 14,
        labelFontWeight: 600,
        labelFontFamily: "Fira Code",
        highlight: (d: NodeData) => Boolean(nodeDatum(d).highlight),
        halo: (d: NodeData) => Boolean(nodeDatum(d).highlight),
        haloStroke: (d: NodeData) => this._nodeFill(d, scheme),
        haloOpacity: 0.35,
        outline: (d: NodeData) => (this._isSelected(d.id) ? t.outline : ""),
        size: (d: NodeData) =>
          2 *
          iconNodeGeometry({
            labelText: nodeLabel(d, this.labelProperty),
            fontSize: 14,
            fontFamily: "Fira Code",
            iconSize: 24,
          }).outerCircleRadius,
      },
    };
  }

  /** Build the edge spec. Reused for initial render and theme swaps. */
  private _edgeOptions(): EdgeOptions {
    const t = this._theme;
    const scheme = this._scheme;
    const manual = this.mode === "manual";

    // In manual mode the stroke (and the arrow, which inherits it) takes the
    // edge's `hl` color; the label text is tinted to match for prose unity.
    const strokeOf = (d: EdgeData): string =>
      manual ? hlColor(edgeDatum(d).hl, scheme) : t.edgeStroke;

    return {
      type: "polyline",
      animation: false,
      style: {
        endArrow: true,
        endArrowType: "triangle",
        stroke: strokeOf,
        // the relations of the selected node
        lineWidth: (d: EdgeData) =>
          this._isSelected(d.source) || this._isSelected(d.target) ? 4 : 2,
        labelText: (d: EdgeData) =>
          edgeDatum(d).name ?? edgeDatum(d).type ?? "",
        labelFill: manual ? strokeOf : t.edgeLabelFill,
        labelFontSize: 14,
        labelFontWeight: 600,
        labelFontFamily: "Fira Code",
        radius: 20,
        labelBackground: true,
        labelPadding: 5,
        labelBackgroundFill: t.edgeLabelBg,
      },
    };
  }

  /** The nodes with the keys under which they are selected on the whole page. */
  private _keys = new Map<string, string>();

  private _isSelected(id: string): boolean {
    return selection.key !== null && this._keys.get(id) === selection.key;
  }

  private _onSelection = (): void => {
    const isAffected = [...this._keys.values()].includes(selection.key ?? "");
    if (!this._firstPaintDone || (!isAffected && !this._hasSelection)) return;
    this._hasSelection = isAffected;
    void this._applyTheme();
  };
  private _hasSelection = false;

  /** The node at a point of the screen. */
  private _nodeAt(clientX: number, clientY: number): string | null {
    if (!this._graph || !this._canvasEl) return null;
    const rect = this._canvasEl.getBoundingClientRect();
    const [x, y] = this._graph.getCanvasByViewport([
      clientX - rect.left,
      clientY - rect.top,
    ]);
    const node = this._graph.getNodeData().find(({ id }) => {
      const [nodeX, nodeY] = this._graph.getElementPosition(id);
      const { size } = this._graph.getElementRenderStyle(id);
      return Math.hypot(x - nodeX, y - nodeY) <= Number(size) / 2;
    });
    return node?.id ?? null;
  }

  private _onClick = (e: MouseEvent): void => {
    const [x, y] = this._pressed ?? [e.clientX, e.clientY];
    if (Math.hypot(e.clientX - x, e.clientY - y) > CLICK_DISTANCE) return;
    const id = this._nodeAt(e.clientX, e.clientY);
    // next to the nodes, a click clears the selection
    selection.toggle(id === null ? null : (this._keys.get(id) ?? null));
  };
  /** Where the pointer was pressed. */
  private _pressed: [number, number] | null = null;

  firstUpdated(): void {
    const payload = this._readData();
    if (!payload) return;

    const data = elementsToGraphData(payload);

    const nodes = data.nodes.map(({ data: datum, id }) => {
      const { name, ref, type } = (datum ?? {}) as NodeDatum;
      return { id, name, ref, type };
    });
    const graph = selection.register(nodes, this._onSelection);
    for (const node of nodes)
      this._keys.set(node.id, selectionKey(node, graph));

    this._tips.clear();
    for (const item of [...data.nodes, ...data.edges]) {
      const tip = (item?.data as { tooltip?: unknown } | undefined)?.tooltip;
      if (tip) this._tips.set(item.id as string, String(tip));
    }

    const options = {
      container: this.renderRoot.querySelector(".canvas") as HTMLElement,
      data,
      animation: false,
      autoResize: false,
      zoomRange: ZOOM_RANGE,
      padding: PAD,
      layout: this._layoutOptions(),
      node: this._nodeOptions(),
      edge: this._edgeOptions(),
      // moving and zooming is handled by this component, see "Moving and zooming"
      behaviors: [],
      plugins: [
        {
          type: "tooltip",
          enable: (e: IElementEvent, items?: ElementDatum[]): boolean =>
            this._tips.has(this._eid(e, items) ?? ""),
          getContent: (e: IElementEvent, items?: ElementDatum[]): string => {
            const tip = this._tips.get(this._eid(e, items) ?? "");
            if (!tip) return "";
            const t = this._theme;
            return (
              `<div style="padding:6px 9px;border-radius:6px;` +
              `font:12px/1.4 'Fira Code',monospace;color:${t.tooltipFill};` +
              `background:${t.tooltipBg};box-shadow:0 1px 6px rgba(0,0,0,.35);` +
              `max-width:240px;white-space:normal;">` +
              escapeHtml(tip) +
              `</div>`
            );
          },
        },
      ],
    } satisfies GraphOptions;

    this._graph = new Graph(options);

    this._graph
      .render()
      .then(async () => {
        await this._fitAndSize();
        this._firstPaintDone = true;
        return;
      })
      .catch((err: unknown) => {
        // Intentional diagnostic — surfaces render failures in the
        // reader's browser console.
        // eslint-disable-next-line no-console
        console.error("[g6-graph] Failed to render graph:", err);
      });

    this._graph.on(GraphEvent.AFTER_TRANSFORM, this._onTransform);
    this._canvasEl = this.renderRoot.querySelector(".canvas") as HTMLElement;
    const active = { passive: false };
    this._canvasEl.addEventListener("wheel", this._onWheel, active);
    this._canvasEl.addEventListener("click", this._onClick);
    this._canvasEl.addEventListener("pointerdown", this._onPointerDown);
    this._canvasEl.addEventListener("pointermove", this._onPointerMove);
    this._canvasEl.addEventListener("pointerup", this._onPointerUp);
    this._canvasEl.addEventListener("pointercancel", this._onPointerUp);
    this._canvasEl.addEventListener("touchstart", this._onTouchStart, active);
    this._canvasEl.addEventListener("touchmove", this._onTouchMove, active);
    this._canvasEl.addEventListener("touchend", this._onTouchEnd);
    this._canvasEl.addEventListener("touchcancel", this._onTouchEnd);

    // Only react to WIDTH changes to avoid feedback loop from our own height writes
    this._ro = new ResizeObserver((entries) => {
      const w =
        entries[0]?.contentBoxSize?.[0]?.inlineSize ?? this.clientWidth ?? 0;
      // height-only change → ignore, except in the full screen view, whose height we do not write
      if (!this._view.fullscreen && Math.abs(w - this._lastWidth) < 1) return;
      this._lastWidth = w;
      this._fitAndSize();
    });
    this._ro.observe(this);
  }

  updated(changed: PropertyValues): void {
    // React to runtime scheme changes (the initial scheme is already baked
    // into the first render via the option builders, so skip until painted).
    if (this._firstPaintDone && changed.has("scheme")) this._applyTheme();
    // React to runtime mode changes the same way: rebuild node/edge specs.
    if (this._firstPaintDone && changed.has("mode")) this._applyTheme();
    // React to runtime layout changes: re-run layout, then refit/resize.
    if (this._firstPaintDone && changed.has("layout")) this._applyLayout();
  }

  /* -------------------------------------------------------------- *
   *  Moving and zooming
   * -------------------------------------------------------------- */

  /** Zooms by a factor around a point of the component, by default its center. */
  zoomView(factor: number, at?: [number, number]): void {
    if (!this._graph) return;
    const zoom = Math.min(
      ZOOM_RANGE[1],
      Math.max(ZOOM_RANGE[0], this._graph.getZoom() * factor),
    );
    const origin = at ?? [this.clientWidth / 2, this.clientHeight / 2];
    void this._graph.zoomTo(zoom, false, origin);
  }

  resetView(): void {
    void this._fit();
  }

  fullscreenChanged(): void {
    // the height was not touched in the full screen view, but the canvas was
    this._appliedH = 0;
    void this.updateComplete.then(() => this._fitAndSize());
  }

  /** Shows the whole graph; this is the view which the reader starts with and can return to. */
  private async _fit(): Promise<void> {
    this._fitting++;
    try {
      await this._graph.fitView({ when: "always", direction: "both" });
      if (this._graph.getZoom() > MAX_FIT_ZOOM) {
        const center: [number, number] = [
          this.clientWidth / 2,
          this.clientHeight / 2,
        ];
        await this._graph.zoomTo(MAX_FIT_ZOOM, false, center);
      }
      const [x, y] = this._graph.getViewportByCanvas([0, 0]);
      this._home = { origin: [x, y], zoom: this._graph.getZoom() };
    } finally {
      this._fitting--;
    }
    this._moveDots();
    this._view.setMoved(false);
  }

  private _onTransform = (): void => {
    this._moveDots();
    if (this._fitting === 0 && this._home) this._view.setMoved(true);
  };

  /** Keeps the dots at their place in the graph. */
  private _moveDots(): void {
    const dots = this.renderRoot.querySelector<HTMLElement>(".dots");
    if (!dots || !this._home || !this._graph) return;
    const [x, y] = this._graph.getViewportByCanvas([0, 0]);
    const scale = this._graph.getZoom() / this._home.zoom;
    // whole steps in both directions, so that the distance to all four edges is the same
    const step = [dots.clientWidth, dots.clientHeight].map(
      (length) => length / Math.max(1, Math.round(length / DOT_STEP)),
    );
    // far away, only every second (fourth, ...) dot is shown
    let skip = 1;
    while (DOT_STEP * scale * skip < DOT_STEP * 0.6) skip *= 2;
    const size = step.map((s) => s * scale * skip);
    const offset = [x, y].map(
      (now, i) =>
        now -
        scale * this._home!.origin[i] +
        (step[i] * scale) / 2 -
        size[i] / 2,
    );
    dots.style.backgroundSize = `${size[0]}px ${size[1]}px`;
    dots.style.backgroundPosition = `${offset[0]}px ${offset[1]}px`;
  }

  private _onWheel = (e: WheelEvent): void => {
    if (!this._view.wheelZooms(e)) return; // scrolls the page
    e.preventDefault();
    const rect = this._canvasEl!.getBoundingClientRect();
    // a mouse wheel sends about 100 per step, a trackpad many small values
    const delta = Math.max(-60, Math.min(60, e.deltaY));
    this.zoomView(Math.exp(-delta / 180), [
      e.clientX - rect.left,
      e.clientY - rect.top,
    ]);
  };

  private _onPointerDown = (e: PointerEvent): void => {
    this._pressed = [e.clientX, e.clientY];
    if (this._drag || e.button !== 0) return;
    // one finger only moves the graph where it does not have to scroll the page
    if (e.pointerType === "touch" && !this._view.fullscreen) return;
    this._drag = { id: e.pointerId, x: e.clientX, y: e.clientY };
    this._canvasEl?.setPointerCapture(e.pointerId);
  };

  private _onPointerMove = (e: PointerEvent): void => {
    if (!this._drag && e.pointerType !== "touch")
      this._canvasEl?.classList.toggle(
        "over-node",
        this._nodeAt(e.clientX, e.clientY) !== null,
      );
    if (this._drag?.id !== e.pointerId || this._pinch) return;
    const { x, y } = this._drag;
    this._drag = { id: e.pointerId, x: e.clientX, y: e.clientY };
    void this._graph?.translateBy([e.clientX - x, e.clientY - y], false);
  };

  private _onPointerUp = (e: PointerEvent): void => {
    if (this._drag?.id === e.pointerId) this._drag = null;
  };

  /** Center and distance of two fingers, in coordinates of the canvas. */
  private _fingers(e: TouchEvent): NonNullable<typeof this._pinch> {
    const [a, b] = [...e.touches];
    const rect = this._canvasEl!.getBoundingClientRect();
    return {
      center: [
        (a.clientX + b.clientX) / 2 - rect.left,
        (a.clientY + b.clientY) / 2 - rect.top,
      ],
      distance: Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY),
    };
  }

  private _onTouchStart = (e: TouchEvent): void => {
    if (e.touches.length !== 2) return;
    e.preventDefault();
    this._drag = null;
    this._pinch = this._fingers(e);
  };

  private _onTouchMove = (e: TouchEvent): void => {
    if (!this._pinch || !this._graph || e.touches.length !== 2) return;
    e.preventDefault();
    const last = this._pinch;
    const next = this._fingers(e);
    this._pinch = next;
    void this._graph.translateBy(
      [next.center[0] - last.center[0], next.center[1] - last.center[1]],
      false,
    );
    if (last.distance > 0)
      this.zoomView(next.distance / last.distance, next.center);
  };

  private _onTouchEnd = (e: TouchEvent): void => {
    if (e.touches.length < 2) this._pinch = null;
  };

  /** Re-skin the graph in place for the current scheme/mode — no relayout. */
  private async _applyTheme(): Promise<void> {
    if (!this._graph) return;
    this._graph.setNode(this._nodeOptions());
    this._graph.setEdge(this._edgeOptions());
    await this._graph.draw(); // re-derives styles; camera/zoom preserved
  }

  /** Swap to the current `layout` variant and re-run layout in place. */
  private async _applyLayout(): Promise<void> {
    if (!this._graph) return;
    this._graph.setLayout(this._layoutOptions());
    await this._graph.layout();
    await this._fitAndSize();
  }

  /* -------------------------------------------------------------- *
   *  Cross-instance height sync
   * -------------------------------------------------------------- */

  /** True when sibling comparison columns are laid out side by side. */
  private _isSideBySide(): boolean {
    // Matches the `md:` breakpoint used by TwoColumn.astro's `flex-col md:flex-row`.
    return (
      typeof window !== "undefined" &&
      window.matchMedia("(min-width: 768px)").matches
    );
  }

  /** Other <g6-graph> instances sharing this element's `.two-column` group. */
  private _groupMembers(): G6Graph[] {
    const group = this.closest(".two-column");
    return group
      ? (Array.from(group.querySelectorAll("g6-graph")) as G6Graph[])
      : [this];
  }

  /**
   * Agree with sibling graphs in the same `.two-column` group on a shared
   * height (the tallest "ideal" height among the group), then have every
   * member refit its content into that height. On narrow viewports (cards
   * stacked, not side by side) each instance just uses its own ideal height.
   *
   * Safe to call repeatedly/concurrently: whichever instance currently has
   * the tallest ideal height wins and re-applies to the whole group, so a
   * late-finishing taller sibling still corrects an already-sized shorter one.
   */
  private async _syncGroupHeight(localIdeal: number): Promise<void> {
    this._idealH = localIdeal;

    if (!this._isSideBySide()) {
      // On mobile the cards stack vertically, each filling its own height.
      // Apply this instance's ideal height, then nudge every sibling in the
      // group to (re-)apply its own ideal height so stale desktop-synced
      // heights don't leave a graph smaller than its card.
      const members = this._groupMembers();
      await Promise.all(
        members.map((m) =>
          m._idealH > 0 ? m._applyHeight(m._idealH) : Promise.resolve(),
        ),
      );
      return;
    }

    const members = this._groupMembers();
    const target = Math.max(...members.map((m) => m._idealH || 0));

    await Promise.all(
      members
        .filter((m) => m._appliedH !== target)
        .map((m) => m._applyHeight(target)),
    );
  }

  /** Apply a (possibly externally-decided) height and refit content into it. */
  private async _applyHeight(h: number): Promise<void> {
    this._appliedH = h;
    this.style.height = `${h}px`;
    if (this._view.fullscreen) return; // applied when it is closed

    if (!this._graph) return; // not initialized yet — it will resync once it is

    const wrapper = this.renderRoot.querySelector(".wrapper") as HTMLElement;
    const containerW = wrapper?.clientWidth ?? this.clientWidth;
    if (!containerW) return;

    this._graph.setSize(containerW, h);

    await new Promise<void>((resolve) =>
      requestAnimationFrame(() => requestAnimationFrame(() => resolve())),
    );

    await this._fit();
  }

  private async _fitAndSize(): Promise<void> {
    if (!this._graph) return;

    if (this._view.fullscreen) {
      this._graph.setSize(this.clientWidth, this.clientHeight);
      await this._fit();
      return;
    }

    this._fitting++;
    try {
      await this._measureAndSize();
    } finally {
      this._fitting--;
    }
  }

  private async _measureAndSize(): Promise<void> {
    const nodes = this._graph.getNodeData();
    if (!nodes?.length) return;

    const wrapper = this.renderRoot.querySelector(".wrapper") as HTMLElement;
    const containerW = wrapper?.clientWidth ?? this.clientWidth;
    if (!containerW) return;

    await this._graph.zoomTo(1, false);
    await this._graph.translateTo([0, 0], false);

    await new Promise<void>((resolve) =>
      requestAnimationFrame(() => resolve()),
    );

    let minX = Infinity,
      minY = Infinity,
      maxX = -Infinity,
      maxY = -Infinity;
    for (const node of nodes) {
      try {
        const b = this._graph.getElementRenderBounds(node.id);
        if (!b) continue;
        if (b.min[0] < minX) minX = b.min[0];
        if (b.min[1] < minY) minY = b.min[1];
        if (b.max[0] > maxX) maxX = b.max[0];
        if (b.max[1] > maxY) maxY = b.max[1];
      } catch {
        /* not yet rendered */
      }
    }
    if (!isFinite(minY) || !isFinite(maxY)) return;

    const contentW = maxX - minX;
    const contentH = maxY - minY;

    const availW = containerW - PAD * 2;
    const zoomFromWidth = contentW > 0 ? Math.min(availW / contentW, 1) : 1;
    const neededH = Math.ceil(contentH * zoomFromWidth) + PAD * 2;

    // Instead of applying neededH directly, reconcile with sibling graphs in
    // the same .two-column group so both sides end up the same height.
    await this._syncGroupHeight(neededH);
  }

  private _eid(e: IElementEvent, items?: ElementDatum[]): string | undefined {
    return (
      (items?.[0]?.id as string | undefined) ??
      (e.target as { id?: string } | undefined)?.id
    );
  }

  _readData(): ElementsPayload | null {
    const script = this.querySelector('script[type="application/json"]');
    let raw = (script ? script.textContent : this.textContent) || "";
    raw = raw.trim();
    raw = raw.replace(/^\{`/, "").replace(/`\}$/, "").trim();
    if (!raw) {
      // Intentional diagnostic — malformed content in the page's own
      // embedded JSON, worth surfacing in the reader's browser console.
      // eslint-disable-next-line no-console
      console.warn("[g6-graph] No JSON data found in element.");
      return null;
    }
    try {
      return JSON.parse(raw) as ElementsPayload;
    } catch (err) {
      // eslint-disable-next-line no-console -- see rationale above
      console.error("[g6-graph] Failed to parse graph JSON data:", err);
      return null;
    }
  }

  disconnectedCallback(): void {
    super.disconnectedCallback();
    this._mql?.removeEventListener("change", this._onSchemeChange);
    this._ro?.disconnect();

    const canvas = this._canvasEl;
    canvas?.removeEventListener("wheel", this._onWheel);
    canvas?.removeEventListener("click", this._onClick);
    canvas?.removeEventListener("pointerdown", this._onPointerDown);
    canvas?.removeEventListener("pointermove", this._onPointerMove);
    canvas?.removeEventListener("pointerup", this._onPointerUp);
    canvas?.removeEventListener("pointercancel", this._onPointerUp);
    canvas?.removeEventListener("touchstart", this._onTouchStart);
    canvas?.removeEventListener("touchmove", this._onTouchMove);
    canvas?.removeEventListener("touchend", this._onTouchEnd);
    canvas?.removeEventListener("touchcancel", this._onTouchEnd);
    this._canvasEl = null;

    selection.unregister(this._onSelection);
    this._graph?.destroy();
  }
}

customElements.define("g6-graph", G6Graph);
