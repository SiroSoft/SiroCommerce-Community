import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const hookMocks = vi.hoisted(() => ({ useProduct: vi.fn(), useUpdateProduct: vi.fn() }));
const pushMock = vi.hoisted(() => vi.fn());
vi.mock("@/hooks/use-products", () => hookMocks);
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: pushMock }), usePathname: () => "/products/1" }));
vi.mock("@/modules/products/components/product-form", () => ({
  ProductForm: ({ onDirtyChange, onSubmit }: { onDirtyChange: (dirty: boolean) => void; onSubmit: (data: unknown) => void }) => (
    <div>
      <button type="button" onClick={() => onDirtyChange(true)}>Mark dirty</button>
      <button type="button" onClick={() => onSubmit({ name: "Updated" })}>Submit product</button>
    </div>
  ),
}));
vi.mock("@/modules/products/components/product-options-editor", () => ({ ProductOptionsEditor: () => <div>Options child</div> }));
vi.mock("@/modules/products/components/product-variants-manager", () => ({ ProductVariantsManager: () => <div>Variants child</div> }));
vi.mock("@/modules/products/components/product-media-manager", () => ({ ProductMediaManager: () => <div>Media child</div> }));
vi.mock("@/modules/products/components/booking-slots-manager", () => ({ BookingSlotsManager: () => <div>Booking child</div> }));

import { ProductDetail } from "@/modules/products/product-detail";
import { I18nProvider } from "@/providers/i18n-provider";

function renderDetail() {
  return render(
    <I18nProvider>
      <ProductDetail id={1} />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  hookMocks.useUpdateProduct.mockReturnValue({ mutate: vi.fn(), isPending: false, isError: false, isSuccess: false, error: null });
  hookMocks.useProduct.mockReturnValue({ isLoading: false, isError: false, data: { id: 1, name: "Linen shirt" } });
});

afterEach(() => {
  cleanup();
});

describe("product detail gaps", () => {
  it("blocks leaving the page while the form is dirty", async () => {
    renderDetail();
    fireEvent.click(screen.getByRole("button", { name: "Mark dirty" }));
    const event = new Event("beforeunload", { cancelable: true });
    fireEvent(window, event);
    expect(event.defaultPrevented).toBe(true);
  });

  it("does not block leaving when the form is clean", async () => {
    renderDetail();
    const event = new Event("beforeunload", { cancelable: true });
    fireEvent(window, event);
    expect(event.defaultPrevented).toBe(false);
  });

  it("cancels the leave confirmation without navigating", async () => {
    renderDetail();
    fireEvent.click(screen.getByRole("button", { name: "Mark dirty" }));
    fireEvent.click(screen.getByRole("link", { name: /Back to products/ }));
    const dialog = await screen.findByRole("dialog", { name: "Leave product?" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Leave product?" })).toBeNull());
    expect(pushMock).not.toHaveBeenCalled();
  });
});
