import type { Hint } from "../util/hints.ts";

const OPEN_DELAY = 250; // the pointer rests on the code, it does not just pass by
const CLOSE_DELAY = 200; // enough time to move into the hint
const GAP = 8;
const FOCUSABLE = "a[href], button";

let popover: HTMLElement | null = null;
let trigger: HTMLElement | null = null;
let timer = 0;
/** Where the code was when its hint was opened. */
let openedAt = 0;

function element<K extends keyof HTMLElementTagNameMap>(
  tag: K,
  className: string,
  text = "",
): HTMLElementTagNameMap[K] {
  const node = document.createElement(tag);
  node.className = className;
  node.textContent = text;
  return node;
}

/** The page which the hint leads to is the one the reader already has. */
const isCurrentPage = (href: string): boolean =>
  location.pathname.replace(/\/$/, "") === href;

function link(href: string, text: string): HTMLAnchorElement {
  // the last word and the icon stay together, as in the links of the text (linkAugmentation.ts)
  const words = text.split(" ");
  const last = element("span", "link-icon-wrap", words.pop());
  last.insertAdjacentHTML(
    "beforeend",
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="link-icon" aria-hidden="true"><path d="M5 12h14M12 5l7 7-7 7"/></svg>',
  );
  const node = element("a", "hint-link");
  node.append(...words.map((word) => `${word} `), last);
  node.href = href;
  return node;
}

function copyButton(code: string): HTMLButtonElement {
  const button = element("button", "hint-copy", "Copy");
  button.type = "button";
  button.addEventListener("click", () => {
    navigator.clipboard
      .writeText(code)
      .then(() => {
        button.textContent = "Copied";
        setTimeout(() => (button.textContent = "Copy"), 1500);
        return;
      })
      .catch(() => (button.textContent = "Not copied"));
  });
  return button;
}

function content(hint: Hint): (HTMLElement | string)[] | null {
  const head = element("div", "hint-head");
  switch (hint.type) {
    case "code": {
      const code = element("div", "hint-code expressive-code");
      code.innerHTML = hint.html; // made by the build, see embeddedLanguages.ts
      code.translate = false;
      head.append(
        element("span", "hint-label", hint.label),
        copyButton(hint.code),
      );
      return [head, code];
    }
    case "endpoint": {
      if (isCurrentPage(hint.href)) return null;
      // the same markup as in the text (httpMethodAugmentation.ts)
      const method = element("span", "", hint.method);
      method.dataset.method = hint.method;
      const code = element("code", "");
      code.append(method, ` ${hint.url}`);
      head.append(code);
      return [head, link(hint.href, hint.name)];
    }
    case "status": {
      head.append(
        element("strong", "hint-status", `${hint.status} ${hint.name}`),
      );
      const text = element("p", "", hint.text);
      return hint.href && !isCurrentPage(hint.href)
        ? [head, text, link(hint.href, "About this error")]
        : [head, text];
    }
  }
}

export function closeHint(): void {
  clearTimeout(timer);
  trigger?.removeAttribute("data-hint-open");
  if (trigger?.hasAttribute("aria-expanded"))
    trigger.setAttribute("aria-expanded", "false");
  trigger = null;
  popover?.hidePopover();
}

/** Below the code, or above it where there is more space. */
function place(target: HTMLElement, point?: { x: number; y: number }): void {
  if (!popover) return;
  const rects = [...target.getClientRects()];
  // code can be wrapped: the line which the reader points at
  const rect =
    rects.find(
      (r) => point && point.y >= r.top - 2 && point.y <= r.bottom + 2,
    ) ?? target.getBoundingClientRect();
  const { offsetHeight: height, offsetWidth: width } = popover;
  // long lines are scrolled inside of their block, only its visible part counts
  const block = target.closest("pre")?.getBoundingClientRect();
  const left = Math.max(
    GAP,
    Math.min(
      Math.max(rect.left, block ? block.left + GAP : 0),
      document.documentElement.clientWidth - width - GAP,
    ),
  );
  const below = innerHeight - rect.bottom - GAP;
  const top =
    below >= height + GAP || below > rect.top
      ? rect.bottom + GAP
      : rect.top - GAP - height;
  popover.style.left = `${left}px`;
  popover.style.top = `${Math.max(GAP, top)}px`;
}

function closeLater(event?: PointerEvent): void {
  if (event?.pointerType === "touch") return;
  clearTimeout(timer);
  timer = window.setTimeout(() => {
    if (!popover?.contains(document.activeElement)) closeHint();
  }, CLOSE_DELAY);
}

function openHint(
  target: HTMLElement,
  point?: { x: number; y: number },
): boolean {
  clearTimeout(timer);
  if (trigger === target) return true;
  closeHint();
  const nodes = content(JSON.parse(target.dataset.hint!) as Hint);
  if (!nodes) return false;
  if (!popover?.isConnected) {
    popover = element("div", "hint");
    popover.popover = "manual";
    popover.addEventListener("pointerenter", () => clearTimeout(timer));
    popover.addEventListener("pointerleave", closeLater);
    document.body.append(popover);
  }
  popover.replaceChildren(...nodes);
  trigger = target;
  target.setAttribute("data-hint-open", "");
  if (target.hasAttribute("aria-expanded"))
    target.setAttribute("aria-expanded", "true");
  openedAt = target.getBoundingClientRect().top;
  popover.showPopover();
  place(target, point);
  return true;
}

const hintOf = (event: Event): HTMLElement | null =>
  event.target instanceof Element
    ? event.target.closest<HTMLElement>("[data-hint]")
    : null;

function listen(): void {
  document.addEventListener("pointerover", (event) => {
    if (event.pointerType === "touch") return;
    const target = hintOf(event);
    if (!target) return;
    clearTimeout(timer);
    if (event.buttons > 0) return; // selects text
    timer = window.setTimeout(
      () => openHint(target, { x: event.clientX, y: event.clientY }),
      OPEN_DELAY,
    );
  });
  document.addEventListener("pointerout", (event) => {
    if (event.pointerType === "touch") return;
    const target = hintOf(event);
    if (target && !target.contains(event.relatedTarget as Node | null))
      closeLater();
  });
  // a finger can not hover: a tap opens the hint, a tap next to it closes it
  document.addEventListener("click", (event) => {
    if (event.target instanceof Node && popover?.contains(event.target)) return;
    const target = hintOf(event);
    const isOpen = target !== null && target === trigger;
    if ((event as PointerEvent).pointerType !== "touch") {
      if (!target) closeHint();
    } else if (target && !isOpen)
      openHint(target, { x: event.clientX, y: event.clientY });
    else closeHint();
  });
  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && trigger) {
      const last = trigger;
      const hadFocus = popover?.contains(document.activeElement);
      closeHint();
      if (hadFocus) last.focus();
      return;
    }
    const target = hintOf(event);
    if (!target || target !== document.activeElement) return;
    if (event.key !== "Enter" && event.key !== " ") return;
    event.preventDefault();
    if (openHint(target))
      popover?.querySelector<HTMLElement>(FOCUSABLE)?.focus();
  });
  document.addEventListener("focusout", (event) => {
    if (
      popover?.contains(event.target as Node) &&
      event.relatedTarget instanceof Node &&
      !popover.contains(event.relatedTarget)
    )
      closeHint();
  });
  document.addEventListener(
    "scroll",
    () => {
      if (!trigger) return;
      const { top } = trigger.getBoundingClientRect();
      // the event of a scroll before the hint was opened can come late
      if (Math.abs(top - openedAt) <= 4) return;
      // who reads the hint with the keyboard did not scroll: the page moved, e.g. because a graph was loaded
      if (popover?.contains(document.activeElement)) {
        openedAt = top;
        place(trigger);
      } else closeHint();
    },
    { capture: true, passive: true },
  );
}

/** Shows the hints of the code (`data-hint`) on hover, tap, and with the keyboard. */
export function initHints(): void {
  if (!("popover" in HTMLElement.prototype)) return;
  for (const node of document.querySelectorAll<HTMLElement>("[data-hint]")) {
    const { href, type } = JSON.parse(node.dataset.hint!) as Hint & {
      href?: string;
    };
    if (type === "endpoint" && href && isCurrentPage(href)) {
      node.removeAttribute("data-hint");
      continue;
    }
    // a status code is only explained, everything else offers something to click
    if (type === "status") continue;
    node.tabIndex = 0;
    node.role = "button";
    node.ariaExpanded = "false";
  }
  if (document.documentElement.dataset.hints) return;
  document.documentElement.dataset.hints = "ready";
  listen();
}
