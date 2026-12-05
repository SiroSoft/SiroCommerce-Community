import { describe, expect, it } from "vitest";
import { PAGE_TOUR_CATALOG, PAGE_TOURS, tourForPath } from "@/components/page-tours";

// Every dashboard route that ships a page.tsx must have a curated tour.
// Keep this list in sync with src/app/(dashboard)/**/page.tsx.
const DASHBOARD_ROUTES = [
  "/",
  "/action-center",
  "/admin-workbench",
  "/ai-copilot",
  "/api-docs",
  "/b2b",
  "/campaigns",
  "/categories",
  "/commerce",
  "/configuration",
  "/customers",
  "/customers/[id]",
  "/extensions",
  "/extensions/[id]",
  "/finance",
  "/flash-sales",
  "/fulfillment",
  "/gdpr-requests",
  "/gdpr-requests/[id]",
  "/gift-cards",
  "/help",
  "/inventory",
  "/launch",
  "/media",
  "/operations",
  "/orders",
  "/orders/[id]",
  "/orders/print",
  "/pages",
  "/parity",
  "/pickup-points",
  "/posts",
  "/products",
  "/products/[id]",
  "/profile",
  "/reporting",
  "/search-seo",
  "/settings",
  "/storefront/theme",
  "/storefront/themes",
  "/subscriptions",
  "/tags",
  "/tax",
  "/users",
  "/users/[id]",
  "/users/new",
  "/vendors",
];

describe("page tour catalog", () => {
  it("has a curated tour for every dashboard route", () => {
    for (const route of DASHBOARD_ROUTES) {
      expect(PAGE_TOURS[route], `missing tour for ${route}`).toBeDefined();
    }
  });

  it("keeps ids unique and steps within 3-6 per tour", () => {
    const ids = PAGE_TOUR_CATALOG.map((tour) => tour.id);
    expect(new Set(ids).size).toBe(ids.length);
    for (const tour of PAGE_TOUR_CATALOG) {
      expect(tour.steps.length, tour.id).toBeGreaterThanOrEqual(3);
      expect(tour.steps.length, tour.id).toBeLessThanOrEqual(6);
      expect(tour.summary.length, tour.id).toBeGreaterThan(10);
      for (const step of tour.steps) {
        expect(step.target, tour.id).toMatch(/^\[data-tour="[a-z-]+"\]$/);
        expect(step.title.length, tour.id).toBeGreaterThan(2);
        expect(step.body.length, tour.id).toBeGreaterThan(20);
      }
    }
  });

  it("does not reuse identical step copy across pages", () => {
    const bodies = PAGE_TOUR_CATALOG.flatMap((tour) => tour.steps.map((step) => step.body));
    // The welcome tour intentionally reuses the orders/theme highlights.
    expect(new Set(bodies).size).toBeGreaterThanOrEqual(bodies.length - 2);
  });
});

describe("tourForPath detail routes", () => {
  it("resolves record pages to their pattern tour", () => {
    expect(tourForPath("/orders/SC-123").id).toBe("admin-order-detail");
    expect(tourForPath("/products/42").id).toBe("admin-product-detail");
    expect(tourForPath("/customers/42").id).toBe("admin-customer-detail");
    expect(tourForPath("/users/7").id).toBe("admin-user-detail");
    expect(tourForPath("/gdpr-requests/9").id).toBe("admin-gdpr-request-detail");
    expect(tourForPath("/extensions/siro%2Fgift-cards").id).toBe("admin-extension-detail");
  });

  it("prefers static children over detail patterns", () => {
    expect(tourForPath("/orders/print").id).toBe("admin-orders-print");
    expect(tourForPath("/users/new").id).toBe("admin-user-new");
    expect(tourForPath("/storefront").id).toBe("admin-theme");
    expect(tourForPath("/admin/help").id).toBe("admin-help");
    expect(tourForPath("/admin/api-docs").id).toBe("admin-api-docs");
  });

  it("falls back to a generic tour only for unknown routes", () => {
    const tour = tourForPath("/no-such-page");
    expect(tour.id).toBe("admin-page-no-such-page");
    expect(tour.steps).toHaveLength(3);
  });
});
