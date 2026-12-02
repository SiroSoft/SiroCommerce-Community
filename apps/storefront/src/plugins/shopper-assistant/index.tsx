"use client";

import { usePathname } from "next/navigation";
import { useRef, useState, type FormEvent } from "react";
import { getCustomerAccessToken } from "@/services/customer";
import type { SlotProps } from "@/slots";

interface Source {
  label: string;
  url: string;
}

interface AssistantReply {
  status: string;
  answer: string | null;
  sources: Source[];
  reason: string | null;
}

/* Suggested questions shown under the form so the panel never opens empty.
   Clicking one fills the input (it does not submit — the shopper can edit
   first). Kept short so each chip fits on one line at 390px. */
const SUGGESTIONS = [
  "What size should I choose?",
  "How long does shipping take?",
  "Is this product in stock?",
];

function apiBase(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
}

function headers(locale?: string): Record<string, string> {
  const result: Record<string, string> = {
    Accept: "application/json",
    "Content-Type": "application/json",
    "X-Store-Id": process.env.NEXT_PUBLIC_STOREFRONT_STORE_ID ?? "default",
    "X-Channel-Id": process.env.NEXT_PUBLIC_STOREFRONT_CHANNEL_ID ?? "web",
    "X-Locale": locale?.trim() || process.env.NEXT_PUBLIC_STOREFRONT_LOCALE || "en",
    "X-Currency": process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY ?? "VND",
  };
  const feToken = process.env.NEXT_PUBLIC_FE_TOKEN;
  if (feToken) result["X-Siro-FE"] = feToken;
  return result;
}

function idempotencyKey(): string {
  if (typeof crypto !== "undefined" && typeof crypto.randomUUID === "function") {
    return `assistant-${crypto.randomUUID()}`;
  }
  return `assistant-${Date.now()}-${Math.random().toString(36).slice(2, 12)}`;
}

function productSlug(pathname: string): string | undefined {
  const match = /^\/product\/([^/?#]+)/.exec(pathname);
  return match?.[1] ? decodeURIComponent(match[1]) : undefined;
}

function readReply(payload: unknown): AssistantReply | null {
  if (typeof payload !== "object" || payload === null) return null;
  const envelope = payload as { success?: unknown; data?: unknown };
  if (envelope.success !== true || typeof envelope.data !== "object" || envelope.data === null) return null;
  const data = envelope.data as Record<string, unknown>;
  const sources = Array.isArray(data.sources)
    ? data.sources.filter((item): item is Source => typeof item === "object" && item !== null
      && typeof (item as Source).label === "string"
      && typeof (item as Source).url === "string")
    : [];
  return {
    status: typeof data.status === "string" ? data.status : "available",
    answer: typeof data.answer === "string" ? data.answer : null,
    sources,
    reason: typeof data.reason === "string" ? data.reason : null,
  };
}

export function ShopperAssistant({ locale }: SlotProps) {
  const pathname = usePathname() || "/";
  const [open, setOpen] = useState(false);
  const [question, setQuestion] = useState("");
  const [reply, setReply] = useState<AssistantReply | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [showOrderAccess, setShowOrderAccess] = useState(false);
  const [orderId, setOrderId] = useState("");
  const [orderToken, setOrderToken] = useState("");
  const questionInputRef = useRef<HTMLInputElement>(null);

  const applySuggestion = (suggestion: string) => {
    setQuestion(suggestion);
    questionInputRef.current?.focus();
  };

  const ask = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const text = question.trim();
    if (text.length < 3 || busy) return;
    setBusy(true);
    setError(null);
    try {
      const body: Record<string, string> = { question: text };
      const slug = productSlug(pathname);
      if (slug) body.product_slug = slug;
      const requestedOrderId = orderId.trim();
      const requestedOrderToken = orderToken.trim();
      if (showOrderAccess && requestedOrderId) {
        body.order_id = requestedOrderId.slice(0, 64);
        if (requestedOrderToken) body.order_token = requestedOrderToken.slice(0, 256);
      }
      const requestHeaders: Record<string, string> = { ...headers(locale), "Idempotency-Key": idempotencyKey() };
      const accessToken = getCustomerAccessToken();
      if (accessToken) requestHeaders.Authorization = `Bearer ${accessToken}`;
      const response = await fetch(`${apiBase()}/api/ext/siro/shopper-assistant/public/ask`, {
        method: "POST",
        headers: requestHeaders,
        body: JSON.stringify(body),
      });
      if (response.status === 429) {
        setError("Too many questions. Please wait a moment and try again.");
        return;
      }
      if (!response.ok) {
        setError("The assistant is unavailable right now.");
        return;
      }
      const parsed = readReply(await response.json());
      if (parsed === null) {
        setError("The assistant returned an invalid response.");
        return;
      }
      setReply(parsed);
    } catch {
      setError("The assistant is unavailable right now.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="sf-assistant">
      {open ? (
        <section
          role="dialog"
          aria-label="Shopping assistant"
          className="sf-assistant-panel"
        >
          <div className="sf-assistant-head">
            <div className="sf-assistant-brand">
              <span className="sf-assistant-avatar" aria-hidden="true">S</span>
              <h2 className="sf-assistant-title">Shopping assistant</h2>
            </div>
            <button
              type="button"
              aria-label="Close shopping assistant"
              className="sf-assistant-close"
              onClick={() => setOpen(false)}
            >
              <svg width="14" height="14" viewBox="0 0 14 14" aria-hidden="true">
                <path d="M1 1l12 12M13 1L1 13" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" />
              </svg>
            </button>
          </div>
          <p className="sf-assistant-greeting">
            Hi! Ask me about a product&rsquo;s size, shipping, stock, or anything else in the catalog.
          </p>
          <form className="sf-assistant-form" onSubmit={ask}>
            <input
              aria-label="Your question"
              className="sf-assistant-input"
              maxLength={1000}
              placeholder="Ask about a product…"
              ref={questionInputRef}
              value={question}
              onChange={(event) => setQuestion(event.target.value)}
            />
            <button type="submit" className="button sf-assistant-ask" disabled={busy || question.trim().length < 3}>
              {busy ? "..." : "Ask"}
            </button>
          </form>
          <div className="sf-assistant-suggestions" aria-label="Suggested questions">
            {SUGGESTIONS.map((suggestion) => (
              <button
                key={suggestion}
                type="button"
                className="sf-assistant-chip"
                onClick={() => applySuggestion(suggestion)}
              >
                {suggestion}
              </button>
            ))}
          </div>
          <button
            type="button"
            aria-expanded={showOrderAccess}
            aria-controls="shopper-order-access"
            className="sf-assistant-order-toggle"
            onClick={() => setShowOrderAccess((value) => !value)}
          >
            {showOrderAccess ? "Hide order details" : "Have an order? Add order details"}
          </button>
          {showOrderAccess && (
            <div id="shopper-order-access" className="sf-assistant-order">
              <label className="sf-assistant-order-label" htmlFor="shopper-order-id">
                Order ID
                <input
                  id="shopper-order-id"
                  className="sf-assistant-input"
                  autoComplete="off"
                  maxLength={64}
                  placeholder="From your order confirmation"
                  value={orderId}
                  onChange={(event) => setOrderId(event.target.value)}
                />
              </label>
              <label className="sf-assistant-order-label" htmlFor="shopper-order-token">
                Order access token
                <input
                  id="shopper-order-token"
                  type="password"
                  className="sf-assistant-input"
                  autoComplete="off"
                  maxLength={256}
                  placeholder="Only for a guest order"
                  value={orderToken}
                  onChange={(event) => setOrderToken(event.target.value)}
                />
              </label>
              <p className="sf-assistant-note">
                Only add details for your own order. Signed-in customers do not need a token.
              </p>
            </div>
          )}
          {error && <p role="alert" className="sf-assistant-error">{error}</p>}
          {reply && (
            <div className="sf-assistant-reply">
              {reply.answer && <p>{reply.answer}</p>}
              {!reply.answer && <p role="status" className="sf-assistant-muted">The assistant could not answer that yet.</p>}
              {reply.sources.length > 0 && (
                <ul className="sf-assistant-sources">
                  {reply.sources.map((source) => (
                    <li key={source.url}><a className="sf-assistant-source-link" href={source.url}>{source.label}</a></li>
                  ))}
                </ul>
              )}
            </div>
          )}
          <p className="sf-assistant-note">Answers are read-only and may be limited to the current product and catalog.</p>
        </section>
      ) : null}
      {open ? null : (
        <button
          type="button"
          aria-label="Open shopping assistant"
          aria-expanded={open}
          className="button sf-assistant-toggle"
          onClick={() => setOpen((value) => !value)}
        >
          Ask
        </button>
      )}
    </div>
  );
}
