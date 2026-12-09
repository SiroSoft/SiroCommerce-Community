import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import TableRateAdminPage from "@/app/(dashboard)/table-rate/page";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  status: vi.fn(),
  zones: vi.fn(),
  saveZone: vi.fn(),
  deleteZone: vi.fn(),
  rates: vi.fn(),
  saveRate: vi.fn(),
  deleteRate: vi.fn(),
  preview: vi.fn(),
  importCsv: vi.fn(),
  exportCsv: vi.fn(),
}));
vi.mock("@/services/table-rate.service", async (importOriginal) => {
  const original = await importOriginal<typeof import("@/services/table-rate.service")>();
  return { ...original, tableRateService: serviceMock };
});

const zone = {
  id: "zone-1",
  name: "Vietnam",
  countries: "VN",
  regions: "",
  priority: 10,
  enabled: true,
  created_at: null,
  updated_at: null,
};

const rate = {
  id: "rate-1",
  zone_id: "zone-1",
  label: "Standard",
  condition_type: "weight" as const,
  min_value: 0,
  max_value: 1000,
  price_minor: 30000,
  per_unit_minor: 0,
  per_unit_step: 0,
  free_over_minor: 500000,
  currency: "VND",
  priority: 10,
  enabled: true,
  created_at: null,
  updated_at: null,
};

function renderPage() {
  return render(
    <I18nProvider>
      <TableRateAdminPage />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  serviceMock.status.mockResolvedValue({
    zones_total: 1,
    zones_enabled: 1,
    rates_total: 1,
    rates_enabled: 1,
    shipping_provider: "native",
    provider_active: false,
    currency: "VND",
    condition_types: ["weight", "subtotal", "item_count"],
  });
  serviceMock.zones.mockResolvedValue([zone]);
  serviceMock.rates.mockResolvedValue([rate]);
  serviceMock.saveZone.mockResolvedValue(zone);
  serviceMock.saveRate.mockResolvedValue(rate);
  serviceMock.preview.mockResolvedValue([
    {
      id: "table:rate-1",
      rate_id: "rate-1",
      label: "Standard",
      amount_minor: 30000,
      currency: "VND",
      zone_name: "Vietnam",
      condition_type: "weight",
      condition_value: 800,
      free: false,
    },
  ]);
});

afterEach(() => {
  cleanup();
});

describe("TableRateAdminPage", () => {
  it("lists zones and rates and warns when the provider is inactive", async () => {
    renderPage();
    expect((await screen.findAllByText("Vietnam")).length).toBeGreaterThan(0);
    expect(screen.getAllByText("Standard").length).toBeGreaterThan(0);
    // Mobile (<640px) cards keep Priority/Enabled/Edit/Delete in the
    // viewport instead of cutting them off the wide table.
    const zonesMobile = screen.getByTestId("table-rate-zones-mobile");
    expect(zonesMobile).toHaveTextContent("Priority");
    expect(zonesMobile).toHaveTextContent("Enabled");
    expect(zonesMobile).toHaveTextContent("Edit");
    expect(zonesMobile).toHaveTextContent("Delete");
    const ratesMobile = screen.getByTestId("table-rate-rates-mobile");
    expect(ratesMobile).toHaveTextContent("Standard");
    expect(ratesMobile).toHaveTextContent("Priority");
    expect(ratesMobile).toHaveTextContent("30,000");
    expect(ratesMobile).not.toHaveTextContent("30000 VND");
    expect(ratesMobile).toHaveTextContent("Edit");
    expect(ratesMobile).toHaveTextContent("Delete");
    expect(screen.getByTestId("table-rate-provider-status")).toHaveTextContent(
      "SHIPPING_PROVIDER=table",
    );
  });

  it("creates a zone through the form", { timeout: 30000 }, async () => {
    renderPage();
    await screen.findAllByText("Vietnam");
    fireEvent.click(screen.getByRole("button", { name: "Add zone" }));
    expect(screen.getByDisplayValue("*")).toBeRequired();
    fireEvent.change(screen.getByLabelText("Zone name"), { target: { value: "World" } });
    fireEvent.click(screen.getByRole("button", { name: "Save zone" }));
    await waitFor(() => expect(serviceMock.saveZone).toHaveBeenCalled());
    expect(serviceMock.saveZone.mock.calls[0][0]).toMatchObject({ name: "World", countries: "*" });
  });

  it("runs the quote preview and shows the priced rate", { timeout: 30000 }, async () => {
    renderPage();
    await screen.findAllByText("Vietnam");
    fireEvent.click(screen.getByRole("button", { name: "Preview rates" }));
    expect(await screen.findByTestId("table-rate-preview-results")).toHaveTextContent("Standard");
    expect(screen.getByTestId("table-rate-preview-results")).toHaveTextContent("30,000");
    expect(screen.getByTestId("table-rate-preview-results")).not.toHaveTextContent("30000 VND");
    expect(serviceMock.preview).toHaveBeenCalledWith(
      expect.objectContaining({ country: "VN", weight_g: 800, currency: "VND" }),
    );
  });

  it("has tableRate copy in all five locales", () => {
    for (const locale of [en, viLocale, de, ja, zh]) {
      expect(Object.keys(locale.tableRate).sort()).toEqual(Object.keys(en.tableRate).sort());
      for (const value of Object.values(locale.tableRate)) {
        expect(value.length).toBeGreaterThan(0);
      }
    }
  });
});
