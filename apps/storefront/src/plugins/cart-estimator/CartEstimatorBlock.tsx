"use client";

import { useEffect, useRef, useState } from "react";
import type { SlotProps } from "@/slots";
import { formatMinor } from "@/lib/money";
import { useLocale } from "@/lib/i18n-client";
import { ESTIMATOR_COUNTRIES, VN_PROVINCES, estimatorCopy } from "./copy";
import {
  CART_ESTIMATOR_DEFAULT_SETTINGS,
  fetchCartEstimatorPublicSettings,
  type CartEstimatorPublicSettings,
} from "./publicSettings";
import {
  distinctVariantIds,
  estimateCacheKey,
  fetchSavedAddresses,
  cartTokenFromCookies,
  mergeEstimateResponses,
  readEstimateCache,
  readLineQuantities,
  requestCartQuote,
  requestEstimatesForLines,
  validateDestination,
  writeEstimateCache,
  type CachedEstimate,
  type CartLineInput,
  type EstimatorDestination,
  type MergedMethods,
  type QuoteTotals,
} from "./api";

/**
 * D-1 live gate (spec §10.3): the quote's `tax_minor` is shown as
 * "Estimated tax" only when the live proof shows it moves with the
 * destination. The proof runs on the demo store during this lane (see
 * lanes/c4/REPORT.md for the numbers); `true` is the pass branch.
 * If the proof shows tax does not move, flip this to `false` — the tax line
 * then reads "Tax calculated at checkout." and the total is labelled
 * "Estimated total (excl. tax)". Shipping is unaffected either way: it
 * always comes from the estimate endpoint.
 */
const QUOTE_TAX_DESTINATION_SENSITIVE = true;

/** Cooldown between manual re-fetches (§7.2): 5 seconds, no auto-retry. */
const REFETCH_COOLDOWN_MS = 5000;

const OTHER_REGION = "__other__";

type EstimateState =
  | { status: "idle" }
  | { status: "loading" }
  | { status: "success"; merged: MergedMethods; quote: QuoteTotals | null; selectedMethod?: string }
  | { status: "methods-only"; merged: MergedMethods; quote: QuoteTotals | null; error: string }
  | { status: "tax-only"; quote: QuoteTotals; error: string }
  | { status: "error"; error: string; rateLimited: boolean };

function cheapestMethod(merged: MergedMethods) {
  return merged.methods.reduce((best, method) => (method.amountMinor < best.amountMinor ? method : best), merged.methods[0]!);
}

function etaLabel(merged: MergedMethods, method: MergedMethods["methods"][number], copy: ReturnType<typeof estimatorCopy>): string {
  if (method.etaDaysMin === undefined && method.etaDaysMax === undefined) return "";
  if (method.etaDaysMin !== undefined && method.etaDaysMax !== undefined && method.etaDaysMin === method.etaDaysMax) {
    return copy.etaDay.replace("{days}", String(method.etaDaysMin));
  }
  const min = method.etaDaysMin ?? method.etaDaysMax ?? 0;
  const max = method.etaDaysMax ?? method.etaDaysMin ?? 0;
  return copy.etaDays.replace("{min}", String(min)).replace("{max}", String(max));
}

/**
 * Cart Estimator for the `cart` slot (`siro/cart-estimator`, priority 100).
 *
 * Slot data (cart page): `lineVariantIds` + `lineProductIds` (core) plus
 * `cartId` + `lineQuantities` (DEV-1 — see REPORT.md: the cart-id cookie is
 * HttpOnly, so the spec's `readCartCookies()` cart-id read cannot work in
 * the browser; the page passes the id and per-line quantities through the
 * slot data instead. The cart TOKEN cookie is not HttpOnly, so the quote
 * call still replays `x-cart-token` from cookies).
 *
 * Estimate-only, display-only: no coupon field of any kind (G14), no price
 * is ever written, the quote URL never contains `coupon=`.
 */
export function CartEstimatorBlock({ locale: slotLocale, data }: SlotProps) {
  const locale = useLocale();
  const copy = estimatorCopy(slotLocale ?? locale);
  const [settings, setSettings] = useState<CartEstimatorPublicSettings>(CART_ESTIMATOR_DEFAULT_SETTINGS);
  const [settingsLoaded, setSettingsLoaded] = useState(false);
  const [country, setCountry] = useState(CART_ESTIMATOR_DEFAULT_SETTINGS.default_country);
  const [region, setRegion] = useState("");
  const [regionOther, setRegionOther] = useState(false);
  const [postalCode, setPostalCode] = useState("");
  const [prefilled, setPrefilled] = useState(false);
  const [fieldError, setFieldError] = useState<string | undefined>(undefined);
  const [estimate, setEstimate] = useState<EstimateState>({ status: "idle" });
  const [cooldownUntil, setCooldownUntil] = useState(0);
  const [cooldownLeft, setCooldownLeft] = useState(0);
  const abortRef = useRef<AbortController | null>(null);
  const linesRef = useRef<CartLineInput[]>([]);
  const cartIdRef = useRef<string | undefined>(undefined);

  const variantIds = distinctVariantIds(data?.lineVariantIds);
  const quantities = readLineQuantities(data);
  const cartId = typeof data?.cartId === "string" && data.cartId !== "" ? data.cartId : undefined;
  // Cart subtotal + currency come from the slot data (DEV-1): the totals
  // block needs the subtotal even when the quote call fails, and the quote
  // is not the only source of it — the cart page already has it.
  const cartSubtotalMinor =
    typeof data?.cartSubtotalMinor === "number" && Number.isSafeInteger(data.cartSubtotalMinor) && data.cartSubtotalMinor >= 0
      ? data.cartSubtotalMinor
      : undefined;
  const cartCurrency = typeof data?.currency === "string" && /^[A-Z]{3}$/.test(data.currency) ? data.currency : undefined;
  const lines: CartLineInput[] = variantIds.map((variantId) => ({
    variantId,
    qty: quantities[variantId] ?? 1,
  }));
  linesRef.current = lines;
  cartIdRef.current = cartId;

  // Settings + signed-in prefill on mount. No estimate fetch happens here
  // (§7.3): fetching requires the shopper's submit gesture.
  //
  // The customer access token is set asynchronously by the purchase flow's
  // session bootstrap (it lives in module state, refreshed from the stored
  // refresh token), so the token may still be empty when this component
  // mounts. Re-attempt the prefill when the session changes
  // (`siro:customer-session`, dispatched by setCustomerAccessToken);
  // guests never have a token, so their mount attempt is a no-op with no
  // network call.
  useEffect(() => {
    const controller = new AbortController();
    let cancelled = false;
    let prefilledDone = false;
    void fetchCartEstimatorPublicSettings(controller.signal, slotLocale ?? locale).then((loaded) => {
      if (cancelled) return;
      const next = loaded ?? CART_ESTIMATOR_DEFAULT_SETTINGS;
      setSettings(next);
      setCountry((current) => (current === CART_ESTIMATOR_DEFAULT_SETTINGS.default_country ? next.default_country : current));
      setSettingsLoaded(true);
    });
    const tryPrefill = () => {
      if (prefilledDone) return;
      void fetchSavedAddresses(controller.signal).then((addresses) => {
        if (cancelled || prefilledDone || !addresses || addresses.length === 0) return;
        prefilledDone = true;
        const first = addresses[0]!;
        setCountry(first.country);
        if (first.country === "VN" && VN_PROVINCES.includes(first.region)) {
          setRegion(first.region);
          setRegionOther(false);
        } else {
          setRegion(first.region);
          setRegionOther(true);
        }
        setPostalCode(first.postalCode ?? "");
        setPrefilled(true);
      });
    };
    tryPrefill();
    window.addEventListener("siro:customer-session", tryPrefill);
    return () => {
      cancelled = true;
      controller.abort();
      window.removeEventListener("siro:customer-session", tryPrefill);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Cooldown ticker (Retry / resubmit disabled for 5 s after a manual fetch).
  useEffect(() => {
    if (cooldownUntil <= Date.now()) return;
    const timer = window.setInterval(() => {
      const left = Math.max(0, Math.ceil((cooldownUntil - Date.now()) / 1000));
      setCooldownLeft(left);
      if (left <= 0) window.clearInterval(timer);
    }, 250);
    return () => window.clearInterval(timer);
  }, [cooldownUntil]);

  if (!settingsLoaded) return null;
  if (!settings.enabled) return null;
  if (!cartId || variantIds.length === 0) return null;

  const coolingDown = cooldownUntil > Date.now();
  const loading = estimate.status === "loading";

  function destination(): EstimatorDestination {
    return {
      country,
      region,
      ...(postalCode.trim() !== "" ? { postalCode: postalCode.trim() } : {}),
    };
  }

  function startCooldown(): void {
    setCooldownUntil(Date.now() + REFETCH_COOLDOWN_MS);
    setCooldownLeft(Math.ceil(REFETCH_COOLDOWN_MS / 1000));
  }

  async function runEstimate(dest: EstimatorDestination): Promise<void> {
    abortRef.current?.abort();
    const controller = new AbortController();
    abortRef.current = controller;
    const currency = process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY ?? "VND";
    const scope = `${process.env.NEXT_PUBLIC_STOREFRONT_STORE_ID ?? "default"}/${process.env.NEXT_PUBLIC_STOREFRONT_CHANNEL_ID ?? "web"}`;
    const key = estimateCacheKey(dest, linesRef.current, currency, scope);
    setEstimate({ status: "loading" });

    const cached = readEstimateCache(key);
    if (cached && cached.destination.postalCode === dest.postalCode && cached.destination.country === dest.country && cached.destination.region === dest.region) {
      setEstimate({ status: "success", merged: cached.merged, quote: cached.quote, selectedMethod: cached.selectedMethod });
      return;
    }

    const [estimates, quoteResult] = await Promise.all([
      requestEstimatesForLines(linesRef.current, { country: dest.country, region: dest.region, ...(dest.postalCode ? { postalCode: dest.postalCode } : {}) }, controller.signal),
      requestCartQuote(cartIdRef.current!, cartTokenFromCookies(), dest, undefined, controller.signal),
    ]);
    if (controller.signal.aborted) return;
    const merged = mergeEstimateResponses(estimates);
    const rateLimited = quoteResult.ok === false && quoteResult.reason === "rate-limited";
    if (merged && quoteResult.ok) {
      const entry: CachedEstimate = {
        expiresAt: Date.now() + settings.cache_ttl_seconds * 1000,
        destination: dest,
        lines: linesRef.current,
        currency,
        merged,
        quote: quoteResult.data,
      };
      writeEstimateCache(key, entry);
      setEstimate({ status: "success", merged, quote: quoteResult.data });
    } else if (merged && !quoteResult.ok) {
      setEstimate({
        status: "methods-only",
        merged,
        quote: null,
        error: rateLimited ? copy.tooManyTries : copy.unavailableError,
      });
    } else if (!merged && quoteResult.ok) {
      setEstimate({ status: "tax-only", quote: quoteResult.data, error: copy.methodsUnavailable });
    } else {
      setEstimate({ status: "error", error: rateLimited ? copy.tooManyTries : copy.networkError, rateLimited });
    }
    startCooldown();
  }

  async function onSubmit(event: React.FormEvent): Promise<void> {
    event.preventDefault();
    if (loading || coolingDown) return;
    const dest = destination();
    const invalid = validateDestination(dest);
    if (invalid) {
      setFieldError(invalid === "region" ? copy.regionRequired : invalid === "postalCode" ? copy.postcodeTooLong : copy.validationError);
      setEstimate({ status: "idle" });
      return;
    }
    setFieldError(undefined);
    await runEstimate(dest);
  }

  async function onSelectMethod(code: string): Promise<void> {
    if (estimate.status !== "success" && estimate.status !== "methods-only") return;
    if (loading) return;
    // Method selection re-runs call B only: call A is destination/variant
    // scoped and its result is already in state (§7.1). The 5 s cooldown
    // gates manual re-fetches (submit / Retry), not method selection — but
    // the previous in-flight quote is aborted first, so rapid switches
    // cannot pile up requests.
    const merged = estimate.merged;
    abortRef.current?.abort();
    const controller = new AbortController();
    abortRef.current = controller;
    const quoteResult = await requestCartQuote(cartIdRef.current!, cartTokenFromCookies(), destination(), code, controller.signal);
    if (controller.signal.aborted) return;
    if (quoteResult.ok) {
      setEstimate({ status: "success", merged, quote: quoteResult.data, selectedMethod: code });
    } else {
      setEstimate({
        status: "methods-only",
        merged,
        quote: null,
        error: quoteResult.reason === "rate-limited" ? copy.tooManyTries : copy.unavailableError,
      });
    }
    startCooldown();
  }

  const showTax = settings.show_tax_line && QUOTE_TAX_DESTINATION_SENSITIVE;
  const result = estimate.status === "success" || estimate.status === "methods-only" ? estimate : null;
  const merged = result?.merged;
  const quote = result?.quote ?? (estimate.status === "tax-only" ? estimate.quote : null);
  const selectedCode = result && "selectedMethod" in result ? result.selectedMethod : undefined;
  const shippingMethod = merged ? (selectedCode ? merged.methods.find((m) => m.code === selectedCode) ?? cheapestMethod(merged) : cheapestMethod(merged)) : undefined;
  const shippingMinor = shippingMethod?.amountMinor;
  // Subtotal prefers the slot data (always present on the cart page) so the
  // totals block still renders when the quote call fails; the quote's
  // subtotal is the fallback. Tax comes from the quote only, when shown.
  const subtotalMinor = cartSubtotalMinor ?? quote?.subtotalMinor;
  const displayCurrency = merged?.currency ?? cartCurrency ?? process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY ?? "VND";
  const taxMinor = showTax && quote ? quote.taxMinor : null;
  const totalMinor =
    merged && subtotalMinor !== undefined && shippingMinor !== undefined
      ? subtotalMinor + shippingMinor + (taxMinor ?? 0)
      : null;

  return (
    <section className="sf-cart-estimator" aria-labelledby="sf-cart-estimator-title">
      <h2 id="sf-cart-estimator-title">{copy.title}</h2>
      <p className="sf-cart-estimator-prompt">{copy.prompt}</p>
      {prefilled && <p className="sf-cart-estimator-prefill">{copy.savedAddress}</p>}
      <form onSubmit={onSubmit} noValidate>
        <div className="sf-cart-estimator-field">
          <label htmlFor="sf-cart-estimator-country">{copy.country}</label>
          <select
            id="sf-cart-estimator-country"
            value={country}
            onChange={(event) => {
              const next = event.target.value;
              setCountry(next);
              if (next === "VN") {
                setRegion(VN_PROVINCES[0]!);
                setRegionOther(false);
              } else {
                setRegion("");
                setRegionOther(true);
              }
            }}
          >
            {ESTIMATOR_COUNTRIES.map((entry) => (
              <option key={entry.code} value={entry.code}>
                {entry.name}
              </option>
            ))}
          </select>
        </div>
        <div className="sf-cart-estimator-field">
          <label htmlFor="sf-cart-estimator-region">{copy.region}</label>
          {country === "VN" && !regionOther ? (
            <select
              id="sf-cart-estimator-region"
              value={region === "" ? "" : VN_PROVINCES.includes(region) ? region : OTHER_REGION}
              onChange={(event) => {
                if (event.target.value === OTHER_REGION) {
                  setRegionOther(true);
                  setRegion("");
                } else {
                  setRegion(event.target.value);
                }
              }}
            >
              <option value="" disabled>
                {copy.selectRegion}
              </option>
              {VN_PROVINCES.map((province) => (
                <option key={province} value={province}>
                  {province}
                </option>
              ))}
              <option value={OTHER_REGION}>{copy.otherRegion}</option>
            </select>
          ) : (
            <input
              id="sf-cart-estimator-region"
              type="text"
              value={region}
              maxLength={64}
              placeholder={copy.regionPlaceholder}
              onChange={(event) => setRegion(event.target.value)}
            />
          )}
        </div>
        <div className="sf-cart-estimator-field">
          <label htmlFor="sf-cart-estimator-postcode">
            {copy.postcode} <span className="sf-cart-estimator-optional">({copy.postcodeOptional})</span>
          </label>
          <input
            id="sf-cart-estimator-postcode"
            type="text"
            value={postalCode}
            maxLength={16}
            placeholder={copy.postcodePlaceholder}
            onChange={(event) => setPostalCode(event.target.value)}
          />
        </div>
        {fieldError && (
          <p className="sf-cart-estimator-error" role="alert">
            {fieldError}
          </p>
        )}
        <button className="button sf-cart-estimator-submit" type="submit" disabled={loading || coolingDown}>
          {loading ? copy.estimating : coolingDown ? copy.retryCooldown.replace("{seconds}", String(cooldownLeft)) : copy.estimate}
        </button>
      </form>

      <div className="sf-cart-estimator-results" role="status" aria-live="polite" aria-busy={loading}>
        {loading && <p>{copy.estimating}</p>}
        {estimate.status === "error" && (
          <div>
            <p className="sf-cart-estimator-error" role="alert">
              {estimate.error}
            </p>
            <button className="button" type="button" disabled={coolingDown} onClick={() => void runEstimate(destination())}>
              {coolingDown ? copy.retryCooldown.replace("{seconds}", String(cooldownLeft)) : copy.retry}
            </button>
          </div>
        )}
        {estimate.status === "tax-only" && (
          <div>
            <p className="sf-cart-estimator-error" role="alert">
              {estimate.error}
            </p>
            {subtotalMinor !== undefined && (
              <dl className="sf-cart-estimator-totals">
                <div>
                  <dt>{copy.cartSubtotal}</dt>
                  <dd>{formatMinor(subtotalMinor, displayCurrency, locale)}</dd>
                </div>
                {showTax && quote && (
                  <div>
                    <dt>{copy.estimatedTax}</dt>
                    <dd>{formatMinor(quote.taxMinor, displayCurrency, locale)}</dd>
                  </div>
                )}
              </dl>
            )}
            <p className="sf-cart-estimator-disclosure">{copy.disclaimer}</p>
            <button className="button" type="button" disabled={coolingDown} onClick={() => void runEstimate(destination())}>
              {coolingDown ? copy.retryCooldown.replace("{seconds}", String(cooldownLeft)) : copy.retry}
            </button>
          </div>
        )}
        {merged && (
          <div>
            <h3>{copy.methodsTitle}</h3>
            <p>
              <span className="sf-cart-estimator-badge">{merged.disclaimer === "live" ? copy.live : copy.estimated}</span>
              {merged.disclaimer === "live" && <span> {copy.liveNote}</span>}
            </p>
            {merged.fallbackReason && <p>{copy.fallbackReason}</p>}
            <ul className="sf-cart-estimator-methods">
              {merged.methods.map((method) => {
                const checked = shippingMethod?.code === method.code;
                const amount = method.amountMinor === 0 ? copy.freeEstimated : formatMinor(method.amountMinor, method.currency, locale);
                const eta = etaLabel(merged, method, copy);
                return (
                  <li key={method.code}>
                    <label>
                      <input
                        type="radio"
                        name="cart-estimator-method"
                        value={method.code}
                        checked={checked}
                        onChange={() => void onSelectMethod(method.code)}
                        disabled={loading}
                      />
                      <span>{method.label}</span>
                      <span>{amount}</span>
                      {eta !== "" && <span>{eta}</span>}
                    </label>
                  </li>
                );
              })}
            </ul>
            {merged.freeShippingThresholdMinor !== null && (
              <p>{copy.freeOver.replace("{threshold}", formatMinor(merged.freeShippingThresholdMinor, merged.currency, locale))}</p>
            )}
            {subtotalMinor !== undefined && totalMinor !== null && shippingMethod && (
              <dl className="sf-cart-estimator-totals">
                <div>
                  <dt>{copy.cartSubtotal}</dt>
                  <dd>{formatMinor(subtotalMinor, displayCurrency, locale)}</dd>
                </div>
                <div>
                  <dt>{copy.estimatedShipping.replace("{method}", shippingMethod.label)}</dt>
                  <dd>{shippingMinor === 0 ? copy.freeEstimated : formatMinor(shippingMinor!, displayCurrency, locale)}</dd>
                </div>
                <div>
                  <dt>{copy.estimatedTax}</dt>
                  <dd>{taxMinor !== null ? formatMinor(taxMinor, displayCurrency, locale) : copy.taxAtCheckout}</dd>
                </div>
                <div>
                  <dt>{taxMinor !== null ? copy.estimatedTotal : copy.estimatedTotalExclTax}</dt>
                  <dd>{formatMinor(totalMinor, displayCurrency, locale)}</dd>
                </div>
              </dl>
            )}
            {quote === null && (
              <p className="sf-cart-estimator-error" role="alert">
                {result && "error" in result ? result.error : copy.unavailableError}
              </p>
            )}
            <p className="sf-cart-estimator-disclosure">{copy.disclaimer}</p>
            {quote === null && (
              <button className="button" type="button" disabled={coolingDown} onClick={() => void runEstimate(destination())}>
                {coolingDown ? copy.retryCooldown.replace("{seconds}", String(cooldownLeft)) : copy.retry}
              </button>
            )}
          </div>
        )}
      </div>
    </section>
  );
}
