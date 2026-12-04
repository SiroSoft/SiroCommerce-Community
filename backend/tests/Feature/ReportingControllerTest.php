<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ReportingController;
use App\Modules\Reporting\Application\ReportingService;
use App\Modules\Reporting\Contracts\ReportingReader;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/** ReportingController — overview/contract/failures/search/advanced. */
final class ReportingControllerTest extends TestCase
{
    private ReportingController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        $this->controller = Container::getInstance()->make(ReportingController::class);
    }

    private function request(array $query = [], array $headers = []): Request
    {
        return new Request('GET', '/admin/reports', $query, $headers, []);
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);

        return $payload['data'];
    }

    public function testOverviewHappyAndBadWindow(): void
    {
        $ok = $this->controller->overview($this->request());
        self::assertSame(200, $ok->statusCode(), (string) json_encode($ok->payload()));
        self::assertIsArray(self::data($ok));

        $reversed = $this->controller->overview($this->request(['from' => '2030-01-10', 'to' => '2030-01-01']));
        self::assertSame(422, $reversed->statusCode());
        self::assertSame('Reporting window must be 1-366 days', $reversed->payload()['message']);

        $badDate = $this->controller->overview($this->request(['from' => 'not-a-date']));
        self::assertSame(422, $badDate->statusCode());
        self::assertSame('Reporting window must contain valid dates', $badDate->payload()['message']);
    }

    public function testOverviewScopeMismatch(): void
    {
        $response = $this->controller->overview($this->request(['store_id' => 'default']));
        self::assertSame(422, $response->statusCode());
        self::assertSame('store_id and channel_id must be provided together', $response->payload()['message']);
    }

    public function testContract(): void
    {
        $response = $this->controller->contract($this->request());
        self::assertSame(200, $response->statusCode());
        self::assertIsArray(self::data($response));
    }

    public function testFailuresPaginated(): void
    {
        $response = $this->controller->failures($this->request(['page' => '1', 'per_page' => '5']));
        self::assertSame(200, $response->statusCode());
        $payload = $response->payload();
        self::assertSame([], $payload['data']);
        self::assertSame(1, (int) $payload['meta']['page']);
        self::assertSame(0, (int) $payload['meta']['total']);
    }

    private function seedScope(): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('stores')->insert([
            'id' => 'default', 'code' => 'default', 'name' => 'Default',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        Database::table('channels')->insert([
            'id' => 'default', 'store_id' => 'default', 'code' => 'default', 'name' => 'Default',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function testSearchHappyAndUnauthorized(): void
    {
        $this->seedScope();
        $ok = $this->controller->search($this->request(
            ['q' => 'widget', 'type' => 'catalog', 'facets' => 'status, ,type'],
            ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'],
        ));
        self::assertSame(200, $ok->statusCode(), (string) json_encode($ok->payload()));

        $badFacet = $this->controller->search($this->request(
            ['q' => 'widget', 'type' => 'catalog', 'facets' => 'color'],
            ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'],
        ));
        self::assertSame(422, $badFacet->statusCode());
        self::assertSame('Unsupported search facet', $badFacet->payload()['message']);

        // CommerceScopeException extends InvalidArgumentException, so the
        // controller's InvalidArgumentException catch fires first: an
        // unauthorized tenant scope is a 422, and the 403 FORBIDDEN arm in
        // search() is only reachable for non-IAE throwables.
        $denied = $this->controller->search($this->request(
            ['q' => 'widget'],
            ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND', 'X-Tenant-Id' => 'tenant-1'],
        ));
        self::assertSame(422, $denied->statusCode());
        self::assertSame('Commerce scope is not authorized.', $denied->payload()['message']);
    }

    public function testSearchBackendFailureMapsToForbidden(): void
    {
        // The 403 arm in search() is only reachable for a non-IAE throwable
        // escaping the reporting service: a reader failure surfaces as
        // 'Search scope is not authorized' with code FORBIDDEN.
        $this->seedScope();
        $controller = new ReportingController(new ReportingService(new ThrowingReportingReader()));
        $response = $controller->search($this->request(
            ['q' => 'widget', 'type' => 'catalog'],
            ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'],
        ));
        self::assertSame(403, $response->statusCode());
        self::assertSame('Search scope is not authorized', $response->payload()['message']);
        self::assertSame('FORBIDDEN', $response->payload()['meta']['error_code'] ?? null);
    }

    public function testAdvancedHappyEtagAndUnknownDimension(): void
    {
        // advanced() passes from/to verbatim (no '' -> null mapping like
        // overview()), so explicit dates are required.
        $first = $this->controller->advanced($this->request(['dimension' => 'widgets', 'from' => '2026-11-03', 'to' => '2026-12-03']));
        self::assertSame(200, $first->statusCode(), (string) json_encode($first->payload()));
        $headers = $first->headers();
        self::assertArrayHasKey('ETag', $headers);
        self::assertArrayHasKey('X-Report-Schema', $headers);

        $cached = $this->controller->advanced($this->request(
            ['dimension' => 'widgets', 'from' => '2026-11-03', 'to' => '2026-12-03'],
            ['If-None-Match' => $headers['ETag']],
        ));
        self::assertSame(304, $cached->statusCode());

        $bad = $this->controller->advanced($this->request(['dimension' => 'nope', 'from' => '2026-11-03', 'to' => '2026-12-03']));
        self::assertSame(422, $bad->statusCode());
        self::assertSame('Unknown reporting dimension', $bad->payload()['message']);
    }

    public function testAdvancedWithoutDatesAlways422(): void
    {
        // Unlike overview(), advanced() does not map '' -> null, so a call
        // with no from/to can never build a window.
        $response = $this->controller->advanced($this->request(['dimension' => 'widgets']));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Reporting window must contain valid dates', $response->payload()['message']);
    }
}

/** ReportingReader whose search() always fails, to exercise the 403 arm. */
final class ThrowingReportingReader implements ReportingReader
{
    public function overview(string $from, string $to, ?string $storeId = null, ?string $channelId = null): array
    {
        return [];
    }

    public function failures(int $page, int $perPage): array
    {
        return [];
    }

    public function search(string $query, string $type, int $page, int $perPage, ?string $storeId = null, ?string $channelId = null, ?string $locale = null, ?string $currency = null, array $facets = []): array
    {
        throw new \RuntimeException('search backend down');
    }

    public function advanced(string $dimension, string $from, string $to, ?string $storeId = null, ?string $channelId = null): array
    {
        return [];
    }
}
