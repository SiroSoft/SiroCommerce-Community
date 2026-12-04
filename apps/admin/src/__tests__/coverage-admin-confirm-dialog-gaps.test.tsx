import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ConfirmDialog } from "@/components/confirm-dialog";

beforeEach(() => {
  vi.clearAllMocks();
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe("confirm dialog gaps", () => {
  it("keeps focus on the dialog when Tab is pressed with no focusable buttons", async () => {
    const onCancel = vi.fn();
    render(
      <ConfirmDialog
        open
        title="Delete item?"
        description="This cannot be undone."
        isPending
        onConfirm={vi.fn()}
        onCancel={onCancel}
      />,
    );
    const dialog = await screen.findByRole("dialog", { name: "Delete item?" });
    expect(screen.getByRole("button", { name: "Cancel" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Confirm" })).toBeDisabled();
    fireEvent.keyDown(dialog, { key: "Tab" });
    expect(document.activeElement).toBe(dialog);
    expect(onCancel).not.toHaveBeenCalled();
  });

  it("closes on backdrop click when not pending", async () => {
    const onCancel = vi.fn();
    render(
      <ConfirmDialog
        open
        title="Delete item?"
        description="This cannot be undone."
        onConfirm={vi.fn()}
        onCancel={onCancel}
      />,
    );
    const dialog = await screen.findByRole("dialog", { name: "Delete item?" });
    const backdrop = dialog.parentElement!.querySelector(".bg-black\\/50") as HTMLElement;
    expect(backdrop).not.toBeNull();
    fireEvent.click(backdrop);
    expect(onCancel).toHaveBeenCalledTimes(1);
  });

  it("ignores backdrop clicks while pending", async () => {
    const onCancel = vi.fn();
    render(
      <ConfirmDialog
        open
        title="Delete item?"
        isPending
        onConfirm={vi.fn()}
        onCancel={onCancel}
      />,
    );
    const dialog = await screen.findByRole("dialog", { name: "Delete item?" });
    const backdrop = dialog.parentElement!.querySelector(".bg-black\\/50") as HTMLElement;
    fireEvent.click(backdrop);
    expect(onCancel).not.toHaveBeenCalled();
  });
});
