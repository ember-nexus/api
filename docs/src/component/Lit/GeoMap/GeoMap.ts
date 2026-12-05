// <en-geo-map>: GeoJSON on a VersaTiles "muted" basemap, for the docs. The GeoJSON is the text of a child
// `<script type="application/geo+json">` (written like the JSON of <g6-graph>, see docs/src/data/pages/geo-map.mdx)
// or the `data` property. MapLibre is only loaded when the map scrolls into view (runtime.ts), and every map is
// removed again when it leaves the DOM, because browsers limit the number of WebGL contexts.

import { LitElement, type TemplateResult, css, html, nothing } from "lit";
import type {
  IControl,
  MapGeoJSONFeature,
  MapLayerMouseEvent,
  Map as MapLibreMap,
  StyleSpecification,
} from "maplibre-gl";

import {
  type BBox,
  type FeatureCollection,
  computeBBox,
  normalizeGeoJson,
  parseGeoJson,
} from "./geojson.ts";
import type { Runtime } from "./runtime.ts";

type StyleModule = typeof import("./style.ts");

const DEFAULT_HEIGHT = "360px";
const DEFAULT_MAX_ZOOM = 12;
const DEFAULT_FIT_PADDING = 40;

const FIT_ICON =
  '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3H5a2 2 0 0 0-2 2v3"/><path d="M21 8V5a2 2 0 0 0-2-2h-3"/><path d="M3 16v3a2 2 0 0 0 2 2h3"/><path d="M16 21h3a2 2 0 0 0 2-2v-3"/><circle cx="12" cy="12" r="3"/></svg>';

/** Control which fits the view to all features. */
class FitControl implements IControl {
  private container: HTMLDivElement | null = null;

  constructor(private readonly fit: () => void) {}

  onAdd(): HTMLElement {
    const container = document.createElement("div");
    container.className = "maplibregl-ctrl maplibregl-ctrl-group";
    const button = document.createElement("button");
    button.type = "button";
    button.className = "en-geo-fit";
    button.title = "Zoom to all features";
    button.setAttribute("aria-label", "Zoom to all features");
    button.innerHTML = FIT_ICON;
    button.addEventListener("click", this.fit);
    container.append(button);
    this.container = container;
    return container;
  }

  onRemove(): void {
    this.container?.remove();
    this.container = null;
  }
}

function formatValue(value: unknown): string {
  if (value === null || value === undefined) return "";
  if (typeof value === "object") return JSON.stringify(value);
  return String(value);
}

/** A table of the properties of a feature; built from DOM nodes, so that property values can not inject HTML. */
function propertiesTable(feature: MapGeoJSONFeature): HTMLElement {
  const table = document.createElement("table");
  table.className = "en-geo-properties";
  const entries = Object.entries(feature.properties ?? {}).filter(
    ([key]) => key !== "hl",
  );
  for (const [key, value] of entries) {
    const row = table.insertRow();
    const th = document.createElement("th");
    th.textContent = key;
    row.append(th);
    row.insertCell().textContent = formatValue(value);
  }
  if (entries.length === 0)
    table.insertRow().insertCell().textContent = "(no properties)";
  return table;
}

export class GeoMap extends LitElement {
  static styles = css`
    :host {
      display: block;
      position: relative;
      margin-block: 1rem;
      border-radius: 0.75rem;
      overflow: hidden;
      border: 1px solid var(--c-hairline, rgba(127, 127, 127, 0.3));
      background: var(--c-geo-map-bg, #e9eaec);
    }
    @media (prefers-color-scheme: dark) {
      :host {
        background: var(--c-geo-map-bg, #1b1d21);
      }
    }
    .map {
      position: absolute;
      inset: 0;
    }
    .error {
      position: absolute;
      inset: auto 0.75rem 0.75rem 0.75rem;
      padding: 0.5rem 0.75rem;
      border-radius: 0.5rem;
      font:
        0.875rem/1.4 system-ui,
        sans-serif;
      color: #7f1d1d;
      background: #fee2e2;
      border: 1px solid #fca5a5;
    }
    @media (prefers-color-scheme: dark) {
      .error {
        color: #fecaca;
        background: #450a0a;
        border-color: #7f1d1d;
      }
    }
    .en-geo-fit {
      display: flex;
      align-items: center;
      justify-content: center;
      color: #333;
    }
    /* MapLibre's controls and popups are light only; the popup text would inherit the light text color of the page */
    .maplibregl-popup-content {
      color: #1f2937;
    }
    @media (prefers-color-scheme: dark) {
      .maplibregl-ctrl-group {
        background: #1f2329;
        box-shadow: 0 0 0 1px rgba(255, 255, 255, 0.15);
      }
      .maplibregl-ctrl-group button + button {
        border-top-color: #3a3f47;
      }
      .maplibregl-ctrl-group button:not(:disabled):hover {
        background-color: rgba(255, 255, 255, 0.08);
      }
      .maplibregl-ctrl button .maplibregl-ctrl-icon,
      .maplibregl-ctrl-attrib-button {
        filter: invert(1);
      }
      .en-geo-fit {
        color: #e5e7eb;
      }
      .maplibregl-ctrl.maplibregl-ctrl-attrib,
      .maplibregl-ctrl-attrib.maplibregl-compact {
        background-color: rgba(31, 35, 41, 0.85);
        color: #d1d5db;
      }
      .maplibregl-ctrl-attrib a {
        color: #d1d5db;
      }
      .maplibregl-popup-content {
        background: #1f2329;
        color: #e5e7eb;
        box-shadow: 0 1px 4px rgba(0, 0, 0, 0.6);
      }
      .maplibregl-popup-close-button {
        color: #e5e7eb;
      }
      .maplibregl-popup-anchor-top .maplibregl-popup-tip,
      .maplibregl-popup-anchor-top-left .maplibregl-popup-tip,
      .maplibregl-popup-anchor-top-right .maplibregl-popup-tip {
        border-bottom-color: #1f2329;
      }
      .maplibregl-popup-anchor-bottom .maplibregl-popup-tip,
      .maplibregl-popup-anchor-bottom-left .maplibregl-popup-tip,
      .maplibregl-popup-anchor-bottom-right .maplibregl-popup-tip {
        border-top-color: #1f2329;
      }
      .maplibregl-popup-anchor-left .maplibregl-popup-tip {
        border-right-color: #1f2329;
      }
      .maplibregl-popup-anchor-right .maplibregl-popup-tip {
        border-left-color: #1f2329;
      }
    }
    .en-geo-properties {
      border-collapse: collapse;
      font:
        0.8125rem/1.4 system-ui,
        sans-serif;
    }
    .en-geo-properties th {
      text-align: left;
      padding-right: 0.75rem;
      font-weight: 600;
      vertical-align: top;
    }
  `;

  static properties = {
    height: { type: String },
    maxZoom: { type: Number, attribute: "max-zoom" },
    fitPadding: { type: Number, attribute: "fit-padding" },
    popups: { type: Boolean },
    interactive: { type: String },
    error: { state: true },
  };

  /** CSS height of the map. */
  declare height: string;
  /** Highest zoom level when fitting the view to the data, so that a single point is not shown at street level. */
  declare maxZoom: number;
  /** Padding around the data when fitting the view to it, in pixels. */
  declare fitPadding: number;
  /** Show the properties of a feature in a popup when it is clicked. */
  declare popups: boolean;
  /** `"false"`: a static map, without controls and interactions. */
  declare interactive: string;
  declare error: string | null;

  private collection: FeatureCollection | null = null;
  private bbox: BBox | null = null;
  private runtime: Runtime | null = null;
  private styleModule: StyleModule | null = null;
  private mapInstance: MapLibreMap | null = null;
  private intersection: IntersectionObserver | null = null;
  private resize: ResizeObserver | null = null;
  private media: MediaQueryList | null = null;
  private stopOfflineListener: (() => void) | null = null;
  private dataOverride: unknown = undefined;

  constructor() {
    super();
    this.height = DEFAULT_HEIGHT;
    this.maxZoom = DEFAULT_MAX_ZOOM;
    this.fitPadding = DEFAULT_FIT_PADDING;
    this.popups = false;
    this.interactive = "true";
    this.error = null;
  }

  /** The GeoJSON (geometry, Feature or FeatureCollection), instead of a child script element. */
  set data(value: unknown) {
    this.dataOverride = value;
    this.loadData();
    if (this.mapInstance && this.collection) {
      const source = this.mapInstance.getSource(
        this.styleModule!.DATA_SOURCE,
      ) as { setData(data: unknown): void } | undefined;
      source?.setData(this.collection);
      this.fit(false);
    }
  }

  get data(): FeatureCollection | null {
    return this.collection;
  }

  /** The MapLibre map, once it was created (for tests). */
  get map(): MapLibreMap | null {
    return this.mapInstance;
  }

  private get isInteractive(): boolean {
    return this.interactive !== "false";
  }

  render(): TemplateResult {
    return html`<div class="map" part="map"></div>
      ${this.error ? html`<div class="error" role="alert">${this.error}</div>` : nothing}`;
  }

  updated(): void {
    this.style.height = this.height || DEFAULT_HEIGHT;
  }

  connectedCallback(): void {
    super.connectedCallback();
    this.dataset.state = "pending";
    this.loadData();
    if (!this.collection) return;
    this.intersection = new IntersectionObserver(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          this.intersection?.disconnect();
          this.intersection = null;
          void this.init();
        }
      },
      { rootMargin: "200px" },
    );
    this.intersection.observe(this);
  }

  disconnectedCallback(): void {
    super.disconnectedCallback();
    this.intersection?.disconnect();
    this.intersection = null;
    this.resize?.disconnect();
    this.resize = null;
    this.media?.removeEventListener("change", this.restyle);
    this.media = null;
    this.stopOfflineListener?.();
    this.stopOfflineListener = null;
    this.mapInstance?.remove();
    this.mapInstance = null;
  }

  private loadData(): void {
    try {
      if (this.dataOverride !== undefined) {
        this.collection = normalizeGeoJson(this.dataOverride);
      } else {
        const script = this.querySelector(
          'script[type="application/geo+json"]',
        );
        if (!script)
          throw new Error(
            'The map needs a <script type="application/geo+json"> with GeoJSON.',
          );
        this.collection = parseGeoJson(script.textContent ?? "");
      }
      this.bbox = computeBBox(this.collection);
      this.error = null;
    } catch (error) {
      this.collection = null;
      this.bbox = null;
      this.error = (error as Error).message;
      this.dataset.state = "error";
    }
  }

  private scheme(): "light" | "dark" {
    return this.styleModule!.prefersDark() ? "dark" : "light";
  }

  private buildStyle(previous?: StyleSpecification): StyleSpecification {
    const { basemapStyle, readDataColors, withData, DATA_SOURCE } =
      this.styleModule!;
    const { metadata, source } = this.runtime!;
    const scheme = this.scheme();
    const data = previous?.sources[DATA_SOURCE] ?? {
      type: "geojson" as const,
      data: this.collection!,
    };
    return withData(
      basemapStyle(scheme, metadata, source.maxZoom),
      data,
      readDataColors(this, scheme),
    );
  }

  /** Switches the basemap (theme change, tile server offline) and keeps the data source and layers. */
  private restyle = (): void => {
    if (!this.mapInstance) return;
    const next = this.buildStyle();
    this.mapInstance.setStyle(next, {
      transformStyle: (previous) => this.buildStyle(previous ?? undefined),
    });
  };

  /** Fits the view to all features. */
  fit(animate = true): void {
    if (!this.mapInstance || !this.bbox) return;
    const [west, south, east, north] = this.bbox;
    this.mapInstance.fitBounds(
      [
        [west, south],
        [east, north],
      ],
      { padding: this.fitPadding, maxZoom: this.maxZoom, animate },
    );
  }

  private async init(): Promise<void> {
    const container = this.renderRoot.querySelector<HTMLElement>(".map");
    if (!container || !this.collection) return;
    this.dataset.state = "loading";
    try {
      const [runtimeModule, styleModule] = await Promise.all([
        import("./runtime.ts"),
        import("./style.ts"),
      ]);
      this.runtime = await runtimeModule.loadRuntime();
      this.styleModule = styleModule;
    } catch (error) {
      this.error = `The map could not be loaded: ${(error as Error).message}`;
      this.dataset.state = "error";
      return;
    }
    if (!this.isConnected) return;

    const { maplibregl, css: maplibreCss, source } = this.runtime;
    if (!this.renderRoot.querySelector("style[data-maplibre]")) {
      const style = document.createElement("style");
      style.dataset.maplibre = "";
      style.textContent = maplibreCss;
      this.renderRoot.prepend(style);
    }

    const interactive = this.isInteractive;
    let map: MapLibreMap;
    try {
      map = new maplibregl.Map({
        container,
        style: this.buildStyle(),
        center: [0, 20],
        zoom: 0,
        interactive,
        dragRotate: false,
        pitchWithRotate: false,
        touchPitch: false,
        boxZoom: false,
        keyboard: false,
        cooperativeGestures: interactive,
        maxPitch: 0,
        attributionControl: { compact: true },
      });
    } catch (error) {
      this.error = `The map can not be shown, WebGL is probably not available: ${(error as Error).message}`;
      this.dataset.state = "error";
      return;
    }
    this.mapInstance = map;
    this.fit(false);

    if (interactive) {
      map.touchZoomRotate.disableRotation();
      map.addControl(
        new maplibregl.NavigationControl({ showCompass: false }),
        "top-right",
      );
      map.addControl(new FitControl(() => this.fit()), "top-right");
    }
    if (this.popups) this.enablePopups(map);

    map.on("error", (event) => {
      // tiles which are not available offline: the style switches to the bundled zoom levels (restyle)
      const message = String((event.error as Error | undefined)?.message ?? "");
      if (/not available offline|abort/i.test(message)) return;
      // MapLibre logs errors itself only without an error listener; keep that for all other errors
      // eslint-disable-next-line no-console
      console.error(event.error);
    });
    map.once("load", () => {
      this.dataset.state = "ready";
    });

    this.media = window.matchMedia("(prefers-color-scheme: dark)");
    this.media.addEventListener("change", this.restyle);
    this.stopOfflineListener = source.onOffline(this.restyle);

    this.resize = new ResizeObserver(() => map.resize());
    this.resize.observe(this);
  }

  private enablePopups(map: MapLibreMap): void {
    const { maplibregl } = this.runtime!;
    const { DATA_LAYER_PREFIX } = this.styleModule!;
    const layers = ["fill", "line", "point"].map(
      (name) => `${DATA_LAYER_PREFIX}${name}`,
    );
    const show = (event: MapLayerMouseEvent): void => {
      const feature = event.features?.[0];
      if (!feature) return;
      new maplibregl.Popup({ closeButton: true, maxWidth: "320px" })
        .setLngLat(event.lngLat)
        .setDOMContent(propertiesTable(feature))
        .addTo(map);
    };
    for (const layer of layers) {
      map.on("click", layer, show);
      map.on(
        "mouseenter",
        layer,
        () => (map.getCanvas().style.cursor = "pointer"),
      );
      map.on("mouseleave", layer, () => (map.getCanvas().style.cursor = ""));
    }
  }
}

if (!customElements.get("en-geo-map"))
  customElements.define("en-geo-map", GeoMap);

declare global {
  interface HTMLElementTagNameMap {
    "en-geo-map": GeoMap;
  }
}
