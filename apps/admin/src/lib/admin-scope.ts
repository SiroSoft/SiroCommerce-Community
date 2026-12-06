/**
 * Shared commerce-scope selection for the admin shell.
 *
 * The scope an operator works in (store / channel / currency) is persisted
 * in localStorage by the scope switcher and sent as X-Store-Id /
 * X-Channel-Id / X-Currency headers on every API request (see
 * services/api.ts). A brand-new operator has nothing persisted, so the
 * first scope must be derived from the backend's real stores/channels —
 * never hardcoded — otherwise the first login lands on an empty scope
 * (historically default/default/USD while the seeded demo data lives in
 * default/default/VND) and every list looks empty.
 *
 * Derivation rules, in order:
 *  1. A fully persisted scope is an explicit operator choice and is never
 *     overridden.
 *  2. Otherwise candidate store/channel pairs are ordered by the
 *     backend's own signals: the default store first, then its default
 *     channel, then the `web` channel, then API order.
 *  3. Candidates are probed for actual data (products per currency, then
 *     orders) and the first scope that has data wins, so the operator
 *     lands where the catalog/orders actually are.
 *  4. If the backend has scopes but no data anywhere yet (fresh install),
 *     the preferred store/channel with the first currency is applied.
 *  5. If the backend has no scopes or the API errors, nothing is
 *     persisted and the caller keeps its static fallback; derivation is
 *     retried on the next load.
 */

export interface ScopeOption {
  id: string;
  label: string;
}

export interface BackendStore {
  id: string;
  code?: string;
  name?: string;
  status?: string;
  is_default?: boolean;
}

export interface BackendChannel {
  id: string;
  code?: string;
  name?: string;
  status?: string;
  is_default?: boolean;
}

export interface ScopeCandidate {
  storeId: string;
  channelId: string;
}

export interface DerivedScope extends ScopeCandidate {
  currency: string;
  /** True when the scope was picked because it actually holds data. */
  hasData: boolean;
}

export const SCOPE_STORAGE_KEYS = {
  store: "siro_store_id",
  channel: "siro_channel_id",
  currency: "siro_currency",
} as const;

/** Currencies the switcher offers, in probe order (seed/demo data is VND). */
export const SCOPE_CURRENCIES = ["VND", "USD"] as const;

/**
 * Static options shown before the stores API answers and kept selectable
 * afterwards. Only a display fallback: with no persisted choice and a
 * reachable backend, the applied scope is derived, not taken from here.
 */
export const FALLBACK_SCOPES: ScopeOption[] = [
  { id: "default:default:USD", label: "Default / default / USD" },
  { id: "default:web:USD", label: "Default / web / USD" },
  { id: "default:web:VND", label: "Default / web / VND" },
  { id: "default:default:VND", label: "Default / default / VND" },
  { id: "demo-store-main:demo-channel-1:USD", label: "Demo store / demo channel / USD" },
];

export const scopeId = (storeId: string, channelId: string, currency: string): string =>
  `${storeId}:${channelId}:${currency}`;

/**
 * The operator's persisted scope id, or null when they have never chosen
 * one (any of the three keys missing). Partial keys are not a choice:
 * only the switcher writes these keys, and it writes all three together.
 */
export function readPersistedScopeId(storage: Pick<Storage, "getItem">): string | null {
  const store = storage.getItem(SCOPE_STORAGE_KEYS.store);
  const channel = storage.getItem(SCOPE_STORAGE_KEYS.channel);
  const currency = storage.getItem(SCOPE_STORAGE_KEYS.currency);
  if (!store || !channel || !currency) return null;
  return scopeId(store, channel, currency);
}

export function persistScope(
  storage: Pick<Storage, "setItem">,
  scope: DerivedScope,
): void {
  storage.setItem(SCOPE_STORAGE_KEYS.store, scope.storeId);
  storage.setItem(SCOPE_STORAGE_KEYS.channel, scope.channelId);
  storage.setItem(SCOPE_STORAGE_KEYS.currency, scope.currency);
}

const isWebChannel = (channel: BackendChannel): boolean =>
  channel.code === "web" || channel.id === "web";

/**
 * Order store/channel pairs for probing: default store first (then a
 * store literally named `default`, then API order); within a store the
 * default channel first, then `web`, then API order. Inactive rows sink
 * below active ones but stay reachable when nothing else exists.
 */
export function orderScopeCandidates(
  stores: BackendStore[],
  channelsByStore: ReadonlyMap<string, BackendChannel[]>,
): ScopeCandidate[] {
  const storeRank = (store: BackendStore, index: number): number =>
    (store.is_default ? 0 : store.id === "default" || store.code === "default" ? 1 : 2) * 1000 +
    (store.status && store.status !== "active" ? 500 : 0) +
    index;
  const channelRank = (channel: BackendChannel, index: number): number =>
    (channel.is_default ? 0 : isWebChannel(channel) ? 1 : 2) * 1000 +
    (channel.status && channel.status !== "active" ? 500 : 0) +
    index;

  const candidates: ScopeCandidate[] = [];
  const orderedStores = stores
    .map((store, index) => ({ store, rank: storeRank(store, index) }))
    .sort((a, b) => a.rank - b.rank);
  for (const { store } of orderedStores) {
    const channels = (channelsByStore.get(store.id) ?? [])
      .map((channel, index) => ({ channel, rank: channelRank(channel, index) }))
      .sort((a, b) => a.rank - b.rank);
    for (const { channel } of channels) {
      candidates.push({ storeId: store.id, channelId: channel.id });
    }
  }
  return candidates;
}

/** Selectable options for every backend store/channel × currency. */
export function buildScopeOptions(
  stores: BackendStore[],
  channelsByStore: ReadonlyMap<string, BackendChannel[]>,
): ScopeOption[] {
  const options: ScopeOption[] = [];
  for (const store of stores) {
    for (const channel of channelsByStore.get(store.id) ?? []) {
      for (const currency of SCOPE_CURRENCIES) {
        options.push({
          id: scopeId(store.id, channel.id, currency),
          label: `${store.name || store.id} / ${channel.name || channel.id} / ${currency}`,
        });
      }
    }
  }
  return options;
}

/**
 * Probe one store/channel pair for data. Returns the currency whose data
 * was found, or null when the pair holds nothing. Implementations throw
 * on API errors so derivation can abort without persisting a guess.
 */
export type ScopeDataProbe = (candidate: ScopeCandidate) => Promise<string | null>;

/** Bound first-login probing so a huge store list cannot fan out. */
export const MAX_SCOPE_PROBES = 6;

/**
 * Pick the first-login scope. Returns null when there are no backend
 * candidates or a probe fails — the caller then keeps its fallback and
 * persists nothing, so the next load retries derivation.
 */
export async function deriveDefaultScope(
  candidates: ScopeCandidate[],
  probe: ScopeDataProbe,
): Promise<DerivedScope | null> {
  if (!candidates.length) return null;
  try {
    for (const candidate of candidates.slice(0, MAX_SCOPE_PROBES)) {
      const currency = await probe(candidate);
      if (currency) return { ...candidate, currency, hasData: true };
    }
  } catch {
    return null;
  }
  // Backend scopes exist but hold no data yet: land on the preferred
  // store/channel so new data is created where the backend expects it.
  return { ...candidates[0], currency: SCOPE_CURRENCIES[0], hasData: false };
}
