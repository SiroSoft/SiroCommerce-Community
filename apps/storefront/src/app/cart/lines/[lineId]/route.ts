import { NextResponse } from "next/server";
import { cookies } from "next/headers";
import { commerceRequest, isCartMissingError, loadCartSnapshot } from "@/lib/cart-server";
import { CART_COOKIE, CART_TOKEN_COOKIE, readCartId, toDisplayCart } from "@/lib/cart-session";

export const dynamic = "force-dynamic";

/**
 * Bag line mutations for the client cart drawer (PATCH quantity, DELETE line).
 *
 * Same reason as `../snapshot/route`: the cart id/token live in httpOnly
 * cookies, so the browser cannot call the commerce API directly. These
 * routes read the cookies server-side, proxy the mutation to the commerce
 * API, and return the fresh display cart. Prices and totals are resolved by
 * the commerce API; nothing the browser sends influences what is charged.
 */

async function currentCart(): Promise<{ cartId: string; cartToken?: string } | undefined> {
  const store = await cookies();
  const cartId = readCartId(store.get(CART_COOKIE)?.value);
  if (!cartId) return undefined;
  const cartToken = store.get(CART_TOKEN_COOKIE)?.value;
  return { cartId, ...(cartToken ? { cartToken } : {}) };
}

async function freshDisplayCart(): Promise<NextResponse> {
  const snapshot = await loadCartSnapshot();
  if (!snapshot) return NextResponse.json({ success: false, error: "cart_not_found" }, { status: 404 });
  return NextResponse.json({ success: true, data: toDisplayCart(snapshot) });
}

export async function PATCH(request: Request, { params }: { params: Promise<{ lineId: string }> }): Promise<NextResponse> {
  const cart = await currentCart();
  if (!cart) return NextResponse.json({ success: false, error: "cart_not_found" }, { status: 404 });
  const lineId = (await params).lineId;
  if (!lineId) return NextResponse.json({ success: false, error: "line_not_found" }, { status: 404 });
  const body = (await request.json().catch(() => undefined)) as { qty?: unknown } | undefined;
  const qty = Number(body?.qty);
  if (!Number.isSafeInteger(qty) || qty < 1 || qty > 99) {
    return NextResponse.json({ success: false, error: "quantity_out_of_range" }, { status: 400 });
  }
  try {
    await commerceRequest(`/api/carts/${encodeURIComponent(cart.cartId)}/lines/${encodeURIComponent(lineId)}`, {
      method: "PATCH",
      body: { qty },
      ...(cart.cartToken ? { cartToken: cart.cartToken } : {}),
    });
    return await freshDisplayCart();
  } catch (error) {
    if (isCartMissingError(error)) return NextResponse.json({ success: false, error: "cart_not_found" }, { status: 404 });
    return NextResponse.json({ success: false, error: "cart_update_failed" }, { status: 502 });
  }
}

export async function DELETE(_request: Request, { params }: { params: Promise<{ lineId: string }> }): Promise<NextResponse> {
  const cart = await currentCart();
  if (!cart) return NextResponse.json({ success: false, error: "cart_not_found" }, { status: 404 });
  const lineId = (await params).lineId;
  if (!lineId) return NextResponse.json({ success: false, error: "line_not_found" }, { status: 404 });
  try {
    await commerceRequest(`/api/carts/${encodeURIComponent(cart.cartId)}/lines/${encodeURIComponent(lineId)}`, {
      method: "DELETE",
      ...(cart.cartToken ? { cartToken: cart.cartToken } : {}),
    });
    return await freshDisplayCart();
  } catch (error) {
    if (isCartMissingError(error)) return NextResponse.json({ success: false, error: "cart_not_found" }, { status: 404 });
    return NextResponse.json({ success: false, error: "cart_update_failed" }, { status: 502 });
  }
}
