<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Launch\Application\ProviderStatusService;
use PHPUnit\Framework\TestCase;

final class ProviderStatusServiceTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'PAYMENT_DEFAULT_PROVIDER', 'PAYMENT_MODE', 'VNPAY_TMN_CODE', 'VNPAY_HASH_SECRET',
            'MOMO_PARTNER_CODE', 'MOMO_ACCESS_KEY', 'MOMO_SECRET_KEY', 'MOMO_API_URL',
            'SHIPPING_PROVIDER', 'SHIPPING_DEFAULT_PROVIDER', 'GHN_ENV', 'GHN_TOKEN', 'GHN_SHOP_ID',
            'VIETTELPOST_API_URL', 'VIETTELPOST_USERNAME', 'VIETTELPOST_PASSWORD', 'DHL_MODE',
        ] as $key) {
            $this->env[$key] = getenv($key);
            putenv($key);
            unset($_ENV[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    public function testVnProvidersAreExposedAsNamesAndBooleansOnly(): void
    {
        $this->setEnv([
            'PAYMENT_DEFAULT_PROVIDER' => 'vnpay',
            'PAYMENT_MODE' => 'sandbox',
            'VNPAY_TMN_CODE' => 'tmn-live-123',
            'VNPAY_HASH_SECRET' => 'hash-secret-xyz',
            'SHIPPING_PROVIDER' => 'ghn',
            'GHN_ENV' => 'sandbox',
            'GHN_TOKEN' => 'ghn-token-xyz',
            'GHN_SHOP_ID' => 'shop-123',
        ]);

        $status = (new ProviderStatusService())->status();
        self::assertSame('vnpay', $status['payment']['provider']);
        self::assertTrue($status['payment']['configured']);
        self::assertSame('ghn', $status['shipping']['provider']);
        self::assertSame('sandbox', $status['shipping']['mode']);
        self::assertTrue($status['shipping']['configured']);
        $encoded = (string) json_encode($status);
        self::assertStringNotContainsString('tmn-live-123', $encoded);
        self::assertStringNotContainsString('hash-secret-xyz', $encoded);
        self::assertStringNotContainsString('ghn-token-xyz', $encoded);
    }

    public function testMomoAndViettelPostStatusAreConfigurationOnly(): void
    {
        $this->setEnv([
            'PAYMENT_DEFAULT_PROVIDER' => 'momo',
            'PAYMENT_MODE' => 'production',
            'MOMO_PARTNER_CODE' => 'MOMO',
            'MOMO_ACCESS_KEY' => 'ACCESS',
            'MOMO_SECRET_KEY' => 'SECRET',
            'SHIPPING_PROVIDER' => 'viettelpost',
            'VIETTELPOST_API_URL' => 'https://sandbox.viettelpost.vn',
            'VIETTELPOST_USERNAME' => 'partner-user',
            'VIETTELPOST_PASSWORD' => 'partner-pass',
        ]);

        $status = (new ProviderStatusService())->status();
        self::assertSame('momo', $status['payment']['provider']);
        self::assertTrue($status['payment']['configured']);
        self::assertSame('viettelpost', $status['shipping']['provider']);
        self::assertSame('sandbox', $status['shipping']['mode']);
        self::assertTrue($status['shipping']['configured']);
        self::assertSame(['provider', 'mode', 'configured'], array_keys($status['payment']));
        self::assertSame(['provider', 'mode', 'configured'], array_keys($status['shipping']));
    }

    public function testMissingVnCredentialsReportNotConfigured(): void
    {
        $this->setEnv([
            'PAYMENT_DEFAULT_PROVIDER' => 'momo',
            'PAYMENT_MODE' => 'sandbox',
            'MOMO_PARTNER_CODE' => '',
            'MOMO_ACCESS_KEY' => '',
            'MOMO_SECRET_KEY' => '',
            'SHIPPING_PROVIDER' => 'ghn',
            'GHN_TOKEN' => '',
            'GHN_SHOP_ID' => '',
        ]);

        $status = (new ProviderStatusService())->status();
        self::assertFalse($status['payment']['configured']);
        self::assertFalse($status['shipping']['configured']);
    }

    // ------------------------------------------------------------ lane-A top-up

    /** @var array<string, string|false> */
    private array $extraBackup = [];

    /** @param array<string, string> $values */
    private function setEnvBackedUp(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, $this->extraBackup)) {
                $existing = $_ENV[$key] ?? getenv($key);
                $this->extraBackup[$key] = is_string($existing) ? $existing : false;
            }
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    private function restoreExtraEnv(): void
    {
        foreach ($this->extraBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        $this->extraBackup = [];
    }

    public function testStatusCodAndNativeDefaults(): void
    {
        $this->setEnvBackedUp([
            'APP_ENV' => 'testing', 'PAYMENT_DEFAULT_PROVIDER' => 'cod', 'PAYMENT_MODE' => 'sandbox',
            'SHIPPING_PROVIDER' => 'native', 'CATALOG_SEARCH_PROVIDER' => 'native',
            'SEARCH_URL' => '', 'SEARCH_API_KEY' => '', 'MAIL_PROVIDER' => 'null',
            'AI_PROVIDER' => 'unavailable', 'AI_BUDGET_MINOR' => '0',
        ]);
        try {
            $status = (new ProviderStatusService())->status();
            self::assertSame('cod', $status['payment']['provider']);
            self::assertSame('sandbox', $status['payment']['mode']);
            self::assertTrue($status['payment']['configured']);
            self::assertSame('native', $status['shipping']['provider']);
            self::assertTrue($status['shipping']['configured']);
            self::assertSame('null', $status['mail']['provider']);
            self::assertFalse($status['mail']['configured']);
            self::assertSame('native', $status['search']['provider']);
            self::assertFalse($status['search']['url_configured']);
            self::assertTrue($status['search']['configured']);
            self::assertSame('unavailable', $status['ai']['provider']);
            self::assertFalse($status['ai']['budget_configured']);
            self::assertFalse($status['ai']['configured']);
        } finally {
            $this->restoreExtraEnv();
        }
    }

    public function testStatusUnknownProvidersAreUnconfigured(): void
    {
        $this->setEnvBackedUp([
            'PAYMENT_DEFAULT_PROVIDER' => 'bitcoin', 'SHIPPING_PROVIDER' => 'weird',
            'CATALOG_SEARCH_PROVIDER' => 'weird',
        ]);
        try {
            $service = new ProviderStatusService();
            self::assertFalse($service->paymentConfigured('bitcoin'));
            self::assertFalse($service->shippingConfigured('weird'));
            self::assertFalse($service->searchConfigured('weird'));
            $status = $service->status();
            self::assertFalse($status['payment']['configured']);
            self::assertFalse($status['shipping']['configured']);
            self::assertFalse($status['search']['configured']);
        } finally {
            $this->restoreExtraEnv();
        }
    }

    public function testStatusPaymentCredentialGroups(): void
    {
        $service = new ProviderStatusService();
        // Every credential-backed provider is unconfigured with no keys.
        foreach (['stripe', 'paypal', 'adyen', 'authorize_net', 'square'] as $provider) {
            self::assertFalse($service->paymentConfigured($provider), $provider);
        }
        $this->setEnvBackedUp(['STRIPE_SECRET_KEY' => 'sk_test_x']);
        try {
            // Stripe needs both groups; one group is not enough.
            self::assertFalse($service->paymentConfigured('stripe'));
            $this->setEnvBackedUp(['STRIPE_WEBHOOK_SECRET' => 'whsec_x']);
            self::assertTrue($service->paymentConfigured('stripe'));
            // PayPal alias keys satisfy its groups.
            $this->setEnvBackedUp([
                'PAYMENT_PAYPAL_ACCESS_TOKEN' => 'tok', 'PAYMENT_PAYPAL_WEBHOOK_SECRET' => 'sec',
            ]);
            self::assertTrue($service->paymentConfigured('paypal'));
        } finally {
            $this->restoreExtraEnv();
        }
    }

    public function testStatusShippingFlatDhlAndModes(): void
    {
        $service = new ProviderStatusService();
        self::assertTrue($service->shippingConfigured('native'));
        // Flat-rate is only configured when the extension is enabled.
        self::assertFalse($service->shippingConfigured('flat'));
        self::assertFalse($service->shippingConfigured('dhl'));

        $this->setEnvBackedUp([
            'DHL_API_KEY' => 'key', 'DHL_API_SECRET' => 'secret', 'DHL_API_URL' => 'not-a-url',
        ]);
        try {
            self::assertFalse($service->shippingConfigured('dhl'));
            $this->setEnvBackedUp(['DHL_API_URL' => 'https://api.dhl.test']);
            self::assertTrue($service->shippingConfigured('dhl'));
            self::assertSame('sandbox', (new ProviderStatusService())->status()['shipping']['mode']);
            $this->setEnvBackedUp(['DHL_MODE' => 'api']);
            self::assertSame('api', (new ProviderStatusService())->status()['shipping']['mode']);
        } finally {
            $this->restoreExtraEnv();
        }
    }

    public function testStatusSearchConfigured(): void
    {
        $service = new ProviderStatusService();
        self::assertTrue($service->searchConfigured('native'));
        self::assertFalse($service->searchConfigured('weird'));

        $this->setEnvBackedUp([
            'CATALOG_SEARCH_PROVIDER' => 'meili',
            'SEARCH_URL' => 'https://search.example.test',
        ]);
        try {
            self::assertFalse($service->searchConfigured('meili'));
            $status = (new ProviderStatusService())->status();
            self::assertTrue($status['search']['url_configured']);
            self::assertFalse($status['search']['configured']);
            $this->setEnvBackedUp(['SEARCH_API_KEY' => 'key']);
            self::assertTrue($service->searchConfigured('meili'));
            self::assertTrue($service->searchConfigured('meilisearch'));
            self::assertTrue($service->searchConfigured('opensearch'));
            self::assertTrue($service->searchConfigured('elasticsearch'));
        } finally {
            $this->restoreExtraEnv();
        }
    }

    public function testStatusAiConfigured(): void
    {
        $this->setEnvBackedUp(['AI_PROVIDER' => 'openai', 'AI_BUDGET_MINOR' => '0']);
        try {
            $status = (new ProviderStatusService())->status();
            self::assertFalse($status['ai']['budget_configured']);
            self::assertFalse($status['ai']['configured']);

            // Ollama needs only a URL (AI_OLLAMA_URL or the AI_BASE_URL fallback).
            $this->setEnvBackedUp(['AI_PROVIDER' => 'ollama', 'AI_BUDGET_MINOR' => '100']);
            $status = (new ProviderStatusService())->status();
            self::assertTrue($status['ai']['budget_configured']);
            self::assertFalse($status['ai']['configured']);
            $this->setEnvBackedUp(['AI_BASE_URL' => 'http://localhost:11434']);
            self::assertTrue((new ProviderStatusService())->status()['ai']['configured']);
            $this->setEnvBackedUp(['AI_BASE_URL' => '', 'AI_OLLAMA_URL' => 'http://localhost:11434']);
            self::assertTrue((new ProviderStatusService())->status()['ai']['configured']);

            // Other providers need both a base URL and an API key.
            $this->setEnvBackedUp(['AI_PROVIDER' => 'openai', 'AI_OLLAMA_URL' => '', 'AI_BASE_URL' => 'https://api.openai.test']);
            self::assertFalse((new ProviderStatusService())->status()['ai']['configured']);
            $this->setEnvBackedUp(['AI_API_KEY' => 'sk-x']);
            self::assertTrue((new ProviderStatusService())->status()['ai']['configured']);
        } finally {
            $this->restoreExtraEnv();
        }
    }

    public function testStatusMailConfigured(): void
    {
        $this->setEnvBackedUp([
            'MAIL_PROVIDER' => 'smtp', 'MAIL_SMTP_HOST' => 'smtp.example.test',
            'MAIL_FROM' => 'orders@example.test',
        ]);
        try {
            $status = (new ProviderStatusService())->status();
            self::assertSame('smtp', $status['mail']['provider']);
            self::assertTrue($status['mail']['configured']);
        } finally {
            $this->restoreExtraEnv();
        }
    }

    /** @param array<string, string> $values */
    private function setEnv(array $values): void
    {
        foreach ($values as $key => $value) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}
