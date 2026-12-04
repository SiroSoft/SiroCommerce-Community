<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ProviderReadiness;
use PHPUnit\Framework\TestCase;

final class ProviderReadinessTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['APP_ENV', 'PAYMENT_MODE', 'PAYMENT_DEFAULT_PROVIDER', 'PAYPAL_ACCESS_TOKEN', 'PAYPAL_WEBHOOK_SECRET', 'SHIPPING_DEFAULT_PROVIDER', 'DHL_MODE', 'DHL_API_URL', 'DHL_API_KEY', 'DHL_API_SECRET', 'DHL_WEBHOOK_SECRET', 'TAX_PROVIDER', 'GHN_ENV', 'GHN_TOKEN', 'GHN_SHOP_ID', 'VIETTELPOST_API_URL', 'VIETTELPOST_USERNAME', 'VIETTELPOST_PASSWORD', 'ADYEN_API_KEY', 'ADYEN_WEBHOOK_SECRET', 'AUTHORIZENET_TRANSACTION_KEY', 'AUTHORIZENET_WEBHOOK_SECRET', 'SQUARE_ACCESS_TOKEN', 'SQUARE_WEBHOOK_SIGNATURE_KEY', 'VNPAY_TMN_CODE', 'VNPAY_HASH_SECRET', 'MOMO_PARTNER_CODE', 'MOMO_ACCESS_KEY', 'MOMO_SECRET_KEY', 'TRANSACTIONAL_MESSAGE_MODE'] as $name) {
            $this->environment[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) $value === false ? putenv($name) : putenv($name . '=' . $value);
        parent::tearDown();
    }

    public function testProductionReadinessFailsWithoutSecrets(): void
    {
        putenv('APP_ENV=production');
        $result = ProviderReadiness::check();
        self::assertFalse($result['ready']);
        self::assertContains('STRIPE_SECRET_KEY', $result['missing']);
        self::assertArrayHasKey('ready', $result);
        self::assertArrayHasKey('missing', $result);
        self::assertArrayNotHasKey('value', $result);
    }

    public function testProductionReadinessUsesRuntimeCredentialNames(): void
    {
        putenv('APP_ENV=production');
        putenv('PAYMENT_MODE=production');
        putenv('PAYMENT_DEFAULT_PROVIDER=paypal');
        putenv('PAYPAL_ACCESS_TOKEN=access-token');
        putenv('PAYPAL_WEBHOOK_SECRET=webhook-secret');
        putenv('DHL_MODE=api');
        putenv('DHL_API_URL=https://dhl.example.test');
        putenv('DHL_API_KEY=dhl-key');
        putenv('DHL_API_SECRET=dhl-secret');
        putenv('DHL_WEBHOOK_SECRET=dhl-webhook');

        $result = ProviderReadiness::check();

        self::assertTrue($result['ready']);
        self::assertNotContains('PAYPAL_CLIENT_ID', $result['missing']);
        self::assertNotContains('ADYEN_MERCHANT_ACCOUNT', $result['missing']);
    }

    public function testInvalidProviderConfigurationFailsClosed(): void
    {
        putenv('APP_ENV=local');
        putenv('PAYMENT_DEFAULT_PROVIDER=unsupported');
        putenv('PAYMENT_MODE=invalid');

        $result = ProviderReadiness::check();

        self::assertFalse($result['ready']);
        self::assertContains('PAYMENT_DEFAULT_PROVIDER', $result['missing']);
        self::assertContains('PAYMENT_MODE=sandbox|production', $result['missing']);
    }

    public function testUnsupportedShippingProviderFailsClosedAgainstRuntimeRegistry(): void
    {
        putenv('APP_ENV=local');
        putenv('SHIPPING_DEFAULT_PROVIDER=ups');

        $result = ProviderReadiness::check();

        self::assertFalse($result['ready']);
        self::assertContains('SHIPPING_DEFAULT_PROVIDER=dhl', $result['missing']);
        self::assertSame('ups', $result['shipping']['provider']);
    }

    public function testUnsupportedTaxProviderFailsClosed(): void
    {
        putenv('APP_ENV=local');
        putenv('TAX_PROVIDER=external');

        $result = ProviderReadiness::check();

        self::assertFalse($result['ready']);
        self::assertContains('TAX_PROVIDER=native', $result['missing']);
        self::assertSame('external', $result['tax']['provider']);
    }

    public function testTransactionalEmailReadinessIsVisibleWithoutLeakingSecrets(): void
    {
        foreach (['MAIL_SMTP_HOST', 'MAIL_FROM'] as $name) { putenv($name); unset($_ENV[$name]); }
        try {
            $result = ProviderReadiness::check();
            self::assertFalse($result['transactional_email']['configured']);
            putenv('MAIL_SMTP_HOST=smtp.example.test');
            $_ENV['MAIL_SMTP_HOST'] = 'smtp.example.test';
            putenv('MAIL_FROM=shop@example.test');
            $_ENV['MAIL_FROM'] = 'shop@example.test';
            $result = ProviderReadiness::check();
            self::assertTrue($result['transactional_email']['configured']);
            self::assertStringNotContainsString('smtp.example.test', (string) json_encode($result));
            self::assertStringNotContainsString('shop@example.test', (string) json_encode($result));
        } finally {
            foreach (['MAIL_SMTP_HOST', 'MAIL_FROM'] as $name) { putenv($name); unset($_ENV[$name]); }
        }
    }

    public function testGhnShippingModeIsReported(): void
    {
        putenv('APP_ENV=local');
        putenv('SHIPPING_DEFAULT_PROVIDER=ghn');
        putenv('GHN_ENV=sandbox');
        $result = ProviderReadiness::check();
        self::assertSame('ghn', $result['shipping']['provider']);
        self::assertSame('sandbox', $result['shipping']['mode']);
        putenv('GHN_ENV=production');
        self::assertSame('production', ProviderReadiness::check()['shipping']['mode']);
    }

    public function testViettelPostShippingModeFollowsApiUrl(): void
    {
        putenv('APP_ENV=local');
        putenv('SHIPPING_DEFAULT_PROVIDER=viettelpost');
        putenv('VIETTELPOST_API_URL=https://sandbox.viettelpost.example.test/api');
        self::assertSame('sandbox', ProviderReadiness::check()['shipping']['mode']);
        putenv('VIETTELPOST_API_URL=https://api.viettelpost.example.test/api');
        self::assertSame('production', ProviderReadiness::check()['shipping']['mode']);
    }

    public function testProductionGhnRequiresProductionEnvAndSecrets(): void
    {
        putenv('APP_ENV=production');
        putenv('PAYMENT_MODE=production');
        putenv('PAYMENT_DEFAULT_PROVIDER=cod');
        putenv('TRANSACTIONAL_MESSAGE_MODE=production');
        putenv('SHIPPING_DEFAULT_PROVIDER=ghn');
        putenv('GHN_ENV=sandbox');
        $result = ProviderReadiness::check();
        self::assertFalse($result['ready']);
        self::assertContains('GHN_ENV=production', $result['missing']);
        self::assertContains('GHN_TOKEN', $result['missing']);
        self::assertContains('GHN_SHOP_ID', $result['missing']);
    }

    public function testProductionViettelPostRequiresCredentials(): void
    {
        putenv('APP_ENV=production');
        putenv('PAYMENT_MODE=production');
        putenv('PAYMENT_DEFAULT_PROVIDER=cod');
        putenv('TRANSACTIONAL_MESSAGE_MODE=production');
        putenv('SHIPPING_DEFAULT_PROVIDER=viettelpost');
        $result = ProviderReadiness::check();
        self::assertFalse($result['ready']);
        self::assertContains('VIETTELPOST_USERNAME', $result['missing']);
        self::assertContains('VIETTELPOST_PASSWORD', $result['missing']);
    }

    /** @return void */
    public function testProductionPaymentCredentialsPerProvider(): void
    {
        $cases = [
            'adyen' => 'ADYEN_API_KEY',
            'authorize_net' => 'AUTHORIZENET_TRANSACTION_KEY',
            'square' => 'SQUARE_ACCESS_TOKEN',
            'vnpay' => 'VNPAY_TMN_CODE',
            'momo' => 'MOMO_PARTNER_CODE',
        ];
        foreach ($cases as $provider => $firstKey) {
            putenv('APP_ENV=production');
            putenv('PAYMENT_MODE=production');
            putenv('PAYMENT_DEFAULT_PROVIDER=' . $provider);
            putenv('TRANSACTIONAL_MESSAGE_MODE=production');
            putenv('SHIPPING_DEFAULT_PROVIDER=dhl');
            putenv('DHL_MODE=api');
            putenv('DHL_API_URL=https://dhl.example.test');
            putenv('DHL_API_KEY=dhl-key');
            putenv('DHL_API_SECRET=dhl-secret');
            putenv('DHL_WEBHOOK_SECRET=dhl-webhook');
            $result = ProviderReadiness::check();
            self::assertContains($firstKey, $result['missing'], 'provider ' . $provider);
        }
    }
}
