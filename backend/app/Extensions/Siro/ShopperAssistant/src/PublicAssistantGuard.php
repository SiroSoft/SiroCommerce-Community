<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopperAssistant;

use Siro\Core\Env;

/**
 * Fail-closed gate for the public shopper `ask` endpoint (AUD-07).
 *
 * The public endpoint is anonymous, so it must never spend AI budget the
 * operator did not explicitly expose. It opens only when ALL hold:
 *  1. SHOPPER_ASSISTANT_PUBLIC_ENABLED=1 — explicit operator opt-in. This
 *     is the kill switch: set it to 0 to close the public surface again
 *     without touching the provider or budget config.
 *  2. A real provider is configured (AI_PROVIDER openai|ollama, with base
 *     URL + API key for openai, or an Ollama URL for ollama).
 *  3. A tenant budget is funded (AI_BUDGET_MINOR > 0).
 *
 * The per-request budget ledger (AiCostLedger) still enforces the remaining
 * budget downstream; this guard only decides whether the public surface may
 * be reached at all. Default is closed: with nothing configured the endpoint
 * answers 503 instead of consuming spend.
 *
 * The provider/budget rules mirror ProviderStatusService::aiConfigured(),
 * restricted to the providers the gateway binding actually serves
 * (openai/ollama); any other AI_PROVIDER value keeps the surface closed.
 */
final class PublicAssistantGuard
{
    public function isAvailable(): bool
    {
        if (!Env::bool('SHOPPER_ASSISTANT_PUBLIC_ENABLED', false)) {
            return false;
        }

        return $this->aiConfigured();
    }

    public function assertAvailable(): void
    {
        if (!$this->isAvailable()) {
            throw new AssistantUnavailableException('Shopper assistant is not enabled for public use.');
        }
    }

    private function aiConfigured(): bool
    {
        $provider = strtolower(trim((string) Env::get('AI_PROVIDER', 'unavailable')));
        if (!in_array($provider, ['openai', 'ollama'], true)) {
            return false;
        }
        if (max(0, (int) Env::get('AI_BUDGET_MINOR', '0')) <= 0) {
            return false;
        }
        if ($provider === 'ollama') {
            return trim((string) Env::get('AI_OLLAMA_URL', (string) Env::get('AI_BASE_URL', ''))) !== '';
        }

        return trim((string) Env::get('AI_BASE_URL', '')) !== ''
            && trim((string) Env::get('AI_API_KEY', '')) !== '';
    }
}
