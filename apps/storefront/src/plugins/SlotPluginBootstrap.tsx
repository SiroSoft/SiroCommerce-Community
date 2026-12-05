"use client";

import { useEffect } from "react";
import { PLUGIN_SLOT_REGISTRY } from "./registry";

let registered = false;

/**
 * Registers first-party plugin slots once per browser session from
 * `PLUGIN_SLOT_REGISTRY` (one entry per backend extension). When the
 * storefront config carries the enabled extension ids, only those slots
 * register — previously every plugin probed its public endpoint on every
 * page (product-labels once per card), so disabled plugins produced a
 * storm of 404s and console errors. Without the list (older backend)
 * all slots register and each plugin still hides itself when its
 * endpoint is unavailable.
 *
 * Do NOT add per-plugin imports here: add the module plus one entry in
 * `registry.ts` instead.
 */
export function registerAllPluginSlots(enabledExtensions?: readonly string[]): void {
  if (registered) return;
  registered = true;
  const enabled = enabledExtensions ? new Set(enabledExtensions) : undefined;
  for (const entry of PLUGIN_SLOT_REGISTRY) {
    if (enabled && !enabled.has(entry.extensionId)) continue;
    try {
      entry.register();
    } catch {
      // A duplicate id after a hot reload must not break the storefront.
    }
  }
}

export function SlotPluginBootstrap({ enabledExtensions }: { enabledExtensions?: readonly string[] }) {
  useEffect(() => {
    registerAllPluginSlots(enabledExtensions);
  }, [enabledExtensions]);
  return null;
}
