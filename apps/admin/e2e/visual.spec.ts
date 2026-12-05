import { test, expect, LOGIN_REDIRECT_TIMEOUT_MS, type Page } from "./fixtures";

const TOKEN = "eyJhbGciOiJub25lIn0.eyJleHAiOjk5OTk5OTk5OTl9.signature";

// Same mocked-login pattern as admin-journey.spec.ts. The old spec ran
// unauthenticated, so it screenshotted the LOGIN page (not parity/finance)
// and its <main> never stabilised inside the 5s default timeout.
async function mockLogin(page: Page) {
  // Pre-mark every tour this spec can hit as seen. PageTourAutoStart fires
  // 800ms after each pathname change on a fresh profile, and the overlay
  // (Step 1 of 3 / Navigation) otherwise lands mid-screenshot and ruins
  // the pixel comparison — it cost the finance baseline 66% of pixels.
  await page.addInitScript(() => {
    for (const id of ["admin-welcome", "admin-page-parity", "admin-page-finance"]) {
      try { localStorage.setItem(`siro-tour-seen-${id}`, "1"); } catch { /* private mode: tour simply won't auto-start */ }
    }
  });
  await page.route("**/api/admin/auth/login", async (route) => {
    await route.fulfill({ json: { success: true, data: { user: { id: 1, email: "admin@example.test", role: "admin" }, token: TOKEN, refresh_token: TOKEN } } });
  });
  await page.route("**/api/auth/me", async (route) => {
    await route.fulfill({ json: { success: true, data: { id: 1, email: "admin@example.test", role: "admin" } } });
  });
  await page.route("**/api/auth/refresh", async (route) => {
    await route.fulfill({ json: { success: true, data: { token: TOKEN, refresh_token: TOKEN } } });
  });
  await page.goto("/admin/login");
  await page.getByLabel(/email/i).fill("admin@example.test");
  await page.getByRole("textbox", { name: /password/i }).fill("password123");
  await page.getByRole("button", { name: "Login" }).click();
  await expect(page).toHaveURL(/\/admin\/?$/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
}

// Navigate client-side through the sidebar instead of page.goto: a full
// reload re-runs SSR, and the async session restore can beat hydration,
// which intermittently logs a React hydration-mismatch console error
// (the fixtures fail any test with console output). Client-side nav has
// no SSR round-trip, so the race cannot fire. Verified: the old goto
// version failed this way once in a full-suite run while passing 4/4
// standalone runs; the nav version is deterministic.
async function gotoParity(page: Page) {
  // Desktop sidebar only: AdminNav is mounted twice (desktop <nav> +
  // mobile drawer), so the bare button selector is ambiguous.
  await page.locator('nav button[aria-label="Expand System"]').click();
  await page.locator('nav a:has-text("Parity diagnostics")').click();
  await expect(page).toHaveURL(/\/admin\/parity/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  await expect(page.locator("main")).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  await expect(page.getByText("Jobs parity")).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
}

async function gotoFinance(page: Page) {
  await page.locator('nav a:has-text("Finance")').first().click();
  await expect(page).toHaveURL(/\/admin\/finance/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  await expect(page.locator("main")).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  await expect(page.getByText("Invoice operations")).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
}

test.describe("visual regression — admin", () => {
  test("parity diagnostics has stable layout", async ({ page }) => {
    await mockLogin(page);
    await gotoParity(page);
    await expect(page.locator("main")).toHaveScreenshot("admin-parity.png", { maxDiffPixels: 150, timeout: 15000 });
  });
  test("finance and booking slots visual", async ({ page }) => {
    await mockLogin(page);
    await gotoFinance(page);
    await expect(page.locator("main")).toHaveScreenshot("admin-finance.png", { maxDiffPixels: 150, timeout: 15000 });
  });
});
