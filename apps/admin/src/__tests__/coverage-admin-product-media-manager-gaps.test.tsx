import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ProductMediaManager } from "@/modules/products/components/product-media-manager";

const fe1Mock = vi.hoisted(() => ({
  media: vi.fn(),
  addMedia: vi.fn(),
  reorderMedia: vi.fn(),
  deleteMedia: vi.fn(),
}));
vi.mock("@/services/fe1.service", () => ({ fe1Service: fe1Mock }));

const image = { id: "m-1", url: "/storage/front.jpg", alt: "Front", type: "image" };
const video = { id: "m-2", url: "https://cdn.test/clip.mp4", type: "video", alt: "Clip" };

beforeEach(() => {
  vi.clearAllMocks();
  fe1Mock.media.mockResolvedValue([image, video]);
  fe1Mock.reorderMedia.mockResolvedValue(undefined);
  fe1Mock.deleteMedia.mockResolvedValue(undefined);
});

afterEach(() => {
  cleanup();
});

describe("product media manager gaps", () => {
  it("moves a later item up and persists the order", async () => {
    render(<ProductMediaManager productId={1} />);
    await screen.findByText("Front");
    fireEvent.click(screen.getAllByRole("button", { name: "Move up" })[1]);
    await waitFor(() => expect(fe1Mock.reorderMedia).toHaveBeenCalledWith(1, ["m-2", "m-1"]));
  });

  it("surfaces a failed reorder as an error", async () => {
    fe1Mock.reorderMedia.mockRejectedValueOnce(Object.assign(new Error("reorder down"), { status: 500 }));
    render(<ProductMediaManager productId={1} />);
    await screen.findByText("Front");
    fireEvent.click(screen.getAllByRole("button", { name: "Move down" })[0]);
    expect(await screen.findByText("Service unavailable")).toBeVisible();
  });

  it("cancels a delete without calling the service", async () => {
    render(<ProductMediaManager productId={1} />);
    await screen.findByText("Front");
    fireEvent.click(screen.getByRole("button", { name: "Delete Front" }));
    expect(await screen.findByRole("dialog", { name: "Delete media" })).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Delete media" })).toBeNull());
    expect(fe1Mock.deleteMedia).not.toHaveBeenCalled();
  });
});
