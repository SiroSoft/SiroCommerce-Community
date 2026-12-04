<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ProviderCertification;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubServer;

final class ProviderCertificationTest extends TestCase
{
    /** @var list<string> */
    private const ENV_KEYS = [
        'PROVIDER_LIVE_SMOKE', 'PAYMENT_DEFAULT_PROVIDER', 'PAYMENT_LIVE_SMOKE_URL', 'PAYMENT_LIVE_SMOKE_WEBHOOK_URL',
        'STRIPE_SECRET_KEY', 'PAYMENT_STRIPE_SECRET_KEY', 'PAYMENT_WEBHOOK_SECRET', 'PAYMENT_STRIPE_WEBHOOK_SECRET', 'STRIPE_WEBHOOK_SECRET',
        'TAX_PROVIDER', 'TAX_API_KEY', 'TAX_PROVIDER_API_KEY', 'TAX_WEBHOOK_SECRET', 'TAX_PROVIDER_WEBHOOK_SECRET',
        'TAX_LIVE_SMOKE_URL', 'TAX_LIVE_SMOKE_WEBHOOK_URL',
        'DHL_API_KEY', 'DHL_API_SECRET', 'DHL_WEBHOOK_SECRET', 'SHIPPING_LIVE_SMOKE_URL', 'SHIPPING_LIVE_SMOKE_WEBHOOK_URL',
        'SEARCH_PROVIDER', 'SEARCH_API_KEY', 'SEARCH_LIVE_SMOKE_URL',
    ];

    /** @var array<string, string|null> */
    private array $envBackup = [];

    /** @var string|null */
    private $sslCertFileBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_KEYS as $key) {
            $value = getenv($key);
            $this->envBackup[$key] = $value === false ? null : $value;
            putenv($key);
            unset($_ENV[$key]);
        }
        StubServer::start();
        // checkProtocol() verifies TLS peer against the default CA bundle;
        // point OpenSSL at the stub's self-signed cert so the local TLS
        // endpoint verifies (verified by probe 3 Dec 2026).
        $this->sslCertFileBackup = getenv('SSL_CERT_FILE') ?: null;
        putenv('SSL_CERT_FILE=' . sys_get_temp_dir() . '/siro-stub-tls/cert.pem');
    }

    protected function tearDown(): void
    {
        StubServer::stop();
        if ($this->sslCertFileBackup === null) {
            putenv('SSL_CERT_FILE');
        } else {
            putenv('SSL_CERT_FILE=' . $this->sslCertFileBackup);
        }
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    /** @param array<string, string> $vars */
    private function setEnv(array $vars): void
    {
        foreach ($vars as $key => $value) putenv($key . '=' . $value);
    }

    private function certUrl(string $provider, string $protocol): string
    {
        return StubServer::tlsBase() . '/provider-cert?provider=' . $provider . '&protocol=' . $protocol;
    }

    /** @param array<string, string> $vars */
    private function setLiveSmokeEnv(array $vars = []): void
    {
        $this->setEnv(array_merge([
            'PROVIDER_LIVE_SMOKE' => '1',
            'STRIPE_SECRET_KEY' => 'sk-test', 'PAYMENT_WEBHOOK_SECRET' => 'whsec-test',
            'TAX_API_KEY' => 'tax-key', 'TAX_WEBHOOK_SECRET' => 'tax-whsec',
            'DHL_API_KEY' => 'dhl-key', 'DHL_API_SECRET' => 'dhl-secret', 'DHL_WEBHOOK_SECRET' => 'dhl-whsec',
            'SEARCH_API_KEY' => 'search-key',
            'PAYMENT_LIVE_SMOKE_URL' => $this->certUrl('stripe', 'health'),
            'PAYMENT_LIVE_SMOKE_WEBHOOK_URL' => $this->certUrl('stripe', 'webhook'),
            'TAX_LIVE_SMOKE_URL' => $this->certUrl('native', 'health'),
            'TAX_LIVE_SMOKE_WEBHOOK_URL' => $this->certUrl('native', 'webhook'),
            'SHIPPING_LIVE_SMOKE_URL' => $this->certUrl('dhl', 'health'),
            'SHIPPING_LIVE_SMOKE_WEBHOOK_URL' => $this->certUrl('dhl', 'webhook'),
            'SEARCH_LIVE_SMOKE_URL' => $this->certUrl('native', 'health'),
        ], $vars));
    }

    public function testMatrixOwnsOnlyFourProviderDomains(): void
    {
        self::assertSame(['payment', 'tax', 'shipping', 'search'], array_keys(ProviderCertification::matrix()));
        self::assertNull(ProviderCertification::matrix()['search']['webhook_url']);
    }

    public function testGenericFixturesDoNotPass(): void
    {
        self::assertFalse(ProviderCertification::validHealthFixture(['status' => 'healthy'], 'stripe'));
        self::assertFalse(ProviderCertification::validWebhookFixture(['accepted' => true], 'stripe'));
        self::assertTrue(ProviderCertification::validHealthFixture(['provider' => 'stripe', 'status' => 'healthy', 'authenticated' => true, 'protocol' => 'health'], 'stripe'));
        self::assertTrue(ProviderCertification::validWebhookFixture(['provider' => 'stripe', 'accepted' => true, 'authenticated' => true, 'protocol' => 'webhook', 'event_id' => 'fixture'], 'stripe', 'fixture'));
        self::assertFalse(ProviderCertification::validWebhookFixture(['provider' => 'stripe', 'accepted' => true, 'authenticated' => true, 'protocol' => 'webhook', 'event_id' => 'other'], 'stripe', 'fixture'));
    }

    public function testDisabledOrCredentiallessCertificationIsNotProven(): void
    {
        $saved = [];
        foreach (['PROVIDER_LIVE_SMOKE', 'STRIPE_SECRET_KEY', 'PAYMENT_STRIPE_SECRET_KEY'] as $name) { $saved[$name] = getenv($name); putenv($name); }
        $result = ProviderCertification::run();
        self::assertSame('BLOCKED_EXTERNAL', $result['status']);
        self::assertSame('BLOCKED_EXTERNAL', $result['results']['payment']['health']['status']);
        foreach ($saved as $name => $value) $value === false ? putenv($name) : putenv($name . '=' . $value);
    }

    public function testRunDisabledIsBlockedExternal(): void
    {
        $result = ProviderCertification::run();
        self::assertSame('BLOCKED_EXTERNAL', $result['status']);
        self::assertSame('BLOCKED_EXTERNAL', $result['results']['payment']['health']['status']);
        self::assertSame('BLOCKED_EXTERNAL', $result['results']['payment']['webhook']['status']);
        self::assertSame('NOT_APPLICABLE', $result['results']['search']['webhook']['status']);
        self::assertSame('Provider has no inbound webhook contract', $result['results']['search']['webhook']['reason']);
        // Secrets never leak into the output matrix.
        self::assertArrayNotHasKey('credential_groups', $result['matrix']['payment']);
        self::assertArrayNotHasKey('webhook_secret', $result['matrix']['payment']);
    }

    public function testRunEnabledWithoutCredentialsIsBlocked(): void
    {
        $this->setEnv(['PROVIDER_LIVE_SMOKE' => '1']);
        $result = ProviderCertification::run();
        self::assertSame('BLOCKED_EXTERNAL', $result['status']);
        self::assertStringContainsString('STRIPE_SECRET_KEY|PAYMENT_STRIPE_SECRET_KEY', $result['results']['payment']['health']['reason']);
        self::assertStringContainsString('webhook signing secret', $result['results']['payment']['health']['reason']);
        self::assertStringContainsString('DHL_API_KEY', $result['results']['shipping']['health']['reason']);
    }

    public function testRunEnabledWithNonHttpsUrlIsBlocked(): void
    {
        $this->setLiveSmokeEnv(['PAYMENT_LIVE_SMOKE_URL' => 'http://example.com/health']);
        $result = ProviderCertification::run();
        self::assertSame('BLOCKED_EXTERNAL', $result['results']['payment']['health']['status']);
        self::assertStringContainsString('PAYMENT_LIVE_SMOKE_URL must be an HTTPS URL', $result['results']['payment']['health']['reason']);
    }

    public function testRunEnabledWithUnreachableTargetIsBlocked(): void
    {
        $this->setLiveSmokeEnv(['PAYMENT_LIVE_SMOKE_URL' => 'https://127.0.0.1:1/health']);
        $result = ProviderCertification::run();
        self::assertSame('BLOCKED', $result['results']['payment']['health']['status']);
        self::assertStringContainsString('Target was unreachable', $result['results']['payment']['health']['reason']);
        self::assertSame(0, $result['results']['payment']['health']['http_status']);
    }

    public function testRunPassesAgainstLocalStubTls(): void
    {
        $this->setLiveSmokeEnv();
        $result = ProviderCertification::run();
        self::assertSame('PASS', $result['status'], json_encode($result['results']));
        foreach (['payment', 'tax', 'shipping', 'search'] as $domain) {
            self::assertSame('PASS', $result['results'][$domain]['health']['status'], $domain);
            self::assertSame(200, $result['results'][$domain]['health']['http_status']);
            self::assertSame('https://127.0.0.1', $result['results'][$domain]['health']['endpoint']);
        }
        foreach (['payment', 'tax', 'shipping'] as $domain) {
            self::assertSame('PASS', $result['results'][$domain]['webhook']['status'], $domain);
        }
        self::assertSame('NOT_APPLICABLE', $result['results']['search']['webhook']['status']);
    }

    public function testRunFailsOnHttpErrorStatus(): void
    {
        $this->setLiveSmokeEnv([
            'PAYMENT_LIVE_SMOKE_URL' => $this->certUrl('stripe', 'health') . '&fail=500',
            'PAYMENT_LIVE_SMOKE_WEBHOOK_URL' => $this->certUrl('stripe', 'webhook') . '&fail=500',
        ]);
        $result = ProviderCertification::run();
        self::assertSame('FAIL', $result['results']['payment']['health']['status']);
        self::assertSame(500, $result['results']['payment']['health']['http_status']);
        self::assertSame('FAIL', $result['results']['payment']['webhook']['status']);
    }

    public function testRunNotProvenOnInvalidFixture(): void
    {
        $this->setLiveSmokeEnv([
            'PAYMENT_LIVE_SMOKE_URL' => $this->certUrl('stripe', 'health') . '&malformed=1',
        ]);
        $result = ProviderCertification::run();
        self::assertSame('NOT_PROVEN', $result['results']['payment']['health']['status']);
        self::assertSame(200, $result['results']['payment']['health']['http_status']);
        self::assertStringContainsString('did not satisfy the provider contract', (string) $result['results']['payment']['health']['reason']);
    }

    public function testLocalFixturesAreLocalPass(): void
    {
        $result = ProviderCertification::localFixtures();
        self::assertSame('LOCAL_PASS', $result['status']);
        self::assertSame('BLOCKED_EXTERNAL', $result['certification']);
        self::assertSame('Local fixtures do not prove live provider certification', $result['reason']);
        foreach (['payment', 'tax', 'shipping', 'search'] as $domain) {
            self::assertSame('LOCAL_PASS', $result['results'][$domain]['health']);
        }
        foreach (['payment', 'tax', 'shipping'] as $domain) {
            self::assertSame('LOCAL_PASS', $result['results'][$domain]['webhook']);
        }
        self::assertArrayNotHasKey('webhook', $result['results']['search']);
    }

    public function testMatrixPaymentProviderSwitch(): void
    {
        $this->setEnv(['PAYMENT_DEFAULT_PROVIDER' => 'paypal']);
        $matrix = ProviderCertification::matrix();
        self::assertSame('paypal', $matrix['payment']['provider']);
        self::assertSame([['PAYPAL_ACCESS_TOKEN', 'PAYMENT_PAYPAL_ACCESS_TOKEN']], $matrix['payment']['credential_groups']);
        self::assertSame('dhl', $matrix['shipping']['provider']);
        self::assertNull($matrix['search']['webhook_url']);
        self::assertSame([], $matrix['search']['webhook_secret']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('healthFixtureProvider')]
    public function testValidHealthFixtureCases(array $fixture, string $provider, bool $expected): void
    {
        self::assertSame($expected, ProviderCertification::validHealthFixture($fixture, $provider));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: bool}> */
    public static function healthFixtureProvider(): array
    {
        $good = ['provider' => 'stripe', 'status' => 'healthy', 'authenticated' => true, 'protocol' => 'health'];
        return [
            'good' => [$good, 'stripe', true],
            'provider case-insensitive' => [$good, 'STRIPE', true],
            'wrong provider' => [$good, 'paypal', false],
            'wrong status' => [array_merge($good, ['status' => 'down']), 'stripe', false],
            'unauthenticated' => [array_merge($good, ['authenticated' => false]), 'stripe', false],
            'wrong protocol' => [array_merge($good, ['protocol' => 'webhook']), 'stripe', false],
            'not an array' => [[], 'stripe', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('webhookFixtureProvider')]
    public function testValidWebhookFixtureCases(array $fixture, string $provider, ?string $eventId, bool $expected): void
    {
        self::assertSame($expected, ProviderCertification::validWebhookFixture($fixture, $provider, $eventId));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string|null, 3: bool}> */
    public static function webhookFixtureProvider(): array
    {
        $good = ['provider' => 'dhl', 'accepted' => true, 'authenticated' => true, 'protocol' => 'webhook', 'event_id' => 'provider-certification-fixture'];
        return [
            'good' => [$good, 'dhl', 'provider-certification-fixture', true],
            'any event id' => [$good, 'dhl', null, true],
            'wrong event id' => [$good, 'dhl', 'other-event', false],
            'not accepted' => [array_merge($good, ['accepted' => false]), 'dhl', null, false],
            'unauthenticated' => [array_merge($good, ['authenticated' => false]), 'dhl', null, false],
            'empty event id' => [array_merge($good, ['event_id' => '']), 'dhl', null, false],
            'wrong provider' => [$good, 'stripe', null, false],
        ];
    }
}
