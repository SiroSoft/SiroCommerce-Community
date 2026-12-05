import { expect, test as base } from "@playwright/test";

export type { Page, Route } from "@playwright/test";

// Shared budget for mocked-login redirects and the first render after
// navigation. The admin runs as a Next dev server on a shared 1.5-CPU
// cell: warm route hits measured 6–19s and a login redirect exceeded
// even 15s when load spiked mid-login (5 Dec 2026), though login itself
// succeeds. Every spec that waits on a redirect or a first heading uses
// this instead of a literal; it is a ceiling, not a wait — on a fast
// runner the assertions return as soon as the page lands.
export const LOGIN_REDIRECT_TIMEOUT_MS = 30_000;

export const test = base.extend({
  page: async ({ page }, use) => {
    const messages: string[] = [];
    const apiFallback = async (route: import("@playwright/test").Route) => {
      await route.fulfill({
        json: { success: true, data: [], meta: { total: 0, page: 1, last_page: 1 } },
      });
    };
    page.on("console", (message) => {
      const text = message.text();
      const expectedResourceFailure = text.startsWith("Failed to load resource:") || text.includes("server responded with a status of");
      if (message.type() === "warning" || (message.type() === "error" && !expectedResourceFailure)) {
        messages.push(`[console.${message.type()}] ${text}`);
      }
    });
    page.on("pageerror", (error) => messages.push(`[pageerror] ${error.message}`));
    await page.route("**/api/**", apiFallback);
    // The first-run guided tour auto-starts on curated pages and its overlay
    // intercepts every click; e2e operates the console, not the tour.
    await page.addInitScript(() => {
      for (const id of ["admin-welcome", "admin-orders", "admin-extensions", "admin-theme", "admin-staff-assistant"]) {
        try { window.localStorage.setItem(`siro-tour-seen-${id}`, "1"); } catch {}
      }
    });

    try {
      await use(page);
      expect(messages, "browser console must be free of warnings and errors").toEqual([]);
    } finally {
      await page.unroute("**/api/**", apiFallback);
      await page.context().clearCookies();
      await page.evaluate(() => {
        try { window.localStorage.clear(); } catch {}
        try { window.sessionStorage.clear(); } catch {}
      }).catch(() => {});
    }
  },
});

export { expect };
