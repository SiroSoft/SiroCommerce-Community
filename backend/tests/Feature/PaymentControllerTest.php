<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\PaymentController;
use App\Modules\Payment\Application\PaymentCommandService;
use App\Modules\Payment\Application\PaymentReconciliationService;
use App\Modules\Payment\Contracts\PaymentReconciliationProvider;
use App\Modules\Payment\Contracts\PaymentStore;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * PaymentController: status, proof submission (validation, ownership,
 * guest tokens, idempotency) and the authorize/capture/refund/void run()
 * paths plus reconciliation, against provider-wired services (COD offline).
 */
final class PaymentControllerTest extends TestCase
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

    public function testStatusFoundAndMissing(): void
    {
        $this->seedPayment('pay-st-1', 'cod', 100000, 'pending', 'ord-st-1');
        $found = $this->controller->status($this->request('GET', [], ['id' => 'pay-st-1']));
        self::assertSame(200, $found->statusCode());
        self::assertSame('pay-st-1', $found->payload()['data']['id'] ?? null);
        self::assertArrayNotHasKey('idempotency_key', $found->payload()['data'] ?? []);

        $missing = $this->controller->status($this->request('GET', [], ['id' => 'pay-nope']));
        self::assertSame(404, $missing->statusCode());
    }

    public function testProofValidationErrors(): void
    {
        $this->seedPayment('pay-pv-1', 'cod', 100000, 'pending', 'ord-pv-1');

        // Missing payment.
        $missing = $this->controller->proof($this->request('POST', ['reference' => 'REF-1'], ['id' => 'pay-nope'], ['Idempotency-Key' => 'k-1']));
        self::assertSame(404, $missing->statusCode());

        // Bad idempotency key.
        $badKey = $this->controller->proof($this->request('POST', ['reference' => 'REF-1'], ['id' => 'pay-pv-1'], ['Idempotency-Key' => 'bad key!']));
        self::assertSame(422, $badKey->statusCode());

        // Bad reference (too short).
        $badRef = $this->controller->proof($this->request('POST', ['reference' => 'x'], ['id' => 'pay-pv-1'], ['Idempotency-Key' => 'k-2']));
        self::assertSame(422, $badRef->statusCode());

        // File URL: not http/uploads.
        $badUrl = $this->controller->proof($this->request('POST', ['reference' => 'REF-1', 'file_url' => 'ftp://example.test/x.jpg'], ['id' => 'pay-pv-1'], ['Idempotency-Key' => 'k-3']));
        self::assertSame(422, $badUrl->statusCode());

        // File URL: forbidden content.
        $badContent = $this->controller->proof($this->request('POST', ['reference' => 'REF-1', 'file_url' => 'https://example.test/javascript.jpg'], ['id' => 'pay-pv-1'], ['Idempotency-Key' => 'k-4']));
        self::assertSame(422, $badContent->statusCode());

        // File URL: wrong extension.
        $badExt = $this->controller->proof($this->request('POST', ['reference' => 'REF-1', 'file_url' => 'https://example.test/x.html'], ['id' => 'pay-pv-1'], ['Idempotency-Key' => 'k-5']));
        self::assertSame(422, $badExt->statusCode());

        // File URL: too long.
        $longUrl = $this->controller->proof($this->request('POST', ['reference' => 'REF-1', 'file_url' => 'https://example.test/' . str_repeat('a', 600) . '.jpg'], ['id' => 'pay-pv-1'], ['Idempotency-Key' => 'k-6']));
        self::assertSame(422, $longUrl->statusCode());

        // Bad file hash.
        $badHash = $this->controller->proof($this->request('POST', ['reference' => 'REF-1', 'file_hash' => 'not-hex'], ['id' => 'pay-pv-1'], ['Idempotency-Key' => 'k-7']));
        self::assertSame(422, $badHash->statusCode());
    }

    public function testProofRequiresAuthWhenNoOrder(): void
    {
        $this->seedPayment('pay-pa-1', 'cod', 100000, 'pending', 'ord-missing');
        $response = $this->controller->proof($this->request('POST', ['reference' => 'REF-1'], ['id' => 'pay-pa-1'], ['Idempotency-Key' => 'k-pa-1']));
        self::assertSame(403, $response->statusCode());
    }

    public function testProofGuestOrderWithValidToken(): void
    {
        $this->seedOrder('ord-g-1', null);
        $this->seedPayment('pay-g-1', 'cod', 100000, 'pending', 'ord-g-1');
        Database::execute(
            "INSERT INTO guest_order_access (id, order_id, token_hash, expires_at, revoked_at) VALUES (?,?,?,?,?)",
            ['goa-1', 'ord-g-1', hash('sha256', 'guest-token-1'), date('Y-m-d H:i:s', time() + 3600), null],
        );

        // No token -> 403.
        $noToken = $this->controller->proof($this->request('POST', ['reference' => 'REF-1'], ['id' => 'pay-g-1'], ['Idempotency-Key' => 'k-g-1']));
        self::assertSame(403, $noToken->statusCode());

        // Wrong token -> 403.
        $wrongToken = $this->controller->proof($this->request('POST', ['reference' => 'REF-1'], ['id' => 'pay-g-1'], ['Idempotency-Key' => 'k-g-2', 'X-Order-Token' => 'wrong']));
        self::assertSame(403, $wrongToken->statusCode());

        // Valid token -> proof created.
        $ok = $this->controller->proof($this->request('POST', ['reference' => 'REF-1', 'file_url' => 'https://example.test/receipt.jpg', 'file_hash' => str_repeat('a', 64)], ['id' => 'pay-g-1'], ['Idempotency-Key' => 'k-g-3', 'X-Order-Token' => 'guest-token-1']));
        self::assertSame(200, $ok->statusCode());
        self::assertSame('Proof submitted', $ok->payload()['message'] ?? '');

        // Idempotent replay returns the existing proof.
        $replay = $this->controller->proof($this->request('POST', ['reference' => 'REF-1'], ['id' => 'pay-g-1'], ['Idempotency-Key' => 'k-g-3', 'X-Order-Token' => 'guest-token-1']));
        self::assertSame(200, $replay->statusCode());
        self::assertSame('Proof already submitted', $replay->payload()['message'] ?? '');
    }

    /**
     * Regression (auctions audit round 2, P1): a guest order
     * (customer_id empty) accepted proof from ANY signed-in user —
     * hasAuth alone passed, so a random customer could overwrite a
     * guest order's proof_reference without the guest token. Guest
     * orders now require the valid X-Order-Token (staff excepted).
     */
    public function testProofGuestOrderRejectsRandomSignedInUser(): void
    {
        $this->seedOrder('ord-g-2', null);
        $this->seedPayment('pay-g-2', 'bank_transfer', 100000, 'pending', 'ord-g-2');
        Database::execute(
            "INSERT INTO guest_order_access (id, order_id, token_hash, expires_at, revoked_at) VALUES (?,?,?,?,?)",
            ['goa-2', 'ord-g-2', hash('sha256', 'guest-token-2'), date('Y-m-d H:i:s', time() + 3600), null],
        );

        // Guest with the right token submits the real proof.
        $guest = $this->controller->proof($this->request(
            'POST', ['reference' => 'REAL-PROOF'], ['id' => 'pay-g-2'],
            ['Idempotency-Key' => 'k-g2-1', 'X-Order-Token' => 'guest-token-2']
        ));
        self::assertSame(200, $guest->statusCode());

        // Random signed-in customer, no guest token: 403, and the
        // stored proof_reference is NOT overwritten.
        $random = $this->request('POST', ['reference' => 'EVIL-PROOF'], ['id' => 'pay-g-2'], ['Idempotency-Key' => 'k-g2-2']);
        $random->setUser(['id' => 'cust-99', 'email' => 'random@example.test', 'role' => 'customer']);
        self::assertSame(403, $this->controller->proof($random)->statusCode());
        $rows = Database::select("SELECT proof_reference FROM payments WHERE id = 'pay-g-2'");
        self::assertSame('REAL-PROOF', $rows[0]['proof_reference']);

        // Signed-in customer WITH the guest token is fine (same person).
        $withToken = $this->request(
            'POST', ['reference' => 'REAL-PROOF-2'], ['id' => 'pay-g-2'],
            ['Idempotency-Key' => 'k-g2-3', 'X-Order-Token' => 'guest-token-2']
        );
        $withToken->setUser(['id' => 'cust-99', 'email' => 'random@example.test', 'role' => 'customer']);
        self::assertSame(200, $this->controller->proof($withToken)->statusCode());

        // Staff may submit on a guest's behalf without the token.
        $staff = $this->request('POST', ['reference' => 'STAFF-PROOF'], ['id' => 'pay-g-2'], ['Idempotency-Key' => 'k-g2-4']);
        $staff->setUser(['id' => 'staff-1', 'email' => 'staff@example.test', 'role' => 'finance']);
        self::assertSame(200, $this->controller->proof($staff)->statusCode());
    }

    public function testProofRegisteredOrderOwnership(): void
    {
        $this->seedOrder('ord-r-1', 'cust-1');
        $this->seedPayment('pay-r-1', 'cod', 100000, 'pending', 'ord-r-1');

        // No auth at all.
        $noAuth = $this->controller->proof($this->request('POST', ['reference' => 'REF-1'], ['id' => 'pay-r-1'], ['Idempotency-Key' => 'k-r-1']));
        self::assertSame(403, $noAuth->statusCode());

        // Wrong user.
        $wrongUser = $this->request('POST', ['reference' => 'REF-1'], ['id' => 'pay-r-1'], ['Idempotency-Key' => 'k-r-2']);
        $wrongUser->setUser(['id' => 'cust-2', 'email' => 'other@example.test', 'role' => 'customer']);
        self::assertSame(403, $this->controller->proof($wrongUser)->statusCode());

        // Owning user.
        $owner = $this->request('POST', ['reference' => 'REF-1'], ['id' => 'pay-r-1'], ['Idempotency-Key' => 'k-r-3']);
        $owner->setUser(['id' => 'cust-1', 'email' => 'owner@example.test', 'role' => 'customer']);
        $ok = $this->controller->proof($owner);
        self::assertSame(200, $ok->statusCode());
        self::assertSame('Proof submitted', $ok->payload()['message'] ?? '');
    }

    public function testAuthorizeCaptureRefundHappyPath(): void
    {
        $this->seedPayment('pay-h-1', 'cod', 100000, 'pending', 'ord-h-1');
        $auth = $this->controller->authorize($this->request('POST', ['amount_minor' => 100000, 'currency' => 'VND'], ['id' => 'pay-h-1'], ['Idempotency-Key' => 'k-h-auth']));
        self::assertSame(200, $auth->statusCode(), json_encode($auth->payload()));

        $capture = $this->controller->capture($this->request('POST', ['amount_minor' => 100000, 'currency' => 'VND'], ['id' => 'pay-h-1'], ['Idempotency-Key' => 'k-h-cap']));
        self::assertSame(200, $capture->statusCode(), json_encode($capture->payload()));

        $refund = $this->controller->refund($this->request('POST', ['amount_minor' => 40000, 'currency' => 'VND'], ['id' => 'pay-h-1'], ['Idempotency-Key' => 'k-h-ref']));
        self::assertSame(200, $refund->statusCode(), json_encode($refund->payload()));
    }

    public function testVoidHappyPathAndStateGuards(): void
    {
        $this->seedPayment('pay-v-1', 'cod', 50000, 'pending', 'ord-v-1');
        // Void on a pending payment is rejected by the state machine.
        $early = $this->controller->void($this->request('POST', ['amount_minor' => 50000, 'currency' => 'VND'], ['id' => 'pay-v-1'], ['Idempotency-Key' => 'k-v-1']));
        self::assertSame(422, $early->statusCode());

        $this->controller->authorize($this->request('POST', ['amount_minor' => 50000, 'currency' => 'VND'], ['id' => 'pay-v-1'], ['Idempotency-Key' => 'k-v-2']));
        $void = $this->controller->void($this->request('POST', ['amount_minor' => 50000, 'currency' => 'VND'], ['id' => 'pay-v-1'], ['Idempotency-Key' => 'k-v-3']));
        self::assertSame(200, $void->statusCode(), json_encode($void->payload()));
    }

    public function testRunValidationErrors(): void
    {
        $this->seedPayment('pay-rv-1', 'cod', 100000, 'pending', 'ord-rv-1');
        // Missing idempotency key.
        $noKey = $this->controller->authorize($this->request('POST', ['amount_minor' => 100000], ['id' => 'pay-rv-1'], []));
        self::assertSame(422, $noKey->statusCode());
        // Unknown payment.
        $missing = $this->controller->authorize($this->request('POST', ['amount_minor' => 100000], ['id' => 'pay-nope'], ['Idempotency-Key' => 'k-rv-2']));
        self::assertSame(422, $missing->statusCode());
        // Capture with an invalid proof reference.
        $badProof = $this->controller->capture($this->request('POST', ['amount_minor' => 100000, 'proof_reference' => 'x'], ['id' => 'pay-rv-1'], ['Idempotency-Key' => 'k-rv-3']));
        self::assertSame(422, $badProof->statusCode());
        // Capture with a non-image proof URL.
        $badUrl = $this->controller->capture($this->request('POST', ['amount_minor' => 100000, 'proof_url' => 'https://example.test/x.html'], ['id' => 'pay-rv-1'], ['Idempotency-Key' => 'k-rv-4']));
        self::assertSame(422, $badUrl->statusCode());
    }

    public function testBankTransferCaptureRequiresProof(): void
    {
        $this->seedPayment('pay-bt-1', 'bank_transfer', 100000, 'authorized', 'ord-bt-1');
        $response = $this->controller->capture($this->request('POST', ['amount_minor' => 100000, 'currency' => 'VND'], ['id' => 'pay-bt-1'], ['Idempotency-Key' => 'k-bt-1']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Proof reference is required', (string) json_encode($response->payload()));
    }

    public function testCaptureWithProofPersistsProofOnPayment(): void
    {
        $this->seedPayment('pay-cp-1', 'cod', 100000, 'authorized', 'ord-cp-1');
        $response = $this->controller->capture($this->request(
            'POST',
            ['amount_minor' => 100000, 'currency' => 'VND', 'proof_reference' => 'CAPTURE-PROOF', 'proof_url' => '/uploads/receipt.jpg'],
            ['id' => 'pay-cp-1'],
            ['Idempotency-Key' => 'k-cp-1'],
        ));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        $rows = Database::select("SELECT proof_reference, proof_url FROM payments WHERE id = 'pay-cp-1'");
        self::assertSame('CAPTURE-PROOF', (string) (array_values($rows[0])[0] ?? ''));
        self::assertSame('/uploads/receipt.jpg', (string) (array_values($rows[0])[1] ?? ''));
    }

    public function testReconcileDryRun(): void
    {
        $response = $this->controller->reconcile($this->request('GET', [], [], []));
        self::assertSame(200, $response->statusCode());
        self::assertSame(0, $response->payload()['data']['inspected'] ?? null);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    private function request(string $method, array $body, array $query = [], array $headers = []): Request
    {
        $request = new Request($method, '/payments', $query, $headers, $body);
        // Route params (e.g. {id}) are separate from the query string.
        $request->setParams($query);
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
}
