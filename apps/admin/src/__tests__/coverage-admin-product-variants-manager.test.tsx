import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { ProductVariantsManager } from "@/modules/products/components/product-variants-manager";

const fe1Mock = vi.hoisted(() => ({ variants: vi.fn(), createVariant: vi.fn() }));
vi.mock("@/services/fe1.service", () => ({ fe1Service: fe1Mock }));

const variants = [
  { id: "v-1", sku: "TEE-M-NAT", price_minor: 6800, currency: "USD" },
  { id: "v-2", sku: "TEE-L-NAT", price_minor: 7000, currency: "USD" },
];

beforeEach(() => {
  vi.clearAllMocks();
  fe1Mock.variants.mockResolvedValue(variants);
  fe1Mock.createVariant.mockResolvedValue({ id: "v-3", sku: "TEE-S-NAT", price_minor: 6500 });
});

afterEach(() => {
  cleanup();
});

function renderManager() {
  return render(<I18nProvider><ProductVariantsManager productId="p-1" /></I18nProvider>);
}

describe("ProductVariantsManager", () => {
  it("lists variants with SKU and price", async () => {
    renderManager();
    expect(await screen.findByText("TEE-M-NAT")).toBeVisible();
    expect(screen.getByText("6800 USD")).toBeVisible();
    expect(screen.getByText("TEE-L-NAT")).toBeVisible();
    expect(fe1Mock.variants).toHaveBeenCalledWith("p-1");
  });

  it("creates a variant, clears the form and reloads", async () => {
    renderManager();
    await screen.findByText("TEE-M-NAT");
    fireEvent.change(screen.getByLabelText("Variant SKU"), { target: { value: " TEE-S-NAT " } });
    fireEvent.change(screen.getByLabelText("Variant price in minor units"), { target: { value: "6500" } });
    fireEvent.click(screen.getByRole("button", { name: "Add variant" }));
    await waitFor(() => expect(fe1Mock.createVariant).toHaveBeenCalledWith("p-1", { sku: "TEE-S-NAT", price_minor: 6500 }));
    expect(await screen.findByText("Variant created.")).toBeVisible();
    expect(screen.getByLabelText("Variant SKU")).toHaveValue("");
    expect(screen.getByLabelText("Variant price in minor units")).toHaveValue("");
    expect(fe1Mock.variants).toHaveBeenCalledTimes(2);
  });

  it("ignores invalid prices without calling the service", async () => {
    renderManager();
    await screen.findByText("TEE-M-NAT");
    fireEvent.change(screen.getByLabelText("Variant SKU"), { target: { value: "BAD-1" } });
    fireEvent.change(screen.getByLabelText("Variant price in minor units"), { target: { value: "12.5" } });
    fireEvent.click(screen.getByRole("button", { name: "Add variant" }));
    expect(fe1Mock.createVariant).not.toHaveBeenCalled();
    fireEvent.change(screen.getByLabelText("Variant price in minor units"), { target: { value: "-5" } });
    fireEvent.click(screen.getByRole("button", { name: "Add variant" }));
    expect(fe1Mock.createVariant).not.toHaveBeenCalled();
    fireEvent.change(screen.getByLabelText("Variant price in minor units"), { target: { value: "abc" } });
    fireEvent.click(screen.getByRole("button", { name: "Add variant" }));
    expect(fe1Mock.createVariant).not.toHaveBeenCalled();
  });

  it("shows the error state when creation fails", async () => {
    fe1Mock.createVariant.mockRejectedValueOnce(Object.assign(new Error("variant down"), { status: 404 }));
    renderManager();
    await screen.findByText("TEE-M-NAT");
    fireEvent.change(screen.getByLabelText("Variant SKU"), { target: { value: "TEE-S-NAT" } });
    fireEvent.change(screen.getByLabelText("Variant price in minor units"), { target: { value: "6500" } });
    fireEvent.click(screen.getByRole("button", { name: "Add variant" }));
    expect(await screen.findByText("Not found")).toBeVisible();
    expect(screen.queryByText("Variant created.")).not.toBeInTheDocument();
  });

  it("shows the empty state when there are no variants", async () => {
    fe1Mock.variants.mockResolvedValue([]);
    renderManager();
    expect(await screen.findByText("No variants yet.")).toBeVisible();
  });
});
