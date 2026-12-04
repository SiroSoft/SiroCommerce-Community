<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\CommerceCheckCommand;
use App\Console\Commands\CommerceOpsCommand;
use App\Console\Commands\MakeExtensionCommand;
use App\Console\Commands\SearchIndexProductsCommand;
use Siro\Core\Database;
use Tests\Support\StubServer;
use Tests\TestCase;

/**
 * Console commands: commerce:ops (readiness/outbox/jobs/webhooks/metrics),
 * search:index-products against the local Meili stub, commerce:check with
 * fake check scripts, and make:extension scaffolding.
 */
final class CommerceCommandsTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    private const ENV_KEYS = [
        'DB_CONNECTION', 'DB_DATABASE', 'CATALOG_SEARCH_PROVIDER', 'SEARCH_URL', 'SEARCH_API_KEY',
    ];

    private string $basePath;

    private string $tmpDir = '';

    public static function setUpBeforeClass(): void
    {
        StubServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        StubServer::stop();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = dirname(__DIR__, 2);
        foreach (self::ENV_KEYS as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? getenv($key);
            putenv($key);
            unset($_ENV[$key]);
        }
        $this->setEnv(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->sqlitePath()]);
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $this->removeDir($this->tmpDir);
        }
        parent::tearDown();
    }

    // ---- commerce:ops ----

    public function testOpsReadinessReportsTableCounts(): void
    {
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run([]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertSame('readiness', $decoded['action']);
        self::assertSame(0, $decoded['checks']['outbox_messages']);
        self::assertSame(0, $decoded['checks']['commerce_jobs']);
        self::assertArrayHasKey('doctor_findings', $decoded);
        self::assertArrayHasKey('audit', $decoded);
    }

    public function testOpsOutboxDispatchDryRunAndPublish(): void
    {
        Database::execute(
            "INSERT INTO outbox_messages (id, event_id, topic, aggregate_type, aggregate_id, payload_json, state, attempts, available_at, published_at, last_error) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
            ['ob-3', 'evt-3', 'order.placed', 'order', 'ord-3', '{}', 'pending', 0, date('Y-m-d H:i:s'), null, null],
        );
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['outbox', 'dispatch', '--limit=1']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        $decoded = json_decode($output, true);
        self::assertSame('dispatch', $decoded['action']);
        self::assertTrue($decoded['dry_run']);
        self::assertSame('pending', $this->scalar("SELECT state FROM outbox_messages WHERE id = 'ob-3'"));

        ob_start();
        $published = (new CommerceOpsCommand($this->basePath))->run(['outbox', 'dispatch', '--limit=1', '--publish']);
        $publishedOutput = (string) ob_get_clean();
        self::assertSame(0, $published, $publishedOutput);
        $decoded = json_decode($publishedOutput, true);
        self::assertFalse($decoded['dry_run']);
    }

    public function testOpsJobsRetryRestoresDeadJob(): void
    {
        Database::execute(
            "INSERT INTO commerce_jobs (id, queue, name, idempotency_key, payload_json, state, attempts, max_attempts, available_at, tenant_id, seller_id, site_id, store_id, channel_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            ['job-dead', 'commerce', 'sync', 'k-dead', '{}', 'dead', 3, 5, date('Y-m-d H:i:s'), null, null, null, 'default', 'web'],
        );
        Database::execute(
            "INSERT INTO commerce_dead_letters (id, job_id, reason, payload_json, failed_at, resolved_at) VALUES (?,?,?,?,?,?)",
            ['dl-1', 'job-dead', 'boom', '{}', date('Y-m-d H:i:s'), null],
        );
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['jobs', 'retry', '--id=job-dead']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        $decoded = json_decode($output, true);
        self::assertSame('queued', $decoded['state']);
        self::assertSame('queued', $this->scalar("SELECT state FROM commerce_jobs WHERE id = 'job-dead'"));
        self::assertNotSame('', $this->scalar("SELECT resolved_at FROM commerce_dead_letters WHERE id = 'dl-1'"));
    }

    public function testOpsJobsRejectsUnknownAction(): void
    {
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['jobs', 'explode', '--id=job-1']);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        self::assertStringContainsString('Jobs action must be', $output);
    }

    public function testOpsInventoryDryRunAndApply(): void
    {
        ob_start();
        $dry = (new CommerceOpsCommand($this->basePath))->run(['inventory']);
        $dryOutput = (string) ob_get_clean();
        self::assertSame(0, $dry, $dryOutput);

        ob_start();
        $applied = (new CommerceOpsCommand($this->basePath))->run(['inventory', '--apply']);
        $appliedOutput = (string) ob_get_clean();
        self::assertSame(0, $applied, $appliedOutput);
    }

    public function testOpsOrdersDryRun(): void
    {
        Database::execute(
            "INSERT INTO orders (id, number, currency, subtotal_minor, grand_total_minor, state, idempotency_key) VALUES (?,?,?,?,?,?,?)",
            ['ord-rescue', 'ORD-1', 'VND', 1000, 1000, 'placed', 'ord-rescue-key'],
        );
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['orders', '--id=ord-rescue']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
    }

    public function testOpsReadinessToleratesMissingTable(): void
    {
        Database::connection()->exec('DROP TABLE payment_webhook_events');
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['readiness']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        $decoded = json_decode($output, true);
        self::assertNull($decoded['checks']['payment_webhook_events']);
    }

    public function testOpsOutboxStatusListsMessages(): void
    {
        Database::execute(
            "INSERT INTO outbox_messages (id, event_id, topic, aggregate_type, aggregate_id, payload_json, state, attempts, available_at, published_at, last_error) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
            ['ob-1', 'evt-1', 'order.placed', 'order', 'ord-1', '{}', 'pending', 0, date('Y-m-d H:i:s'), null, null],
        );
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['outbox']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        $decoded = json_decode($output, true);
        self::assertSame('status', $decoded['action']);
        self::assertSame('ob-1', $decoded['messages'][0]['id']);
    }

    public function testOpsOutboxReplayRestoresFailedMessage(): void
    {
        Database::execute(
            "INSERT INTO outbox_messages (id, event_id, topic, aggregate_type, aggregate_id, payload_json, state, attempts, available_at, published_at, last_error) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
            ['ob-2', 'evt-2', 'order.placed', 'order', 'ord-2', '{}', 'failed', 3, date('Y-m-d H:i:s'), null, 'boom'],
        );
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['outbox', 'replay', '--id=ob-2']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        $decoded = json_decode($output, true);
        self::assertSame('pending', $decoded['state']);
        self::assertSame('pending', $this->scalar("SELECT state FROM outbox_messages WHERE id = 'ob-2'"));
    }

    public function testOpsOutboxReplayRejectsMissingMessage(): void
    {
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['outbox', 'replay', '--id=nope']);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        self::assertStringContainsString('Outbox message is missing', $output);
    }

    public function testOpsOutboxRejectsUnknownAction(): void
    {
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['outbox', 'explode']);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        self::assertStringContainsString('Outbox action must be', $output);
    }

    public function testOpsJobsStatusAndDeadLetter(): void
    {
        Database::execute(
            "INSERT INTO commerce_jobs (id, queue, name, idempotency_key, payload_json, state, attempts, max_attempts, available_at, tenant_id, seller_id, site_id, store_id, channel_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            ['job-1', 'commerce', 'sync', 'k-1', '{}', 'queued', 0, 5, date('Y-m-d H:i:s'), null, null, null, 'default', 'web'],
        );
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['jobs']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        $decoded = json_decode($output, true);
        self::assertSame('job-1', $decoded['jobs'][0]['id']);

        ob_start();
        $dead = (new CommerceOpsCommand($this->basePath))->run(['jobs', 'dead-letter', '--id=job-1', '--reason=manual']);
        $deadOutput = (string) ob_get_clean();
        self::assertSame(0, $dead);
        $decoded = json_decode($deadOutput, true);
        self::assertSame('dead', $decoded['state']);
    }

    public function testOpsJobsRetryRequiresDeadJob(): void
    {
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['jobs', 'retry', '--id=nope']);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        self::assertStringContainsString('Only dead commerce jobs can be retried', $output);
    }

    public function testOpsWebhooksListsEvents(): void
    {
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['webhooks']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        $decoded = json_decode($output, true);
        self::assertSame('replay', $decoded['action']);
        self::assertTrue($decoded['dry_run']);
        self::assertSame([], $decoded['events']);
    }

    public function testOpsMetricsSnapshots(): void
    {
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['metrics']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        $decoded = json_decode($output, true);
        self::assertSame('snapshot', $decoded['action']);
        self::assertArrayHasKey('metrics', $decoded);
    }

    public function testOpsUnknownOperationAndMissingOptionFail(): void
    {
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['nope']);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        self::assertStringContainsString('Unknown commerce operation', $output);

        ob_start();
        $orders = (new CommerceOpsCommand($this->basePath))->run(['orders']);
        $ordersOutput = (string) ob_get_clean();
        self::assertSame(1, $orders);
        self::assertStringContainsString('Missing --id=', $ordersOutput);

        ob_start();
        $payments = (new CommerceOpsCommand($this->basePath))->run(['payments']);
        $paymentsOutput = (string) ob_get_clean();
        // The test container registers the reconciliation bindings; with no
        // operations pending the reconcile is a no-op success.
        self::assertSame(0, $payments, $paymentsOutput);
        self::assertSame('reconcile', json_decode($paymentsOutput, true)['action']);
    }

    // ---- search:index-products ----

    public function testSearchIndexValidatesConfiguration(): void
    {
        $this->setEnv(['CATALOG_SEARCH_PROVIDER' => 'meili']);
        ob_start();
        $missing = (new SearchIndexProductsCommand($this->basePath))->run([]);
        $missingOutput = (string) ob_get_clean();
        self::assertSame(1, $missing);
        self::assertStringContainsString('SEARCH_URL and SEARCH_API_KEY must be configured', $missingOutput);

        $this->setEnv(['SEARCH_URL' => 'not-a-url', 'SEARCH_API_KEY' => 'key']);
        ob_start();
        $invalid = (new SearchIndexProductsCommand($this->basePath))->run([]);
        $invalidOutput = (string) ob_get_clean();
        self::assertSame(1, $invalid);
        self::assertStringContainsString('must be an http(s) URL', $invalidOutput);
    }

    public function testSearchIndexReportsBootFailure(): void
    {
        $missing = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-no-app-' . bin2hex(random_bytes(4));
        $this->setEnv(['CATALOG_SEARCH_PROVIDER' => 'meili']);
        ob_start();
        $exit = (new SearchIndexProductsCommand($missing))->run(['--batch=1']);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        self::assertStringContainsString('FAIL', $output);
    }

    public function testSearchIndexFreshFailureIsReported(): void
    {
        $this->seedCatalog();
        $this->setEnv([
            'CATALOG_SEARCH_PROVIDER' => 'meili',
            'SEARCH_URL' => 'http://127.0.0.1:1',
            'SEARCH_API_KEY' => 'stub-key',
        ]);
        ob_start();
        $exit = (new SearchIndexProductsCommand($this->basePath))->run(['--fresh']);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        $decoded = json_decode($output, true);
        self::assertSame('FAIL', $decoded['status']);
        self::assertTrue($decoded['fresh']);
    }

    public function testSearchIndexBatchFailureSurfacesProviderMessage(): void
    {
        $this->seedCatalog();
        Database::execute(
            "INSERT INTO products (id, name, slug, status, store_id, channel_id, locale, currency, category_id, tags_json, allow_backorder, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)",
            ['stub-fail', 'Failing Product', 'failing-product', 'active', 'default', 'web', 'en', 'VND', '', '[]', 0, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')],
        );
        $this->setEnv([
            'CATALOG_SEARCH_PROVIDER' => 'meili',
            'SEARCH_URL' => StubServer::httpBase(),
            'SEARCH_API_KEY' => 'stub-key',
        ]);
        ob_start();
        $exit = (new SearchIndexProductsCommand($this->basePath))->run([]);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        $decoded = json_decode($output, true);
        self::assertSame('FAIL', $decoded['status']);
        self::assertSame(4, $decoded['documents_failed']);
        self::assertStringContainsString('index documents failed (500)', $decoded['errors'][0]);
    }

    public function testSearchIndexSkipsForNativeProviderUnlessForced(): void
    {
        $this->setEnv(['CATALOG_SEARCH_PROVIDER' => 'native']);
        ob_start();
        $exit = (new SearchIndexProductsCommand($this->basePath))->run([]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        self::assertStringContainsString('"status": "SKIP"', $output);
    }

    public function testSearchIndexIndexesProductsInBatches(): void
    {
        $this->seedCatalog();
        $this->setEnv([
            'CATALOG_SEARCH_PROVIDER' => 'meili',
            'SEARCH_URL' => StubServer::httpBase(),
            'SEARCH_API_KEY' => 'stub-key',
        ]);
        StubServer::clearCaptured();
        ob_start();
        $exit = (new SearchIndexProductsCommand($this->basePath))->run(['--batch=2']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        $decoded = json_decode($output, true);
        self::assertSame('PASS', $decoded['status']);
        self::assertSame(3, $decoded['documents_indexed']);
        self::assertSame(2, $decoded['batches']);
        self::assertFalse($decoded['fresh']);
        self::assertFalse($decoded['settings_applied']);

        $docs = array_filter(StubServer::captured(), static fn (array $row): bool => $row['path'] === '/indexes/siro_products/documents');
        self::assertCount(2, $docs);
        $firstBody = json_decode((string) $docs[array_key_first($docs)]['body'], true);
        self::assertIsArray($firstBody);
        $ids = array_column($firstBody, 'id');
        self::assertContains('idx-p-1', $ids);
        // p-1 has the cheapest variant at 900 minor and stock on hand.
        $p1 = null;
        foreach ($firstBody as $doc) {
            if ($doc['id'] === 'idx-p-1') {
                $p1 = $doc;
            }
        }
        self::assertNotNull($p1);
        self::assertSame(900, $p1['price_minor']);
        self::assertTrue($p1['in_stock']);
        self::assertSame('shirts', $p1['category']);
    }

    public function testSearchIndexFreshRecreatesIndexAndAppliesSettings(): void
    {
        $this->seedCatalog();
        $this->setEnv([
            'CATALOG_SEARCH_PROVIDER' => 'meili',
            'SEARCH_URL' => StubServer::httpBase(),
            'SEARCH_API_KEY' => 'stub-key',
        ]);
        ob_start();
        $exit = (new SearchIndexProductsCommand($this->basePath))->run(['--fresh', '--batch=10']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        $decoded = json_decode($output, true);
        self::assertSame('PASS', $decoded['status']);
        self::assertTrue($decoded['fresh']);
        self::assertTrue($decoded['settings_applied']);
        self::assertSame(3, $decoded['documents_indexed']);

        $paths = array_column(StubServer::captured(), 'path');
        self::assertContains('/indexes/siro_products', $paths);
        self::assertContains('/indexes/siro_products/settings', $paths);
    }

    public function testSearchIndexReportsFailureWhenMeiliUnreachable(): void
    {
        $this->seedCatalog();
        $this->setEnv([
            'CATALOG_SEARCH_PROVIDER' => 'meili',
            'SEARCH_URL' => 'http://127.0.0.1:1',
            'SEARCH_API_KEY' => 'stub-key',
        ]);
        ob_start();
        $exit = (new SearchIndexProductsCommand($this->basePath))->run([]);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        $decoded = json_decode($output, true);
        self::assertSame('FAIL', $decoded['status']);
        self::assertSame(3, $decoded['documents_failed']);
        self::assertNotSame([], $decoded['errors']);
    }

    public function testSearchIndexBatchOptionIsClamped(): void
    {
        $this->seedCatalog();
        $this->setEnv([
            'CATALOG_SEARCH_PROVIDER' => 'meili',
            'SEARCH_URL' => StubServer::httpBase(),
            'SEARCH_API_KEY' => 'stub-key',
        ]);
        ob_start();
        $exit = (new SearchIndexProductsCommand($this->basePath))->run(['--batch=0']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        self::assertSame(3, json_decode($output, true)['documents_indexed']);
    }

    // ---- commerce:check ----

    public function testCommerceCheckIncludesTestsCheckWhenNotQuick(): void
    {
        $dir = $this->fakeCheckDir(0);
        ob_start();
        $exit = (new CommerceCheckCommand($dir))->run(['--json']);
        $output = (string) ob_get_clean();
        // The fake dir has no vendor/bin/phpunit, so the tests check fails;
        // the point is the ninth check runs at all (line: !$quick branch).
        self::assertSame(1, $exit);
        $decoded = $this->checkJson($output);
        self::assertCount(9, $decoded['checks']);
        self::assertSame('tests', $decoded['checks'][8]['name']);
        self::assertFalse($decoded['checks'][8]['passed']);
    }

    public function testCommerceCheckPassesWhenAllChecksPass(): void
    {
        $dir = $this->fakeCheckDir(0);
        ob_start();
        $exit = (new CommerceCheckCommand($dir))->run(['--quick', '--json']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        $decoded = $this->checkJson($output);
        self::assertTrue($decoded['passed']);
        self::assertCount(8, $decoded['checks']);
        self::assertSame('phpstan', $decoded['checks'][0]['name']);
    }

    public function testCommerceCheckStopsAtFirstFailureWithoutContinue(): void
    {
        $dir = $this->fakeCheckDir(0, ['mapping' => 1]);
        ob_start();
        $exit = (new CommerceCheckCommand($dir))->run(['--quick', '--json']);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        $decoded = $this->checkJson($output);
        self::assertFalse($decoded['passed']);
        self::assertCount(2, $decoded['checks']);
        self::assertSame('mapping', $decoded['checks'][1]['name']);
        self::assertSame(1, $decoded['checks'][1]['exit_code']);
    }

    public function testCommerceCheckContinuesThroughFailuresWithContinueFlag(): void
    {
        $dir = $this->fakeCheckDir(0, ['mapping' => 1, 'audit' => 2]);
        ob_start();
        $exit = (new CommerceCheckCommand($dir))->run(['--quick', '--continue', '--json']);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        $decoded = $this->checkJson($output);
        self::assertCount(8, $decoded['checks']);
        self::assertSame(2, $decoded['checks'][3]['exit_code']);
    }

    // ---- make:extension ----

    public function testMakeExtensionScaffoldsAndReportsExisting(): void
    {
        $dir = $this->freshTmpDir();
        ob_start();
        $exit = (new MakeExtensionCommand($dir))->run(['Acme', 'Demo']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        self::assertDirectoryExists($dir . '/app/Extensions/Acme/Demo');
        self::assertStringContainsString('Created', $output);
        self::assertStringContainsString('Next steps:', $output);

        ob_start();
        $again = (new MakeExtensionCommand($dir))->run(['Acme', 'Demo']);
        $againOutput = (string) ob_get_clean();
        self::assertSame(0, $again);
        self::assertStringContainsString('already exists', $againOutput);

        ob_start();
        $forced = (new MakeExtensionCommand($dir))->run(['Acme', 'Demo', '--force']);
        $forcedOutput = (string) ob_get_clean();
        self::assertSame(0, $forced);
        self::assertStringContainsString('Created', $forcedOutput);
    }

    public function testMakeExtensionAcceptsNamedOptions(): void
    {
        $dir = $this->freshTmpDir();
        ob_start();
        $exit = (new MakeExtensionCommand($dir))->run(['--vendor=Acme', '--name=Widget']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        self::assertDirectoryExists($dir . '/app/Extensions/Acme/Widget');
    }

    public function testMakeExtensionMixesNamedOptionWithPositional(): void
    {
        $dir = $this->freshTmpDir();
        ob_start();
        $exit = (new MakeExtensionCommand($dir))->run(['--vendor=Acme', 'Gadget']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        self::assertDirectoryExists($dir . '/app/Extensions/Acme/Gadget');

        $dir2 = $this->freshTmpDir();
        ob_start();
        $exit2 = (new MakeExtensionCommand($dir2))->run(['--name=Widget', 'Acme']);
        $output2 = (string) ob_get_clean();
        self::assertSame(0, $exit2, $output2);
        self::assertDirectoryExists($dir2 . '/app/Extensions/Acme/Widget');
    }

    public function testMakeExtensionFallsBackToWorkingDirectory(): void
    {
        $dir = $this->freshTmpDir();
        $previous = getcwd();
        self::assertIsString($previous);
        chdir($dir);
        try {
            ob_start();
            $exit = (new MakeExtensionCommand(''))->run(['Acme', 'CwdDemo']);
            $output = (string) ob_get_clean();
        } finally {
            chdir($previous);
        }
        self::assertSame(0, $exit, $output);
        self::assertDirectoryExists($dir . '/app/Extensions/Acme/CwdDemo');
    }

    public function testMakeExtensionRequiresVendorAndName(): void
    {
        $dir = $this->freshTmpDir();
        ob_start();
        $exit = (new MakeExtensionCommand($dir))->run([]);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        self::assertStringContainsString('Usage:', $output);
    }

    public function testMakeExtensionRejectsInvalidSegments(): void
    {
        $dir = $this->freshTmpDir();
        ob_start();
        $exit = (new MakeExtensionCommand($dir))->run(['Bad Vendor!', 'Demo']);
        $output = (string) ob_get_clean();
        self::assertSame(1, $exit);
        self::assertNotSame('', $output);
    }

    private function seedCatalog(): void
    {
        Database::execute(
            "INSERT INTO categories (id, name, slug, sort) VALUES (?,?,?,?)",
            ['idx-cat-1', 'Shirts', 'shirts', 0],
        );
        $now = date('Y-m-d H:i:s');
        $products = [
            ['idx-p-1', 'Linen Shirt', 'linen-shirt', 'idx-cat-1', '["linen","summer"]', 0],
            ['idx-p-2', 'Cotton Tee', 'cotton-tee', 'idx-cat-1', '[]', 1],
            ['idx-p-3', 'Wool Scarf', 'wool-scarf', '', '[]', 0],
        ];
        foreach ($products as [$id, $name, $slug, $cat, $tags, $backorder]) {
            Database::execute(
                "INSERT INTO products (id, name, slug, status, store_id, channel_id, locale, currency, category_id, tags_json, allow_backorder, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)",
                [$id, $name, $slug, 'active', 'default', 'web', 'en', 'VND', $cat, $tags, $backorder, $now, $now],
            );
        }
        Database::execute(
            "INSERT INTO product_variants (id, product_id, sku, price_minor) VALUES (?,?,?,?)",
            ['idx-v-1', 'idx-p-1', 'SKU-1A', 1200],
        );
        Database::execute(
            "INSERT INTO product_variants (id, product_id, sku, price_minor) VALUES (?,?,?,?)",
            ['idx-v-2', 'idx-p-1', 'SKU-1B', 900],
        );
        Database::execute(
            "INSERT INTO inventory_items (id, variant_id, source_id, on_hand, reserved) VALUES (?,?,?,?,?)",
            ['idx-item-1', 'idx-v-1', 'default', 5, 0],
        );
        Database::execute(
            "INSERT INTO inventory_items (id, variant_id, source_id, on_hand, reserved) VALUES (?,?,?,?,?)",
            ['idx-item-2', 'idx-v-2', 'default', 0, 2],
        );
    }

    /** The check command prints one "[name]" line per check before the JSON summary. */
    private function checkJson(string $output): array
    {
        $pos = strpos($output, '{');
        self::assertNotFalse($pos, 'expected JSON in output: ' . $output);
        $decoded = json_decode(substr($output, $pos), true);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /** @param array<string, int> $failures map of check name => exit code */
    private function fakeCheckDir(int $defaultExit, array $failures = []): string
    {
        $dir = $this->freshTmpDir();
        mkdir($dir . '/vendor/bin', 0777, true);
        mkdir($dir . '/scripts', 0777, true);
        $scripts = [
            'vendor/bin/phpstan' => $failures['phpstan'] ?? $defaultExit,
            'scripts/check-mapping.php' => $failures['mapping'] ?? $defaultExit,
            'scripts/check-i18n.php' => $failures['i18n'] ?? $defaultExit,
            'scripts/check-audit.php' => $failures['audit'] ?? $defaultExit,
            'scripts/check-api-coverage.php' => $failures['api-coverage'] ?? $defaultExit,
            'scripts/check-v2-boundaries.php' => $failures['module-boundaries'] ?? $defaultExit,
            'scripts/check-native-runtime.php' => $failures['native-runtime'] ?? $defaultExit,
            'scripts/check-production-proof.php' => $failures['production-proof'] ?? $defaultExit,
        ];
        foreach ($scripts as $rel => $code) {
            file_put_contents($dir . '/' . $rel, '<?php exit(' . (int) $code . ');');
        }
        return $dir;
    }

    private function freshTmpDir(): string
    {
        $dir = sys_get_temp_dir() . '/siro-cmd-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->tmpDir = $dir;
        return $dir;
    }

    private function removeDir(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }

    private function sqlitePath(): string
    {
        $statement = Database::connection()->query('PRAGMA database_list');
        $rows = $statement === false ? [] : $statement->fetchAll(\PDO::FETCH_ASSOC);
        $first = $rows[0] ?? [];
        $file = is_array($first) ? ($first['file'] ?? '') : '';
        return is_string($file) && $file !== '' ? $file : ':memory:';
    }

    private function scalar(string $sql): string
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? '') : '';
        return is_string($value) ? $value : (string) $value;
    }

    /** @param array<string, string> $values */
    private function setEnv(array $values): void
    {
        foreach ($values as $key => $value) {
            $_ENV[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    public function testOpsReadinessReportsDoctorFailureWhenDiagnoseThrows(): void
    {
        Database::connection()->exec('DROP TABLE inventory_items');
        ob_start();
        $exit = (new CommerceOpsCommand($this->basePath))->run(['readiness']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertNotSame([], $decoded['doctor_findings']);
        self::assertSame('critical', $decoded['doctor_findings'][0]['level']);
        self::assertStringContainsString('inventory_items', $decoded['doctor_findings'][0]['finding']);
    }

    public function testSearchIndexReportsBootFailureWhenJwtSecretMissing(): void
    {
        $savedEnv = $_ENV['JWT_SECRET'] ?? false;
        $savedGetenv = getenv('JWT_SECRET');
        unset($_ENV['JWT_SECRET']);
        putenv('JWT_SECRET');
        try {
            ob_start();
            $exit = (new SearchIndexProductsCommand($this->basePath))->run([]);
            $output = (string) ob_get_clean();
        } finally {
            if ($savedEnv !== false) $_ENV['JWT_SECRET'] = $savedEnv;
            if ($savedGetenv !== false) putenv('JWT_SECRET=' . $savedGetenv);
        }
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('JWT_SECRET', $output);
    }
}
