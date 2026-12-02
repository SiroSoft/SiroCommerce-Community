import { NextResponse } from "next/server";
import { loadCartSnapshot } from "@/lib/cart-server";
import { toDisplayCart } from "@/lib/cart-session";
import { requestScope } from "@/lib/request-locale";

export const dynamic = "force-dynamic";

/**
 * GET-only bag snapshot for the client cart drawer.
 *
 * The cart id/token live in httpOnly cookies, so the browser cannot call the
 * commerce API directly (document.cookie never sees the cart id). This route
 * reads the cookies server-side and returns the display cart, so the drawer
 * can show the real bag on every page instead of only optimistic quick-add
 * lines. No mutation happens here.
 */
export async function GET(): Promise<NextResponse> {
  try {
    const snapshot = await loadCartSnapshot();
    if (!snapshot) {
      const scope = await requestScope();
      return NextResponse.json({
        success: true,
        data: { id: "", lines: [], subtotal: { amount_minor: 0, currency: scope.currency } },
      });
    }
    return NextResponse.json({ success: true, data: toDisplayCart(snapshot) });
  } catch {
    return NextResponse.json({ success: false, error: "cart_snapshot_failed" }, { status: 502 });
  }
}
