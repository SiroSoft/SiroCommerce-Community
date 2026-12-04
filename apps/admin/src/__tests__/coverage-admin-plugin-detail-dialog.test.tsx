import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { PluginDetailDialog } from "@/components/extensions/plugin-detail-dialog";
import type { CatalogItem, ExtensionItem } from "@/services/extensions.service";

const baseItem: CatalogItem = {
  id: "siro/stripe",
  name: "Stripe Payments",
  vendor: "Siro",
  type: "plugin",
  edition: "pro",
  status: "published",
  compatible: true,
  update_available: true,
  license_required: true,
  license_status: "valid",
  license_sku: "SIRO-PRO",
  artifact_url: null,
  sha256: null,
  latest_version: "1.4.0",
  installed_version: "1.3.0",
  installed_state: "enabled",
  installable: true,
  can_update: true,
  min_core: "1.5.0",
  min_commerce: "0.3.0",
  tags: ["payments", "checkout"],
  description: "Accept cards via Stripe.",
  changelog: "1.4.0\n- Faster checkout",
  changelog_url: "https://example.com/changelog",
  preview_url: "/extensions/siro/stripe/preview",
  action_reason: null,
};

const installed: ExtensionItem = {
  id: "siro/stripe",
  version: "1.3.0",
  manifest_version: "1",
  state: "enabled",
  last_error: null,
  auto_update: false,
  capabilities: ["payments"],
  permissions: ["orders:read"],
  migrations: [],
  routes: [],
  requires: { "siro/core": ">=1.5.0" },
  admin_ui: null,
};

afterEach(() => {
  cleanup();
});

function renderDialog(props: Partial<React.ComponentProps<typeof PluginDetailDialog>> = {}) {
  const onClose = vi.fn();
  const onInstall = vi.fn();
  const onUpdate = vi.fn();
  render(
    <PluginDetailDialog
      open
      item={baseItem}
      installed={installed}
      busy={false}
      onClose={onClose}
      onInstall={onInstall}
      onUpdate={onUpdate}
      {...props}
    />,
  );
  return { onClose, onInstall, onUpdate };
}

describe("PluginDetailDialog", () => {
  it("renders nothing when closed or without an item", () => {
    const { container, rerender } = render(
      <PluginDetailDialog open={false} item={baseItem} busy={false} onClose={vi.fn()} onInstall={vi.fn()} onUpdate={vi.fn()} />,
    );
    expect(container).toBeEmptyDOMElement();
    expect(document.body).not.toHaveTextContent("Stripe Payments");
    rerender(
      <PluginDetailDialog open item={null} busy={false} onClose={vi.fn()} onInstall={vi.fn()} onUpdate={vi.fn()} />,
    );
    expect(document.body).not.toHaveTextContent("Stripe Payments");
  });

  it("renders full metadata, chips, requires and links", () => {
    renderDialog();
    expect(screen.getByRole("dialog", { name: /stripe payments/i })).toBeVisible();
    expect(screen.getByText("siro/stripe · Siro · plugin")).toBeVisible();
    expect(screen.getByText("v1.4.0")).toBeVisible();
    expect(screen.getByText("v1.3.0")).toBeVisible();
    expect(screen.getByText("enabled")).toBeVisible();
    expect(screen.getAllByText("Pro")).toHaveLength(2);
    expect(screen.getAllByText("Compatible")).toHaveLength(2);
    expect(screen.getAllByText("License valid")).toHaveLength(2);
    expect(screen.getByText("SIRO-PRO")).toBeVisible();
    expect(screen.getByText("1.5.0")).toBeVisible();
    expect(screen.getAllByText("payments")).toHaveLength(2);
    expect(screen.getByText("checkout")).toBeVisible();
    expect(screen.getByText("Capabilities")).toBeVisible();
    expect(screen.getByText("Permissions")).toBeVisible();
    expect(screen.getByText("siro/core >=1.5.0")).toBeVisible();
    expect(screen.getByText("Accept cards via Stripe.")).toBeVisible();
    expect(screen.getByText(/Faster checkout/)).toBeVisible();
    expect(screen.getByRole("link", { name: "Open full changelog" })).toHaveAttribute("href", "https://example.com/changelog");
    expect(screen.getByRole("link", { name: "Preview" })).toHaveAttribute("href", "/extensions/siro/stripe/preview");
    expect(screen.getByRole("button", { name: "Install" })).toBeVisible();
    expect(screen.getByRole("button", { name: "Update" })).toBeVisible();
  });

  it("calls install and update, and closes from the close button", async () => {
    const { onClose, onInstall, onUpdate } = renderDialog();
    fireEvent.click(screen.getByRole("button", { name: "Install" }));
    expect(onInstall).toHaveBeenCalledWith("siro/stripe");
    fireEvent.click(screen.getByRole("button", { name: "Update" }));
    expect(onUpdate).toHaveBeenCalledWith("siro/stripe");
    fireEvent.click(screen.getByRole("button", { name: "Close details" }));
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it("closes on Escape and on backdrop click, but not while busy", async () => {
    const { onClose } = renderDialog();
    const dialog = screen.getByRole("dialog");
    fireEvent.keyDown(dialog, { key: "Escape" });
    expect(onClose).toHaveBeenCalledTimes(1);
    // Backdrop is the aria-hidden div inside the portal.
    const backdrop = document.querySelector('[aria-hidden="true"].absolute.inset-0') as HTMLElement;
    fireEvent.click(backdrop);
    expect(onClose).toHaveBeenCalledTimes(2);

    cleanup();
    const busyClose = vi.fn();
    render(
      <PluginDetailDialog open item={baseItem} busy onClose={busyClose} onInstall={vi.fn()} onUpdate={vi.fn()} />,
    );
    fireEvent.keyDown(screen.getByRole("dialog"), { key: "Escape" });
    expect(busyClose).not.toHaveBeenCalled();
    const busyBackdrop = document.querySelector('[aria-hidden="true"].absolute.inset-0') as HTMLElement;
    fireEvent.click(busyBackdrop);
    expect(busyClose).not.toHaveBeenCalled();
    // Busy disables the action buttons.
    expect(screen.getByRole("button", { name: "Install" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Close details" })).toBeDisabled();
  });

  it("traps Tab focus inside the dialog and wraps at the ends", async () => {
    renderDialog();
    const dialog = screen.getByRole("dialog");
    const close = screen.getByRole("button", { name: "Close details" });
    const install = screen.getByRole("button", { name: "Install" });
    // Focus starts on Close via the open effect timer.
    await waitFor(() => expect(close).toHaveFocus());
    // Shift+Tab on the first focusable wraps to the last.
    fireEvent.keyDown(dialog, { key: "Tab", shiftKey: true });
    const preview = screen.getByRole("link", { name: "Preview" });
    expect(preview).toHaveFocus();
    // Tab on the last focusable wraps to the first.
    fireEvent.keyDown(dialog, { key: "Tab" });
    expect(close).toHaveFocus();
    // Tab on a middle element does not wrap (jsdom leaves focus in place).
    install.focus();
    fireEvent.keyDown(dialog, { key: "Tab" });
    expect(install).toHaveFocus();
    // Non-Tab/Escape keys are ignored.
    fireEvent.keyDown(dialog, { key: "a" });
  });

  it("shows the license reason when install and update are blocked", () => {
    renderDialog({
      item: {
        ...baseItem,
        license_status: "missing",
        installable: false,
        can_update: false,
        installed_version: null,
        action_reason: "A valid license is required.",
      },
      installed: undefined,
    });
    expect(screen.getByRole("alert")).toHaveTextContent("A valid license is required.");
    expect(screen.queryByRole("button", { name: "Install" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Update" })).not.toBeInTheDocument();
    expect(screen.getByText("Not installed")).toBeVisible();
  });

  it("derives the pro-license reason and hides empty chip lists", () => {
    renderDialog({
      item: {
        ...baseItem,
        license_status: "expired",
        installable: false,
        can_update: false,
        tags: [],
        description: "",
        changelog: null,
        changelog_url: "javascript:alert(1)",
        preview_url: "ftp://example.com/x",
      },
      installed: undefined,
    });
    expect(screen.getByRole("alert")).toHaveTextContent("Pro license required");
    expect(screen.queryByText("Tags")).not.toBeInTheDocument();
    expect(screen.queryByText("Capabilities")).not.toBeInTheDocument();
    expect(screen.getByText("No changelog was provided for this version.")).toBeVisible();
    expect(screen.queryByRole("link", { name: "Open full changelog" })).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: "Preview" })).not.toBeInTheDocument();
  });

  it("restores focus to the previously focused element on close", async () => {
    const trigger = document.createElement("button");
    trigger.textContent = "Open";
    document.body.appendChild(trigger);
    trigger.focus();
    const { unmount } = render(
      <PluginDetailDialog open item={baseItem} busy={false} onClose={vi.fn()} onInstall={vi.fn()} onUpdate={vi.fn()} />,
    );
    await waitFor(() => expect(screen.getByRole("button", { name: "Close details" })).toHaveFocus());
    unmount();
    expect(trigger).toHaveFocus();
    trigger.remove();
  });
});
