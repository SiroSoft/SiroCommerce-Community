"use client";

import { useEffect, useState } from "react";
import { Globe2 } from "lucide-react";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import api, { setApiScope } from "@/services/api";

interface ScopeOption { id: string; label: string }

// Fallback when the stores API is unreachable or empty (fresh install
// before seeding). Real stores/channels from the backend merge ahead.
const FALLBACK_SCOPES: ScopeOption[] = [
  { id: "default:default:USD", label: "Default / default / USD" },
  { id: "default:web:USD", label: "Default / web / USD" },
  { id: "default:web:VND", label: "Default / web / VND" },
  { id: "default:default:VND", label: "Default / default / VND" },
  { id: "demo-store-main:demo-channel-1:USD", label: "Demo store / demo channel / USD" },
];

const CURRENCIES = ["VND", "USD"] as const;

function persistedScopeId(): string {
  if (typeof window === "undefined") return "default:default:USD";
  const store = window.localStorage.getItem("siro_store_id") || "default";
  const channel = window.localStorage.getItem("siro_channel_id") || "default";
  const currency = window.localStorage.getItem("siro_currency") || "USD";
  return `${store}:${channel}:${currency}`;
}

export function AdminScopeSwitcher() {
  const [scopes, setScopes] = useState<ScopeOption[]>(FALLBACK_SCOPES);
  const [scope, setScope] = useState<string>("default:default:USD");

  useEffect(() => {
    const persisted = persistedScopeId();
    setScope(FALLBACK_SCOPES.some((item) => item.id === persisted) ? persisted : "default:default:USD");
    let cancelled = false;
    (async () => {
      try {
        const storesRes = await api.get<{ data?: { id: string; name?: string }[] }>("/api/admin/stores");
        const stores = storesRes.data.data ?? [];
        if (!stores.length) return;
        const options: ScopeOption[] = [];
        for (const store of stores) {
          const channelsRes = await api.get<{ data?: { id: string; name?: string }[] }>(
            `/api/admin/stores/${encodeURIComponent(store.id)}/channels`,
          );
          for (const channel of channelsRes.data.data ?? []) {
            for (const currency of CURRENCIES) {
              options.push({
                id: `${store.id}:${channel.id}:${currency}`,
                label: `${store.name || store.id} / ${channel.name || channel.id} / ${currency}`,
              });
            }
          }
        }
        if (cancelled || !options.length) return;
        // Keep any fallback scope the operator may already be on selectable.
        const merged = [...options];
        for (const fallback of FALLBACK_SCOPES) {
          if (!merged.some((item) => item.id === fallback.id)) merged.push(fallback);
        }
        setScopes(merged);
        setScope(merged.some((item) => item.id === persisted) ? persisted : merged[0].id);
      } catch {
        // Keep fallback scopes; the switcher must never break the header.
      }
    })();
    return () => { cancelled = true; };
  }, []);

  const change = (next: string) => {
    const selected = scopes.find((item) => item.id === next);
    if (!selected) return;
    const [store_id, channel_id, currency] = selected.id.split(":");
    window.localStorage.setItem("siro_store_id", store_id);
    window.localStorage.setItem("siro_channel_id", channel_id);
    window.localStorage.setItem("siro_currency", currency);
    setApiScope({ store_id, channel_id, locale: "en", currency });
    setScope(selected.id);
    window.location.reload();
  };

  return (
    <div className="hidden items-center gap-1.5 lg:flex" aria-label="Commerce scope">
      <Globe2 className="h-4 w-4 text-muted-foreground" aria-hidden="true" />
      <Select value={scope} onValueChange={change}>
        <SelectTrigger className="h-8 w-48 text-xs" aria-label="Admin commerce scope">
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          {scopes.map((item) => <SelectItem key={item.id} value={item.id}>{item.label}</SelectItem>)}
        </SelectContent>
      </Select>
    </div>
  );
}
