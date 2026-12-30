// Shared by <g6-graph> and <en-geo-map>, so that both look and behave the same: the buttons in the top right corner,
// the full screen view, and the hint which explains how to zoom.
//
// Rules of interaction: scrolling the page over a graph or map scrolls the page. Zooming needs Ctrl/Cmd and the wheel,
// or two fingers. In the full screen view there is nothing to scroll, so the wheel and one finger are enough.

import {
  type ReactiveController,
  type ReactiveControllerHost,
  type TemplateResult,
  css,
  html,
  nothing,
  svg,
} from "lit";

const HINT_DURATION_MS = 1600;
/** Wheel events with a longer pause between them belong to different gestures. */
const WHEEL_GESTURE_PAUSE_MS = 250;
/** A finger has to move this far sideways, before the hint is shown. */
const SWIPE_THRESHOLD_PX = 24;

export const viewControlStyles = css`
  :host([data-fullscreen]) {
    position: fixed !important;
    inset: 0 !important;
    z-index: 1000;
    width: 100vw !important;
    height: 100vh !important;
    height: 100dvh !important;
    max-width: none !important;
    margin: 0 !important;
    border: 0 !important;
    border-radius: 0 !important;
  }
  .view-controls {
    position: absolute;
    top: 0.5rem;
    right: 0.5rem;
    z-index: 2;
    display: flex;
    gap: 0.25rem;
  }
  .view-controls button {
    display: grid;
    place-items: center;
    width: 1.75rem;
    height: 1.75rem;
    padding: 0;
    border: 1px solid var(--c-hairline, #e3e3e0);
    border-radius: 0.25rem;
    color: #71717a; /* zinc-500 */
    background: var(--c-surface, #ffffff);
    cursor: pointer;
    transition:
      color 0.15s ease,
      border-color 0.15s ease;
  }
  .view-controls button:hover {
    color: #18181b;
    border-color: #a1a1aa;
  }
  .view-controls button:focus-visible {
    outline: 2px solid var(--c-focus, #f97316);
    outline-offset: 2px;
  }
  .view-controls svg {
    width: 1rem;
    height: 1rem;
    fill: none;
    stroke: currentColor;
    stroke-width: 2;
    stroke-linecap: round;
    stroke-linejoin: round;
  }
  .view-hint {
    position: absolute;
    left: 50%;
    bottom: 0.75rem;
    z-index: 2;
    max-width: calc(100% - 1.5rem);
    padding: 0.25rem 0.625rem;
    border-radius: 0.25rem;
    font:
      0.8125rem/1.4 Inter,
      system-ui,
      sans-serif;
    white-space: nowrap;
    color: #ffffff;
    background: rgba(24, 24, 27, 0.85);
    opacity: 0;
    transform: translateX(-50%);
    transition: opacity 0.2s ease;
    pointer-events: none;
  }
  .view-hint.visible {
    opacity: 1;
  }
  /* With a mouse, the buttons only appear when they can be used. Touch screens have no hover, they always show them. */
  @media (hover: hover) {
    :host(:not([data-fullscreen])) .view-controls {
      opacity: 0;
      transition: opacity 0.15s ease;
    }
    :host(:hover) .view-controls,
    :host .view-controls:has(:focus-visible) {
      opacity: 1;
    }
  }
  /* larger targets for fingers */
  @media (pointer: coarse) {
    .view-controls button {
      width: 2.5rem;
      height: 2.5rem;
    }
  }
  @media (prefers-color-scheme: dark) {
    .view-controls button {
      color: #a1a1aa;
      border-color: #3f3f46;
      background: #18181b;
    }
    .view-controls button:hover {
      color: #f4f4f5;
      border-color: #71717a;
    }
    .view-hint {
      color: #18181b;
      background: rgba(244, 244, 245, 0.9);
    }
  }
  @media (prefers-reduced-motion: reduce) {
    .view-controls,
    .view-controls button,
    .view-hint {
      transition: none !important;
    }
  }
  @media print {
    .view-controls,
    .view-hint {
      display: none;
    }
  }
`;

const ICONS = {
  close: svg`<path d="M8 3v3a2 2 0 0 1-2 2H3"/><path d="M21 8h-3a2 2 0 0 1-2-2V3"/><path d="M3 16h3a2 2 0 0 1 2 2v3"/><path d="M16 21v-3a2 2 0 0 1 2-2h3"/>`,
  open: svg`<path d="M8 3H5a2 2 0 0 0-2 2v3"/><path d="M21 8V5a2 2 0 0 0-2-2h-3"/><path d="M3 16v3a2 2 0 0 0 2 2h3"/><path d="M16 21h3a2 2 0 0 0 2-2v-3"/>`,
  reset: svg`<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>`,
  zoomIn: svg`<path d="M5 12h14"/><path d="M12 5v14"/>`,
  zoomOut: svg`<path d="M5 12h14"/>`,
};

export interface ViewHost extends ReactiveControllerHost, HTMLElement {
  /** Zooms by a factor, e.g. `1.4`, around the center. */
  zoomView(factor: number): void;
  /** Moves the view back to where it started. */
  resetView(): void;
  /** The size of the component changed, because the full screen view was opened or closed. */
  fullscreenChanged(): void;
}

/** What is moved, for the hint: "Use two fingers to move the graph". */
type Subject = "graph" | "map";

export class ViewController implements ReactiveController {
  /** The full screen view is open. */
  fullscreen = false;
  /** The reader moved or zoomed the view, so that there is something to reset. */
  moved = false;

  private hint = "";
  private hintVisible = false;
  private hintTimer: ReturnType<typeof setTimeout> | undefined;
  private lastWheel = 0;
  private touchStart: { x: number; y: number } | null = null;
  private scrollY = 0;

  constructor(
    private readonly host: ViewHost,
    private readonly subject: Subject,
  ) {
    host.addController(this);
  }

  hostConnected(): void {
    document.addEventListener("fullscreenchange", this.onNativeChange);
    document.addEventListener("keydown", this.onKeydown);
    window.addEventListener("wheel", this.onAnyWheel, {
      capture: true,
      passive: true,
    });
    this.host.addEventListener("touchstart", this.onTouchStart, {
      passive: true,
    });
    this.host.addEventListener("touchmove", this.onTouchMove, {
      passive: true,
    });
  }

  hostDisconnected(): void {
    if (this.fullscreen) this.setFullscreen(false);
    clearTimeout(this.hintTimer);
    document.removeEventListener("fullscreenchange", this.onNativeChange);
    document.removeEventListener("keydown", this.onKeydown);
    window.removeEventListener("wheel", this.onAnyWheel, { capture: true });
    this.host.removeEventListener("touchstart", this.onTouchStart);
    this.host.removeEventListener("touchmove", this.onTouchMove);
  }

  setMoved(moved: boolean): void {
    if (this.moved === moved) return;
    this.moved = moved;
    this.host.requestUpdate();
  }

  /** Whether a wheel event zooms; without Ctrl/Cmd (a pinch on a trackpad has it, too) it belongs to the page. */
  wheelZooms(event: WheelEvent): boolean {
    return this.fullscreen || event.ctrlKey || event.metaKey;
  }

  /* ---------------------------------------------------------------- *
   *  Full screen
   * ---------------------------------------------------------------- */

  toggleFullscreen = async (): Promise<void> => {
    if (this.fullscreen) {
      if (document.fullscreenElement) await document.exitFullscreen();
      else this.setFullscreen(false);
      return;
    }
    this.scrollY = window.scrollY;
    // Safari on the iPhone has no full screen for elements, and an embedding page can forbid it. The component then
    // fills the window instead, see `:host([data-fullscreen])`.
    try {
      if (!document.fullscreenEnabled) throw new Error("not available");
      await this.host.requestFullscreen();
    } catch {
      this.setFullscreen(true);
    }
  };

  private onNativeChange = (): void => {
    const active = document.fullscreenElement === this.host;
    if (active !== this.fullscreen) this.setFullscreen(active);
  };

  private onKeydown = (event: KeyboardEvent): void => {
    // the browser closes its own full screen view itself
    if (
      event.key === "Escape" &&
      this.fullscreen &&
      !document.fullscreenElement
    )
      this.setFullscreen(false);
  };

  private setFullscreen(active: boolean): void {
    this.fullscreen = active;
    this.host.toggleAttribute("data-fullscreen", active);
    document.documentElement.style.overflow = active ? "hidden" : "";
    this.hintVisible = false;
    this.host.requestUpdate();
    this.host.fullscreenChanged();
    // the page is shorter without the component, which can move the scroll position
    if (!active) window.scrollTo({ behavior: "instant", top: this.scrollY });
  }

  /* ---------------------------------------------------------------- *
   *  Hint
   * ---------------------------------------------------------------- */

  /** Only a gesture which starts on the component gets the hint, not a page which scrolls past below the pointer. */
  private onAnyWheel = (event: WheelEvent): void => {
    const starts = event.timeStamp - this.lastWheel > WHEEL_GESTURE_PAUSE_MS;
    this.lastWheel = event.timeStamp;
    if (this.wheelZooms(event)) {
      if (this.hintVisible) this.hideHint();
      return;
    }
    if (!starts) return;
    if (!event.composedPath().includes(this.host)) return;
    const mac = /Mac/i.test(navigator.userAgent);
    this.showHint(`${mac ? "⌘" : "Ctrl"} + scroll to zoom`);
  };

  private onTouchStart = (event: TouchEvent): void => {
    const [touch] = event.touches;
    this.touchStart =
      event.touches.length === 1
        ? { x: touch.clientX, y: touch.clientY }
        : null;
  };

  /** One finger scrolls the page. A swipe to the side can't, so it was meant for the component. */
  private onTouchMove = (event: TouchEvent): void => {
    if (!this.touchStart || this.fullscreen || event.touches.length !== 1)
      return;
    const dx = Math.abs(event.touches[0].clientX - this.touchStart.x);
    const dy = Math.abs(event.touches[0].clientY - this.touchStart.y);
    if (dx < SWIPE_THRESHOLD_PX || dx < 2 * dy) return;
    this.touchStart = null;
    this.showHint(`Use two fingers to move the ${this.subject}`);
  };

  private showHint(text: string): void {
    this.hint = text;
    this.hintVisible = true;
    this.host.requestUpdate();
    clearTimeout(this.hintTimer);
    this.hintTimer = setTimeout(this.hideHint, HINT_DURATION_MS);
  }

  private hideHint = (): void => {
    this.hintVisible = false;
    this.host.requestUpdate();
  };

  /* ---------------------------------------------------------------- *
   *  Rendering
   * ---------------------------------------------------------------- */

  /** `zoom`: always show the zoom buttons, not only in the full screen view. */
  render({ zoom = false } = {}): TemplateResult {
    const button = (
      name: string,
      label: string,
      icon: TemplateResult,
      onClick: () => void,
    ): TemplateResult =>
      html`<button
        type="button"
        class="view-${name}"
        title=${label}
        aria-label=${label}
        @click=${onClick}
      >
        <svg viewBox="0 0 24 24" aria-hidden="true">${icon}</svg>
      </button>`;
    return html`<div class="view-controls" part="controls">
        ${
          this.moved
            ? button("reset", "Reset view", ICONS.reset, () =>
                this.host.resetView(),
              )
            : nothing
        }
        ${
          zoom || this.fullscreen
            ? html`${button("zoom-out", "Zoom out", ICONS.zoomOut, () =>
                this.host.zoomView(1 / 1.4),
              )}${button("zoom-in", "Zoom in", ICONS.zoomIn, () =>
                this.host.zoomView(1.4),
              )}`
            : nothing
        }
        ${button(
          "fullscreen",
          this.fullscreen ? "Close full screen" : "Full screen",
          this.fullscreen ? ICONS.close : ICONS.open,
          this.toggleFullscreen,
        )}
      </div>
      <div class="view-hint ${this.hintVisible ? "visible" : ""}">
        ${this.hint}
      </div>`;
  }
}
