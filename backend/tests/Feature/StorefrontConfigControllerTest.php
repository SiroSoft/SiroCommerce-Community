<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\StorefrontConfigController;
use App\Modules\StorefrontConfig\Infrastructure\StorefrontConfigSeeder;
use Siro\Core\Cache;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class StorefrontConfigControllerTest extends TestCase
{
    private StorefrontConfigController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        StorefrontConfigSeeder::seed(Database::connection());
        $this->controller = new StorefrontConfigController();
    }

    /** @return array<string, string> */
    private function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'USD'];
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $body @param array<string, string> $headers */
    private function request(string $method, string $path, array $query = [], array $body = [], array $headers = [], ?array $user = null, ?array $params = null): Request
    {
        $request = new Request($method, $path, $query, $headers, $body);
        if ($user !== null) $request->setUser($user);
        if ($params !== null) $request->setParams($params);
        return $request;
    }

    /** @param array<string, mixed> $body @param array<string, string> $extraHeaders */
    private function adminRequest(string $method, string $path, array $body = [], array $extraHeaders = [], ?array $user = null, ?array $params = null): Request
    {
        return $this->request($method, $path, [], $body, array_merge($this->scopeHeaders(), $extraHeaders), $user ?? ['id' => '1'], $params);
    }

    public function testShowReturnsPublishedConfig(): void
    {
        $response = $this->controller->show($this->request('GET', '/storefront-config', [], [], $this->scopeHeaders()));
        self::assertSame(200, $response->statusCode());
        self::assertSame('editorial', $response->payload()['data']['theme']['key']);
        self::assertSame(1, $response->payload()['meta']['schema_version']);
        $headers = $response->headers();
        self::assertArrayHasKey('ETag', $headers);
        self::assertSame('default:default:en:USD', $headers['X-Commerce-Scope']);
        self::assertSame('1', $headers['X-Storefront-Config-Version']);
    }

    public function testShow304OnMatchingEtag(): void
    {
        $first = $this->controller->show($this->request('GET', '/storefront-config', [], [], $this->scopeHeaders()));
        $etag = $first->headers()['ETag'];
        $second = $this->controller->show($this->request('GET', '/storefront-config', [], [], array_merge($this->scopeHeaders(), ['If-None-Match' => $etag])));
        self::assertSame(304, $second->statusCode());
    }

    public function testShowScopeErrorIs400(): void
    {
        $response = $this->controller->show($this->request('GET', '/storefront-config'));
        self::assertSame(400, $response->statusCode());
        self::assertSame('SCOPE_ERROR', $response->payload()['meta']['error_code']);
    }

    public function testPublicPresets(): void
    {
        $response = $this->controller->publicPresets($this->request('GET', '/storefront-config/presets/public'));
        self::assertSame(200, $response->statusCode());
        $items = $response->payload()['data'];
        self::assertNotSame([], $items);
        foreach ($items as $item) {
            self::assertArrayHasKey('key', $item);
            self::assertArrayHasKey('theme', $item);
            self::assertArrayHasKey('sections', $item);
        }
        self::assertSame('public, max-age=300', $response->headers()['Cache-Control']);
    }

    public function testAdminShowReturnsDraft(): void
    {
        $response = $this->controller->adminShow($this->adminRequest('GET', '/admin/storefront-config'));
        self::assertSame(200, $response->statusCode());
        self::assertSame(1, $response->payload()['data']['version']);
        self::assertSame('published', $response->payload()['data']['status']);
        self::assertSame('editorial', $response->payload()['data']['config']['theme']['key']);
    }

    public function testAdminShowScopeErrorIs400(): void
    {
        $response = $this->controller->adminShow($this->request('GET', '/admin/storefront-config', [], [], [], ['id' => '1']));
        self::assertSame(400, $response->statusCode());
    }

    public function testUpdateSavesDraft(): void
    {
        $response = $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', [
            'expected_version' => 1, 'theme_key' => 'editorial', 'vertical_key' => 'general',
            'brand' => ['name' => 'Acme', 'wordmark' => 'acme', 'logo_url' => '/brand/acme.svg', 'favicon_url' => null],
        ], ['Idempotency-Key' => 'upd-1']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame(2, $response->payload()['data']['version']);
        self::assertSame('draft', $response->payload()['data']['status']);
        self::assertSame('Acme', $response->payload()['data']['config']['brand']['name']);
        $draft = $this->controller->adminShow($this->adminRequest('GET', '/admin/storefront-config'));
        self::assertSame(2, $draft->payload()['data']['version']);
    }

    public function testUpdateMissingIdempotencyKeyIs422(): void
    {
        $response = $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', ['expected_version' => 1]));
        self::assertSame(422, $response->statusCode());
    }

    public function testUpdateVersionConflictIs409(): void
    {
        $response = $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', [
            'expected_version' => 99, 'theme_key' => 'editorial', 'vertical_key' => 'general',
        ], ['Idempotency-Key' => 'upd-conflict']));
        self::assertSame(409, $response->statusCode());
        self::assertSame('CONFLICT', $response->payload()['meta']['error_code']);
        self::assertSame(1, $response->payload()['meta']['errors']['actual_version']);
    }

    public function testUpdateReplayReturnsOriginalResult(): void
    {
        $body = ['expected_version' => 1, 'theme_key' => 'editorial', 'vertical_key' => 'general',
            'brand' => ['name' => 'Acme', 'wordmark' => 'acme', 'logo_url' => '/brand/acme.svg', 'favicon_url' => null]];
        $first = $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', $body, ['Idempotency-Key' => 'upd-replay']));
        self::assertSame(200, $first->statusCode());
        // Replayed with a different body and a stale version: the stored
        // result is returned instead of re-applying the update.
        $second = $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', ['expected_version' => 99], ['Idempotency-Key' => 'upd-replay']));
        self::assertSame(200, $second->statusCode());
        self::assertSame(2, $second->payload()['data']['version']);
        self::assertSame('Acme', $second->payload()['data']['config']['brand']['name']);
    }

    public function testUpdateUnauthorizedScopeIs403(): void
    {
        $response = $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', [
            'expected_version' => 1, 'theme_key' => 'editorial', 'vertical_key' => 'general',
        ], ['Idempotency-Key' => 'upd-forbidden'], ['id' => '1', 'store_ids' => ['other-store']]));
        self::assertSame(403, $response->statusCode());
        self::assertSame('FORBIDDEN', $response->payload()['meta']['error_code']);
    }

    public function testPreviewReturnsPreviewConfig(): void
    {
        $response = $this->controller->preview($this->adminRequest('POST', '/admin/storefront-config/preview', [
            'expected_version' => 1, 'theme_key' => 'editorial', 'vertical_key' => 'general',
            'brand' => ['name' => 'Preview Brand', 'wordmark' => 'preview', 'logo_url' => '/brand/preview.svg', 'favicon_url' => null],
        ]));
        self::assertSame(200, $response->statusCode());
        self::assertSame('preview', $response->payload()['data']['status']);
        self::assertSame('Preview Brand', $response->payload()['data']['config']['brand']['name']);
        self::assertSame('private, no-store', $response->headers()['Cache-Control']);
    }

    public function testPreviewUnknownFieldIs422(): void
    {
        $response = $this->controller->preview($this->adminRequest('POST', '/admin/storefront-config/preview', [
            'expected_version' => 1, 'bogus_field' => true,
        ]));
        self::assertSame(422, $response->statusCode());
    }

    public function testPublishPublishesDraft(): void
    {
        $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', [
            'expected_version' => 1, 'theme_key' => 'editorial', 'vertical_key' => 'general',
            'brand' => ['name' => 'Acme', 'wordmark' => 'acme', 'logo_url' => '/brand/acme.svg', 'favicon_url' => null],
        ], ['Idempotency-Key' => 'pub-1']));
        $response = $this->controller->publish($this->adminRequest('POST', '/admin/storefront-config/publish', [
            'expected_version' => 2,
        ], ['Idempotency-Key' => 'pub-2']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('published', $response->payload()['data']['status']);
        self::assertSame(3, $response->payload()['data']['version']);
        Cache::flush();
        $shown = $this->controller->show($this->request('GET', '/storefront-config', [], [], $this->scopeHeaders()));
        self::assertSame('Acme', $shown->payload()['data']['brand']['name']);
    }

    /** @return array<string, mixed> */
    private function revisionRows(): array
    {
        return Database::select('SELECT id, version, action FROM storefront_config_revisions ORDER BY version ASC');
    }

    public function testRevisionsListsActions(): void
    {
        $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', [
            'expected_version' => 1, 'theme_key' => 'editorial', 'vertical_key' => 'general',
        ], ['Idempotency-Key' => 'rev-1']));
        $response = $this->controller->revisions($this->adminRequest('GET', '/admin/storefront-config/revisions'));
        self::assertSame(200, $response->statusCode());
        $rows = $response->payload()['data'];
        self::assertNotSame([], $rows);
        self::assertSame('updated', $rows[0]['action']);
    }

    public function testRestoreRestoresRevision(): void
    {
        $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', [
            'expected_version' => 1, 'theme_key' => 'editorial', 'vertical_key' => 'general',
            'brand' => ['name' => 'Acme', 'wordmark' => 'acme', 'logo_url' => '/brand/acme.svg', 'favicon_url' => null],
        ], ['Idempotency-Key' => 'rst-1']));
        $this->controller->publish($this->adminRequest('POST', '/admin/storefront-config/publish', ['expected_version' => 2], ['Idempotency-Key' => 'rst-2']));
        $rows = $this->revisionRows();
        self::assertCount(2, $rows);
        $response = $this->controller->restore($this->adminRequest('POST', '/admin/storefront-config/restore', [
            'expected_version' => 3,
        ], ['Idempotency-Key' => 'rst-3'], null, ['revision' => (string) $rows[0]['id']]));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame(4, $response->payload()['data']['version']);
        self::assertSame('published', $response->payload()['data']['status']);
        self::assertSame('Acme', $response->payload()['data']['config']['brand']['name']);
    }

    public function testRestoreUnknownRevisionIs422(): void
    {
        $response = $this->controller->restore($this->adminRequest('POST', '/admin/storefront-config/restore', [
            'expected_version' => 1,
        ], ['Idempotency-Key' => 'rst-404'], null, ['revision' => 'no-such-revision']));
        self::assertSame(422, $response->statusCode());
    }

    public function testDiffBetweenRevisions(): void
    {
        $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', [
            'expected_version' => 1, 'theme_key' => 'editorial', 'vertical_key' => 'general',
            'brand' => ['name' => 'Acme', 'wordmark' => 'acme', 'logo_url' => '/brand/acme.svg', 'favicon_url' => null],
        ], ['Idempotency-Key' => 'dif-1']));
        $this->controller->update($this->adminRequest('PUT', '/admin/storefront-config', [
            'expected_version' => 2, 'theme_key' => 'editorial', 'vertical_key' => 'general',
            'brand' => ['name' => 'Beta', 'wordmark' => 'beta', 'logo_url' => '/brand/beta.svg', 'favicon_url' => null],
        ], ['Idempotency-Key' => 'dif-2']));
        $rows = $this->revisionRows();
        self::assertCount(2, $rows);
        $response = $this->controller->diff($this->request('GET', '/admin/storefront-config/diff', ['from' => (string) $rows[0]['id'], 'to' => (string) $rows[1]['id']], [], $this->scopeHeaders(), ['id' => '1']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame((string) $rows[0]['id'], $response->payload()['data']['from']);
        $changes = $response->payload()['data']['changes'];
        self::assertNotSame([], $changes);
        self::assertSame('Acme', $changes['brand']['from']['name']);
        self::assertSame('Beta', $changes['brand']['to']['name']);
    }

    public function testDiffUnknownRevisionIs422(): void
    {
        $response = $this->controller->diff($this->request('GET', '/admin/storefront-config/diff', ['from' => 'nope', 'to' => 'nope'], [], $this->scopeHeaders(), ['id' => '1']));
        self::assertSame(422, $response->statusCode());
    }

    public function testThemesAndPresets(): void
    {
        $themes = $this->controller->themes();
        self::assertSame(200, $themes->statusCode());
        $keys = array_column($themes->payload()['data'], 'key');
        self::assertContains('editorial', $keys);
        $presets = $this->controller->presets();
        self::assertSame(200, $presets->statusCode());
        $presetKeys = array_column($presets->payload()['data'], 'key');
        self::assertContains('general', $presetKeys);
        self::assertContains('apparel', $presetKeys);
    }

    public function testApplyPreset(): void
    {
        $response = $this->controller->applyPreset($this->adminRequest('POST', '/admin/storefront-config/apply-preset', [
            'expected_version' => 1, 'preset_key' => 'apparel',
        ], ['Idempotency-Key' => 'preset-1']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('apparel', $response->payload()['data']['config']['vertical']['key']);
        self::assertSame(2, $response->payload()['data']['version']);
    }

    public function testApplyPresetUnknownIs422(): void
    {
        $response = $this->controller->applyPreset($this->adminRequest('POST', '/admin/storefront-config/apply-preset', [
            'expected_version' => 1, 'preset_key' => 'no-such-preset',
        ], ['Idempotency-Key' => 'preset-404']));
        self::assertSame(422, $response->statusCode());
    }

    public function testExportReturnsDraft(): void
    {
        $response = $this->controller->export($this->adminRequest('GET', '/admin/storefront-config/export'));
        self::assertSame(200, $response->statusCode());
        self::assertArrayHasKey('exported_at', $response->payload()['data']);
        self::assertSame('editorial', $response->payload()['data']['config']['theme']['key']);
    }

    public function testImportImportsConfigAsDraft(): void
    {
        $response = $this->controller->import($this->adminRequest('POST', '/admin/storefront-config/import', [
            'expected_version' => 1,
            'config' => ['theme' => ['key' => 'editorial'], 'vertical' => ['key' => 'apparel']],
        ], ['Idempotency-Key' => 'imp-1']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('apparel', $response->payload()['data']['config']['vertical']['key']);
        self::assertSame(2, $response->payload()['data']['version']);
    }

    public function testImportWithoutConfigIs422(): void
    {
        $response = $this->controller->import($this->adminRequest('POST', '/admin/storefront-config/import', [
            'expected_version' => 1,
        ], ['Idempotency-Key' => 'imp-404']));
        self::assertSame(422, $response->statusCode());
    }

    /** @return array<string, mixed> */
    private function themePackage(): array
    {
        return [
            'schema' => 'siro.theme/1', 'id' => 'siro/editorial', 'key' => 'editorial',
            'name' => 'Editorial', 'version' => '1.0.0', 'extends' => 'general', 'vertical' => 'general',
            'homepage' => ['sections' => [['id' => 'hero', 'type' => 'campaign_hero', 'enabled' => true, 'order' => 10, 'props' => []]]],
        ];
    }

    public function testImportThemeImportsPackageAsDraft(): void
    {
        $response = $this->controller->importTheme($this->adminRequest('POST', '/admin/storefront-config/import-theme', [
            'expected_version' => 1, 'theme' => $this->themePackage(),
        ], ['Idempotency-Key' => 'impth-1']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('editorial', $response->payload()['data']['config']['theme']['key']);
        self::assertSame(2, $response->payload()['data']['version']);
    }

    public function testImportThemeWithoutPackageIs422(): void
    {
        $response = $this->controller->importTheme($this->adminRequest('POST', '/admin/storefront-config/import-theme', [
            'expected_version' => 1,
        ], ['Idempotency-Key' => 'impth-404']));
        self::assertSame(422, $response->statusCode());
    }

    public function testImportThemeArchiveWithoutFileIs422(): void
    {
        $response = $this->controller->importThemeArchive($this->adminRequest('POST', '/admin/storefront-config/import-theme-archive', [
            'expected_version' => 1,
        ], ['Idempotency-Key' => 'imparc-1']));
        self::assertSame(422, $response->statusCode());
        self::assertSame('A theme archive is required', $response->payload()['message']);
    }

    public function testExportThemeExportsPackage(): void
    {
        $response = $this->controller->exportTheme($this->adminRequest('GET', '/admin/storefront-config/export-theme'));
        self::assertSame(200, $response->statusCode());
        self::assertSame('siro.theme/1', $response->payload()['data']['schema']);
        self::assertSame('siro/editorial', $response->payload()['data']['id']);
    }

    public function testExportThemeArchiveReturnsZip(): void
    {
        $response = $this->controller->exportThemeArchive($this->adminRequest('GET', '/admin/storefront-config/export-theme-archive'));
        self::assertSame(200, $response->statusCode());
        $raw = new \ReflectionProperty(\Siro\Core\Response::class, 'rawContent');
        $raw->setAccessible(true);
        $content = $raw->getValue($response);
        self::assertIsString($content);
        self::assertStringStartsWith('PK', $content);
        self::assertStringContainsString('attachment; filename="siro-theme-', $response->headers()['Content-Disposition']);
    }

    public function testExportThemeArchiveScopeErrorIs403(): void
    {
        $response = $this->controller->exportThemeArchive($this->request('GET', '/admin/storefront-config/export-theme-archive', [], [], [], ['id' => '1']));
        self::assertSame(403, $response->statusCode());
        self::assertSame('FORBIDDEN', $response->payload()['meta']['error_code']);
    }
}
