<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\AccountingSync\AccountingSyncService;
use App\Extensions\Siro\AccountingSync\Extension as AccountingSyncExtension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\HttpResponse;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/accounting-sync: scoped QuickBooks/Xero settings with masked,
 * encrypted OAuth credentials, idempotent customer/invoice/credit-note
 * sync via fake transport, batch + retry, token refresh, auth matrix,
 * packaging and QIT-lite. No live provider call.
 */
final class ExtensionAccountingSyncTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(AccountingSyncExtension::class);
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        parent::tearDown();
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(ExtensionRouteLoader::class))->getProperty('mounted');
        $property->setAccessible(true);
        $property->setValue(null, null);
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, json: mixed}
     */
    private function call(string $method, string $path, array $body = [], array $headers = [], array $query = []): array
    {
        $request = new Request($method, $path, $query, $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'accounting-sync-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'accounting-sync', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web'): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'accounting-sync-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(string $store = 'default', string $channel = 'web'): array
    {
        return [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
        ];
    }

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new AccountingSyncExtension())->manifest()));
        $service->enable(AccountingSyncExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /** @return array<string, mixed> */
    private function quickbooksBody(): array
    {
        return [
            'enabled' => true,
            'provider' => 'quickbooks',
            'mode' => 'sandbox',
            'qb_realm_id' => '123145701234567',
            'qb_client_id' => 'qb-client-id-1234',
            'qb_client_secret' => 'qb-client-secret-5678',
            'qb_access_token' => 'qb-access-token-9012',
            'qb_refresh_token' => 'qb-refresh-token-3456',
            'income_account_ref' => '42',
        ];
    }

    /** @return array<string, mixed> */
    private function xeroBody(): array
    {
        return [
            'enabled' => true,
            'provider' => 'xero',
            'mode' => 'sandbox',
            'xero_tenant_id' => 'tenant-abc-123',
            'xero_client_id' => 'xero-client-id-1234',
            'xero_client_secret' => 'xero-client-secret-5678',
            'xero_access_token' => 'xero-access-token-9012',
            'xero_refresh_token' => 'xero-refresh-token-3456',
            'income_account_ref' => '200',
        ];
    }

    private function seedCustomer(string $email = 'buyer@example.com', string $name = 'Buyer One'): string
    {
        $id = Ids::new();
        Database::table('customers')->insert([
            'id' => $id,
            'email' => $email,
            'name' => $name,
            'store_id' => 'default',
            'channel_id' => 'web',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    private function seedOrder(?string $customerId, string $state = 'paid', ?string $guestEmail = null): string
    {
        $id = Ids::new();
        $now = date('Y-m-d H:i:s');
        Database::table('orders')->insert([
            'id' => $id,
            'number' => 'SC-' . substr($id, 0, 8),
            'customer_id' => $customerId,
            'guest_email' => $guestEmail,
            'currency' => 'USD',
            'subtotal_minor' => 12900,
            'discount_minor' => 0,
            'shipping_minor' => 500,
            'tax_minor' => 0,
            'grand_total_minor' => 13400,
            'state' => $state,
            'idempotency_key' => 'order-' . $id,
            'store_id' => 'default',
            'channel_id' => 'web',
            'created_at' => $now,
        ]);
        Database::table('order_lines')->insert([
            'id' => Ids::new(),
            'order_id' => $id,
            'variant_id' => Ids::new(),
            'sku' => 'SKU-1',
            'name' => 'Widget',
            'qty' => 2,
            'unit_price_minor' => 6450,
        ]);
        return $id;
    }

    private function seedCreditMemo(string $orderId): string
    {
        $id = Ids::new();
        Database::table('credit_memos')->insert([
            'id' => $id,
            'number' => 'CM-' . substr($id, 0, 8),
            'invoice_id' => Ids::new(),
            'order_id' => $orderId,
            'payment_id' => Ids::new(),
            'refund_id' => Ids::new(),
            'state' => 'issued',
            'currency' => 'USD',
            'amount_minor' => 6450,
            'reason' => 'returned one widget',
            'idempotency_key' => 'cm-' . $id,
            'evidence_json' => '{}',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    public function testManifestAndMigrationDeclareScopedAccountingSync(): void
    {
        self::assertContains(AccountingSyncExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new AccountingSyncExtension())->manifest();
        self::assertSame('siro/accounting-sync', $manifest['id']);
        self::assertSame(['accounting-sync:read', 'accounting-sync:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261206180001_create_ext_accounting_sync.php', $manifest['migrations'][0]);
        self::assertSame([], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/status', $manifest['admin']['panels'][1]['endpoint']);
        self::assertSame('admin/records', $manifest['admin']['panels'][2]['endpoint']);
        self::assertSame('admin/log', $manifest['admin']['panels'][3]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/AccountingSync/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/accounting-sync', $package['id'] ?? null);
        self::assertSame([], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        foreach (['ext_accounting_sync', 'ext_accounting_sync_records', 'ext_accounting_sync_log'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/accounting-sync/admin/settings', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/accounting-sync/admin/settings', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);
        $syncDenied = $this->call('POST', '/api/ext/siro/accounting-sync/admin/sync', [], $this->headers($viewer['access']));
        self::assertSame(403, $syncDenied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/accounting-sync/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertSame('quickbooks', $allowed['json']['data']['provider']);
        self::assertSame('sandbox', $allowed['json']['data']['mode']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testSettingsMaskAndEncryptCredentialsAndScopeIsolation(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');

        $saved = $this->call('PUT', '/api/ext/siro/accounting-sync/admin/settings', $this->quickbooksBody(), $this->headers($admin['access']));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));
        self::assertIsArray($saved['json']);
        self::assertSame('••••9012', $saved['json']['data']['qb_access_token']);
        self::assertSame('••••3456', $saved['json']['data']['qb_refresh_token']);
        self::assertTrue($saved['json']['data']['has_qb_client_secret']);
        self::assertStringNotContainsString('qb-access-token', (string) json_encode($saved['json']));
        self::assertStringNotContainsString('qb-client-secret', (string) json_encode($saved['json']));

        $raw = Database::connection()->query(
            "SELECT qb_access_token_enc FROM ext_accounting_sync WHERE store_id = 'default' AND channel_id = 'web'"
        )->fetchColumn();
        self::assertIsString($raw);
        self::assertStringStartsWith('enc:v1:', $raw);
        self::assertStringNotContainsString('qb-access-token-9012', $raw);

        // Masked placeholder keeps the stored secret.
        $again = $this->call('PUT', '/api/ext/siro/accounting-sync/admin/settings', [
            'qb_access_token' => '••••9012',
            'income_account_ref' => '43',
        ], $this->headers($admin['access']));
        self::assertIsArray($again['json']);
        self::assertSame('••••9012', $again['json']['data']['qb_access_token']);
        self::assertSame('43', $again['json']['data']['income_account_ref']);

        $other = $this->call('GET', '/api/ext/siro/accounting-sync/admin/settings', [], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertIsArray($other['json']);
        self::assertFalse($other['json']['data']['enabled']);
        self::assertSame('', $other['json']['data']['qb_realm_id']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $cases = [
            ['provider' => 'sage'],
            ['mode' => 'production'],
            ['qb_realm_id' => 'bad realm!'],
            ['qb_access_token' => 'short'],
            ['xero_tenant_id' => 'bad tenant!'],
            ['income_account_ref' => 'bad ref!'],
            ['sync_orders' => 'maybe'],
        ];
        foreach ($cases as $override) {
            $response = $this->call(
                'PUT',
                '/api/ext/siro/accounting-sync/admin/settings',
                array_merge($this->quickbooksBody(), $override),
                $this->headers($admin['access'])
            );
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($override));
        }
    }

    public function testQuickBooksCustomerInvoiceCreditNoteSyncIsIdempotent(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $memoId = $this->seedCreditMemo($orderId);

        $calls = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$calls): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            if (str_contains($url, '/customer')) {
                return new HttpResponse(200, '{"Customer":{"Id":"qb-cust-1"}}', '');
            }
            if (str_contains($url, '/creditmemo')) {
                return new HttpResponse(200, '{"CreditMemo":{"Id":"qb-cm-1"}}', '');
            }
            return new HttpResponse(200, '{"Invoice":{"Id":"qb-inv-1"}}', '');
        };
        $service = new AccountingSyncService($transport);
        $service->save($scope, $this->quickbooksBody());

        $invoice = $service->syncOrder($scope, $orderId);
        self::assertSame('synced', $invoice['status']);
        self::assertSame('qb-inv-1', $invoice['external_id']);
        self::assertFalse($invoice['already_synced']);
        self::assertSame(1, $invoice['attempts']);
        // Customer pushed first, then the invoice referencing it.
        self::assertCount(2, $calls);
        self::assertSame(
            'https://quickbooks.api.intuit.com/v3/company/123145701234567/customer?minorversion=65',
            $calls[0]['url']
        );
        self::assertSame('Bearer qb-access-token-9012', $calls[0]['headers']['Authorization']);
        self::assertNotSame('', $calls[0]['headers']['Idempotency-Key']);
        $customerPayload = json_decode((string) $calls[0]['body'], true);
        self::assertSame('Buyer One', $customerPayload['DisplayName']);
        self::assertSame('buyer@example.com', $customerPayload['PrimaryEmailAddr']['Address']);

        self::assertStringContainsString('/invoice?minorversion=65', $calls[1]['url']);
        $invoicePayload = json_decode((string) $calls[1]['body'], true);
        self::assertSame('qb-cust-1', $invoicePayload['CustomerRef']['value']);
        self::assertSame('USD', $invoicePayload['CurrencyRef']['value']);
        self::assertEquals(129.0, $invoicePayload['Line'][0]['Amount']);
        self::assertEquals(64.5, $invoicePayload['Line'][0]['SalesItemLineDetail']['UnitPrice']);
        self::assertSame(2, $invoicePayload['Line'][0]['SalesItemLineDetail']['Qty']);
        self::assertSame('42', $invoicePayload['Line'][0]['SalesItemLineDetail']['ItemRef']['value']);

        // Idempotent re-sync: no further provider calls.
        $again = $service->syncOrder($scope, $orderId);
        self::assertTrue($again['already_synced']);
        self::assertCount(2, $calls);
        $customerAgain = $service->syncCustomer($scope, $customerId);
        self::assertTrue($customerAgain['already_synced']);
        self::assertCount(2, $calls);

        $creditNote = $service->syncCreditNote($scope, $memoId);
        self::assertSame('synced', $creditNote['status']);
        self::assertSame('qb-cm-1', $creditNote['external_id']);
        self::assertCount(3, $calls);
        $memoPayload = json_decode((string) $calls[2]['body'], true);
        self::assertEquals(64.5, $memoPayload['Line'][0]['Amount']);
        self::assertSame('qb-cust-1', $memoPayload['CustomerRef']['value']);

        $status = $service->status($scope);
        self::assertTrue($status['configured']);
        self::assertSame(1, $status['records']['customer']['synced']);
        self::assertSame(1, $status['records']['invoice']['synced']);
        self::assertSame(1, $status['records']['credit_note']['synced']);
        self::assertNotNull($status['last_synced_at']);
        self::assertCount(3, $service->records($scope));
        self::assertCount(3, $service->log($scope));
    }

    public function testXeroSyncPayloadsAndGuestCustomer(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $orderId = $this->seedOrder(null, 'paid', 'Guest@Example.com');
        $memoId = $this->seedCreditMemo($orderId);

        $calls = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$calls): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            if (str_ends_with($url, '/Contacts')) {
                return new HttpResponse(200, '{"Contacts":[{"ContactID":"xero-contact-1"}]}', '');
            }
            if (str_ends_with($url, '/CreditNotes')) {
                return new HttpResponse(200, '{"CreditNotes":[{"CreditNoteID":"xero-cn-1"}]}', '');
            }
            return new HttpResponse(200, '{"Invoices":[{"InvoiceID":"xero-inv-1"}]}', '');
        };
        $service = new AccountingSyncService($transport);
        $service->save($scope, $this->xeroBody());

        $invoice = $service->syncOrder($scope, $orderId);
        self::assertSame('synced', $invoice['status']);
        self::assertSame('xero-inv-1', $invoice['external_id']);
        self::assertCount(2, $calls);
        self::assertSame('https://api.xero.com/api.xro/2.0/Contacts', $calls[0]['url']);
        self::assertSame('tenant-abc-123', $calls[0]['headers']['Xero-tenant-id']);
        self::assertSame('Bearer xero-access-token-9012', $calls[0]['headers']['Authorization']);
        $contactPayload = json_decode((string) $calls[0]['body'], true);
        self::assertSame('guest@example.com', $contactPayload['Contacts'][0]['EmailAddress']);
        self::assertTrue($contactPayload['Contacts'][0]['IsCustomer']);

        $invoicePayload = json_decode((string) $calls[1]['body'], true);
        self::assertSame('ACCREC', $invoicePayload['Invoices'][0]['Type']);
        self::assertSame('xero-contact-1', $invoicePayload['Invoices'][0]['Contact']['ContactID']);
        self::assertSame('AUTHORISED', $invoicePayload['Invoices'][0]['Status']);
        self::assertEquals(64.5, $invoicePayload['Invoices'][0]['LineItems'][0]['UnitAmount']);
        self::assertSame('200', $invoicePayload['Invoices'][0]['LineItems'][0]['AccountCode']);

        $creditNote = $service->syncCreditNote($scope, $memoId);
        self::assertSame('xero-cn-1', $creditNote['external_id']);
        $memoPayload = json_decode((string) $calls[2]['body'], true);
        self::assertSame('ACCRECCREDIT', $memoPayload['CreditNotes'][0]['Type']);
    }

    public function testSandboxFakeTransportIsDeterministicWithoutNetwork(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $customerId = $this->seedCustomer('sandbox@example.com', 'Sandbox Buyer');
        $orderId = $this->seedOrder($customerId);

        // No injected transport + sandbox mode = deterministic fake.
        $service = new AccountingSyncService();
        $service->save($scope, $this->quickbooksBody());
        $first = $service->syncOrder($scope, $orderId);
        self::assertSame('synced', $first['status']);
        self::assertStringStartsWith('qb-invoice-', (string) $first['external_id']);

        $fakeA = AccountingSyncService::fakeTransport('quickbooks', 'invoice', $orderId);
        $fakeB = AccountingSyncService::fakeTransport('quickbooks', 'invoice', $orderId);
        self::assertSame($fakeA->body(), $fakeB->body());
        $decoded = json_decode($fakeA->body(), true);
        self::assertSame($first['external_id'], $decoded['Invoice']['Id']);
    }

    public function testProviderFailureIsRecordedAndRetryRecovers(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $customerId = $this->seedCustomer('retry@example.com', 'Retry Buyer');
        $orderId = $this->seedOrder($customerId);

        $fail = true;
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$fail): HttpResponse {
            if ($fail && str_contains($url, '/invoice')) {
                return new HttpResponse(500, '{"Fault":"boom"}', '');
            }
            if (str_contains($url, '/customer')) {
                return new HttpResponse(200, '{"Customer":{"Id":"qb-cust-9"}}', '');
            }
            return new HttpResponse(200, '{"Invoice":{"Id":"qb-inv-9"}}', '');
        };
        $service = new AccountingSyncService($transport);
        $service->save($scope, $this->quickbooksBody());

        $failed = $service->syncOrder($scope, $orderId);
        self::assertSame('failed', $failed['status']);
        self::assertStringContainsString('500', (string) $failed['last_error']);
        self::assertSame(1, $failed['attempts']);
        self::assertSame(1, $service->status($scope)['records']['invoice']['failed']);

        $fail = false;
        $retry = $service->retryFailed($scope);
        self::assertSame(1, $retry['retried']);
        self::assertSame(1, $retry['synced']);
        self::assertSame(0, $retry['failed']);
        $record = $service->syncOrder($scope, $orderId);
        self::assertTrue($record['already_synced']);
        self::assertSame('qb-inv-9', $record['external_id']);
        self::assertSame(2, $record['attempts']);
    }

    public function testBatchSyncSkipsSyncedAndHonoursToggles(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $customerId = $this->seedCustomer('batch@example.com', 'Batch Buyer');
        $orderId = $this->seedOrder($customerId);
        $this->seedCreditMemo($orderId);
        $this->seedOrder($customerId, 'pending'); // not syncable, must be ignored

        $service = new AccountingSyncService();
        $service->save($scope, $this->quickbooksBody());

        $first = $service->syncBatch($scope);
        self::assertSame(1, $first['customers']['synced']);
        self::assertSame(1, $first['invoices']['synced']);
        self::assertSame(1, $first['credit_notes']['synced']);

        $second = $service->syncBatch($scope);
        self::assertSame(0, $second['customers']['synced']);
        self::assertSame(1, $second['customers']['skipped']);
        self::assertSame(1, $second['invoices']['skipped']);
        self::assertSame(1, $second['credit_notes']['skipped']);

        // Toggle off refunds: a new credit memo is not picked up.
        $service->save($scope, ['sync_refunds' => false]);
        $this->seedCreditMemo($orderId);
        $third = $service->syncBatch($scope);
        self::assertSame(0, $third['credit_notes']['synced']);
        self::assertSame(0, $third['credit_notes']['skipped']);
    }

    public function testUnsyncableOrderAndDisabledPluginAreRejected(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $customerId = $this->seedCustomer('state@example.com', 'State Buyer');
        $pendingOrder = $this->seedOrder($customerId, 'pending');

        $service = new AccountingSyncService();
        try {
            $service->syncOrder($scope, $pendingOrder);
            self::fail('Expected disabled rejection');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('disabled', $exception->getMessage());
        }

        $service->save($scope, $this->quickbooksBody());
        try {
            $service->syncOrder($scope, $pendingOrder);
            self::fail('Expected state rejection');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('not syncable', $exception->getMessage());
        }
        try {
            $service->syncOrder($scope, 'missing-order');
            self::fail('Expected not-found rejection');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('not found', $exception->getMessage());
        }
    }

    public function testRefreshTokenStoresRotatedCredentialsEncrypted(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');

        $calls = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$calls): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            return new HttpResponse(200, '{"access_token":"qb-access-token-new1","refresh_token":"qb-refresh-token-new2","expires_in":3600}', '');
        };
        $service = new AccountingSyncService($transport);
        $service->save($scope, $this->quickbooksBody());

        $refreshed = $service->refreshAccessToken($scope);
        self::assertTrue($refreshed['refreshed']);
        self::assertSame('••••new1', $refreshed['access_token']);
        self::assertCount(1, $calls);
        self::assertSame('https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer', $calls[0]['url']);
        self::assertSame(
            'Basic ' . base64_encode('qb-client-id-1234:qb-client-secret-5678'),
            $calls[0]['headers']['Authorization']
        );
        self::assertStringContainsString('grant_type=refresh_token', (string) $calls[0]['body']);
        self::assertStringContainsString('refresh_token=qb-refresh-token-3456', (string) $calls[0]['body']);

        $settings = $service->settings($scope);
        self::assertSame('••••new1', $settings['qb_access_token']);
        self::assertSame('••••new2', $settings['qb_refresh_token']);
        $raw = Database::connection()->query(
            "SELECT qb_access_token_enc FROM ext_accounting_sync WHERE store_id = 'default' AND channel_id = 'web'"
        )->fetchColumn();
        self::assertIsString($raw);
        self::assertStringStartsWith('enc:v1:', $raw);
        self::assertStringNotContainsString('qb-access-token-new1', $raw);
    }

    public function testHttpAdminContracts(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $customerId = $this->seedCustomer('http@example.com', 'Http Buyer');
        $orderId = $this->seedOrder($customerId);
        $this->call('PUT', '/api/ext/siro/accounting-sync/admin/settings', $this->quickbooksBody(), $this->headers($admin['access']));

        $synced = $this->call('POST', '/api/ext/siro/accounting-sync/admin/sync-order', [
            'order_id' => $orderId,
        ], $this->headers($admin['access']));
        self::assertSame(200, $synced['status'], (string) json_encode($synced['json']));
        self::assertIsArray($synced['json']);
        self::assertSame('synced', $synced['json']['data']['status']);

        $status = $this->call('GET', '/api/ext/siro/accounting-sync/admin/status', [], $this->headers($admin['access']));
        self::assertSame(200, $status['status']);
        self::assertIsArray($status['json']);
        self::assertTrue($status['json']['data']['configured']);
        self::assertSame(1, $status['json']['data']['records']['invoice']['synced']);
        self::assertArrayHasKey('table', $status['json']['data']);

        $records = $this->call('GET', '/api/ext/siro/accounting-sync/admin/records', [], $this->headers($admin['access']));
        self::assertSame(200, $records['status']);
        self::assertIsArray($records['json']);
        self::assertCount(2, $records['json']['data']['records']);
        self::assertArrayHasKey('table', $records['json']['data']);

        $log = $this->call('GET', '/api/ext/siro/accounting-sync/admin/log', [], $this->headers($admin['access']));
        self::assertSame(200, $log['status']);
        self::assertIsArray($log['json']);
        self::assertCount(2, $log['json']['data']['log']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/AccountingSync';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'accounting-sync-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($dir, $zip);
            self::assertTrue($pack['ok']);
            $report = (new ExtensionQualityGate($this->basePath()))->run($zip);
            self::assertTrue($report['ok'], (string) json_encode($report));
            $checks = array_column($report['checks'], 'ok', 'name');
            self::assertTrue($checks['package']);
            self::assertTrue($checks['store-scope']);
            self::assertTrue($checks['route-auth']);
            self::assertTrue($checks['secret-scan']);
            self::assertTrue($checks['php-lint']);
        } finally {
            if (is_file($zip)) {
                @unlink($zip);
            }
        }
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/accounting-sync/admin/settings', $this->quickbooksBody(), $this->headers($admin['access']));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(AccountingSyncExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/accounting-sync/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);

        $lifecycle->uninstall(AccountingSyncExtension::id(), true);
        foreach (['ext_accounting_sync', 'ext_accounting_sync_records', 'ext_accounting_sync_log'] as $table) {
            $tables = $this->tableNamesLike($table);
            self::assertSame([], $tables, $table);
        }
    }
}
