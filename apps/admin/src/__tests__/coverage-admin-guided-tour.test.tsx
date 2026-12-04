import "@testing-library/jest-dom/vitest";
import { act, cleanup, render } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { PAGE_TOURS, PageTourAutoStart, hasSeenTour, tourForPath } from "@/components/guided-tour";

const pathnameValue = vi.hoisted(() => ({ value: "/" }));
vi.mock("next/navigation", () => ({
  usePathname: () => pathnameValue.value,
  useRouter: () => ({ push: vi.fn() }),
}));

describe("tourForPath", () => {
  it("returns the home tour for / and /admin", () => {
    expect(tourForPath("/")).toBe(PAGE_TOURS["/"]);
    expect(tourForPath("/admin")).toBe(PAGE_TOURS["/"]);
    expect(tourForPath("/admin/")).toBe(PAGE_TOURS["/"]);
  });

  it("returns the registered tours for extensions, orders and theme", () => {
    expect(tourForPath("/extensions")).toBe(PAGE_TOURS["/extensions"]);
    expect(tourForPath("/admin/extensions")).toBe(PAGE_TOURS["/extensions"]);
    expect(tourForPath("/orders")).toBe(PAGE_TOURS["/orders"]);
    expect(tourForPath("/storefront/theme")).toBe(PAGE_TOURS["/storefront/theme"]);
    expect(tourForPath("/admin/storefront/theme")).toBe(PAGE_TOURS["/storefront/theme"]);
  });

  it("returns the staff-assistant tour for encoded and plain extension paths", () => {
    const encoded = tourForPath("/extensions/siro%2Fstaff-assistant");
    expect(encoded.id).toBe("admin-staff-assistant");
    expect(encoded.steps).toHaveLength(2);
    expect(encoded.steps[1].target).toBe('[data-tour="staff-assistant-panel"]');
    const plain = tourForPath("/extensions/siro/staff-assistant");
    expect(plain.id).toBe("admin-staff-assistant");
  });

  it("builds a generic tour for any other page", () => {
    const tour = tourForPath("/finance/reports");
    expect(tour.id).toBe("admin-page-finance-reports");
    expect(tour.steps).toHaveLength(3);
    expect(tour.steps[0].target).toBe('[data-tour="sidebar"]');
    expect(tourForPath("/customers/42").id).toBe("admin-page-customers-42");
  });
});

describe("hasSeenTour", () => {
  it("reads the seen flag from localStorage", () => {
    localStorage.removeItem("siro-tour-seen-admin-page-x");
    expect(hasSeenTour("admin-page-x")).toBe(false);
    localStorage.setItem("siro-tour-seen-admin-page-x", "1");
    expect(hasSeenTour("admin-page-x")).toBe(true);
  });
});

describe("PageTourAutoStart", () => {
  beforeEach(() => {
    localStorage.clear();
    // jsdom reports 0x0 rects, which the tour treats as a missing target
    // and skips — give every element a real rect like the existing tour test.
    Element.prototype.getBoundingClientRect = () =>
      ({ top: 100, left: 100, width: 200, height: 40, bottom: 140, right: 300, x: 100, y: 100, toJSON: () => ({}) }) as DOMRect;
  });

  afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
  });

  it("auto-starts the page tour after 800ms when unseen", async () => {
    pathnameValue.value = "/orders";
    const { TourProvider, useTour } = await import("@/components/guided-tour");
    let seen: { tourId: string | null } | null = null;
    function Probe() {
      seen = useTour();
      return null;
    }
    render(
      <TourProvider>
        <PageTourAutoStart />
        <Probe />
        <div data-tour="sidebar">nav</div>
      </TourProvider>,
    );
    expect(seen!.tourId).toBeNull();
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 900));
    });
    expect(seen!.tourId).toBe(PAGE_TOURS["/orders"].id);
  });

  it("does not auto-start a tour that was already seen", async () => {
    pathnameValue.value = "/orders";
    localStorage.setItem(`siro-tour-seen-${PAGE_TOURS["/orders"].id}`, "1");
    const { TourProvider, useTour } = await import("@/components/guided-tour");
    let seen: { tourId: string | null } | null = null;
    function Probe() {
      seen = useTour();
      return null;
    }
    render(
      <TourProvider>
        <PageTourAutoStart />
        <Probe />
      </TourProvider>,
    );
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 1000));
    });
    expect(seen!.tourId).toBeNull();
  });
});
