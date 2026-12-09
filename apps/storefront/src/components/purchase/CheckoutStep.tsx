import { PaymentStep } from "./PaymentStep";
import { CartStep } from "./CartStep";
import { CheckoutQuoteFields } from "./CheckoutQuoteFields";
import { Slot } from "@/slots";
import type { PurchaseController } from "./usePurchaseFlow";

export function CheckoutStep({ flow, onePage = false }: { flow: PurchaseController; onePage?: boolean }) {
  const { copy, address, cart, navigate, email, setEmail, fieldErrors, error, quoteStepEnabled, commerceContext } = flow;
  // Shipping-picker slots price the checkout delivery address itself
  // (no duplicate destination form) and re-price when the address or
  // cart changes, so a stale pick never shows as selected.
  const checkoutSlotData = {
    checkoutDestination: true,
    destinationCountry: address.country,
    destinationRegion: address.city,
    cartId: cart?.id,
    cartSubtotalMinor: cart?.subtotal?.amount_minor,
    lineQuantities: cart?.lines?.map((line) => line.quantity),
    lineVariantIds: cart?.lines?.map((line) => line.product_id),
    currency: cart?.subtotal?.currency,
  };
  const emailField = (
    <label htmlFor="email">
      {copy.purchase.email}
      <input
        id="email"
        aria-label={copy.purchase.email}
        aria-invalid={Boolean(fieldErrors.email?.length)}
        aria-describedby={error ? "purchase-error" : undefined}
        type="email"
        autoComplete="email"
        value={email}
        onChange={(event) => setEmail(event.target.value)}
      />
    </label>
  );
  // Checkout-slot plugins (shipping-rate picker, delivery window, gift
  // cards, payment widgets…) render inside the checkout form, after the
  // delivery details and before payment / the place-order button. They
  // used to render after the whole purchase flow, so a shopper met the
  // shipping-method picker only below "Place order".
  if (onePage) {
    return (
      <div className="purchase-panel one-page-checkout">
        <section className="one-page-cart" aria-label={copy.purchase.cartItems}>
          <CartStep flow={flow} />
        </section>
        <section className="one-page-delivery" aria-labelledby="one-page-delivery-title">
          <h3 id="one-page-delivery-title">{copy.purchase.deliveryTitle}</h3>
          <CheckoutQuoteFields flow={flow} />
        </section>
        <Slot name="checkout" data={checkoutSlotData} />
        {emailField}
        <PaymentStep flow={flow} />
        {commerceContext && commerceContext.organization.name !== "default" && (
          <p className="muted">
            <a className="text-link" href="/quote">{copy.purchase.requestOrgQuote}</a>
          </p>
        )}
      </div>
    );
  }
  return (
    <div className="purchase-panel">
      {quoteStepEnabled ? (
        <section aria-labelledby="delivery-review-title">
          <h3 id="delivery-review-title">{copy.purchase.deliveryTitle}</h3>
          <p>{address.name}, {address.line1}, {address.city}, {address.country} {address.postal_code}</p>
          <button className="text-button" type="button" onClick={() => navigate("quote")}>
            {copy.purchase.editDelivery}
          </button>
        </section>
      ) : (
        <section aria-label={copy.purchase.deliveryTitle}>
          <h3>{copy.purchase.deliveryTitle}</h3>
          <CheckoutQuoteFields flow={flow} />
        </section>
      )}
      <Slot name="checkout" data={checkoutSlotData} />
      {emailField}
      <PaymentStep flow={flow} />
    </div>
  );
}
