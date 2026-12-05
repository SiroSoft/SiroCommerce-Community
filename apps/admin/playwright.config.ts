import { defineConfig } from "@playwright/test";

export default defineConfig({
  testDir: "./e2e",
  // Per-test budget: a mocked login + first render on the dev server
  // legitimately takes >30s under shared-cell load (see
  // LOGIN_REDIRECT_TIMEOUT_MS in e2e/fixtures.ts), so Playwright's 30s
  // default kills tests mid-goto. Specs with longer sweeps override via
  // test.setTimeout (accessibility).
  timeout: 60_000,
  grep: process.env.PLAYWRIGHT_RELEASE
    ? /shows login page|shows validation errors for empty form|has forgot password link|password visibility toggle works|shows error with invalid credentials|shows forgot password page|shows validation error for empty form|shows register page|validates and submits with turnstile token/
    : undefined,
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 2 : 0,
  workers: 1,
  reporter: "html",
  use: {
    baseURL: process.env.PLAYWRIGHT_BASE_URL || "http://localhost:3005/admin",
    trace: "on-first-retry",
  },
  webServer: process.env.PLAYWRIGHT_BASE_URL
    ? undefined
      : {
        command: "node ../../node_modules/next/dist/bin/next dev --hostname 127.0.0.1 --port 3005",
        url: "http://localhost:3005/admin/login",
       timeout: 60000,
       reuseExistingServer: false,
       gracefulShutdown: { signal: "SIGTERM", timeout: 5000 },
     },
});
