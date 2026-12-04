<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\PaymentController;
use App\Modules\Payment\Application\PaymentCommandService;
use App\Modules\Payment\Application\PaymentReconciliationService;
use App\Modules\Payment\Contracts\PaymentReconciliationProvider;
use App\Modules\Payment\Contracts\PaymentReconciliationStore;
use App\Modules\Payment\Contracts\PaymentStore;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * PaymentController gap arms: legacy guest-token fallback, missing-table
 * catches, reconcile 503, capture amount default, proof-persist swallow.
 */
final class PaymentControllerGapTest extends TestCase
{
    private PaymentController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        $container = Container::getInstance();
        $this->controller = new PaymentController(
            $container->make(PaymentCommandService::class),
            $container->make(PaymentStore::class),
            $container->make(PaymentReconciliationService::class),
            $container->make(PaymentReconciliationProvider::class),
        );
    }

    /** @param array<string, mixed> $body */
    private function request(string $method, array $body, array $params = [], array $headers = []): Request
    {
        $request = new Request($method, '/payments', [], $headers, $body);
        $request->setParams($params);

        return $request;
    }

    private function seedPayment(string $id, string $provider, int $amount, string $state, string $orderId): void
    {
        Database::execute(
            "INSERT INTO payments (id, order_id, provider, amount_minor, currency, state, provider_ref, idempotency_key, captured_amount_minor, refunded_amount_minor) VALUES (?,?,?,?,?,?,?,?,?,?)",
            [$id, $orderId, $provider, $amount, 'VND', $state, null, 'key-' . $id, 0, 0],
        );
    }

    private function seedOrder(string $id, ?string $customerId): void
    {
        Database::execute(
            "INSERT INTO orders (id, number, customer_id, guest_email, currency, subtotal_minor, discount_minor, shipping_minor, tax_minor, grand_total_minor, state, idempotency_key, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [$id, 'N-' . $id, $customerId, null, 'VND', 100000, 0, 0, 0, 100000, 'pending', 'ordkey-' . $id, date('Y-m-d H:i:s')],
        );
    }

    private function seedGuestAccess(string $orderId, string $token): void
    {
        Database::execute(
            "INSERT INTO guest_order_access (id, order_id, token_hash, expires_at, revoked_at) VALUES (?,?,?,?,?)",
            [Ids::new(), $orderId, hash('sha256', $token), date('Y-m-d H:i:s', time() + 3600), null],
        );
    }

    public function testProofLegacyFallbackWhenNoAccessRows(): void
    {
        // No guest_order_access rows at all: the legacy-column fallback runs
        // (lines 97-99). The orders table has no guest_access_token column,
        // so the legacy value is always '' and the token stays unauthorized.
        $this->seedOrder('ord-lg-1', null);
        $this->seedPayment('pay-lg-1', 'cod', 100000, 'pending', 'ord-lg-1');
        $response = $this->controller->proof($this->request(
            'POST', ['reference' => 'REF-1'], ['id' => 'pay-lg-1'],
            ['Idempotency-Key' => 'k-lg-1', 'X-Order-Token' => 'legacy-token'],
        ));
        self::assertSame(403, $response->statusCode());
    }

    public function testProofAccessTableMissingFallsBackToLegacy(): void
    {
        $this->seedOrder('ord-lg-2', null);
        $this->seedPayment('pay-lg-2', 'cod', 100000, 'pending', 'ord-lg-2');
        Database::connection()->exec('DROP TABLE guest_order_access');
        $response = $this->controller->proof($this->request(
            'POST', ['reference' => 'REF-1'], ['id' => 'pay-lg-2'],
            ['Idempotency-Key' => 'k-lg-2', 'X-Order-Token' => 'any-token'],
        ));
        self::assertSame(403, $response->statusCode());
    }

    public function testProofSaveFailsWhenProofsTableMissing(): void
    {
        $this->seedOrder('ord-pp-1', null);
        $this->seedPayment('pay-pp-1', 'cod', 100000, 'pending', 'ord-pp-1');
        $this->seedGuestAccess('ord-pp-1', 'guest-token-1');
        Database::connection()->exec('DROP TABLE payment_proofs');
        $response = $this->controller->proof($this->request(
            'POST', ['reference' => 'REF-1'], ['id' => 'pay-pp-1'],
            ['Idempotency-Key' => 'k-pp-1', 'X-Order-Token' => 'guest-token-1'],
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Proof could not be saved', (string) json_encode($response->payload()));
    }

    public function testReconcileProviderThrowReturns503(): void
    {
        Database::table('payment_operations')->insert([
            'id' => Ids::new(), 'payment_id' => 'pay-unk-1', 'type' => 'capture',
            'amount_minor' => 100000, 'currency' => 'VND', 'idempotency_key' => 'op-' . uniqid(),
            'state' => 'unknown', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $throwing = new class implements PaymentReconciliationProvider {
            /** @param array<string, mixed> $operation @return array<string, mixed> */
            public function reconcile(array $operation): array { throw new \RuntimeException('provider down'); }
        };
        $container = Container::getInstance();
        $controller = new PaymentController(
            $container->make(PaymentCommandService::class),
            $container->make(PaymentStore::class),
            new PaymentReconciliationService($container->make(PaymentReconciliationStore::class)),
            $throwing,
        );
        $response = $controller->reconcile($this->request('POST', ['apply' => true]));
        self::assertSame(503, $response->statusCode());
    }

    public function testCaptureDefaultsAmountFromStoredPayment(): void
    {
        $this->seedPayment('pay-da-1', 'cod', 100000, 'authorized', 'ord-da-1');
        $response = $this->controller->capture($this->request(
            'POST', [], ['id' => 'pay-da-1'], ['Idempotency-Key' => 'k-da-1'],
        ));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame(100000, (int) ($response->payload()['data']['amount_minor'] ?? 0));
    }

    public function testCaptureProofPersistFailureIsSwallowed(): void
    {
        $this->seedPayment('pay-cp-2', 'cod', 100000, 'authorized', 'ord-cp-2');
        Database::table('payment_proofs')->insert([
            'id' => Ids::new(), 'payment_id' => 'pay-cp-2', 'order_id' => 'ord-cp-2',
            'reference' => 'OLD', 'file_url' => null, 'file_hash' => null, 'uploaded_by' => 'system',
            'channel' => 'admin', 'idempotency_key' => 'k-cp-2:capture-proof', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $response = $this->controller->capture($this->request(
            'POST',
            ['amount_minor' => 100000, 'currency' => 'VND', 'proof_reference' => 'CAPTURE-PROOF', 'proof_url' => '/uploads/receipt.jpg'],
            ['id' => 'pay-cp-2'],
            ['Idempotency-Key' => 'k-cp-2'],
        ));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
    }
}
