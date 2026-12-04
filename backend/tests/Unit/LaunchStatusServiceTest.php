<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Launch\Application\LaunchStatusService;
use Siro\Core\Database;
use Tests\TestCase;

final class LaunchStatusServiceTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                putenv($key . '=' . $value);
            }
        }
        $this->envBackup = [];
        parent::tearDown();
    }

    public function testFreshStoreReportsBlockingChecksAndWeightedScore(): void
    {
        $this->setEnv([
            'APP_ENV' => 'testing',
            'APP_URL' => '',
            'PAYMENT_DEFAULT_PROVIDER' => 'stripe',
            'PAYMENT_MODE' => 'sandbox',
            'STRIPE_SECRET_KEY' => '',
            'STRIPE_WEBHOOK_SECRET' => '',
            'SHIPPING_PROVIDER' => 'native',
            'CATALOG_SEARCH_PROVIDER' => 'native',
            'MAIL_PROVIDER' => 'null',
            'MAIL_SMTP_HOST' => '',
            'MAIL_FROM' => '',
            'MAIL_FROM_ADDRESS' => '',
        ]);

        $status = (new LaunchStatusService())->status();
        $checks = $this->checksByKey($status['checks']);

        self::assertFalse($status['ready']);
        self::assertSame('fail', $checks['store_config']['state']);
        self::assertSame('fail', $checks['catalog']['state']);
        self::assertSame('warn', $checks['payments']['state']);
        self::assertSame('ok', $checks['shipping']['state']);
        self::assertSame('warn', $checks['mail']['state']);
        self::assertSame('ok', $checks['search']['state']);
        self::assertSame('fail', $checks['legal_pages']['state']);
        self::assertSame('fail', $checks['domain_tls']['state']);
        self::assertSame(38, $status['score']);
        self::assertSame(['key', 'state', 'hint', 'href', 'weight', 'detail'], array_keys($status['checks'][0]));
    }

    public function testFullyConfiguredStoreScoresOneHundredAndWarnUsesHalfWeight(): void
    {
        $this->setEnv([
            'APP_ENV' => 'testing',
            'APP_URL' => 'https://shop.example.test',
            'PAYMENT_DEFAULT_PROVIDER' => 'cod',
            'PAYMENT_MODE' => 'production',
            'SHIPPING_PROVIDER' => 'native',
            'CATALOG_SEARCH_PROVIDER' => 'native',
            'MAIL_PROVIDER' => 'smtp',
            'MAIL_SMTP_HOST' => 'smtp.example.test',
            'MAIL_FROM' => 'orders@example.test',
        ]);

        $this->seedPublishedStore();

        $status = (new LaunchStatusService())->status();
        self::assertTrue($status['ready']);
        self::assertSame(100, $status['score']);

        $this->setEnv(['APP_URL' => 'http://shop.example.test']);
        $status = (new LaunchStatusService())->status();
        $checks = $this->checksByKey($status['checks']);
        self::assertFalse($status['ready']);
        self::assertSame('warn', $checks['domain_tls']['state']);
        self::assertSame(94, $status['score']);
    }

    // ------------------------------------------------------------ lane-A top-up

    public function testDraftStoreConfigAndFewProductsWarn(): void
    {
        $this->setEnv($this->quietEnv());
        $now = date('Y-m-d H:i:s');
        Database::execute(
            "INSERT INTO storefront_configs (store_id, channel_id, locale, currency, theme_key, vertical_key, status, version, config_json, published_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
            ['default', 'default', 'en', 'VND', 'editorial', 'general', 'draft', 0, '{}', null, $now, $now],
        );
        foreach (['launch-a', 'launch-b'] as $index => $slug) {
            Database::execute(
                'INSERT INTO products (id, name, slug, status, store_id, channel_id, locale, currency) VALUES (?,?,?,?,?,?,?,?)',
                ['prod-' . $index, 'Launch ' . $index, $slug, 'active', 'default', 'default', 'en', 'VND'],
            );
        }

        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['store_config']['state']);
        self::assertSame('config exists but is not published', $checks['store_config']['detail']);
        self::assertSame('warn', $checks['catalog']['state']);
        self::assertSame('active products: 2', $checks['catalog']['detail']);
    }

    public function testPaymentsProviderAndCredentialStates(): void
    {
        // Unknown provider → fail.
        $this->setEnv($this->quietEnv(['PAYMENT_DEFAULT_PROVIDER' => 'bitcoin']));
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('fail', $checks['payments']['state']);
        self::assertSame('provider: bitcoin', $checks['payments']['detail']);

        // Stripe without credentials: warn outside production, fail in it.
        $this->setEnv($this->quietEnv(['APP_ENV' => 'testing', 'PAYMENT_DEFAULT_PROVIDER' => 'stripe', 'PAYMENT_MODE' => 'sandbox']));
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['payments']['state']);
        self::assertSame('provider: stripe, credentials: missing', $checks['payments']['detail']);

        $this->setEnv(['APP_ENV' => 'production']);
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('fail', $checks['payments']['state']);

        // Stripe with credentials: bad mode → fail, sandbox → warn, production → ok.
        $this->setEnv([
            'APP_ENV' => 'testing', 'STRIPE_SECRET_KEY' => 'sk_test_x',
            'STRIPE_WEBHOOK_SECRET' => 'whsec_x', 'PAYMENT_MODE' => 'weird',
        ]);
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('fail', $checks['payments']['state']);
        self::assertSame('provider: stripe, mode invalid', $checks['payments']['detail']);

        $this->setEnv(['PAYMENT_MODE' => 'sandbox']);
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['payments']['state']);
        self::assertSame('provider: stripe, mode: sandbox', $checks['payments']['detail']);

        $this->setEnv(['PAYMENT_MODE' => 'production']);
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('ok', $checks['payments']['state']);
        self::assertSame('provider: stripe, credentials: present', $checks['payments']['detail']);
    }

    public function testShippingDhlAndUnknownProviderStates(): void
    {
        // Unknown shipping provider → fail.
        $this->setEnv($this->quietEnv(['SHIPPING_PROVIDER' => 'ghn']));
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('fail', $checks['shipping']['state']);
        self::assertSame('provider: ghn', $checks['shipping']['detail']);

        // DHL without credentials → warn.
        $this->setEnv(['SHIPPING_PROVIDER' => 'dhl']);
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['shipping']['state']);
        self::assertSame('provider: dhl, credentials: missing', $checks['shipping']['detail']);

        // DHL with credentials, sandbox mode → warn; api mode → ok.
        $this->setEnv([
            'DHL_API_URL' => 'https://api.dhl.test', 'DHL_API_KEY' => 'key',
            'DHL_API_SECRET' => 'secret', 'DHL_MODE' => 'sandbox',
        ]);
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['shipping']['state']);
        self::assertSame('provider: dhl, mode: sandbox', $checks['shipping']['detail']);

        $this->setEnv(['DHL_MODE' => 'api']);
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('ok', $checks['shipping']['state']);
        self::assertSame('provider: dhl, mode: api', $checks['shipping']['detail']);
    }

    public function testSearchProviderStates(): void
    {
        // Configured but non-Meili provider → index count unavailable.
        $this->setEnv($this->quietEnv([
            'CATALOG_SEARCH_PROVIDER' => 'opensearch',
            'SEARCH_URL' => 'https://search.example.test', 'SEARCH_API_KEY' => 'key',
        ]));
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['search']['state']);
        self::assertSame('provider: opensearch', $checks['search']['detail']);

        // Meili without an API key → not configured.
        $this->setEnv(['CATALOG_SEARCH_PROVIDER' => 'meili', 'SEARCH_API_KEY' => '']);
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['search']['state']);
        self::assertSame('provider: meili, configured: false', $checks['search']['detail']);

        // Meili with an unreachable host → index unreachable.
        $this->setEnv(['SEARCH_URL' => 'http://127.0.0.1:9', 'SEARCH_API_KEY' => 'key']);
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['search']['state']);
        self::assertSame('provider: meili, index: unreachable', $checks['search']['detail']);

        // Meili with a non-HTTP(S) scheme → index unreachable.
        $this->setEnv(['SEARCH_URL' => 'ftp://127.0.0.1:18931']);
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['search']['state']);
        self::assertSame('provider: meili, index: unreachable', $checks['search']['detail']);
    }

    public function testSearchMeiliZeroDocumentsWarns(): void
    {
        \Tests\Support\StubServer::start();
        $this->setEnv($this->quietEnv([
            'CATALOG_SEARCH_PROVIDER' => 'meili',
            'SEARCH_URL' => \Tests\Support\StubServer::httpBase(), 'SEARCH_API_KEY' => 'key',
        ]));
        // The shared stub has no /stats route: its fallthrough returns
        // {"ok":true} with no numberOfDocuments, so the count reads as 0.
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['search']['state']);
        self::assertSame('provider: meili, documents: 0', $checks['search']['detail']);
    }

    public function testSearchMeiliStatsResponses(): void
    {
        [$server, $port, $countFile] = $this->startMeiliStatsServer();
        try {
            $this->setEnv($this->quietEnv([
                'CATALOG_SEARCH_PROVIDER' => 'meili',
                'SEARCH_URL' => 'http://127.0.0.1:' . $port, 'SEARCH_API_KEY' => 'key',
            ]));

            file_put_contents($countFile, "42\n");
            $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
            self::assertSame('ok', $checks['search']['state']);
            self::assertSame('provider: meili, documents: 42', $checks['search']['detail']);

            file_put_contents($countFile, "fail\n");
            $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
            self::assertSame('warn', $checks['search']['state']);
            self::assertSame('provider: meili, index: unreachable', $checks['search']['detail']);

            file_put_contents($countFile, "raw\n");
            $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
            self::assertSame('warn', $checks['search']['state']);
            self::assertSame('provider: meili, index: unreachable', $checks['search']['detail']);
        } finally {
            if (is_resource($server)) {
                proc_terminate($server);
                proc_close($server);
            }
        }
    }

    public function testLegalPagesPartialWarnsAndDomainTlsInvalidFails(): void
    {
        $this->setEnv($this->quietEnv(['APP_URL' => 'not-a-url']));
        $now = date('Y-m-d H:i:s');
        Database::execute(
            'INSERT INTO cms_pages (id, slug, title, body, status, locale, published_at, version, store_id, channel_id, currency, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
            ['page-shipping', 'shipping', 'Shipping', '<p>Policy</p>', 'published', 'en', $now, 1, 'default', 'default', 'VND', $now, $now],
        );
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('warn', $checks['legal_pages']['state']);
        self::assertSame('published pages: 1/3', $checks['legal_pages']['detail']);
        self::assertSame('fail', $checks['domain_tls']['state']);
        self::assertSame('APP_URL: invalid', $checks['domain_tls']['detail']);
    }

    public function testCountFailureDegradesToZero(): void
    {
        $this->setEnv($this->quietEnv());
        // Drop the products table behind the service: the count() catch
        // degrades to 0 instead of throwing.
        Database::connection()->exec('DROP TABLE products');
        $checks = $this->checksByKey((new LaunchStatusService())->status()['checks']);
        self::assertSame('fail', $checks['catalog']['state']);
        self::assertSame('active products: 0', $checks['catalog']['detail']);
    }

    /** @return array<string, string> base env that keeps every other check quiet */
    private function quietEnv(array $overrides = []): array
    {
        return array_merge([
            'APP_ENV' => 'testing',
            'APP_URL' => 'https://shop.example.test',
            'PAYMENT_DEFAULT_PROVIDER' => 'cod',
            'PAYMENT_MODE' => 'production',
            'STRIPE_SECRET_KEY' => '',
            'STRIPE_WEBHOOK_SECRET' => '',
            'SHIPPING_PROVIDER' => 'native',
            'CATALOG_SEARCH_PROVIDER' => 'native',
            'SEARCH_URL' => '',
            'SEARCH_API_KEY' => '',
            'MAIL_PROVIDER' => 'smtp',
            'MAIL_SMTP_HOST' => 'smtp.example.test',
            'MAIL_FROM' => 'orders@example.test',
        ], $overrides);
    }

    /**
     * Start a throwaway php -S server answering /indexes/siro_products/stats
     * from a count file: a number → {"numberOfDocuments": N}, "fail" → HTTP
     * 500, "raw" → a non-JSON body.
     *
     * @return array{0: resource, 1: int, 2: string} process, port, count file
     */
    private function startMeiliStatsServer(): array
    {
        $dir = sys_get_temp_dir() . '/siro-meili-stats-' . getmypid();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $countFile = $dir . '/count.txt';
        file_put_contents($countFile, "0\n");
        $router = $dir . '/router.php';
        file_put_contents($router, <<<'PHP'
<?php
$countFile = (string) getenv('MEILI_COUNT_FILE');
$count = is_file($countFile) ? trim((string) file_get_contents($countFile)) : '0';
if ($count === 'fail') { http_response_code(500); echo '{"message":"stub failure"}'; return; }
if ($count === 'raw') { echo 'not-json'; return; }
header('Content-Type: application/json');
echo json_encode(['numberOfDocuments' => (int) $count]);
PHP);
        foreach ([18941, 18942, 18943, 18944, 18945] as $port) {
            $proc = proc_open(
                ['php8.3', '-S', '127.0.0.1:' . $port, $router],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                null,
                array_merge(getenv(), ['MEILI_COUNT_FILE' => $countFile]),
            );
            if (!is_resource($proc)) {
                continue;
            }
            $deadline = microtime(true) + 5;
            while (microtime(true) < $deadline) {
                $context = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
                $body = @file_get_contents('http://127.0.0.1:' . $port . '/indexes/siro_products/stats', false, $context);
                if (is_string($body) && str_contains($body, 'numberOfDocuments')) {
                    return [$proc, $port, $countFile];
                }
                usleep(100000);
            }
            proc_terminate($proc);
            proc_close($proc);
        }
        self::fail('Meili stats stub server did not become ready');
    }

    private function seedPublishedStore(): void
    {
        $now = date('Y-m-d H:i:s');
        Database::execute(
            "INSERT INTO storefront_configs (store_id, channel_id, locale, currency, theme_key, vertical_key, status, version, config_json, published_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
            ['default', 'default', 'en', 'VND', 'editorial', 'general', 'published', 1, '{}', $now, $now, $now],
        );
        foreach (['launch-a', 'launch-b', 'launch-c'] as $index => $slug) {
            Database::execute(
                'INSERT INTO products (id, name, slug, status, store_id, channel_id, locale, currency) VALUES (?,?,?,?,?,?,?,?)',
                ['prod-' . $index, 'Launch ' . $index, $slug, 'active', 'default', 'default', 'en', 'VND'],
            );
        }
        foreach (['shipping' => 'Shipping', 'returns' => 'Returns', 'contact' => 'Contact'] as $slug => $title) {
            Database::execute(
                'INSERT INTO cms_pages (id, slug, title, body, status, locale, published_at, version, store_id, channel_id, currency, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                ['page-' . $slug, $slug, $title, '<p>Policy</p>', 'published', 'en', $now, 1, 'default', 'default', 'VND', $now, $now],
            );
        }
    }

    /** @param array<int, array<string, mixed>> $checks @return array<string, array<string, mixed>> */
    private function checksByKey(array $checks): array
    {
        $indexed = [];
        foreach ($checks as $check) {
            self::assertIsString($check['key']);
            $indexed[$check['key']] = $check;
        }
        return $indexed;
    }

    /** @param array<string, string> $values */
    private function setEnv(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, $this->envBackup)) {
                $existing = $_ENV[$key] ?? getenv($key);
                $this->envBackup[$key] = is_string($existing) ? $existing : false;
            }
            $_ENV[$key] = $value;
            putenv($key . '=' . $value);
        }
    }
}
