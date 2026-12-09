<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\EmailMarketingSync\Extension as EmailMarketingSyncExtension;
use App\Extensions\Siro\EmailMarketingSync\EmailMarketingSyncService;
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
use App\Extensions\Siro\EmailCapturePopup\Extension as EmailCaptureExtension;
use App\Modules\Consent\Application\ConsentService;
use App\Modules\Consent\Domain\ConsentPolicy;
use App\Repositories\ConsentRecordRepository;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\HttpResponse;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/email-marketing-sync: scoped Klaviyo/Mailchimp settings with masked,
 * encrypted keys, consent-gated subscriber/event sync via fake transport,
 * unsubscribe webhook, auth matrix, packaging and QIT-lite. No live call.
 */
final class ExtensionEmailMarketingSyncTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(EmailMarketingSyncExtension::class);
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
        $email = 'email-marketing-sync-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'email-marketing-sync', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => 'email-marketing-sync-' . bin2hex(random_bytes(6)),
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
        $service->install(ExtensionManifest::fromArray((new EmailMarketingSyncExtension())->manifest()));
        $service->enable(EmailMarketingSyncExtension::id());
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
    private function klaviyoBody(): array
    {
        return [
            'enabled' => true,
            'provider' => 'klaviyo',
            'klaviyo_api_key' => 'pk_klaviyo_key_1234',
            'klaviyo_list_id' => 'AbC123',
            'double_opt_in' => true,
            'webhook_secret' => 'webhook-secret-9876',
        ];
    }

    /** @return array<string, mixed> */
    private function mailchimpBody(): array
    {
        return [
            'enabled' => true,
            'provider' => 'mailchimp',
            'mailchimp_api_key' => 'mailchimp-key-4321-us1',
            'mailchimp_audience_id' => 'aud123',
            'mailchimp_server_prefix' => 'us1',
            'double_opt_in' => false,
            'webhook_secret' => 'webhook-secret-9876',
        ];
    }

    public function testManifestAndMigrationDeclareScopedEmailMarketingSync(): void
    {
        self::assertContains(EmailMarketingSyncExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new EmailMarketingSyncExtension())->manifest();
        self::assertSame('siro/email-marketing-sync', $manifest['id']);
        self::assertSame(['email-marketing-sync:read', 'email-marketing-sync:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261206000102_create_ext_email_marketing_sync.php', $manifest['migrations'][0]);
        self::assertSame([], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/status', $manifest['admin']['panels'][1]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/EmailMarketingSync/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/email-marketing-sync', $package['id'] ?? null);
        self::assertSame([], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        foreach (['ext_email_marketing_sync', 'ext_email_marketing_subscribers', 'ext_email_marketing_events'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/email-marketing-sync/admin/settings', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/email-marketing-sync/admin/settings', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);
        $eventDenied = $this->call('POST', '/api/ext/siro/email-marketing-sync/admin/events', [
            'email' => 'a@example.com', 'event_type' => 'placed_order',
        ], $this->headers($viewer['access']));
        self::assertSame(403, $eventDenied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/email-marketing-sync/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertSame('klaviyo', $allowed['json']['data']['provider']);
        self::assertTrue($allowed['json']['data']['double_opt_in']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    public function testSettingsMaskAndEncryptKeysAndScopeIsolation(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');

        $saved = $this->call('PUT', '/api/ext/siro/email-marketing-sync/admin/settings', $this->klaviyoBody(), $this->headers($admin['access']));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));
        self::assertIsArray($saved['json']);
        self::assertSame('••••1234', $saved['json']['data']['klaviyo_api_key']);
        self::assertSame('••••9876', $saved['json']['data']['webhook_secret']);
        self::assertTrue($saved['json']['data']['has_klaviyo_api_key']);
        self::assertStringNotContainsString('pk_klaviyo_key', (string) json_encode($saved['json']));
        self::assertStringNotContainsString('webhook-secret-9876', (string) json_encode($saved['json']));

        $raw = Database::connection()->query(
            "SELECT klaviyo_api_key_enc FROM ext_email_marketing_sync WHERE store_id = 'default' AND channel_id = 'web'"
        )->fetchColumn();
        self::assertIsString($raw);
        self::assertStringStartsWith('enc:v1:', $raw);
        self::assertStringNotContainsString('pk_klaviyo_key_1234', $raw);

        $other = $this->call('GET', '/api/ext/siro/email-marketing-sync/admin/settings', [], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertIsArray($other['json']);
        self::assertFalse($other['json']['data']['enabled']);
        self::assertSame('', $other['json']['data']['klaviyo_list_id']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $cases = [
            ['provider' => 'sendgrid'],
            ['klaviyo_list_id' => 'bad list!'],
            ['klaviyo_api_key' => 'short'],
            ['mailchimp_audience_id' => 'bad audience!'],
            ['mailchimp_server_prefix' => 'usa1'],
            ['mailchimp_server_prefix' => 'US1'],
            ['double_opt_in' => 'maybe'],
        ];
        foreach ($cases as $override) {
            $response = $this->call(
                'PUT',
                '/api/ext/siro/email-marketing-sync/admin/settings',
                array_merge($this->klaviyoBody(), $override),
                $this->headers($admin['access'])
            );
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($override));
        }
    }

    public function testKlaviyoConsentGateSubscribeEventAndWebhook(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');

        $calls = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$calls): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            return new HttpResponse(202, '', '');
        };
        $service = new EmailMarketingSyncService($transport);
        $service->save($scope, $this->klaviyoBody());

        // No consent: rejected, nothing stored, no provider call.
        try {
            $service->subscribe($scope, 'noconsent@example.com');
            self::fail('Expected consent rejection');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('marketing consent required', $exception->getMessage());
        }
        self::assertCount(0, $calls);
        $stored = Database::connection()->query(
            "SELECT COUNT(*) FROM ext_email_marketing_subscribers WHERE email = 'noconsent@example.com'"
        )->fetchColumn();
        self::assertSame(0, (int) $stored);

        // Explicit opt-in + double opt-in: pending, Klaviyo payload shape.
        $result = $service->subscribe($scope, 'Fan@Example.com', 'popup', true);
        self::assertSame('pending', $result['status']);
        self::assertSame('fan@example.com', $result['email']);
        self::assertFalse($result['already_synced']);
        self::assertNotNull($result['consent_at']);
        self::assertCount(1, $calls);
        self::assertSame('https://a.klaviyo.com/api/profile-subscription-bulk-create-jobs/', $calls[0]['url']);
        self::assertSame('Klaviyo-API-Key pk_klaviyo_key_1234', $calls[0]['headers']['Authorization']);
        self::assertSame('2024-10-15', $calls[0]['headers']['revision']);
        $payload = json_decode((string) $calls[0]['body'], true);
        self::assertIsArray($payload);
        self::assertSame('profile-subscription-bulk-create-job', $payload['data']['type']);
        self::assertSame('AbC123', $payload['data']['relationships']['list']['data']['id']);
        self::assertSame('fan@example.com', $payload['data']['attributes']['subscriptions'][0]['profile']['data']['attributes']['email']);
        self::assertSame(['MARKETING'], $payload['data']['attributes']['subscriptions'][0]['channels']['email']);

        // Idempotent re-subscribe: no second provider call.
        $again = $service->subscribe($scope, 'fan@example.com', 'popup', true);
        self::assertTrue($again['already_synced']);
        self::assertCount(1, $calls);

        // Placed-order event for the consented subscriber.
        $event = $service->trackEvent($scope, 'fan@example.com', 'placed_order', ['order_number' => 'SC-1'], 12900, 'USD');
        self::assertSame('sent', $event['status']);
        $eventCall = $calls[count($calls) - 1];
        self::assertSame('https://a.klaviyo.com/api/events/', $eventCall['url']);
        $eventPayload = json_decode((string) $eventCall['body'], true);
        self::assertSame('Placed Order', $eventPayload['data']['attributes']['metric']['data']['attributes']['name']);
        self::assertEquals(129.0, $eventPayload['data']['attributes']['value']);
        self::assertSame(12900, $eventPayload['data']['attributes']['properties']['value_minor']);

        // Event for a never-consented email is rejected.
        try {
            $service->trackEvent($scope, 'stranger@example.com', 'viewed_product', ['sku' => 'X']);
            self::fail('Expected consent rejection for event');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('marketing consent required', $exception->getMessage());
        }

        // Webhook: wrong secret rejected, right secret unsubscribes.
        try {
            $service->unsubscribeWebhook($scope, 'fan@example.com', 'wrong-secret');
            self::fail('Expected webhook secret rejection');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Invalid webhook secret', $exception->getMessage());
        }
        $unsubscribed = $service->unsubscribeWebhook($scope, 'fan@example.com', 'webhook-secret-9876');
        self::assertSame('unsubscribed', $unsubscribed['status']);

        // Resubscribe needs a fresh explicit opt-in.
        try {
            $service->subscribe($scope, 'fan@example.com');
            self::fail('Expected resubscribe consent rejection');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('previously unsubscribed', $exception->getMessage());
        }
        $resubscribed = $service->subscribe($scope, 'fan@example.com', 'popup', true);
        self::assertSame('pending', $resubscribed['status']);

        $status = $service->status($scope);
        self::assertTrue($status['configured']);
        self::assertSame(1, $status['subscribers']['pending']);
        self::assertSame(1, $status['events_synced']);
    }

    public function testSessionConsentFromCoreLedgerAllowsSubscribe(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $consent = new ConsentService(new ConsentRecordRepository());
        $consent->record(
            ['necessary' => true, 'analytics' => false, 'marketing' => true],
            ConsentPolicy::version(),
            'session-abc',
            '127.0.0.1',
            'phpunit'
        );

        $service = new EmailMarketingSyncService(
            static fn (): HttpResponse => new HttpResponse(202, '', ''),
            $consent
        );
        $service->save($scope, $this->klaviyoBody());
        $result = $service->subscribe($scope, 'session@example.com', 'popup', false, null, 'session-abc');
        self::assertSame('pending', $result['status']);

        try {
            $service->subscribe($scope, 'other@example.com', 'popup', false, null, 'session-unknown');
            self::fail('Expected consent rejection for unknown session');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('marketing consent required', $exception->getMessage());
        }
    }

    public function testMailchimpSubscribeEventAndUnsubscribe(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');

        $calls = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$calls): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            return new HttpResponse(200, '{"id":"member"}', '');
        };
        $service = new EmailMarketingSyncService($transport);
        $service->save($scope, $this->mailchimpBody());

        $result = $service->subscribe($scope, 'buyer@example.com', 'checkout', true);
        self::assertSame('subscribed', $result['status']);
        $hash = md5('buyer@example.com');
        self::assertSame('PUT', $calls[0]['method']);
        self::assertSame('https://us1.api.mailchimp.com/3.0/lists/aud123/members/' . $hash, $calls[0]['url']);
        self::assertSame('Basic ' . base64_encode('siro:mailchimp-key-4321-us1'), $calls[0]['headers']['Authorization']);
        $payload = json_decode((string) $calls[0]['body'], true);
        self::assertSame('subscribed', $payload['status']);
        self::assertSame('subscribed', $payload['status_if_new']);

        $event = $service->trackEvent($scope, 'buyer@example.com', 'viewed_product', ['sku' => 'SKU-1', 'nested' => ['x' => 1]]);
        self::assertSame('sent', $event['status']);
        $eventCall = $calls[count($calls) - 1];
        self::assertSame('https://us1.api.mailchimp.com/3.0/lists/aud123/members/' . $hash . '/events', $eventCall['url']);
        $eventPayload = json_decode((string) $eventCall['body'], true);
        self::assertSame('viewed_product', $eventPayload['name']);
        self::assertSame('SKU-1', $eventPayload['properties']['sku']);
        self::assertArrayNotHasKey('nested', $eventPayload['properties']);

        $unsubscribed = $service->unsubscribe($scope, 'buyer@example.com');
        self::assertSame('unsubscribed', $unsubscribed['status']);
        $unsubCall = $calls[count($calls) - 1];
        self::assertSame('PATCH', $unsubCall['method']);
        self::assertSame('unsubscribed', json_decode((string) $unsubCall['body'], true)['status']);
    }

    public function testSyncFromEmailCaptureOnlyConsentedRows(): void
    {
        $this->enablePlugin();
        $lifecycle = $this->lifecycle();
        $lifecycle->install(ExtensionManifest::fromArray((new EmailCaptureExtension())->manifest()));
        $lifecycle->enable(EmailCaptureExtension::id());

        $now = date('Y-m-d H:i:s');
        foreach ([
            ['consented@example.com', $now],
            ['alsoconsented@example.com', $now],
            ['silent@example.com', null],
        ] as [$email, $consentedAt]) {
            Database::table('ext_email_capture_subscribers')->insert([
                'id' => Ids::new(),
                'store_id' => 'default',
                'channel_id' => 'web',
                'email' => $email,
                'customer_id' => null,
                'source' => 'popup',
                'coupon_code' => null,
                'consented_at' => $consentedAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $calls = 0;
        $service = new EmailMarketingSyncService(
            function () use (&$calls): HttpResponse {
                $calls++;
                return new HttpResponse(202, '', '');
            }
        );
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $service->save($scope, $this->klaviyoBody());

        $first = $service->syncFromEmailCapture($scope);
        self::assertTrue($first['capture_available']);
        self::assertSame(2, $first['synced']);
        self::assertSame(0, $first['failed']);
        self::assertSame(2, $calls);
        $silent = Database::connection()->query(
            "SELECT COUNT(*) FROM ext_email_marketing_subscribers WHERE email = 'silent@example.com'"
        )->fetchColumn();
        self::assertSame(0, (int) $silent);

        $second = $service->syncFromEmailCapture($scope);
        self::assertSame(0, $second['synced']);
        self::assertSame(2, $second['skipped']);
        self::assertSame(2, $calls);
    }

    public function testProviderFailureIsRecordedNotHidden(): void
    {
        $this->enablePlugin();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $service = new EmailMarketingSyncService(
            static fn (): HttpResponse => new HttpResponse(500, '{"detail":"boom"}', '')
        );
        $service->save($scope, $this->klaviyoBody());

        $result = $service->subscribe($scope, 'unlucky@example.com', 'popup', true);
        self::assertSame('failed', $result['status']);
        self::assertStringContainsString('500', $result['last_error']);

        $status = $service->status($scope);
        self::assertSame(1, $status['subscribers']['failed']);
    }

    public function testHttpSubscribeAndWebhookContracts(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/email-marketing-sync/admin/settings', $this->klaviyoBody(), $this->headers($admin['access']));

        // Public subscribe without consent: 422, no sync.
        $noConsent = $this->call('POST', '/api/ext/siro/email-marketing-sync/subscribe', [
            'email' => 'http@example.com',
        ], $this->scopeHeaders() + ['Idempotency-Key' => 'ems-' . bin2hex(random_bytes(6))]);
        self::assertSame(422, $noConsent['status'], (string) json_encode($noConsent['json']));

        // Webhook without secret: 401.
        $webhook = $this->call('POST', '/api/ext/siro/email-marketing-sync/webhook/unsubscribe', [
            'email' => 'http@example.com',
        ], $this->scopeHeaders() + ['Idempotency-Key' => 'ems-' . bin2hex(random_bytes(6))]);
        self::assertSame(401, $webhook['status'], (string) json_encode($webhook['json']));

        $status = $this->call('GET', '/api/ext/siro/email-marketing-sync/admin/status', [], $this->headers($admin['access']));
        self::assertSame(200, $status['status']);
        self::assertIsArray($status['json']);
        self::assertTrue($status['json']['data']['configured']);
        self::assertArrayHasKey('table', $status['json']['data']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/EmailMarketingSync';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'email-marketing-sync-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->call('PUT', '/api/ext/siro/email-marketing-sync/admin/settings', $this->klaviyoBody(), $this->headers($admin['access']));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(EmailMarketingSyncExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/email-marketing-sync/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);

        $lifecycle->uninstall(EmailMarketingSyncExtension::id(), true);
        foreach (['ext_email_marketing_sync', 'ext_email_marketing_subscribers', 'ext_email_marketing_events'] as $table) {
            $tables = $this->tableNamesLike($table);
            self::assertSame([], $tables, $table);
        }
    }
}
