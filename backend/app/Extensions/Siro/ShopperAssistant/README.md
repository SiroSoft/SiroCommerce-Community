# Shopper Assistant

Public, read-only storefront assistant.

- Route: `POST /api/ext/siro/shopper-assistant/public/ask` (`optional-auth`)
- Optional context: `product_id`, `product_slug`, `order_id` + `order_token`
- Product facts are public; order facts are added only after a signed-in
  customer owns the order or a guest presents the order access token.
- Failed order verification adds no context, so existence is never revealed.
- Order facts are limited to number, state, currency, total, created_at and
  line item names/qty. No payment, address, email, token or customer id.
- Storefront surface: floating widget registered on the `header` slot.
- The widget shows a friendly "unavailable" message for any non-2xx answer,
  including the 503 below, so a closed assistant never breaks the PDP.

## Cost & operations (AUD-07, fail-closed)

The public endpoint is anonymous, so it is **closed by default** and can only
spend AI budget the operator explicitly exposed. It opens only when ALL hold:

1. `SHOPPER_ASSISTANT_PUBLIC_ENABLED=1` — explicit opt-in. This is the kill
   switch: set it back to `0` to close the public surface without touching
   the provider or budget config.
2. A real provider is configured: `AI_PROVIDER=openai` with `AI_BASE_URL` +
   `AI_API_KEY`, or `AI_PROVIDER=ollama` with `AI_OLLAMA_URL`.
3. A budget is funded: `AI_BUDGET_MINOR > 0`.

With anything missing the endpoint answers **503** (`Shopper assistant is
not enabled for public use`) before doing any product/order lookup, so a
closed endpoint does no work and consumes no spend. The per-request budget
ledger still enforces the remaining budget downstream: an unfunded or
exhausted tenant budget answers `budget_exceeded` without calling the
provider, and a zero-cost reservation is only allowed on a funded budget
(`PersistentAiCostLedger`).

- Cost per request (defaults): 25 minor per answer
  (`ASSISTANT_ANSWER_COST_MINOR`) + 10 minor per translation
  (`ASSISTANT_TRANSLATION_COST_MINOR`). A non-English question can make up
  to 3 model calls (translate in, answer, translate out); repeated text is
  served from the translation cache (`ASSISTANT_TRANSLATION_CACHE_SECONDS`,
  default 900s) instead of a new call.
- Rate limit: 20 requests/min per IP (`throttle:20,1` on the route).
- Provider defaults: `AI_MAX_OUTPUT_TOKENS=4096`, `AI_TIMEOUT_SECONDS=120`
  (reasoning models need the larger output budget; 512/2048 produced no
  content in dogfood).
- Before exposing: set the budget to a deliberate cap, enable the flag, and
  watch spend in the `ai_budgets` table and the AI audit ledger. Blocked
  public requests are visible as HTTP 503s, not audit rows, so monitor them
  in the HTTP logs.
- The staff assistant is auth-gated (`cap:staff-assistant:ask`) and is not
  affected by this flag.
