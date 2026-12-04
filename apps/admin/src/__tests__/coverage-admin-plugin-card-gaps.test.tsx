import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { PluginCard, UpdatePluginCard } from "@/components/extensions/plugin-card";
import type { CatalogItem } from "@/services/extensions.service";

const item: CatalogItem = {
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
  tags: ["payments"],
  description: "Accept cards via Stripe.",
  changelog: null,
  changelog_url: null,
  preview_url: null,
  action_reason: null,
};

afterEach(() => {
  cleanup();
});

describe("plugin card gaps", () => {
  it("opens the detail dialog from the catalog card", () => {
    const onOpen = vi.fn();
    render(<PluginCard item={item} busy={false} onOpen={onOpen} onInstall={vi.fn()} onUpdate={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "Details" }));
    expect(onOpen).toHaveBeenCalledWith(item);
  });

  it("opens the detail dialog from the update card", () => {
    const onOpen = vi.fn();
    render(<UpdatePluginCard item={item} busy={false} onOpen={onOpen} onUpdate={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "Details" }));
    expect(onOpen).toHaveBeenCalledWith(item);
  });
});
