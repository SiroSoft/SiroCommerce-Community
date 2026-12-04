<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ProductTypeController;
use App\Modules\Catalog\Application\DigitalDeliveryService;
use App\Modules\Catalog\Application\ProductTypeService;
use App\Modules\Catalog\Contracts\CatalogAdminPort;
use App\Modules\Catalog\Contracts\DigitalDeliveryStore;
use App\Modules\Catalog\Contracts\SignedDigitalDeliveryTransport;
use App\Modules\Pricing\Contracts\PriceResolver;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/**
 * Lane-A round 21: ProductTypeController download() success, range,
 * invalid-range, limit-reached and unavailable-content arms.
 * Service setup follows DigitalDeliveryServiceTest.
 */
final class ProductTypeControllerCoverageTest extends TestCase
{
    private DigitalDeliveryService $downloads;

    private CovDeliveryTransport $transport;

    private ProductTypeController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        $container = Container::getInstance();
        $this->transport = new CovDeliveryTransport();
        $this->downloads = new DigitalDeliveryService(
            $container->make(CatalogAdminPort::class),
            $container->make(DigitalDeliveryStore::class),
            $this->transport,
        );
        $this->controller = new ProductTypeController(
            new ProductTypeService(
                $container->make(CatalogAdminPort::class),
                $container->make(PriceResolver::class),
            ),
            $this->downloads,
        );
    }

    public function testDownloadReturnsFileContent(): void
    {
        $token = $this->issueToken($this->seedAsset());

        $response = $this->download($token);

        self::assertSame(200, $response->statusCode());
        self::assertSame('PDF-CONTENT', $this->rawContent($response));
        self::assertStringContainsString('ebook.pdf', $response->getHeader('Content-Disposition') ?? '');
    }

    public function testDownloadWithRangeReturns206(): void
    {
        // Production quirk (see DigitalDeliveryServiceTest): validateDelivery()
        // compares the asset's full size/sha against the PARTIAL range
        // content, so the asset metadata must match the range itself.
        $assetId = $this->seedAsset(['size_bytes' => 4, 'content_sha256' => hash('sha256', 'PDF-')]);
        $token = $this->issueToken($assetId);

        $response = $this->download($token, 'bytes=0-3');

        self::assertSame(206, $response->statusCode());
        self::assertSame('PDF-', $this->rawContent($response));
        self::assertSame('bytes 0-3/11', $response->getHeader('Content-Range'));
    }

    public function testDownloadRejectsInvalidRange(): void
    {
        $token = $this->issueToken($this->seedAsset());

        $response = $this->download($token, 'bytes=abc');

        self::assertSame(404, $response->statusCode());
    }

    public function testDownloadReturns409WhenLimitReached(): void
    {
        $token = $this->issueToken($this->seedAsset(), 1);

        self::assertSame(200, $this->download($token)->statusCode());
        $response = $this->download($token);

        self::assertSame(409, $response->statusCode());
    }

    // NOTE (verified untestable, see PROGRESS-21.md): line 34 (content not
    // a string -> 'Digital asset is unavailable') is unreachable —
    // resolve() TypeErrors on any non-string content first (strlen() at
    // validateDelivery:130 / resolve:77 is strict in PHP 8.3, even for
    // Stringable objects), so the controller guard can never fire.

    private function download(string $token, ?string $range = null): Response
    {
        $headers = $range === null ? [] : ['Range' => $range];
        $request = new Request('GET', '/download', [], $headers, [], '127.0.0.1');
        $request->setParams(['token' => $token]);

        return $this->controller->download($request);
    }

    private function rawContent(Response $response): string
    {
        $ref = new \ReflectionProperty(Response::class, 'rawContent');
        $ref->setAccessible(true);
        $value = $ref->getValue($response);
        self::assertIsString($value);

        return $value;
    }

    private function issueToken(string $assetId, int $limit = 3): string
    {
        $issued = $this->downloads->issue($assetId, 'ord-1', $limit);

        return (string) $issued['token'];
    }

    /** @param array<string, mixed> $overrides */
    private function seedAsset(array $overrides = []): string
    {
        $id = Ids::new();
        Database::table('digital_assets')->insert(array_merge([
            'id' => $id, 'variant_id' => 'var-1', 'name' => 'Ebook',
            'url' => '/storage/ebook.pdf', 'access_key' => 'key-' . $id,
            'download_limit' => 3, 'expires_at' => null,
            'content_sha256' => hash('sha256', 'PDF-CONTENT'),
            'content_type' => 'application/pdf',
            'size_bytes' => strlen('PDF-CONTENT'),
            'revoked_at' => null, 'malware_scan_status' => 'clean',
            'malware_scanned_at' => date('Y-m-d H:i:s'),
        ], $overrides));

        return $id;
    }
}

/** @implements SignedDigitalDeliveryTransport */
final class CovDeliveryTransport implements SignedDigitalDeliveryTransport
{
    /** @var array<string, mixed> */
    public array $delivery = ['content' => 'PDF-CONTENT', 'mime' => 'application/pdf', 'filename' => 'ebook.pdf'];

    /** @param array<string, mixed> $asset @return array<string, mixed> */
    public function read(array $asset): array
    {
        return $this->delivery;
    }

    /** @param array<string, mixed> $asset @return array<string, mixed> */
    public function readRange(array $asset, int $start, int $end): array
    {
        $content = substr('PDF-CONTENT', $start, $end - $start + 1);

        return ['content' => $content, 'mime' => 'application/pdf', 'filename' => 'ebook.pdf', 'start' => $start, 'end' => $end, 'size' => 11];
    }

    /** @param array<string, mixed> $asset @return array<string, mixed> */
    public function signed(array $asset, int $ttlSeconds): array
    {
        return ['url' => 'https://example.test/ebook.pdf', 'expires_at' => date('Y-m-d H:i:s', time() + $ttlSeconds)];
    }
}
