"use client";

import { useEffect, useState } from "react";
import { Globe2 } from "lucide-react";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import api, { setApiScope } from "@/services/api";
import {
  FALLBACK_SCOPES,
  SCOPE_CURRENCIES,
  buildScopeOptions,
  deriveDefaultScope,
  orderScopeCandidates,
  persistScope,
  readPersistedScopeId,
  scopeId,
  type BackendChannel,
  type BackendStore,
  type DerivedScope,
  type ScopeCandidate,
  type ScopeOption,
} from "@/lib/admin-scope";

/** Scope the API layer assumes before anything is persisted (services/api.ts). */
const IMPLICIT_SCOPE_ID = "default:default:USD";
/** One derivation reload per tab session, even if storage writes fail. */
const DERIVE_RELOAD_FLAG = "siro_scope_derived_reload";

interface ListResponse<T> {
  data?: T[];
  meta?: { total?: number };
}

/**
 * Does this store/channel hold data, and in which currency? Products are
 * scoped by currency, so probe each offered currency; orders ignore the
 * currency header but carry their own, which covers order-only scopes.
 * Throws on API errors so derivation aborts instead of guessing.
 */
async function probeScopeData(candidate: ScopeCandidate): Promise<string | null> {
  const locale = window.localStorage.getItem("siro_locale") || "en";
  for (const currency of SCOPE_CURRENCIES) {
    const res = await api.get<ListResponse<unknown>>("/api/admin/products", {
      params: { per_page: 1 },
      scope: { store_id: candidate.storeId, channel_id: candidate.channelId, locale, currency },
    });
    const total = res.data.meta?.total ?? res.data.data?.length ?? 0;
    if (total > 0) return currency;
  }
  const orders = await api.get<ListResponse<{ currency?: string }>>("/api/admin/orders", {
    params: { per_page: 1 },
    scope: {
      store_id: candidate.storeId,
      channel_id: candidate.channelId,
      locale,
      currency: SCOPE_CURRENCIES[0],
    },
  });
  const first = orders.data.data?.[0];
  if (!first) return null;
  return (SCOPE_CURRENCIES as readonly string[]).includes(first.currency ?? "")
    ? (first.currency as string)
    : SCOPE_CURRENCIES[0];
}

export function AdminScopeSwitcher() {
  const [scopes, setScopes] = useState<ScopeOption[]>(FALLBACK_SCOPES);
  const [scope, setScope] = useState<string>(IMPLICIT_SCOPE_ID);

  useEffect(() => {
    const persisted = readPersistedScopeId(window.localStorage);
    if (persisted && FALLBACK_SCOPES.some((item) => item.id === persisted)) {
      setScope(persisted);
    }
    let cancelled = false;
    (async () => {
      try {
        const storesRes = await api.get<ListResponse<BackendStore>>("/api/admin/stores");
        const stores = storesRes.data.data ?? [];
        if (!stores.length) return;
        const channelsByStore = new Map<string, BackendChannel[]>();
        for (const store of stores) {
          const channelsRes = await api.get<ListResponse<BackendChannel>>(
            `/api/admin/stores/${encodeURIComponent(store.id)}/channels`,
          );
          channelsByStore.set(store.id, channelsRes.data.data ?? []);
        }
        const options = buildScopeOptions(stores, channelsByStore);
        if (cancelled || !options.length) return;
        // Keep any fallback scope the operator may already be on
        // selectable, plus a persisted scope the backend no longer lists
        // so the switcher never displays a scope it is not sending.
        const merged = [...options];
        for (const fallback of FALLBACK_SCOPES) {
          if (!merged.some((item) => item.id === fallback.id)) merged.push(fallback);
        }
        if (persisted && !merged.some((item) => item.id === persisted)) {
          merged.push({ id: persisted, label: persisted.split(":").join(" / ") });
        }
        setScopes(merged);

        if (persisted) {
          // Explicit operator choice: display it, never override it.
          setScope(persisted);
          return;
        }

        // First login: derive the default from the backend's real
        // stores/channels and the scope that actually holds data,
        // instead of leaving the operator on an empty hardcoded scope.
        const derived = await deriveDefaultScope(
          orderScopeCandidates(stores, channelsByStore),
          probeScopeData,
        );
        if (cancelled || !derived) return;
        applyDerivedScope(derived, setScope);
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
    persistScope(window.localStorage, { storeId: store_id, channelId: channel_id, currency, hasData: true });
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

/**
 * Persist a derived first-login scope and reload once so every list
 * refetches with the derived headers (the page already loaded under the
 * implicit scope). No reload when the derived scope is the implicit one,
 * when the write did not stick, or when this tab already reloaded once.
 */
function applyDerivedScope(derived: DerivedScope, setScope: (id: string) => void): void {
  const id = scopeId(derived.storeId, derived.channelId, derived.currency);
  persistScope(window.localStorage, derived);
  setApiScope({
    store_id: derived.storeId,
    channel_id: derived.channelId,
    locale: window.localStorage.getItem("siro_locale") || "en",
    currency: derived.currency,
  });
  setScope(id);
  if (id === IMPLICIT_SCOPE_ID) return;
  if (readPersistedScopeId(window.localStorage) !== id) return;
  try {
    if (window.sessionStorage.getItem(DERIVE_RELOAD_FLAG)) return;
    window.sessionStorage.setItem(DERIVE_RELOAD_FLAG, "1");
  } catch {
    // Session storage unavailable: the persisted scope still applies to
    // every request from now on; skip the reload rather than risk a loop.
    return;
  }
  window.location.reload();
}
