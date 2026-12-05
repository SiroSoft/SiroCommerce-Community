import { test, expect, LOGIN_REDIRECT_TIMEOUT_MS, type Page } from "./fixtures";

const FAKE_TOKEN = "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJleHAiOjk5OTk5OTk5OTksImlhdCI6MTY3MDAwMDAwMH0.fake";
const FAKE_USER = {
  id: 1,
  name: "Admin User",
  email: "admin@example.com",
  role: "admin",
  status: "active",
  created_at: "2025-01-01T00:00:00Z",
  avatar: null,
};

const MOCK_USER_RESPONSE = { success: true, data: FAKE_USER };
const MOCK_DASHBOARD = {
  success: true,
  data: {
    total_users: 42,
    active_users: 38,
    total_orders: 156,
    total_products: 89,
    total_revenue: 45200,
    recent_activity: [],
    api_status: { status: "healthy", version: "1.0.0", uptime: 86400, response_time: 45 },
    monthly_revenue: [],
  },
};
const MOCK_PAGINATED = { data: [], meta: { total: 0, per_page: 10, current_page: 1, last_page: 0 } };

async function setupAuth(page: Page) {
  await page.goto("/admin/login");
  await page.locator('input[type="email"]').fill(FAKE_USER.email);
  await page.locator('input[type="password"]').fill("password123");
  await page.locator('button[type="submit"]').click();
  await expect(page).toHaveURL(/\/admin\/?$/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
}

async function mockApi(page: Page) {
  await page.route("**/api/admin/auth/login", async (route) => {
    await route.fulfill({ json: { success: true, data: { user: FAKE_USER, token: FAKE_TOKEN, refresh_token: FAKE_TOKEN } } });
  });
  await page.route("**/api/auth/refresh", async (route) => {
    await route.fulfill({ json: { success: true, data: { user: FAKE_USER, token: FAKE_TOKEN, refresh_token: FAKE_TOKEN } } });
  });
  await page.route("**/api/auth/me", async (route) => {
    await route.fulfill({ json: MOCK_USER_RESPONSE });
  });
  await page.route("**/api/dashboard/stats", async (route) => {
    await route.fulfill({ json: MOCK_DASHBOARD });
  });
  await page.route("**/api/users**", async (route) => {
    await route.fulfill({ json: MOCK_PAGINATED });
  });
  await page.route("**/api/products**", async (route) => {
    await route.fulfill({ json: MOCK_PAGINATED });
  });
  await page.route("**/api/orders**", async (route) => {
    await route.fulfill({ json: MOCK_PAGINATED });
  });
  await page.route("**/api/categories**", async (route) => {
    await route.fulfill({ json: MOCK_PAGINATED });
  });
  await page.route("**/api/tags**", async (route) => {
    await route.fulfill({ json: MOCK_PAGINATED });
  });
  await page.route("**/api/posts**", async (route) => {
    await route.fulfill({ json: MOCK_PAGINATED });
  });
  await page.route("**/api/settings**", async (route) => {
    await route.fulfill({
      json: { success: true, data: { app_name: "Siro Admin", app_description: "", language: "en", timezone: "UTC", currency: "USD", pagination_per_page: 15, maintenance_mode: false, email_notifications: true } },
    });
  });
  await page.route("**/api/auth/logout", async (route) => {
    await route.fulfill({ json: { success: true } });
  });
}

async function loginAndMock(page: Page) {
  await mockApi(page);
  await setupAuth(page);
}

test.describe("CRUD Page Navigation", () => {
  test.beforeEach(async ({ page }) => {
    await loginAndMock(page);
  });

  test("Dashboard loads after login", async ({ page }) => {
    await page.goto("/admin/");
    await expect(page).toHaveURL(/\/admin\/?$/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    await expect(page.locator("h1").first()).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  });

  test("Users page renders user table", async ({ page }) => {
    await page.goto("/admin/users");
    await expect(page).toHaveURL(/\/admin\/users/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    await expect(page.locator("text=Users").or(page.locator("text=users")).first()).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  });

  test("Products page renders", async ({ page }) => {
    await page.goto("/admin/products");
    await expect(page).toHaveURL(/\/admin\/products/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    await expect(page.locator("text=Products").or(page.locator("text=products")).first()).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  });

  test("Orders page renders", async ({ page }) => {
    await page.goto("/admin/orders");
    await expect(page).toHaveURL(/\/admin\/orders/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    await expect(page.locator("text=Orders").or(page.locator("text=orders")).first()).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  });

  test("Categories page renders", async ({ page }) => {
    await page.goto("/admin/categories");
    await expect(page).toHaveURL(/\/admin\/categories/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    await expect(page.locator("text=Categories").or(page.locator("text=categories")).first()).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  });

  test("Tags page renders", async ({ page }) => {
    await page.goto("/admin/tags");
    await expect(page).toHaveURL(/\/admin\/tags/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    await expect(page.locator("text=Tags").or(page.locator("text=tags")).first()).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  });

  test("Posts page renders", async ({ page }) => {
    await page.goto("/admin/posts");
    await expect(page).toHaveURL(/\/admin\/posts/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    await expect(page.locator("text=Posts").or(page.locator("text=posts")).first()).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  });

  test("Settings page renders", async ({ page }) => {
    await page.goto("/admin/settings");
    await expect(page).toHaveURL(/\/admin\/settings/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    await expect(page.locator("text=Settings").or(page.locator("text=settings")).first()).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
  });

  test("Sidebar navigation links are present", async ({ page }) => {
    await page.goto("/admin/");
    // Top-level nav groups of the current IA (admin-nav.tsx NAV_GROUPS).
    // Sub-items render only when their group is expanded, so assert the
    // always-visible group links, not collapsed children.
    const sidebarLinks = ["Dashboard", "Orders", "Catalog", "Customers", "Marketing", "Storefront", "Finance", "System"];
    for (const link of sidebarLinks) {
      await expect(page.locator(`nav a:has-text("${link}")`).first()).toBeVisible({ timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    }
  });

  test("Logout clears auth and redirects to login", async ({ page }) => {
    await page.goto("/admin/");
    await page.waitForSelector("nav", { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    await page.locator('button:has-text("Logout"), a:has-text("Logout"), button[aria-label*="logout" i]').first().click();
    await expect(page).toHaveURL(/\/login/, { timeout: LOGIN_REDIRECT_TIMEOUT_MS });
    const token = await page.evaluate(() => localStorage.getItem("siro_access_token"));
    expect(token).toBeNull();
  });
});
