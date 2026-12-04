"use client";

import { formatMinor } from "@/lib/money";
import { useCopy, useLocale } from "@/lib/i18n-client";
import type { FinancialDocuments } from "@/purchase/contracts";

export function InvoicePrint({ documents, orderNumber }: { documents: Pick<FinancialDocuments, "order_id" | "order" | "currency" | "invoices">; orderNumber?: string }) {
  const copy = useCopy().purchase;
  const locale = useLocale();
  const invoice = documents.invoices[0];
  if (!invoice) return null;

  const currency = invoice.currency ?? documents.currency;
  const amount = (value: number | undefined) => formatMinor(value, currency, locale);
  const number = orderNumber ?? documents.order?.number ?? documents.order_id;

  return (
    <section className="invoice-print" aria-labelledby="invoice-print-title">
      <style>{`@media print {
        @page { margin: 14mm; }
        body * { visibility: hidden !important; }
        .invoice-print, .invoice-print * { visibility: visible !important; }
        .invoice-print { position: absolute !important; inset: 0 auto auto 0 !important; width: 100% !important; max-width: none !important; margin: 0 !important; padding: 0 !important; border: 0 !important; box-shadow: none !important; color: #111 !important; background: #fff !important; }
        .invoice-print__actions { display: none !important; }
      }`}</style>
      <header className="invoice-print__header">
        <div>
          <p className="eyebrow">{copy.invoiceTitle}</p>
          <h2 id="invoice-print-title">{invoice.number}</h2>
        </div>
        <dl>
          <div><dt>Order</dt><dd>{number}</dd></div>
          {documents.order?.email && <div><dt>Bill to</dt><dd>{documents.order.email}</dd></div>}
          {invoice.issued_at && <div><dt>Issued</dt><dd>{new Date(invoice.issued_at).toLocaleDateString(locale)}</dd></div>}
        </dl>
      </header>
      <div className="invoice-print__lines">
        {invoice.lines?.map((line, index) => (
          <div className="invoice-print__line" key={line.id ?? `${line.name}-${index}`}>
            <span>{line.name}{line.sku ? <small>{line.sku}</small> : null}</span>
            <span>{line.qty} × {amount(line.unit_price_minor)}</span>
            <strong>{amount(line.amount_minor)}</strong>
          </div>
        ))}
      </div>
      <dl className="invoice-print__totals">
        <div><dt>Subtotal</dt><dd>{amount(invoice.subtotal_minor)}</dd></div>
        {invoice.discount_minor ? <div><dt>Discount</dt><dd>−{amount(invoice.discount_minor)}</dd></div> : null}
        {invoice.shipping_minor ? <div><dt>Shipping</dt><dd>{amount(invoice.shipping_minor)}</dd></div> : null}
        {invoice.tax_minor ? <div><dt>Tax</dt><dd>{amount(invoice.tax_minor)}</dd></div> : null}
        <div className="invoice-print__grand-total"><dt>{copy.orderTotal}</dt><dd>{amount(invoice.amount_minor)}</dd></div>
      </dl>
      <div className="invoice-print__actions">
        <button className="button" type="button" onClick={() => window.print()}>{copy.printInvoice}</button>
      </div>
    </section>
  );
}
