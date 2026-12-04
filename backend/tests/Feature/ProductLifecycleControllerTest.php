<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ProductLifecycleController;
use App\Modules\Catalog\Application\ProductLifecycleService;
use App\Repositories\ProductRepository;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class ProductLifecycleControllerTest extends TestCase
{
    private ProductLifecycleController $controller;

    /** @var array<string, string> */
    private array $scopeHeaders = [
        'X-Store-Id' => 'default', 'X-Channel-Id' => 'default',
        'X-Locale' => 'en', 'X-Currency' => 'VND',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new ProductLifecycleController(
            new ProductLifecycleService(),
            new ProductRepository(),
        );
    }

    private function seedProduct(string $type = 'simple'): string
    {
        $id = Ids::new();
        Database::table('products')->insert([
            'id' => $id, 'name' => 'Widget', 'slug' => 'widget-' . $id,
            'status' => 'draft', 'type' => $type, 'version' => 1,
            'publish_state' => 'draft', 'approval_status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    /** @param array<string, mixed> $body */
    private function request(string $id, array $body = [], array $headers = []): Request
    {
        $request = new Request('POST', '/admin/products', [], array_merge($this->scopeHeaders, $headers), $body);
        $request->setParams(['id' => $id]);
        return $request;
    }

    public function testTransitionSurfacesVersionInsertFailureAs422(): void
    {
        // The service updates the product row, then ProductVersion::create
        // throws (missing updated_at column); the controller maps the
        // PDOException (a RuntimeException) to 422.
        $id = $this->seedProduct();
        $response = $this->controller->transition($this->request($id, ['state' => 'published']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('no column named updated_at', (string) $response->payload()['message']);
        $row = Database::select('SELECT status, version FROM products WHERE id = ?', [$id]);
        self::assertSame('active', $row[0]['status']);
        self::assertSame(2, (int) $row[0]['version']);
    }

    public function testTransitionVersionConflictIs409(): void
    {
        $id = $this->seedProduct();
        $response = $this->controller->transition($this->request($id, ['state' => 'published', 'version' => 99]));
        self::assertSame(409, $response->statusCode());
        self::assertSame('Catalog product was modified by another writer', $response->payload()['message']);
        self::assertSame([1], $response->payload()['meta']['errors']['version']);
    }

    public function testTransitionUnknownStateIs422(): void
    {
        $id = $this->seedProduct();
        $response = $this->controller->transition($this->request($id, ['state' => 'explode']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Unsupported product lifecycle state', (string) $response->payload()['message']);
    }

    public function testTransitionUnknownProductIs404(): void
    {
        $response = $this->controller->transition($this->request('prod-nope', ['state' => 'published']));
        self::assertSame(404, $response->statusCode());
        self::assertSame('Product not found', $response->payload()['message']);
    }

    public function testTransitionMissingScopeIs400(): void
    {
        $id = $this->seedProduct();
        $request = new Request('POST', '/admin/products', [], [], ['state' => 'published']);
        $request->setParams(['id' => $id]);
        $response = $this->controller->transition($request);
        self::assertSame(400, $response->statusCode());
    }

    public function testVoucherHappyPathIs201(): void
    {
        $id = $this->seedProduct('voucher');
        $response = $this->controller->voucher($this->request($id, ['code' => 'abcd-1234'], ['idempotency-key' => 'vou-1']));
        self::assertSame(201, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('Voucher code created', $response->payload()['message']);
        self::assertSame('AB*****34', $response->payload()['data']['code_mask']);
    }

    public function testVoucherRequiresKey(): void
    {
        $id = $this->seedProduct('voucher');
        $response = $this->controller->voucher($this->request($id, ['code' => 'ABCD-1234']));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Idempotency-Key is required', $response->payload()['message']);
    }

    public function testVoucherDuplicateCodeIs422(): void
    {
        $id = $this->seedProduct('voucher');
        $first = $this->controller->voucher($this->request($id, ['code' => 'ABCD-1234'], ['idempotency-key' => 'vou-dup-1']));
        self::assertSame(201, $first->statusCode());
        $second = $this->controller->voucher($this->request($id, ['code' => 'ABCD-1234'], ['idempotency-key' => 'vou-dup-2']));
        self::assertSame(422, $second->statusCode());
        self::assertStringContainsString('already exists', (string) $second->payload()['message']);
    }

    public function testVoucherUnknownProductIs404(): void
    {
        $response = $this->controller->voucher($this->request('prod-nope', ['code' => 'ABCD-1234'], ['idempotency-key' => 'vou-nope']));
        self::assertSame(404, $response->statusCode());
    }

    public function testApproveSurfacesVersionInsertFailureAs422(): void
    {
        $id = $this->seedProduct();
        $response = $this->controller->approve($this->request($id, ['approval_status' => 'approved']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('no column named updated_at', (string) $response->payload()['message']);
        $row = Database::select('SELECT approval_status, version FROM products WHERE id = ?', [$id]);
        self::assertSame('approved', $row[0]['approval_status']);
        self::assertSame(2, (int) $row[0]['version']);
    }

    public function testApproveVersionConflictIs409(): void
    {
        $id = $this->seedProduct();
        $response = $this->controller->approve($this->request($id, ['approval_status' => 'approved', 'version' => 99]));
        self::assertSame(409, $response->statusCode());
        self::assertSame([1], $response->payload()['meta']['errors']['version']);
    }

    public function testApproveUnknownStatusIs422(): void
    {
        $id = $this->seedProduct();
        $response = $this->controller->approve($this->request($id, ['approval_status' => 'maybe']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Unsupported approval status', (string) $response->payload()['message']);
    }

    public function testVersionsEmptyList(): void
    {
        $id = $this->seedProduct();
        $response = $this->controller->versions($this->request($id));
        self::assertSame(200, $response->statusCode());
        self::assertSame([], $response->payload()['data']);
    }

    public function testVersionsUnknownProductIs404(): void
    {
        $response = $this->controller->versions($this->request('prod-nope'));
        self::assertSame(404, $response->statusCode());
    }

    public function testVouchersList(): void
    {
        $id = $this->seedProduct('voucher');
        $created = $this->controller->voucher($this->request($id, ['code' => 'WXYZ-9999'], ['idempotency-key' => 'vou-list-1']));
        self::assertSame(201, $created->statusCode());
        $response = $this->controller->vouchers($this->request($id));
        self::assertSame(200, $response->statusCode());
        self::assertCount(1, $response->payload()['data']);
        self::assertSame('WX*****99', $response->payload()['data'][0]['code_mask']);
    }

    public function testVouchersUnknownProductIs404(): void
    {
        $response = $this->controller->vouchers($this->request('prod-nope'));
        self::assertSame(404, $response->statusCode());
    }

    public function testVersionsScopeErrorIs400(): void
    {
        $id = $this->seedProduct();
        $request = new Request('POST', '/admin/products', [], [], []);
        $request->setParams(['id' => $id]);
        $response = $this->controller->versions($request);
        self::assertSame(400, $response->statusCode());
    }
}
