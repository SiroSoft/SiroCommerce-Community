<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\SmsNotifications\Extension as SmsExtension;
use App\Extensions\Siro\SmsNotifications\SmsNotificationsService;
use App\Extensions\Siro\SmsNotifications\SmsTemplates;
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
use Siro\Core\Database;
use Siro\Core\HttpResponse;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/sms-notifications: scoped settings with masked/encrypted
 * credentials, consent-gated order-event SMS via fake transport,
 * idempotency, rate limits, OTP, signed status webhook, auth matrix,
 * packaging and QIT-lite. No live provider call is made.
 */
final class ExtensionSmsNotificationsTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(SmsExtension::class);
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        (new SmsExtension())->shutdown();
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
     * @param array<string, mixed> $body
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
        $email = 'sms-notifications-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'sms-notifications', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => 'sms-notifications-' . bin2hex(random_bytes(6)),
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
            'Idempotency-Key' => 'sms-notifications-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new SmsExtension())->manifest()));
        $service->enable(SmsExtension::id());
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
    private function fakeBody(): array
    {
        return [
            'enabled' => true,
            'provider' => 'fake',
            'sender_id' => 'SiroShop',
            'store_name' => 'Siro Shop',
            'default_country_code' => '+84',
            'webhook_secret' => 'webhook-secret-9876',
            'otp_enabled' => true,
        ];
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'USD');
    }

    private function insertOrder(string $id, ?string $customerId = null, int $total = 1299000, string $currency = 'VND'): void
    {
        Database::connection()->prepare(
            'INSERT INTO orders (id, number, customer_id, currency, subtotal_minor, grand_total_minor, minor_unit, state, store_id, channel_id, idempotency_key, created_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $id, 'SC-' . $id, $customerId, $currency, $total, $total,
            $currency === 'VND' ? 0 : 2, 'pending', 'default', 'web',
            'sms-order-' . $id, date('Y-m-d H:i:s'),
        ]);
    }

    public function testManifestAndMigrationDeclareScopedSmsNotifications(): void
    {
        self::assertContains(SmsExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new SmsExtension())->manifest();
        self::assertSame('siro/sms-notifications', $manifest['id']);
        self::assertSame(['sms-notifications:read', 'sms-notifications:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261207150001_create_ext_sms_notifications.php', $manifest['migrations'][0]);
        self::assertSame(['checkout', 'my-account'], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/messages', $manifest['admin']['panels'][1]['endpoint']);
        self::assertSame('admin/status', $manifest['admin']['panels'][2]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/SmsNotifications/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/sms-notifications', $package['id'] ?? null);
        self::assertSame(['checkout', 'my-account'], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        foreach (['ext_sms_settings', 'ext_sms_consents', 'ext_sms_messages', 'ext_sms_otp'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/sms-notifications/admin/settings', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        foreach ([
            ['GET', '/api/ext/siro/sms-notifications/admin/settings'],
            ['GET', '/api/ext/siro/sms-notifications/admin/messages'],
            ['POST', '/api/ext/siro/sms-notifications/admin/test-send'],
        ] as [$method, $path]) {
            $denied = $this->call($method, $path, ['phone' => '+84901234567'], $this->headers($viewer['access']));
            self::assertSame(403, $denied['status'], $method . ' ' . $path);
        }

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/sms-notifications/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertSame('fake', $allowed['json']['data']['provider']);
        self::assertTrue($allowed['json']['data']['sandbox']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
        self::assertArrayHasKey('placed', $allowed['json']['data']['templates']);
        self::assertArrayHasKey('vi', $allowed['json']['data']['templates']['placed']);
    }

    public function testSettingsMaskAndEncryptCredentialsAndScopeIsolation(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $body = array_merge($this->fakeBody(), [
            'provider' => 'twilio',
            'twilio_account_sid' => 'ACtest1234567890',
            'twilio_auth_token' => 'twilio-token-4321',
            'vonage_api_key' => 'vonage-key-1111',
            'vonage_api_secret' => 'vonage-secret-2222',
        ]);
        $saved = $this->call('PUT', '/api/ext/siro/sms-notifications/admin/settings', $body, $this->headers($admin['access']));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));
        self::assertIsArray($saved['json']);
        self::assertSame('••••4321', $saved['json']['data']['twilio_auth_token']);
        self::assertSame('••••1111', $saved['json']['data']['vonage_api_key']);
        self::assertSame('••••2222', $saved['json']['data']['vonage_api_secret']);
        self::assertSame('••••9876', $saved['json']['data']['webhook_secret']);
        self::assertTrue($saved['json']['data']['configured']);
        $encoded = (string) json_encode($saved['json']);
        foreach (['twilio-token-4321', 'vonage-key-1111', 'vonage-secret-2222', 'webhook-secret-9876'] as $secret) {
            self::assertStringNotContainsString($secret, $encoded);
        }

        $raw = Database::connection()->query(
            "SELECT twilio_auth_token_enc FROM ext_sms_settings WHERE store_id = 'default' AND channel_id = 'web'"
        )->fetchColumn();
        self::assertIsString($raw);
        self::assertStringStartsWith('enc:v1:', $raw);
        self::assertStringNotContainsString('twilio-token-4321', $raw);

        // Masked placeholder keeps the stored credential.
        $again = $this->call('PUT', '/api/ext/siro/sms-notifications/admin/settings', [
            'twilio_auth_token' => '••••4321',
        ], $this->headers($admin['access']));
        self::assertSame(200, $again['status']);
        self::assertIsArray($again['json']);
        self::assertTrue($again['json']['data']['has_twilio_auth_token']);
        self::assertSame('••••4321', $again['json']['data']['twilio_auth_token']);

        $other = $this->call('GET', '/api/ext/siro/sms-notifications/admin/settings', [], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertIsArray($other['json']);
        self::assertFalse($other['json']['data']['enabled']);
        self::assertSame('', $other['json']['data']['sender_id']);
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $cases = [
            ['provider' => 'sendgrid'],
            ['sender_id' => 'way too long sender!'],
            ['default_country_code' => '84'],
            ['twilio_auth_token' => 'short'],
            ['rate_limit_per_hour' => 0],
            ['daily_cap' => 100001],
            ['events' => ['placed' => 'yes']],
            ['events' => ['unknown_event' => true]],
            ['templates' => ['placed' => ['en' => 'Hi {coupon}']]],
            ['templates' => ['placed' => ['en' => 'Code {code}']]],
            ['templates' => ['otp' => ['en' => 'No code here']]],
            ['templates' => ['placed' => ['fr' => 'Bonjour']]],
        ];
        foreach ($cases as $override) {
            $response = $this->call(
                'PUT',
                '/api/ext/siro/sms-notifications/admin/settings',
                array_merge($this->fakeBody(), $override),
                $this->headers($admin['access'])
            );
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($override) . ' got ' . json_encode($response['json']));
        }
    }

    public function testTemplateRenderLocalesAndOverrides(): void
    {
        $templates = SmsTemplates::merged(['placed' => ['vi' => 'Đơn {order_number} tổng {total} tại {store_name}']]);
        $vars = ['store_name' => 'Siro Shop', 'order_number' => 'SC-1', 'total' => '1,299,000 VND'];
        self::assertSame(
            'Đơn SC-1 tổng 1,299,000 VND tại Siro Shop',
            SmsTemplates::render($templates, 'placed', 'vi', $vars)
        );
        // Default locale template + unknown locale falls back to English.
        self::assertStringContainsString('SC-1', SmsTemplates::render($templates, 'placed', 'ja', $vars));
        self::assertStringContainsString('received', SmsTemplates::render($templates, 'placed', 'fr', $vars));
        // Missing tracking collapses cleanly.
        $shipped = SmsTemplates::render($templates, 'shipped', 'en', $vars);
        self::assertStringNotContainsString('  ', $shipped);
        self::assertStringNotContainsString('{tracking}', $shipped);
        // Every event has all five locales by default.
        foreach (SmsTemplates::defaults() as $event => $byLocale) {
            self::assertSame(['en', 'vi', 'ja', 'de', 'zh'], array_keys($byLocale), $event);
        }
    }

    public function testConsentGateOrderEventsIdempotencyAndOptOut(): void
    {
        $this->enablePlugin();
        $service = new SmsNotificationsService();
        $service->save($this->scope(), $this->fakeBody());
        $this->insertOrder('ord1', 'cust-1');

        // No consent: nothing sent, nothing logged.
        $blocked = $service->onOrderPlaced(['order_id' => 'ord1', 'cart_id' => 'cart-1', 'customer_id' => 'cust-1']);
        self::assertFalse($blocked['sent']);
        self::assertSame('no_consent', $blocked['reason']);
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM ext_sms_messages')->fetchColumn());

        // Consent without explicit opt-in is rejected and not stored.
        try {
            $service->optIn($this->scope(), '+84901234567', 'vi', false, 'checkout', 'cart-1');
            self::fail('Expected consent rejection');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('consent required', $exception->getMessage());
        }
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM ext_sms_consents')->fetchColumn());

        // National number normalized via default country code; vi locale.
        $consent = $service->optIn($this->scope(), '0901 234 567', 'vi', true, 'checkout', 'cart-1', 'cust-1');
        self::assertSame('opted_in', $consent['status']);
        self::assertStringNotContainsString('0901234567', (string) json_encode($consent));

        $placed = $service->onOrderPlaced(['order_id' => 'ord1', 'cart_id' => 'cart-1', 'customer_id' => 'cust-1']);
        self::assertTrue($placed['sent'], (string) json_encode($placed));
        self::assertSame('sent', $placed['status']);
        self::assertSame('fake', $placed['provider']);
        self::assertStringStartsWith('fake_', (string) $placed['provider_message_id']);
        self::assertStringContainsString('SC-ord1', (string) $placed['body']);
        self::assertStringContainsString('1,299,000 VND', (string) $placed['body']);
        self::assertStringContainsString('Đã nhận đơn', (string) $placed['body']);

        // Replay: idempotent, no second row.
        $replay = $service->onOrderPlaced(['order_id' => 'ord1', 'cart_id' => 'cart-1', 'customer_id' => 'cust-1']);
        self::assertTrue($replay['duplicate']);
        self::assertSame(1, (int) Database::connection()->query('SELECT COUNT(*) FROM ext_sms_messages')->fetchColumn());

        // Paid resolves through the order-bound consent.
        $paid = $service->onPaymentCaptured(['order_id' => 'ord1', 'payment_id' => 'pay-1']);
        self::assertTrue($paid['sent'], (string) json_encode($paid));
        self::assertStringContainsString('thanh toán', (string) $paid['body']);

        // Event toggle off: shipped disabled in settings.
        $service->save($this->scope(), ['events' => ['shipped' => false]]);
        Database::table('fulfillment_orders')->insert([
            'id' => 'ful-1', 'order_id' => 'ord1', 'state' => 'shipped',
            'idempotency_key' => 'ful-key-1', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $shipped = $service->onFulfillmentShipped(['fulfillment_id' => 'ful-1', 'package_id' => 'pkg-1']);
        self::assertFalse($shipped['sent']);
        self::assertSame('event_disabled', $shipped['reason']);
        $service->save($this->scope(), ['events' => ['shipped' => true]]);
        Database::table('packages')->insert([
            'id' => 'pkg-1', 'fulfillment_id' => 'ful-1', 'carrier' => 'test',
            'state' => 'shipped', 'idempotency_key' => 'pkg-key-1', 'tracking' => 'TRK123',
        ]);
        $shipped = $service->onFulfillmentShipped(['fulfillment_id' => 'ful-1', 'package_id' => 'pkg-1']);
        self::assertTrue($shipped['sent'], (string) json_encode($shipped));
        self::assertStringContainsString('TRK123', (string) $shipped['body']);

        // Opt-out stops everything, including later events.
        $service->optOut($this->scope(), '+84901234567');
        $delivered = $service->onFulfillmentDelivered(['fulfillment_id' => 'ful-1']);
        self::assertFalse($delivered['sent']);
        self::assertSame('opted_out', $delivered['reason']);

        // Cancelled transition + refund are gated the same way.
        $cancelled = $service->onOrderTransitioned(['order_id' => 'ord1', 'from' => 'pending', 'to' => 'cancelled']);
        self::assertFalse($cancelled['sent']);
        $ignored = $service->onOrderTransitioned(['order_id' => 'ord1', 'from' => 'pending', 'to' => 'processing']);
        self::assertSame('ignored_transition', $ignored['reason']);
    }

    public function testPhoneValidation(): void
    {
        $service = new SmsNotificationsService();
        self::assertSame('+84901234567', $service->normalizePhone('+84 901-234-567'));
        self::assertSame('+84901234567', $service->normalizePhone('0084901234567'));
        self::assertSame('+84901234567', $service->normalizePhone('0901234567', '+84'));
        foreach (['0901234567', '+0123', 'abc', '+8490123456789012345', ''] as $bad) {
            try {
                $service->normalizePhone($bad);
                self::fail('Expected rejection for ' . $bad);
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('E.164', $exception->getMessage());
            }
        }
    }

    public function testRateLimitAndDailyCap(): void
    {
        $this->enablePlugin();
        $service = new SmsNotificationsService();
        $service->save($this->scope(), array_merge($this->fakeBody(), ['rate_limit_per_hour' => 2]));
        $service->optIn($this->scope(), '+84901234567', 'en', true);

        $first = $service->sendTest($this->scope(), '+84901234567');
        $second = $service->sendTest($this->scope(), '+84901234567');
        $third = $service->sendTest($this->scope(), '+84901234567');
        self::assertSame('sent', $first['status']);
        self::assertSame('sent', $second['status']);
        self::assertSame('rate_limited', $third['status']);
        self::assertNotNull($third['next_retry_at']);

        // A different phone is unaffected by the per-phone limit.
        $other = $service->sendTest($this->scope(), '+84907654321');
        self::assertSame('sent', $other['status']);

        // Daily cap: scope-wide ceiling.
        $service->save($this->scope(), ['rate_limit_per_hour' => 100, 'daily_cap' => 3]);
        $capped = $service->sendTest($this->scope(), '+84907654321');
        self::assertSame('rate_limited', $capped['status']);
    }

    public function testTwilioAndVonagePayloadsViaFakeTransport(): void
    {
        $this->enablePlugin();
        $calls = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$calls): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            if (str_contains($url, 'twilio')) {
                return new HttpResponse(201, '{"sid":"SM1234567890"}', '');
            }
            return new HttpResponse(200, '{"messages":[{"status":"0","message-id":"vonage-msg-1"}]}', '');
        };
        $service = new SmsNotificationsService($transport);
        $service->save($this->scope(), array_merge($this->fakeBody(), [
            'provider' => 'twilio',
            'twilio_account_sid' => 'ACtest1234567890',
            'twilio_auth_token' => 'twilio-token-4321',
        ]));
        $result = $service->sendTest($this->scope(), '+84901234567', 'en');
        self::assertSame('sent', $result['status']);
        self::assertSame('SM1234567890', $result['provider_message_id']);
        self::assertCount(1, $calls);
        self::assertSame('https://api.twilio.com/2010-04-01/Accounts/ACtest1234567890/Messages.json', $calls[0]['url']);
        self::assertSame('Basic ' . base64_encode('ACtest1234567890:twilio-token-4321'), $calls[0]['headers']['Authorization']);
        parse_str((string) $calls[0]['body'], $form);
        self::assertSame('SiroShop', $form['From']);
        self::assertSame('+84901234567', $form['To']);
        self::assertStringContainsString('test SMS', (string) $form['Body']);

        $service->save($this->scope(), [
            'provider' => 'vonage',
            'vonage_api_key' => 'vonage-key-1111',
            'vonage_api_secret' => 'vonage-secret-2222',
        ]);
        $result = $service->sendTest($this->scope(), '+84901234567', 'vi');
        self::assertSame('sent', $result['status']);
        self::assertSame('vonage-msg-1', $result['provider_message_id']);
        self::assertCount(2, $calls);
        self::assertSame('https://rest.nexmo.com/sms/json', $calls[1]['url']);
        $payload = json_decode((string) $calls[1]['body'], true);
        self::assertIsArray($payload);
        self::assertSame('vonage-key-1111', $payload['api_key']);
        self::assertSame('84901234567', $payload['to']);
        self::assertSame('SiroShop', $payload['from']);
        self::assertStringContainsString('tin nhắn thử', (string) $payload['text']);

        // Provider failure: recorded with backoff, no secret/body leak.
        $failing = new SmsNotificationsService(
            static fn (): HttpResponse => new HttpResponse(500, '{"detail":"boom vonage-secret-2222"}', '')
        );
        $failed = $failing->sendTest($this->scope(), '+84901234567');
        self::assertSame('failed', $failed['status']);
        self::assertSame(1, $failed['attempts']);
        self::assertNotNull($failed['next_retry_at']);
        self::assertStringContainsString('500', (string) $failed['last_error']);
        self::assertStringNotContainsString('vonage-secret-2222', (string) $failed['last_error']);

        // Retry succeeds once the provider recovers.
        $retried = $service->retryMessage($this->scope(), (string) $failed['id']);
        self::assertSame('sent', $retried['status']);
        self::assertSame(2, $retried['attempts']);
    }

    public function testFakeProviderIsDeterministicAndOffline(): void
    {
        $this->enablePlugin();
        $calls = 0;
        $transport = function () use (&$calls): HttpResponse {
            $calls++;
            return new HttpResponse(200, '{}', '');
        };
        $service = new SmsNotificationsService($transport);
        $service->save($this->scope(), $this->fakeBody());
        $result = $service->sendTest($this->scope(), '+84901234567');
        self::assertSame('sent', $result['status']);
        self::assertSame(0, $calls, 'fake provider must never touch the network');
        self::assertSame(
            SmsNotificationsService::fakeMessageId('default', 'web', (string) $result['id'], '+84901234567'),
            $result['provider_message_id']
        );
        $status = $service->status($this->scope());
        self::assertTrue($status['sandbox']);
        self::assertTrue($status['configured']);
        self::assertSame(1, $status['messages']['sent']);
    }

    public function testOtpFlowConsentHashExpiryAttemptsAndNoBodyStored(): void
    {
        $this->enablePlugin();
        $service = new SmsNotificationsService(null, static fn (): string => '123456');
        $service->save($this->scope(), $this->fakeBody());

        // No consent: OTP refused.
        try {
            $service->sendOtp($this->scope(), '+84901234567');
            self::fail('Expected consent rejection');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('consent required', $exception->getMessage());
        }

        $service->optIn($this->scope(), '+84901234567', 'vi', true);
        $sent = $service->sendOtp($this->scope(), '+84901234567');
        self::assertTrue($sent['sent']);
        self::assertSame(300, $sent['expires_in']);
        self::assertStringNotContainsString('123456', (string) json_encode($sent));

        // Stored hash is not the code; message body is empty.
        $hash = Database::connection()->query('SELECT code_hash FROM ext_sms_otp LIMIT 1')->fetchColumn();
        self::assertIsString($hash);
        self::assertStringNotContainsString('123456', $hash);
        $body = Database::connection()->query("SELECT body FROM ext_sms_messages WHERE event_type = 'otp' LIMIT 1")->fetchColumn();
        self::assertSame('', (string) $body);
        $log = $service->messages($this->scope(), 10, 0, '', 'otp');
        self::assertSame('', $log['messages'][0]['body']);

        // Wrong code counts attempts; right code verifies once only.
        self::assertFalse($service->verifyOtp($this->scope(), '+84901234567', '000000')['valid']);
        self::assertTrue($service->verifyOtp($this->scope(), '+84901234567', '123456')['valid']);
        $replay = $service->verifyOtp($this->scope(), '+84901234567', '123456');
        self::assertFalse($replay['valid']);
        self::assertSame('consumed', $replay['reason']);

        // OTP disabled in settings: refused.
        $service->save($this->scope(), ['otp_enabled' => false]);
        try {
            $service->sendOtp($this->scope(), '+84901234567');
            self::fail('Expected OTP disabled rejection');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('OTP is disabled', $exception->getMessage());
        }
    }

    public function testWebhookSignatureStatusAndStopOptOut(): void
    {
        $this->enablePlugin();
        $service = new SmsNotificationsService();
        $service->save($this->scope(), $this->fakeBody());
        $service->optIn($this->scope(), '+84901234567', 'en', true);
        $sent = $service->sendTest($this->scope(), '+84901234567');
        $providerId = (string) $sent['provider_message_id'];

        $body = json_encode(['provider_message_id' => $providerId, 'status' => 'delivered'], JSON_THROW_ON_ERROR);

        // Wrong signature: rejected, status unchanged.
        try {
            $service->handleWebhook($this->scope(), $body, ['x-sms-signature' => 'sha256=' . str_repeat('0', 64)]);
            self::fail('Expected signature rejection');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Invalid webhook signature', $exception->getMessage());
        }
        $row = Database::connection()->query(
            "SELECT status FROM ext_sms_messages WHERE provider_message_id = '" . $providerId . "'"
        )->fetchColumn();
        self::assertSame('sent', (string) $row);

        // Correct HMAC: delivered; replay is a duplicate no-op.
        $signature = 'sha256=' . hash_hmac('sha256', $body, 'webhook-secret-9876');
        $handled = $service->handleWebhook($this->scope(), $body, ['X-Sms-Signature' => $signature]);
        self::assertSame('delivered', $handled['status']);
        self::assertFalse($handled['duplicate']);
        $replay = $service->handleWebhook($this->scope(), $body, ['x-sms-signature' => $signature]);
        self::assertTrue($replay['duplicate']);

        // Shared-secret header also works.
        $failedBody = json_encode(['provider_message_id' => $providerId, 'status' => 'failed'], JSON_THROW_ON_ERROR);
        $terminal = $service->handleWebhook($this->scope(), $failedBody, ['x-webhook-secret' => 'webhook-secret-9876']);
        self::assertSame('delivered', $terminal['status'], 'delivered is terminal');

        // Inbound STOP opts the phone out.
        $stopBody = json_encode(['type' => 'inbound', 'from' => '+84901234567', 'text' => 'STOP'], JSON_THROW_ON_ERROR);
        $stopSignature = 'sha256=' . hash_hmac('sha256', $stopBody, 'webhook-secret-9876');
        $stopped = $service->handleWebhook($this->scope(), $stopBody, ['x-sms-signature' => $stopSignature]);
        self::assertSame('opt_out', $stopped['handled']);
        $consentStatus = Database::connection()->query(
            "SELECT status FROM ext_sms_consents WHERE phone_e164 = '+84901234567'"
        )->fetchColumn();
        self::assertSame('opted_out', (string) $consentStatus);
    }

    public function testHttpConsentConfigOptOutAndWebhookContracts(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/sms-notifications/admin/settings', $this->fakeBody(), $this->headers($admin['access']));

        $config = $this->call('GET', '/api/ext/siro/sms-notifications/public/config', [], $this->scopeHeaders());
        self::assertSame(200, $config['status']);
        self::assertIsArray($config['json']);
        self::assertTrue($config['json']['data']['enabled']);
        self::assertStringNotContainsString('webhook-secret', (string) json_encode($config['json']));

        // Consent without explicit opt-in: 422.
        $noConsent = $this->call('POST', '/api/ext/siro/sms-notifications/consent', [
            'phone' => '+84901234567', 'locale' => 'vi', 'cart_id' => 'cart-http',
        ], $this->scopeHeaders());
        self::assertSame(422, $noConsent['status'], (string) json_encode($noConsent['json']));

        $consent = $this->call('POST', '/api/ext/siro/sms-notifications/consent', [
            'phone' => '+84901234567', 'locale' => 'vi', 'consent' => true, 'cart_id' => 'cart-http',
        ], $this->scopeHeaders());
        self::assertSame(200, $consent['status'], (string) json_encode($consent['json']));
        self::assertIsArray($consent['json']);
        self::assertSame('opted_in', $consent['json']['data']['status']);
        self::assertStringNotContainsString('901234567', (string) json_encode($consent['json']));

        // Webhook without signature: 401.
        $webhook = $this->call('POST', '/api/ext/siro/sms-notifications/webhook/status', [
            'provider_message_id' => 'fake_x', 'status' => 'delivered',
        ], $this->scopeHeaders());
        self::assertSame(401, $webhook['status'], (string) json_encode($webhook['json']));

        $optOut = $this->call('POST', '/api/ext/siro/sms-notifications/opt-out', [
            'phone' => '+84901234567',
        ], $this->scopeHeaders());
        self::assertSame(200, $optOut['status']);
        self::assertIsArray($optOut['json']);
        self::assertSame('opted_out', $optOut['json']['data']['status']);

        // Admin delivery log + status panels.
        $messages = $this->call('GET', '/api/ext/siro/sms-notifications/admin/messages', [], $this->headers($admin['access']));
        self::assertSame(200, $messages['status']);
        self::assertIsArray($messages['json']);
        self::assertArrayHasKey('table', $messages['json']['data']);
        $status = $this->call('GET', '/api/ext/siro/sms-notifications/admin/status', [], $this->headers($admin['access']));
        self::assertSame(200, $status['status']);
        self::assertIsArray($status['json']);
        self::assertSame(1, $status['json']['data']['consents']['opted_out']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/SmsNotifications';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sms-notifications-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->call('PUT', '/api/ext/siro/sms-notifications/admin/settings', $this->fakeBody(), $this->headers($admin['access']));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(SmsExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/sms-notifications/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);

        $lifecycle->uninstall(SmsExtension::id(), true);
        foreach (['ext_sms_settings', 'ext_sms_consents', 'ext_sms_messages', 'ext_sms_otp'] as $table) {
            self::assertSame([], $this->tableNamesLike($table), $table);
        }
    }
}
