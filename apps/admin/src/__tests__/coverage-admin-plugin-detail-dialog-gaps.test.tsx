import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { PluginDetailDialog } from "@/components/extensions/plugin-detail-dialog";
import type { CatalogItem } from "@/services/extensions.service";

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

afterEach(() => {
  cleanup();
});

describe("plugin detail dialog gaps", () => {
  it("keeps focus on the dialog when Tab is pressed while busy", async () => {
    render(
      <PluginDetailDialog
        open
        item={{ ...baseItem, changelog_url: null, preview_url: null }}
        busy
        onClose={vi.fn()}
        onInstall={vi.fn()}
        onUpdate={vi.fn()}
      />,
    );
    const dialog = await screen.findByRole("dialog", { name: /Stripe Payments/ });
    expect(screen.getByRole("button", { name: "Close details" })).toBeDisabled();
    fireEvent.keyDown(dialog, { key: "Tab" });
    expect(document.activeElement).toBe(dialog);
  });
});
