<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\PaymentLaunchCertification;
use PHPUnit\Framework\TestCase;

final class PaymentLaunchCertificationTest extends TestCase
{
    public function testSandboxIsUsefulButCannotClaimLiveCertification(): void
    {
        $report = PaymentLaunchCertification::run(['PAYMENT_DEFAULT_PROVIDER' => 'stripe', 'PAYMENT_MODE' => 'sandbox', 'PAYMENT_CERTIFICATION_SANDBOX' => '1']);
        self::assertSame('BLOCKED_EXTERNAL', $report['status']);
        self::assertSame('NOT_CERTIFIED', $report['live_claim']);
        self::assertSame('PASS', $report['sandbox']['status']);
        self::assertSame('PASS', $report['sandbox']['checks']['capture_refund_money']);
        self::assertSame('PASS', $report['sandbox']['checks']['webhook_signature_and_tamper']);
        self::assertSame('PASS', $report['sandbox']['checks']['reconciliation_unknown_is_explicit']);
        self::assertArrayNotHasKey('secret_key', $report);
    }

    public function testProductionReportsExactMissingCredentialGroups(): void
    {
        $report = PaymentLaunchCertification::run(['PAYMENT_DEFAULT_PROVIDER' => 'paypal', 'PAYMENT_MODE' => 'production', 'PAYMENT_CERTIFICATION_LIVE' => '0']);
        self::assertSame('BLOCKED_EXTERNAL', $report['status']);
        self::assertSame(['PAYPAL_ACCESS_TOKEN|PAYMENT_PAYPAL_ACCESS_TOKEN', 'PAYPAL_WEBHOOK_SECRET|PAYMENT_PAYPAL_WEBHOOK_SECRET'], $report['checks'][1]['evidence']);
        self::assertSame('NOT_CERTIFIED', $report['live_claim']);
    }

    // ------------------------------------------------------------ lane-A top-up

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    private function pinProcessEnv(string $appEnv = 'testing', string $mode = 'sandbox'): void
    {
        foreach (['APP_ENV', 'PAYMENT_MODE'] as $name) {
            $this->savedEnv[$name] = $_ENV[$name] ?? false;
            $this->savedEnv['putenv:' . $name] = getenv($name);
        }
        $_ENV['APP_ENV'] = $appEnv;
        $_ENV['PAYMENT_MODE'] = $mode;
        putenv('APP_ENV=' . $appEnv);
        putenv('PAYMENT_MODE=' . $mode);
    }

    protected function tearDown(): void
    {
        foreach (['APP_ENV', 'PAYMENT_MODE'] as $name) {
            if (array_key_exists($name, $this->savedEnv)) {
                if ($this->savedEnv[$name] === false) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $this->savedEnv[$name];
                }
            }
            $put = $this->savedEnv['putenv:' . $name] ?? false;
            if ($put === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $put);
            }
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $result */
    private static function check(array $result, string $id): array
    {
        foreach ($result['checks'] as $check) {
            if ($check['id'] === $id) {
                return $check;
            }
        }
        self::fail('No check named ' . $id);

        return [];
    }

    public function testUnsupportedProviderFailsFast(): void
    {
        $result = PaymentLaunchCertification::run(['PAYMENT_DEFAULT_PROVIDER' => 'bitcoin']);
        self::assertSame('FAIL', $result['status']);
        self::assertSame(1, $result['certification_version']);
        self::assertSame('unsupported', $result['provider']['id']);
        self::assertSame('invalid', $result['provider']['mode']);
        self::assertSame([], $result['provider']['capabilities']);
        self::assertSame('NOT_CERTIFIED', $result['live_claim']);
        self::assertSame('NOT_RUN', $result['sandbox']['status']);
        $check = self::check($result, 'configuration');
        self::assertSame('FAIL', $check['status']);
        self::assertSame('PAYMENT_DEFAULT_PROVIDER is unsupported', $check['reason']);
        self::assertTrue($result['redaction']['applied']);
        self::assertFalse($result['redaction']['secrets_included']);
    }

    public function testInvalidModeFailsConfiguration(): void
    {
        $result = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'stripe', 'PAYMENT_MODE' => 'weird',
        ]);
        self::assertSame('FAIL', $result['status']);
        self::assertSame('FAIL', self::check($result, 'configuration')['status']);
        self::assertSame('PAYMENT_MODE must be sandbox or production', self::check($result, 'configuration')['reason']);
        self::assertSame('BLOCKED_EXTERNAL', self::check($result, 'capabilities')['status']);
        self::assertSame('NOT_RUN', $result['sandbox']['status']);
    }

    public function testSandboxStripeCapabilitiesAndSandboxChecks(): void
    {
        $result = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'stripe', 'PAYMENT_MODE' => 'sandbox',
        ]);
        self::assertSame('BLOCKED_EXTERNAL', $result['status']);
        self::assertSame('PASS', self::check($result, 'configuration')['status']);
        $live = self::check($result, 'live_credentials');
        self::assertSame('BLOCKED_EXTERNAL', $live['status']);
        self::assertSame(['STRIPE_SECRET_KEY|PAYMENT_STRIPE_SECRET_KEY', 'STRIPE_WEBHOOK_SECRET|PAYMENT_STRIPE_WEBHOOK_SECRET'], $live['evidence']);
        self::assertSame('PASS', self::check($result, 'capabilities')['status']);
        self::assertSame(['authorize', 'capture', 'dispute', 'refund', 'void'], $result['provider']['capabilities']);
        self::assertSame('PASS', $result['sandbox']['status']);
        self::assertSame([
            'capture_refund_money' => 'PASS', 'dispute_capability' => 'PASS',
            'reconciliation_unknown_is_explicit' => 'PASS', 'webhook_replay_same_payload' => 'PASS',
            'webhook_replay_conflicting_payload_rejected' => 'PASS', 'webhook_signature_and_tamper' => 'PASS',
        ], $result['sandbox']['checks']);
    }

    public function testSandboxCodHasNoMissingCredentials(): void
    {
        $result = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'cod', 'PAYMENT_MODE' => 'sandbox',
        ]);
        self::assertSame('PASS', self::check($result, 'live_credentials')['status']);
        self::assertSame('PASS', self::check($result, 'capabilities')['status']);
        self::assertSame('PASS', $result['sandbox']['status']);
        self::assertSame('BLOCKED_EXTERNAL', $result['status']);
    }

    public function testSandboxStripeCheckoutFailsWebhookSignature(): void
    {
        // stripe_checkout is canonical but NOT in the sandbox webhook
        // candidate list, so no candidate signature verifies and the
        // webhook check falls through to false.
        $result = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'stripe_checkout', 'PAYMENT_MODE' => 'sandbox',
        ]);
        self::assertSame('FAIL', $result['sandbox']['status']);
        self::assertSame('FAIL', $result['sandbox']['checks']['webhook_signature_and_tamper']);
        self::assertSame('FAIL', $result['status']);
    }

    public function testSandboxBankTransferFailsWebhookSignature(): void
    {
        $result = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'bank_transfer', 'PAYMENT_MODE' => 'sandbox',
        ]);
        self::assertSame('FAIL', $result['sandbox']['status']);
        self::assertSame('FAIL', $result['sandbox']['checks']['webhook_signature_and_tamper']);
        self::assertSame('FAIL', $result['status']);
    }

    public function testProductionMissingCredentialsIsBlocked(): void
    {
        $result = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'stripe', 'PAYMENT_MODE' => 'production',
        ]);
        self::assertSame('BLOCKED_EXTERNAL', $result['status']);
        self::assertSame('BLOCKED_EXTERNAL', self::check($result, 'live_credentials')['status']);
        self::assertSame('BLOCKED_EXTERNAL', self::check($result, 'capabilities')['status']);
        self::assertSame('NOT_RUN', $result['sandbox']['status']);
    }

    public function testProductionWithCredentialsAndLiveEvidencePasses(): void
    {
        $this->pinProcessEnv();
        $result = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'stripe', 'PAYMENT_MODE' => 'production',
            'STRIPE_SECRET_KEY' => 'sk_test_x', 'STRIPE_WEBHOOK_SECRET' => 'whsec_x',
            'PAYMENT_CERTIFICATION_LIVE' => '1',
        ]);
        self::assertSame('PASS', $result['status']);
        self::assertSame('CERTIFIED', $result['live_claim']);
        self::assertSame('PASS', self::check($result, 'live_credentials')['status']);
        self::assertSame('PASS', self::check($result, 'capabilities')['status']);
        self::assertSame('NOT_RUN', $result['sandbox']['status']);
    }

    public function testProductionWithCredentialsButNoLiveEvidenceIsBlocked(): void
    {
        $this->pinProcessEnv();
        $result = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'stripe', 'PAYMENT_MODE' => 'production',
            'STRIPE_SECRET_KEY' => 'sk_test_x', 'STRIPE_WEBHOOK_SECRET' => 'whsec_x',
        ]);
        self::assertSame('BLOCKED_EXTERNAL', $result['status']);
        self::assertSame('NOT_CERTIFIED', $result['live_claim']);
    }

    public function testSandboxFlagForcesSandboxScenariosInProduction(): void
    {
        // The sandbox scenarios run, but the production adapter for cod is
        // the real CodPaymentProvider, which declares only four
        // capabilities (no 'dispute') — so the capabilities check FAILs
        // and the overall status is FAIL, not BLOCKED_EXTERNAL.
        $result = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'cod', 'PAYMENT_MODE' => 'production',
            'PAYMENT_CERTIFICATION_SANDBOX' => 'yes',
        ]);
        self::assertSame('PASS', $result['sandbox']['status']);
        $capabilities = self::check($result, 'capabilities');
        self::assertSame('FAIL', $capabilities['status']);
        self::assertSame(['dispute'], $capabilities['evidence']['missing']);
        self::assertSame([], $capabilities['evidence']['unexpected']);
        self::assertSame('FAIL', $result['status']);
    }

    public function testSandboxFlagTruthyValues(): void
    {
        foreach (['1', 'true', 'yes', 'TRUE', ' Yes '] as $value) {
            $result = PaymentLaunchCertification::run([
                'PAYMENT_DEFAULT_PROVIDER' => 'cod', 'PAYMENT_MODE' => 'production',
                'PAYMENT_CERTIFICATION_SANDBOX' => $value,
            ]);
            self::assertSame('PASS', $result['sandbox']['status'], 'flag value: ' . $value);
        }
        foreach (['0', 'no', '', 'maybe'] as $value) {
            $result = PaymentLaunchCertification::run([
                'PAYMENT_DEFAULT_PROVIDER' => 'cod', 'PAYMENT_MODE' => 'production',
                'PAYMENT_CERTIFICATION_SANDBOX' => $value,
            ]);
            self::assertSame('NOT_RUN', $result['sandbox']['status'], 'flag value: ' . $value);
        }
    }

    public function testMissingCredentialsPerProvider(): void
    {
        // MoMo needs all three groups; one present leaves two missing.
        $momo = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'momo', 'PAYMENT_MODE' => 'sandbox',
            'MOMO_PARTNER_CODE' => 'MOMO123',
        ]);
        self::assertSame(['MOMO_ACCESS_KEY', 'MOMO_SECRET_KEY'], self::check($momo, 'live_credentials')['evidence']);

        // VNPay with only the TMN code still misses the hash secret.
        $vnpay = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'vnpay', 'PAYMENT_MODE' => 'sandbox',
            'VNPAY_TMN_CODE' => 'TMN123',
        ]);
        self::assertSame(['VNPAY_HASH_SECRET'], self::check($vnpay, 'live_credentials')['evidence']);

        // Adyen / Authorize.Net / Square groups are reported the same way.
        $adyen = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'adyen', 'PAYMENT_MODE' => 'sandbox',
        ]);
        self::assertSame(
            ['ADYEN_API_KEY|PAYMENT_ADYEN_API_KEY', 'ADYEN_WEBHOOK_SECRET|PAYMENT_ADYEN_WEBHOOK_SECRET'],
            self::check($adyen, 'live_credentials')['evidence'],
        );
        $authorizeNet = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'authorize_net', 'PAYMENT_MODE' => 'sandbox',
        ]);
        self::assertSame(
            ['AUTHORIZENET_TRANSACTION_KEY|PAYMENT_AUTHORIZENET_API_KEY', 'AUTHORIZENET_WEBHOOK_SECRET|PAYMENT_AUTHORIZENET_WEBHOOK_SECRET'],
            self::check($authorizeNet, 'live_credentials')['evidence'],
        );
        $square = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'square', 'PAYMENT_MODE' => 'sandbox',
        ]);
        self::assertSame(
            ['SQUARE_ACCESS_TOKEN|PAYMENT_SQUARE_ACCESS_TOKEN', 'SQUARE_WEBHOOK_SIGNATURE_KEY|PAYMENT_SQUARE_WEBHOOK_SECRET'],
            self::check($square, 'live_credentials')['evidence'],
        );

        // PayPal alias keys (PAYMENT_*) satisfy the groups.
        $paypal = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'paypal', 'PAYMENT_MODE' => 'sandbox',
            'PAYMENT_PAYPAL_ACCESS_TOKEN' => 'tok', 'PAYMENT_PAYPAL_WEBHOOK_SECRET' => 'sec',
        ]);
        self::assertSame('PASS', self::check($paypal, 'live_credentials')['status']);

        // Canonical aliases resolve: 'stripe-hosted' is stripe_checkout.
        $alias = PaymentLaunchCertification::run([
            'PAYMENT_DEFAULT_PROVIDER' => 'stripe-hosted', 'PAYMENT_MODE' => 'sandbox',
        ]);
        self::assertSame('stripe_checkout', $alias['provider']['id']);
    }

    public function testRunWithNullEnvironmentReadsProcessEnv(): void
    {
        $this->pinProcessEnv();
        $_ENV['PAYMENT_DEFAULT_PROVIDER'] = 'cod';
        putenv('PAYMENT_DEFAULT_PROVIDER=cod');
        try {
            $result = PaymentLaunchCertification::run();
            self::assertSame('cod', $result['provider']['id']);
            self::assertSame('sandbox', $result['provider']['mode']);
            self::assertSame('PASS', $result['sandbox']['status']);
        } finally {
            unset($_ENV['PAYMENT_DEFAULT_PROVIDER']);
            putenv('PAYMENT_DEFAULT_PROVIDER');
        }
    }
}
