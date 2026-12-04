<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\PrivacyController;
use App\Models\Address;
use App\Models\Customer;
use App\Modules\Platform\Infrastructure\CustomerPrivacyService;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** PrivacyController — customer export/anonymize/legal-hold/consent. */
final class PrivacyControllerTest extends TestCase
{
    private PrivacyController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new PrivacyController(new CustomerPrivacyService());
    }

    private function req(array $body = [], array $headers = [], ?array $user = null, array $params = []): Request
    {
        $request = new Request('POST', '/privacy', [], $headers, $body);
        if ($user !== null) {
            $request->setUser($user);
        }
        if ($params !== []) {
            $request->setParams($params);
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);

        return $payload['data'];
    }

    private function seedCustomer(string $email = 'owner@example.com'): string
    {
        $id = Ids::new();
        Database::table('customers')->insert([
            'id' => $id, 'email' => $email, 'name' => 'Owner',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    private function seedOrder(string $customerId): string
    {
        $id = 'ord-' . uniqid();
        Database::table('orders')->insert([
            'id' => $id, 'number' => 'ORD-' . uniqid(), 'customer_id' => $customerId,
            'guest_email' => 'owner@example.com', 'currency' => 'VND',
            'subtotal_minor' => 10000, 'grand_total_minor' => 10000,
            'idempotency_key' => 'idem-' . uniqid(),
        ]);
        Database::table('guest_order_access')->insert([
            'id' => Ids::new(), 'order_id' => $id, 'token_hash' => hash('sha256', 'tok-' . $id),
            'expires_at' => date('Y-m-d H:i:s', time() + 3600), 'revoked_at' => null,
        ]);

        return $id;
    }

    private function seedAddress(string $customerId): string
    {
        $id = Ids::new();
        Database::table('addresses')->insert([
            'id' => $id, 'customer_id' => $customerId, 'label' => 'home',
            'line1' => '1 Nguyen Hue', 'city' => 'Ho Chi Minh City', 'phone' => '+84 900 000 001',
        ]);

        return $id;
    }

    private function seedPreferences(string $customerId): void
    {
        Database::table('customer_notification_preferences')->insert([
            'customer_id' => $customerId, 'transactional_email' => 1, 'marketing_email' => 1,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function user(string $email = 'owner@example.com'): array
    {
        return ['id' => 'auth-1', 'email' => $email];
    }

    // ------------------------------------------------------------ export

    public function testExportHappyAndGuards(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $addressId = $this->seedAddress($customerId);
        $this->seedPreferences($customerId);

        $ok = $this->controller->export($this->req([], ['Idempotency-Key' => 'exp-1'], $this->user()));
        self::assertSame(200, $ok->statusCode());
        $data = self::data($ok);
        self::assertSame($customerId, $data['customer']['id']);
        self::assertSame('owner@example.com', $data['customer']['email']);
        self::assertCount(1, $data['orders']);
        self::assertSame($orderId, $data['orders'][0]['id']);
        self::assertCount(1, $data['addresses']);
        self::assertSame($addressId, $data['addresses'][0]['id']);
        self::assertSame(1, (int) $data['notification_preferences']['transactional_email']);
        self::assertSame([], $data['consents']);

        // Replaying the same key returns the cached result.
        $replay = $this->controller->export($this->req([], ['Idempotency-Key' => 'exp-1'], $this->user()));
        self::assertSame(200, $replay->statusCode());
        self::assertSame($data, self::data($replay));

        // Reusing the key for a different request type → 422.
        $reused = $this->controller->anonymize($this->req([], ['Idempotency-Key' => 'exp-1'], $this->user()));
        self::assertSame(422, $reused->statusCode());
        self::assertStringContainsString('Idempotency key was reused', (string) $reused->payload()['message']);

        // No user / unknown email → 404; missing key → 422.
        self::assertSame(404, $this->controller->export($this->req([], ['Idempotency-Key' => 'exp-2']))->statusCode());
        $ghost = $this->controller->export($this->req([], ['Idempotency-Key' => 'exp-3'], $this->user('ghost@example.com')));
        self::assertSame(404, $ghost->statusCode());
        $noKey = $this->controller->export($this->req([], [], $this->user()));
        self::assertSame(422, $noKey->statusCode());
        self::assertStringContainsString('Idempotency-Key is required', (string) $noKey->payload()['message']);
    }

    // ------------------------------------------------------------ anonymize

    public function testAnonymizeHappy(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $addressId = $this->seedAddress($customerId);
        $this->seedPreferences($customerId);

        $ok = $this->controller->anonymize($this->req([], ['Idempotency-Key' => 'anon-1'], $this->user()));
        self::assertSame(200, $ok->statusCode());
        self::assertSame('anonymized', self::data($ok)['state']);
        self::assertSame('retained', self::data($ok)['financial_records']);

        $customer = Customer::find($customerId);
        self::assertNotNull($customer);
        self::assertStringStartsWith('deleted-', (string) $customer->getAttribute('email'));
        self::assertStringEndsWith('@invalid.local', (string) $customer->getAttribute('email'));
        self::assertSame('Deleted customer', $customer->getAttribute('name'));
        self::assertNull(Address::find($addressId));
        $order = Database::table('orders')->where('id', $orderId)->first();
        self::assertIsArray($order);
        self::assertNull($order['guest_email'] ?? null);
        $access = Database::table('guest_order_access')->where('order_id', $orderId)->first();
        self::assertIsArray($access);
        self::assertNotNull($access['revoked_at']);
        $prefs = Database::table('customer_notification_preferences')->where('customer_id', $customerId)->first();
        self::assertIsArray($prefs);
        self::assertSame(0, (int) $prefs['marketing_email']);
    }

    public function testAnonymizeBlockedByLegalHold(): void
    {
        $customerId = $this->seedCustomer();
        $hold = $this->controller->legalHold(
            $this->req(['held' => true], ['Idempotency-Key' => 'hold-1'], null, ['id' => $customerId]),
        );
        self::assertSame(200, $hold->statusCode(), (string) json_encode($hold->payload()));
        self::assertSame('held', self::data($hold)['state']);

        $blocked = $this->controller->anonymize($this->req([], ['Idempotency-Key' => 'anon-2'], $this->user()));
        self::assertSame(422, $blocked->statusCode());
        self::assertStringContainsString('subject to legal hold', (string) $blocked->payload()['message']);
    }

    // ------------------------------------------------------------ legalHold

    public function testLegalHoldStatesAndGuards(): void
    {
        $customerId = $this->seedCustomer();

        $held = $this->controller->legalHold(
            $this->req(['held' => true], ['Idempotency-Key' => 'lh-1'], null, ['id' => $customerId]),
        );
        self::assertSame(200, $held->statusCode());
        self::assertSame(1, (int) self::data($held)['legal_hold']);
        self::assertSame('held', self::data($held)['state']);

        $released = $this->controller->legalHold(
            $this->req(['held' => false], ['Idempotency-Key' => 'lh-2'], null, ['id' => $customerId]),
        );
        self::assertSame(200, $released->statusCode());
        self::assertSame(0, (int) self::data($released)['legal_hold']);
        self::assertSame('released', self::data($released)['state']);

        // Non-boolean held → 422; missing key → 422; unknown customer → 422.
        $badHeld = $this->controller->legalHold(
            $this->req(['held' => 'yes'], ['Idempotency-Key' => 'lh-3'], null, ['id' => $customerId]),
        );
        self::assertSame(422, $badHeld->statusCode());
        self::assertStringContainsString('held must be boolean', (string) $badHeld->payload()['message']);
        $noKey = $this->controller->legalHold(
            $this->req(['held' => true], [], null, ['id' => $customerId]),
        );
        self::assertSame(422, $noKey->statusCode());
        $ghost = $this->controller->legalHold(
            $this->req(['held' => true], ['Idempotency-Key' => 'lh-4'], null, ['id' => Ids::new()]),
        );
        self::assertSame(422, $ghost->statusCode());
        self::assertStringContainsString('Customer not found', (string) $ghost->payload()['message']);

        // Missing route id throws before the try block.
        try {
            $this->controller->legalHold($this->req(['held' => true], ['Idempotency-Key' => 'lh-5']));
            self::fail('Expected InvalidArgumentException for a missing id param');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Missing route param: id', $e->getMessage());
        }
    }

    // ------------------------------------------------------------ consent

    public function testConsentHappyAndGuards(): void
    {
        $this->seedCustomer();
        $user = $this->user();

        $ok = $this->controller->consent($this->req([
            'purpose' => 'marketing', 'version' => 'v2', 'source' => 'checkout', 'granted' => true,
        ], [], $user));
        self::assertSame(201, $ok->statusCode());
        self::assertSame('marketing', self::data($ok)['purpose']);
        self::assertSame(1, (int) self::data($ok)['granted']);

        // Unsupported purpose → 422.
        $badPurpose = $this->controller->consent($this->req([
            'purpose' => 'spam', 'version' => 'v2', 'source' => 'checkout', 'granted' => true,
        ], [], $user));
        self::assertSame(422, $badPurpose->statusCode());
        self::assertStringContainsString('Unsupported consent purpose', (string) $badPurpose->payload()['message']);

        // Missing fields fail validation before the service runs.
        try {
            $this->controller->consent($this->req(['purpose' => 'marketing'], [], $user));
            self::fail('Expected ValidationException for missing consent fields');
        } catch (\Siro\Core\ValidationException $e) {
            self::assertSame('Validation failed', $e->getMessage());
        }

        // No user / unknown email → 404.
        self::assertSame(404, $this->controller->consent($this->req([
            'purpose' => 'marketing', 'version' => 'v2', 'source' => 'checkout', 'granted' => true,
        ]))->statusCode());
        $ghost = $this->controller->consent($this->req([
            'purpose' => 'marketing', 'version' => 'v2', 'source' => 'checkout', 'granted' => true,
        ], [], $this->user('ghost@example.com')));
        self::assertSame(404, $ghost->statusCode());
    }
}
