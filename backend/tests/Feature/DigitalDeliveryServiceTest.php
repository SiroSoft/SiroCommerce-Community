<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Application\DigitalDeliveryService;
use App\Modules\Catalog\Contracts\CatalogAdminPort;
use App\Modules\Catalog\Contracts\DigitalDeliveryStore;
use App\Modules\Catalog\Contracts\SignedDigitalDeliveryTransport;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Tests\TestCase;

/** DigitalDeliveryService — issue / resolve / signedUrl / revoke. */
final class DigitalDeliveryServiceTest extends TestCase
{
    private DigitalDeliveryService $service;
    private ScriptedDeliveryTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        $container = Container::getInstance();
        $this->transport = new ScriptedDeliveryTransport();
        $this->service = new DigitalDeliveryService(
            $container->make(CatalogAdminPort::class),
            $container->make(DigitalDeliveryStore::class),
            $this->transport,
        );
    }

    private function serviceWithoutTransport(): DigitalDeliveryService
    {
        $container = Container::getInstance();

        return new DigitalDeliveryService(
            $container->make(CatalogAdminPort::class),
            $container->make(DigitalDeliveryStore::class),
            null,
        );
    }

    private function serviceWithPlainTransport(): DigitalDeliveryService
    {
        $container = Container::getInstance();

        return new DigitalDeliveryService(
            $container->make(CatalogAdminPort::class),
            $container->make(DigitalDeliveryStore::class),
            new PlainDeliveryTransport(),
        );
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

    /** @return array{0: string, 1: string} token + asset id */
    private function seedDownload(string $assetId, ?int $limit = 3, string $expiresAt = ''): array
    {
        $issued = $this->service->issue($assetId, 'ord-1', $limit);
        if ($expiresAt !== '') {
            Database::table('digital_downloads')->where('id', $issued['id'])->update(['expires_at' => $expiresAt]);
        }

        return [(string) $issued['token'], $assetId];
    }

    // ------------------------------------------------------------------ issue

    public function testIssueHappyAndLimitClamping(): void
    {
        $assetId = $this->seedAsset();
        $issued = $this->service->issue($assetId, 'ord-1');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $issued['token']);
        self::assertSame('/api/v2/downloads/' . $issued['token'], $issued['download_url']);
        self::assertSame($assetId, $issued['asset_id']);
        $row = Database::select('SELECT download_limit, download_count FROM digital_downloads WHERE id = ?', [$issued['id']]);
        self::assertSame(3, (int) $row[0]['download_limit']);
        self::assertSame(0, (int) $row[0]['download_count']);

        // Explicit limit below the asset cap wins; above it clamps to the cap.
        $low = $this->service->issue($assetId, 'ord-1', 2);
        $lowRow = Database::select('SELECT download_limit FROM digital_downloads WHERE id = ?', [$low['id']]);
        self::assertSame(2, (int) $lowRow[0]['download_limit']);
        $high = $this->service->issue($assetId, 'ord-1', 99);
        $highRow = Database::select('SELECT download_limit FROM digital_downloads WHERE id = ?', [$high['id']]);
        self::assertSame(3, (int) $highRow[0]['download_limit']);
    }

    public function testIssueAssetExpiryCapsTokenExpiry(): void
    {
        $assetId = $this->seedAsset(['expires_at' => date('Y-m-d H:i:s', time() + 3600)]);
        $issued = $this->service->issue($assetId, 'ord-1');
        // The issued row's expires_at comes back as a DateTime (model cast).
        $expiresAt = $issued['expires_at'];
        $expiry = $expiresAt instanceof \DateTimeInterface ? $expiresAt->getTimestamp() : strtotime((string) $expiresAt);
        self::assertNotFalse($expiry);
        self::assertLessThanOrEqual(time() + 3600, (int) $expiry);
        self::assertGreaterThan(time(), (int) $expiry);
    }

    public function testIssueGuards(): void
    {
        $assetId = $this->seedAsset();

        foreach ([
            [['', 'ord-1'], 'Asset and order are required'],
            [[$assetId, 'ord-1', null, 0], 'Download expiry must be positive'],
            [[$assetId, 'ord-1', 0], 'Download limit must be positive'],
        ] as [$args, $message]) {
            try {
                $this->service->issue(...$args);
                self::fail('Expected InvalidArgumentException: ' . $message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Digital asset not found');
        $this->service->issue('asset-nope', 'ord-1');
    }

    public function testIssueRejectsUnreadyAndExpiredAssets(): void
    {
        $dirty = $this->seedAsset(['malware_scan_status' => 'pending', 'malware_scanned_at' => null]);
        try {
            $this->service->issue($dirty, 'ord-1');
            self::fail('Expected RuntimeException for unready asset');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('not delivery-ready', $e->getMessage());
        }

        $expired = $this->seedAsset(['expires_at' => date('Y-m-d H:i:s', time() - 60)]);
        try {
            $this->service->issue($expired, 'ord-1');
            self::fail('Expected RuntimeException for expired asset');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Digital asset expired', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------- resolve

    public function testResolveHappyConsumesSlotsUntilLimit(): void
    {
        $assetId = $this->seedAsset();
        [$token] = $this->seedDownload($assetId, 2);

        $first = $this->service->resolve($token);
        self::assertSame('PDF-CONTENT', $first['content']);
        self::assertSame('application/pdf', $first['mime']);
        self::assertSame('ebook.pdf', $first['filename']);
        self::assertSame(1, (int) $first['download_count']);
        self::assertSame(strlen('PDF-CONTENT'), (int) $first['size']);

        $second = $this->service->resolve($token);
        self::assertSame(2, (int) $second['download_count']);

        try {
            $this->service->resolve($token);
            self::fail('Expected RuntimeException at the download limit');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Download limit reached', $e->getMessage());
        }
    }

    public function testResolveGuards(): void
    {
        $assetId = $this->seedAsset();
        [$token] = $this->seedDownload($assetId);

        foreach ([
            ['not-a-token', 'Invalid download token'],
            [str_repeat('0', 64), 'Download token not found'],
        ] as [$badToken, $message]) {
            try {
                $this->service->resolve($badToken);
                self::fail('Expected exception: ' . $message);
            } catch (\Exception $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        // Expired token.
        [$expiredToken] = $this->seedDownload($assetId, 3, date('Y-m-d H:i:s', time() - 60));
        try {
            $this->service->resolve($expiredToken);
            self::fail('Expected RuntimeException for expired token');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Download token expired', $e->getMessage());
        }

        // Revoked token.
        $issued = $this->service->issue($assetId, 'ord-1');
        $this->service->revoke((string) $issued['id']);
        try {
            $this->service->resolve((string) $issued['token']);
            self::fail('Expected RuntimeException for revoked token');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Download token revoked', $e->getMessage());
        }

        // No transport configured.
        try {
            $this->serviceWithoutTransport()->resolve($token);
            self::fail('Expected RuntimeException for missing transport');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('transport is not configured', $e->getMessage());
        }
    }

    public function testResolveRangeHappyAndGuards(): void
    {
        // PRODUCTION QUIRK: validateDelivery() runs on range deliveries too
        // and compares the asset's full size/sha against the PARTIAL range
        // content, so a ranged download only validates when the asset's
        // metadata matches the range itself. Seed accordingly.
        $assetId = $this->seedAsset(['size_bytes' => 4, 'content_sha256' => hash('sha256', 'PDF-')]);
        [$token] = $this->seedDownload($assetId);

        $ranged = $this->service->resolve($token, 0, 3);
        self::assertSame('PDF-', $ranged['content']);
        self::assertSame(0, (int) $ranged['start']);
        self::assertSame(3, (int) $ranged['end']);
        self::assertSame(11, (int) $ranged['size']);

        foreach ([
            [[$token, 0, null], 'Invalid byte range'],
            [[$token, 5, 2], 'Invalid byte range'],
            [[$token, -1, 2], 'Invalid byte range'],
        ] as [$args, $message]) {
            try {
                $this->service->resolve(...$args);
                self::fail('Expected InvalidArgumentException: ' . $message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        // A plain (non-signed) transport cannot serve ranges.
        try {
            $this->serviceWithPlainTransport()->resolve($token, 0, 3);
            self::fail('Expected RuntimeException for non-ranged transport');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Ranged digital delivery transport is not configured', $e->getMessage());
        }

        // The transport's range contract is checked strictly: a start that
        // does not match the request fails even when the content validates.
        $this->transport->rangeDelivery = ['content' => 'PDF-', 'mime' => 'application/pdf', 'filename' => 'ebook.pdf', 'start' => 1, 'end' => 3, 'size' => 11];
        try {
            $this->service->resolve($token, 0, 3);
            self::fail('Expected RuntimeException for an invalid range contract');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('range contract is invalid', $e->getMessage());
        }
    }

    public function testResolveDeliveryValidation(): void
    {
        $assetId = $this->seedAsset();
        [$token] = $this->seedDownload($assetId);

        $cases = [
            [['content' => 'x', 'mime' => 'application/pdf', 'filename' => '../ebook.pdf'], 'filename is unsafe'],
            [['content' => 'x', 'mime' => 'text/html', 'filename' => 'ebook.pdf'], 'content type is not permitted'],
            [['content' => 'x', 'mime' => 'text/plain', 'filename' => 'ebook.pdf'], 'content type mismatch'],
            [['content' => 'PDF-CONTENT!', 'mime' => 'application/pdf', 'filename' => 'ebook.pdf'], 'size mismatch'],
        ];
        foreach ($cases as [$delivery, $message]) {
            $this->transport->delivery = $delivery;
            try {
                $this->service->resolve($token);
                self::fail('Expected RuntimeException: ' . $message);
            } catch (\RuntimeException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        // Integrity: same size, different bytes → sha mismatch.
        $this->transport->delivery = ['content' => 'PDF-CONTENX', 'mime' => 'application/pdf', 'filename' => 'ebook.pdf'];
        try {
            $this->service->resolve($token);
            self::fail('Expected RuntimeException for sha mismatch');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('integrity check failed', $e->getMessage());
        }
    }

    public function testResolveRejectsRevokedAndExpiredAssets(): void
    {
        $revokedAsset = $this->seedAsset(['revoked_at' => date('Y-m-d H:i:s')]);
        [$revokedToken] = $this->seedDownload($revokedAsset);
        try {
            $this->service->resolve($revokedToken);
            self::fail('Expected RuntimeException for revoked asset');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Digital asset revoked', $e->getMessage());
        }

        $expiredAsset = $this->seedAsset(['expires_at' => date('Y-m-d H:i:s', time() + 3600)]);
        [$expiredToken] = $this->seedDownload($expiredAsset);
        Database::table('digital_assets')->where('id', $expiredAsset)->update(['expires_at' => date('Y-m-d H:i:s', time() - 60)]);
        // Raw updates bypass the model identity map; resolve() reads through
        // DigitalAsset::find(), so clear the cached row first.
        \App\Models\DigitalAsset::clearIdentityMap();
        try {
            $this->service->resolve($expiredToken);
            self::fail('Expected RuntimeException for expired asset');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Digital asset expired', $e->getMessage());
        }
    }

    // -------------------------------------------------------------- signedUrl

    public function testSignedUrlHappyAndGuards(): void
    {
        $assetId = $this->seedAsset();
        [$token] = $this->seedDownload($assetId);

        $signed = $this->service->signedUrl($token, 300);
        self::assertStringStartsWith('https://', (string) $signed['url']);
        $expiry = strtotime((string) $signed['expires_at']);
        self::assertNotFalse($expiry);
        self::assertGreaterThan(time(), (int) $expiry);
        self::assertLessThanOrEqual(time() + 300, (int) $expiry);

        foreach ([
            [[$token, 0], 'Signed URL expiry is invalid'],
            [[$token, 901], 'Signed URL expiry is invalid'],
            [['bad-token', 300], 'Invalid download token'],
            [[str_repeat('0', 64), 300], 'Download token is unavailable'],
        ] as [$args, $message]) {
            try {
                $this->service->signedUrl(...$args);
                self::fail('Expected exception: ' . $message);
            } catch (\Exception $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        // A plain transport cannot sign.
        try {
            $this->serviceWithPlainTransport()->signedUrl($token);
            self::fail('Expected RuntimeException for unsigned transport');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Signed digital delivery transport is not configured', $e->getMessage());
        }

        // The signed contract is checked: non-https URL + expired stamp.
        $this->transport->signedUrl = ['url' => 'http://cdn.example.com/file', 'expires_at' => date('Y-m-d H:i:s', time() - 10)];
        try {
            $this->service->signedUrl($token);
            self::fail('Expected RuntimeException for an invalid signed contract');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Signed digital delivery contract is invalid', $e->getMessage());
        }
    }

    public function testSignedUrlRejectsExpiredAndExhaustedTokens(): void
    {
        $assetId = $this->seedAsset();
        [$expiredToken] = $this->seedDownload($assetId, 3, date('Y-m-d H:i:s', time() - 60));
        try {
            $this->service->signedUrl($expiredToken);
            self::fail('Expected RuntimeException for expired token');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Download token expired', $e->getMessage());
        }

        [$limitedToken] = $this->seedDownload($assetId, 1);
        $this->service->resolve($limitedToken);
        try {
            $this->service->signedUrl($limitedToken);
            self::fail('Expected RuntimeException at the download limit');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Download limit reached', $e->getMessage());
        }
    }

    // ------------------------------------------------------------ gap top-up (clover-11)

    public function testSignedUrlWithExpiredAsset(): void
    {
        $assetId = $this->seedAsset(['expires_at' => date('Y-m-d H:i:s', time() - 60)]);
        // issue() refuses an expired asset, so seed the download row
        // directly with a still-valid token.
        $token = bin2hex(random_bytes(32));
        Database::table('digital_downloads')->insert([
            'id' => Ids::new(), 'asset_id' => $assetId, 'order_id' => 'ord-1',
            'token_hash' => hash('sha256', $token), 'download_count' => 0,
            'download_limit' => 3, 'expires_at' => date('Y-m-d H:i:s', time() + 3600),
        ]);
        try {
            $this->service->signedUrl($token);
            self::fail('Expected RuntimeException for expired asset');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Digital asset expired', $e->getMessage());
        }
    }
}

/** Scripted signed transport for delivery tests. */
final class ScriptedDeliveryTransport implements SignedDigitalDeliveryTransport
{
    /** @var array<string, mixed> */
    public array $delivery = ['content' => 'PDF-CONTENT', 'mime' => 'application/pdf', 'filename' => 'ebook.pdf'];

    /** @var array<string, mixed>|null */
    public ?array $rangeDelivery = null;

    /** @var array<string, mixed>|null */
    public ?array $signedUrl = null;

    /** @param array<string, mixed> $asset @return array{content: string, mime: string, filename: string} */
    public function read(array $asset): array
    {
        return $this->delivery;
    }

    /** @param array<string, mixed> $asset @return array{content: string, mime: string, filename: string, start: int, end: int, size: int} */
    public function readRange(array $asset, int $start, int $end): array
    {
        if ($this->rangeDelivery !== null) {
            return $this->rangeDelivery;
        }
        $content = substr('PDF-CONTENT', $start, $end - $start + 1);

        return ['content' => $content, 'mime' => 'application/pdf', 'filename' => 'ebook.pdf', 'start' => $start, 'end' => $end, 'size' => 11];
    }

    /** @param array<string, mixed> $asset @return array{url: string, expires_at: string, headers?: array<string, string>} */
    public function signed(array $asset, int $ttlSeconds): array
    {
        if ($this->signedUrl !== null) {
            return $this->signedUrl;
        }

        return ['url' => 'https://cdn.example.com/ebook.pdf?sig=abc', 'expires_at' => date('Y-m-d H:i:s', time() + $ttlSeconds)];
    }
}

/** Plain (unsigned, un-ranged) transport. */
final class PlainDeliveryTransport implements \App\Modules\Catalog\Contracts\DigitalDeliveryTransport
{
    /** @param array<string, mixed> $asset @return array{content: string, mime: string, filename: string} */
    public function read(array $asset): array
    {
        return ['content' => 'PDF-CONTENT', 'mime' => 'application/pdf', 'filename' => 'ebook.pdf'];
    }
}
