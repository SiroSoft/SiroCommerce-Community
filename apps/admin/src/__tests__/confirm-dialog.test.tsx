import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { useState } from "react";
import { ConfirmDialog } from "@/components/confirm-dialog";

function Harness({ onConfirm = vi.fn(), isPending = false }: { onConfirm?: () => void; isPending?: boolean }) {
  const [open, setOpen] = useState(false);
  return (
    <div>
      <button type="button" onClick={() => setOpen(true)}>
        Open confirmation
      </button>
      <ConfirmDialog
        open={open}
        title="Archive product"
        description="This changes its lifecycle state and cannot be undone."
        isPending={isPending}
        onCancel={() => setOpen(false)}
        onConfirm={() => {
          onConfirm();
          setOpen(false);
        }}
      />
    </div>
  );
}

async function openDialog() {
  const trigger = screen.getByRole("button", { name: "Open confirmation" });
  trigger.focus();
  fireEvent.click(trigger);
  return screen.findByRole("dialog", { name: "Archive product" });
}

afterEach(() => {
  cleanup();
});

describe("ConfirmDialog", () => {
  it("exposes an accessible modal dialog with title, description, Cancel and Confirm", async () => {
    render(<Harness />);
    const dialog = await openDialog();

    expect(dialog).toHaveAttribute("aria-modal", "true");
    expect(dialog).toHaveAccessibleDescription("This changes its lifecycle state and cannot be undone.");
    expect(screen.getByRole("button", { name: "Cancel" })).toBeVisible();
    expect(screen.getByRole("button", { name: "Confirm" })).toBeVisible();
  });

  it("moves focus into the dialog and keeps Tab focus trapped", async () => {
    render(<Harness />);
    const dialog = await openDialog();
    const cancel = screen.getByRole("button", { name: "Cancel" });
    const confirm = screen.getByRole("button", { name: "Confirm" });

    await waitFor(() => expect(cancel).toHaveFocus());

    confirm.focus();
    fireEvent.keyDown(dialog, { key: "Tab" });
    expect(cancel).toHaveFocus();

    cancel.focus();
    fireEvent.keyDown(dialog, { key: "Tab", shiftKey: true });
    expect(confirm).toHaveFocus();
  });

  it("closes on Escape and returns focus to the trigger", async () => {
    render(<Harness />);
    const trigger = screen.getByRole("button", { name: "Open confirmation" });
    const dialog = await openDialog();

    fireEvent.keyDown(dialog, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Archive product" })).toBeNull());
    await waitFor(() => expect(trigger).toHaveFocus());
  });

  it("cancels without confirming and restores focus", async () => {
    const onConfirm = vi.fn();
    render(<Harness onConfirm={onConfirm} />);
    const trigger = screen.getByRole("button", { name: "Open confirmation" });
    await openDialog();

    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Archive product" })).toBeNull());
    expect(onConfirm).not.toHaveBeenCalled();
    await waitFor(() => expect(trigger).toHaveFocus());
  });

  it("invokes onConfirm only when Confirm is pressed", async () => {
    const onConfirm = vi.fn();
    render(<Harness onConfirm={onConfirm} />);
    await openDialog();

    fireEvent.click(screen.getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(onConfirm).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Archive product" })).toBeNull());
  });

  it("renders nothing while closed", () => {
    render(<Harness />);
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  describe("F15b — confirm over an open Radix Dialog/Sheet (shared-layer trap)", () => {
    afterEach(() => {
      document.body.style.pointerEvents = "";
    });

    it("closes on Escape even when focus sits outside the dialog (focus trapped in the Radix dialog)", async () => {
      render(<Harness />);
      const trigger = screen.getByRole("button", { name: "Open confirmation" });
      await openDialog();
      // The user path: focus never reaches this portal — Radix keeps it in
      // the underlying dialog. Escape must still cancel the confirm.
      trigger.focus();
      expect(screen.getByRole("button", { name: "Cancel" })).not.toHaveFocus();
      fireEvent.keyDown(document, { key: "Escape" });
      await waitFor(() => expect(screen.queryByRole("dialog", { name: "Archive product" })).toBeNull());
    });

    it("stays mouse-usable when body has pointer-events:none (Radix modal open)", async () => {
      // Radix sets `pointer-events: none` on <body> while a modal is open;
      // this portal is a child of body, so it must re-enable pointer events
      // on its own root or every button in it is dead.
      document.body.style.pointerEvents = "none";
      render(<Harness />);
      const dialog = await openDialog();
      const overlay = dialog.closest("div.fixed");
      expect(overlay?.className).toContain("pointer-events-auto");
      const onConfirm = vi.fn();
      cleanup();
      render(<Harness onConfirm={onConfirm} />);
      await openDialog();
      fireEvent.click(screen.getByRole("button", { name: "Confirm" }));
      await waitFor(() => expect(onConfirm).toHaveBeenCalledTimes(1));
    });

    it("does not close on Escape while pending", async () => {
      render(<Harness isPending />);
      await openDialog();
      fireEvent.keyDown(document, { key: "Escape" });
      expect(screen.getByRole("dialog", { name: "Archive product" })).toBeInTheDocument();
    });
  });
});
