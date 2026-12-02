import { NextResponse } from "next/server";
import { addVariantToCart } from "@/lib/cart-server";

export const dynamic = "force-dynamic";

/**
 * POST-only bag mutation. The browser submits a variant id and quantity; the
 * commerce API resolves price, name and currency, then redirects to a clean
 * `/cart` URL so no cart state ever lives in the query string.
 *
 * Redirect targets are built from the request URL's own origin — the
 * storefront the browser posted to. They must NEVER come from the commerce
 * API base: `publicOrigin()` falls back to `STOREFRONT_API_BASE_URL` on
 * localhost, which used to send a failed add to `<api-base>/cart?add=failed`.
 *
 * On a mutation failure the shopper stays on the page they came from
 * (same-origin Referer, `add=failed` flag for the inline error state) and
 * only falls back to `/cart?add=failed` when there is no usable referer.
 */
export async function POST(request: Request): Promise<NextResponse> {
  const origin = new URL(request.url).origin;
  const bag = new URL("/cart", origin);
  const form = await request.formData().catch(() => undefined);
  const productId = String(form?.get("product_id") ?? "").trim();
  const rawQuantity = Number(form?.get("quantity") ?? 1);
  const quantity = Number.isSafeInteger(rawQuantity) && rawQuantity > 0 ? Math.min(99, rawQuantity) : 1;
  const slotStart = String(form?.get("slot_start") ?? "").trim() || undefined;
  const buyNow = String(form?.get("redirect") ?? "").trim() === "checkout" || new URL(request.url).searchParams.get("redirect") === "checkout";
  const destination = buyNow ? new URL("/checkout", origin) : bag;
  // Reject missing/placeholder variants before any commerce mutation.
  if (!productId || productId.length > 120 || /^(undefined|null|nan)$/i.test(productId)) return NextResponse.redirect(bag, 303);
  if (slotStart && slotStart.length > 120) return NextResponse.redirect(bag, 303);
  try {
    await addVariantToCart(productId, quantity, slotStart);
  } catch (error) {
    console.error("cart_add_failed", error instanceof Error ? error.message : error);
    return NextResponse.redirect(returnToOnFailure(request, origin), 303);
  }
  destination.searchParams.set("added", "1");
  return NextResponse.redirect(destination, 303);
}

/**
 * Failure return target: the same-origin page the shopper posted from, with
 * any stale success flags stripped and `add=failed` set so the page can
 * render its inline error state. Falls back to `/cart?add=failed` when the
 * referer is missing, cross-origin, unparsable, or the cart itself.
 */
function returnToOnFailure(request: Request, origin: string): URL {
  const fallback = new URL("/cart", origin);
  fallback.searchParams.set("add", "failed");
  const referer = request.headers.get("referer");
  if (!referer) return fallback;
  let target: URL;
  try {
    target = new URL(referer);
  } catch {
    return fallback;
  }
  if (!sameOriginAllowingLoopbackAliases(target, new URL(origin))) return fallback;
  if (target.pathname === "/cart" || target.pathname.startsWith("/cart/")) return fallback;
  target.searchParams.delete("added");
  target.searchParams.delete("updated");
  target.searchParams.delete("removed");
  target.searchParams.set("add", "failed");
  return target;
}

const LOOPBACK_HOSTS = new Set(["localhost", "127.0.0.1", "[::1]"]);

/**
 * Same-origin check that treats the loopback spellings as one origin:
 * the dev server reports `request.url` as `localhost` even when the browser
 * reached it at `127.0.0.1` (same scheme + port), so a strict origin
 * comparison would bounce every local add-to-cart failure to the cart.
 * Non-loopback hosts must still match exactly.
 */
function sameOriginAllowingLoopbackAliases(a: URL, b: URL): boolean {
  if (a.origin === b.origin) return true;
  return a.protocol === b.protocol
    && a.port === b.port
    && LOOPBACK_HOSTS.has(a.hostname.toLowerCase())
    && LOOPBACK_HOSTS.has(b.hostname.toLowerCase());
}
