import { type Locator, type Page, expect, test } from "@playwright/test";

// the headless shell, which Playwright uses by default, ignores the flag of playwright.config.ts which makes the site of a
// local run a secure context, without which there is no clipboard
test.use({ channel: "chromium" });

const PAGE = "/getting-started/first-api-requests";
const hint = (page: Page): Locator => page.locator(".hint");

async function hover(target: Locator): Promise<void> {
  await target.evaluate((node) => node.scrollIntoView({ block: "center" }));
  await target.page().waitForTimeout(200); // scrolling closes hints
  await target.hover();
}

test.describe("hints of the code", () => {
  test.beforeEach(async ({ page }) => {
    await page.goto(PAGE);
    await expect(page.locator("html[data-hints]")).toBeAttached();
  });

  test("shows a query in lines, and copies it", async ({ context, page }) => {
    await context.grantPermissions(["clipboard-read", "clipboard-write"]);
    await hover(page.locator('[data-hint*="MATCH"]').first());
    await expect(hint(page)).toContainText("Cypher");
    await hint(page).getByRole("button", { name: "Copy" }).click();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(
      "MATCH path=((:Customer)-[:RUNS]->(:Product))\nRETURN path",
    );
    await page.keyboard.press("Escape");
    await expect(hint(page)).toBeHidden();
  });

  test("explains a status code", async ({ page }) => {
    await hover(page.locator('code[data-hint*="Forbidden"]').first());
    await expect(hint(page)).toContainText("403 Forbidden");
    await page.mouse.move(2, 300);
    await expect(hint(page)).toBeHidden();
  });

  test("links an endpoint, also with the keyboard", async ({ page }) => {
    const target = page.locator('[data-hint*="get-element"]').first();
    await expect(target).toHaveText("$EMBER_NEXUS/$ACME");
    await target.focus();
    await page.keyboard.press("Enter");
    const link = hint(page).getByRole("link", { name: "Get element" });
    await expect(link).toBeFocused();
    await expect(link).toHaveAttribute("href", "/api/get-element");
    await page.keyboard.press("Escape");
    await expect(target).toBeFocused();
  });

  test("does not link the page which is open", async ({ page }) => {
    await page.goto("/api/get-element");
    await expect(
      page.locator('[data-hint*="/api/get-element\\""]'),
    ).toHaveCount(0);
  });
});

test.describe("hints on a touch screen", () => {
  test.use({ hasTouch: true, viewport: { height: 760, width: 390 } });

  test("opens with a tap, and stays on the screen", async ({ page }) => {
    await page.goto(PAGE);
    await expect(page.locator("html[data-hints]")).toBeAttached();
    const target = page.locator('[data-hint*="MATCH"]').first();
    await target.evaluate((node) => node.scrollIntoView({ block: "center" }));
    await page.waitForTimeout(200);
    await target.tap();
    await expect(hint(page)).toBeVisible();
    const box = (await hint(page).boundingBox())!;
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(390);
    await page.locator("h1").first().dispatchEvent("click");
    await expect(hint(page)).toBeHidden();
  });
});

test("a click on an id selects its node on the whole page", async ({
  page,
}) => {
  await page.goto(PAGE);
  const refs = page.locator(
    '[data-node="02IiNr0GQiEnllBjZB4K5zDNwyJURyqlLUm8N"]',
  );
  await expect(refs.first()).toBeAttached({ timeout: 15_000 });
  await refs.filter({ hasText: /^ACME$/ }).click();
  for (const text of ["$ACME", "ACME", /^02Ii/])
    await expect(refs.filter({ hasText: text }).first()).toHaveAttribute(
      "data-selected",
    );
  await expect(page.locator("[data-selected]")).toHaveCount(await refs.count());
  await page.keyboard.press("Escape");
  await expect(page.locator("[data-selected]")).toHaveCount(0);
});
