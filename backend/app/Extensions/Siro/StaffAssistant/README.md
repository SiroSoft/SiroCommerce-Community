# Staff Assistant

Read-only AI assistant for admin and staff.

- Route: `POST /api/ext/siro/staff-assistant/admin/ask`
- Optional context: `order_id`, `product_id`, `customer_id`
- Context is gated by `StaffAssistantPolicy`: owners have broad read-only
  access, other roles follow the existing `orders`, `products` and `customers`
  capabilities. Customer PII is owner-only; other roles get a masked name and no
  email.
- Only scoped order/product facts and safe customer facts are sent to the
  existing AI gateway. Payment, token and password fields are never included.
- No refunds, price changes, inventory writes, or order transitions.
- Admin surface: Extensions -> Staff Assistant -> chat panel + provider status.
- Tool scope (AUD-03, known gap): the assistant can only ground on
  order/product/customer facts. Revenue, inventory, extensions/system and
  aggregate reports are NOT exposed yet — that is a product feature, not a
  bypass, and is out of scope for this version.

## Cost & operations

- The staff endpoint is auth-gated (`cap:staff-assistant:ask`, `throttle:20,1`)
  and is NOT affected by `SHOPPER_ASSISTANT_PUBLIC_ENABLED` (that flag only
  gates the public shopper endpoint).
- It spends from the same tenant budget as the shopper assistant:
  `AI_BUDGET_MINOR` funds the tenant (`ai_budgets` table, seeded from env on
  first use; default 0 = closed). An unfunded or exhausted budget answers
  `budget_exceeded` without calling the provider.
- Cost per request (defaults): 25 minor per answer
  (`ASSISTANT_ANSWER_COST_MINOR`) + 10 minor per translation
  (`ASSISTANT_TRANSLATION_COST_MINOR`). A non-English question can make up
  to 3 model calls (translate in, answer, translate out); repeated text is
  served from the translation cache (`ASSISTANT_TRANSLATION_CACHE_SECONDS`,
  default 900s) instead of a new call.
- Provider defaults: `AI_MAX_OUTPUT_TOKENS=4096`, `AI_TIMEOUT_SECONDS=120`
  (reasoning models need the larger output budget; 512/2048 produced no
  content in dogfood).
- Provider setup: `AI_PROVIDER=openai|ollama` with `AI_BASE_URL` + `AI_API_KEY`
  (or `AI_OLLAMA_URL`). `AI_PROVIDER=unavailable` (the default) means no
  model call is possible. Check `ProviderStatusService` / the launch
  checklist for the configured state.
- Before relying on it: fund a deliberate budget cap and watch spend in the
  `ai_budgets` table and the AI audit ledger (task/status/provider/model/usage
  only — prompts and PII are never stored).
- Customer context is fail-closed on scope: a customer profile is only
  readable when an order for that customer exists in the current
  store/channel scope, so a global customer profile cannot be read
  cross-store through the assistant.
