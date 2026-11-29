import AxeBuilder from "@axe-core/playwright";
import { expect, test } from "@playwright/test";
import type { Page } from "@playwright/test";

async function seriousOrCritical(page: Page) {
  const results = await new AxeBuilder({ page }).analyze();
  return results.violations.filter(
    (violation) => violation.impact === "serious" || violation.impact === "critical",
  );
}

async function waitForFbtSettled(page: Page) {
  // The PDP/cart blocks fetch only when scrolled near (IntersectionObserver),
  // so bring the bottom of the page into view first, then wait for the block.
  // The FBT slot is a dynamic import (ssr: false) and other lazy widgets
  // keep growing the page after load: a single scroll can land above the
  // anchor once the page grows tall (mobile-320), so the observer never
  // fires. Scroll twice with a settle delay so the second scroll targets
  // the final page height.
  await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
  await page.waitForTimeout(2000);
  await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
  await page
    .locator(".sf-fbt")
    .first()
    .waitFor({ state: "attached", timeout: 20000 })
    .catch(() => page.waitForTimeout(3000));
}

/**
 * Frequently Bought Together accessibility (batch 2, C2).
 *
 * Live rig: seeded backend on :8092 (serum + cream, one co-purchase pair) and
 * the production storefront on :3112 (PLAYWRIGHT_BASE_URL). The PDP test
 * asserts the upgraded block (per-item Add + "Add all"); the cart test seeds
 * the cart cookies from the live cart (C2_CART_ID / C2_CART_TOKEN env) so the
 * affinity cart block renders. No axe serious/critical violations on either
 * placement, desktop or mobile-320.
 */
test.describe("Frequently Bought Together accessibility (batch 2 C2)", () => {
  test("PDP shows the FBT block with Add all and no serious or critical axe violations", async ({ page }) => {
    await page.goto("/product/serum", { waitUntil: "load", timeout: 60000 });
    await waitForFbtSettled(page);
    await expect(page.locator(".sf-fbt #sf-fbt-title")).toHaveText("Frequently bought together");
    await expect(page.getByRole("button", { name: /add all/i })).toBeVisible();
    await expect(page.getByRole("button", { name: /^add to cart$/i }).first()).toBeVisible();
    const bad = await seriousOrCritical(page);
    expect(bad, JSON.stringify(bad, null, 2)).toEqual([]);
  });

  test("cart shows the affinity FBT block and no serious or critical axe violations", async ({ page }) => {
    const cartId = process.env.C2_CART_ID ?? "";
    const cartToken = process.env.C2_CART_TOKEN ?? "";
    test.skip(cartId === "" || cartToken === "", "C2_CART_ID / C2_CART_TOKEN not set for the live cart rig");
    await page.context().addCookies([
      { name: "siro_cart_id", value: cartId, domain: "127.0.0.1", path: "/" },
      { name: "siro_cart_token", value: cartToken, domain: "127.0.0.1", path: "/" },
    ]);
    await page.goto("/cart", { waitUntil: "load", timeout: 60000 });
    await waitForFbtSettled(page);
    await expect(page.locator(".sf-fbt #sf-fbt-cart-title")).toHaveText("Frequently bought together");
    await expect(page.getByRole("button", { name: /^add to cart$/i }).first()).toBeVisible();
    const bad = await seriousOrCritical(page);
    expect(bad, JSON.stringify(bad, null, 2)).toEqual([]);
  });
});
