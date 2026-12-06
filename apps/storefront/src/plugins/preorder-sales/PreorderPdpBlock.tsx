"use client";

import { useEffect, useState } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import {
  apiBase,
  expectedDateLabel,
  extensionBase,
  newIdempotencyKey,
  readCurrentCart,
  readWindows,
  scopeHeaders,
  setCartCookies,
  type PreorderWindowsPayload,
} from "./api";

function readString(data: SlotProps["data"], key: string): string {
  const value = data?.[key];
  return typeof value === "string" ? value.trim() : "";
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

/**
 * Pre-order block for `pdp.below-atc` (SPEC-pre-order §2.1).
 *
 * The slot only carries productId/productSlug/category, so windows are
 * fetched by product id and one CTA is rendered per OPEN window (variant SKU
 * labelled); the product name comes from the core product read so the
 * button's accessible name names the product. A backorder product renders
 * nothing (backorder takes precedence); a product with no window renders
 * nothing. While loading, a fixed-height skeleton reserves the space so the
 * page does not shift (no CLS); a failed fetch also renders nothing rather
 * than a broken block.
 */
export function PreorderPdpBlock({ locale, data }: SlotProps) {
  const copy = useCopy().preorder;
  const productId = readString(data, "productId");
  const productSlug = readString(data, "productSlug");
  const [payload, setPayload] = useState<PreorderWindowsPayload | null>(null);
  const [productName, setProductName] = useState("");
  const [loaded, setLoaded] = useState(false);
  const [addingVariant, setAddingVariant] = useState<string | null>(null);
  const [error, setError] = useState("");

  useEffect(() => {
    if (productId === "") {
      setLoaded(true);
      return;
    }
    const base = apiBase();
    if (base === "") {
      setLoaded(true);
      return;
    }
    const controller = new AbortController();
    void (async () => {
      try {
        const [windowsResponse, productResponse] = await Promise.all([
          fetch(`${extensionBase()}/windows?product_id=${encodeURIComponent(productId)}`, {
            cache: "no-store",
            headers: scopeHeaders(locale),
            signal: controller.signal,
          }),
          productSlug === ""
            ? Promise.resolve(null)
            : fetch(`${base}/api/products/${encodeURIComponent(productSlug)}`, {
                cache: "no-store",
                headers: scopeHeaders(locale),
                signal: controller.signal,
              }),
        ]);
        if (!windowsResponse.ok) throw new Error(`Pre-order windows request failed: ${windowsResponse.status}`);
        setPayload(readWindows(await windowsResponse.json()));
        if (productResponse !== null && productResponse.ok) {
          const body: unknown = await productResponse.json();
          if (isRecord(body) && body.success === true && isRecord(body.data) && typeof body.data.name === "string") {
            setProductName(body.data.name.trim());
          }
        }
      } catch {
        if (!controller.signal.aborted) setPayload(null);
      } finally {
        if (!controller.signal.aborted) setLoaded(true);
      }
    })();
    return () => controller.abort();
  }, [productId, productSlug, locale]);

  if (!loaded) {
    return (
      <div
        className="preorder-pdp preorder-pdp--loading"
        style={{ minHeight: 96 }}
        aria-busy="true"
        aria-label={copy.loadingOptions}
        data-testid="preorder-pdp-skeleton"
      />
    );
  }

  const openWindows = (payload?.windows ?? []).filter((window) => window.status === "open");
  // Backorder takes precedence and a non-preorder product has no block.
  if (payload === null || !payload.is_preorder || payload.allow_backorder || openWindows.length === 0) return null;

  const addToCart = async (variantId: string) => {
    if (addingVariant !== null) return;
    setError("");
    setAddingVariant(variantId);
    try {
      const current = readCurrentCart();
      const response = await fetch(`${extensionBase()}/cart`, {
        method: "POST",
        cache: "no-store",
        headers: {
          ...scopeHeaders(locale),
          "Content-Type": "application/json",
          "Idempotency-Key": newIdempotencyKey(),
        },
        body: JSON.stringify({
          variant_id: variantId,
          qty: 1,
          ...(current.cartId ? { cart_id: current.cartId } : {}),
          ...(current.cartToken ? { cart_token: current.cartToken } : {}),
        }),
      });
      const body: unknown = await response.json().catch(() => null);
      if (!response.ok) {
        const message =
          isRecord(body) && typeof body.message === "string" && body.message !== ""
            ? body.message
            : copy.errAdd;
        throw new Error(message);
      }
      const data = isRecord(body) && isRecord(body.data) ? body.data : null;
      const cartId = data !== null && typeof data.cart_id === "string" ? data.cart_id : current.cartId ?? "";
      const accessToken = data !== null && typeof data.access_token === "string" ? data.access_token : current.cartToken ?? "";
      if (cartId !== "") setCartCookies(cartId, accessToken);
      window.location.assign("/cart");
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : copy.errAdd);
      setAddingVariant(null);
    }
  };

  return (
    <section className="preorder-pdp" aria-label={copy.optionsAria} data-testid="preorder-pdp">
      <p className="preorder-pdp__eyebrow">{copy.badge}</p>
      <p className="muted">{copy.payNote}</p>
      {error !== "" ? (
        <p role="alert" className="preorder-pdp__error">
          {error}
        </p>
      ) : null}
      <ul className="preorder-pdp__windows">
        {openWindows.map((window) => {
          const label = window.variant_sku !== "" ? window.variant_sku : window.variant_id;
          const expected = expectedDateLabel(window.expected_date, copy.toBeConfirmed);
          const name = productName !== "" ? productName : label;
          const accessibleName = fill(copy.accessibleName, {
            name,
            sku: window.variant_sku !== "" ? fill(copy.accessibleSku, { sku: window.variant_sku }) : "",
            date: expected,
          });
          const adding = addingVariant === window.variant_id;
          return (
            <li key={window.id} className="preorder-pdp__window">
              <span className="preorder-pdp__variant">{label}</span>
              <span className="muted">{fill(copy.expected, { date: expected })}</span>
              {window.expected_note !== null && window.expected_note !== "" ? (
                <span className="muted">{window.expected_note}</span>
              ) : null}
              <button
                className="button preorder-pdp__button"
                type="button"
                aria-label={accessibleName}
                aria-disabled={window.purchasable ? undefined : true}
                aria-busy={adding}
                disabled={adding}
                onClick={() => {
                  if (!window.purchasable || adding) return;
                  void addToCart(window.variant_id);
                }}
              >
                {adding ? copy.adding : fill(copy.cta, { date: expected })}
              </button>
              {!window.purchasable && window.reason !== "" ? <span className="muted">{window.reason}</span> : null}
            </li>
          );
        })}
      </ul>
    </section>
  );
}
