import { fill } from "@/lib/i18n";
import { BankProofPanel } from "./PaymentStep";
import type { PurchaseController } from "./usePurchaseFlow";

export function OrderResultStep({ flow }: { flow: PurchaseController }) {
  const {
    copy, order, total, money, isPending, isUnknown, paymentMethod, bankTransferInstructions, fixtureMode,
    refreshing, refreshOrder, navigate,
  } = flow;
  const method: string = order?.payment.method ?? paymentMethod;
  const methodLabel = method === "cash_on_delivery" || method === "cod"
    ? copy.purchase.cashPayment
    : method === "bank_transfer"
      ? copy.purchase.bankTransfer
      : method === "card" || method === "stripe_checkout" || method === "stripe" || method === "card_payment"
        ? copy.purchase.cardPayment
        : method.replace(/_/g, " ");
  // COD is pending by design until delivery; presenting it as a payment
  // still processing reads as a stuck checkout.
  const showPending = isPending && method !== "cash_on_delivery" && method !== "cod";
  return <div className="purchase-panel"><p className="eyebrow">{copy.purchase.confirmation}</p><h2>{showPending ? copy.purchase.securing : isUnknown ? copy.purchase.checking : copy.purchase.confirmed}</h2><p data-testid="order-number">{copy.purchase.orderWord} {order?.number ?? (fixtureMode ? "SO-100001" : "")}</p><div className="order-summary"><p><span className="muted">{copy.purchase.orderTotal}</span><strong>{money(order?.total.amount_minor ?? total, order?.total.currency)}</strong></p><p><span className="muted">{copy.purchase.orderPayment}</span><strong>{showPending ? copy.purchase.processing : isUnknown ? copy.purchase.needsReview : copy.purchase.authorized}</strong></p><p className="muted">{copy.purchase.paymentMethodLabel} <strong>{methodLabel}</strong>{order?.payment.method === "bank_transfer" || paymentMethod === "bank_transfer" ? (bankTransferInstructions ? ` · ${bankTransferInstructions}` : "") : ""}</p>{order?.pickup_point_code && <p role="note">{fill(copy.purchase.pickupAt, { code: order.pickup_point_code })}</p>}</div>{order?.delivery && <p role="note">{copy.purchase.deliveryPrefix} {order.delivery.state}. {order.delivery.mode === "downloadable" ? copy.product.dlDownload : copy.purchase.deliveryUpdate}</p>}<p role="status">{showPending ? copy.purchase.pendingNote : isUnknown ? copy.purchase.unknownNote : copy.purchase.thanksNote}</p>{(order?.payment.method === "bank_transfer" || paymentMethod === "bank_transfer") && <BankProofPanel flow={flow} order={order} variant="result" />}<button className={refreshing ? "button is-loading" : "button"} type="button" onClick={refreshOrder} aria-busy={refreshing} disabled={refreshing}>{refreshing ? copy.purchase.refreshing : copy.purchase.refresh}</button>{showPending && <button className="text-button" type="button" onClick={refreshOrder} disabled={refreshing}>{copy.purchase.checkPayment}</button>}<button className="text-button" type="button" onClick={() => navigate("account")}>{copy.purchase.viewHistory}</button><button className="text-button" type="button" onClick={() => navigate("cart")}>{copy.purchase.startAnother}</button><p className="trust-strip" role="note">{fill(copy.purchase.helpWithResult, { order: order?.number ?? "number" })} {copy.purchase.neverShare}</p></div>;
}
