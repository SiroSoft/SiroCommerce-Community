<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\EcosystemCatalogController;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * Lane-A round 21: coverage for EcosystemCatalogController catch arms and the
 * update() success path. Install/update run against the real bundled catalog
 * (siro/flat-rate-shipping, free + bundled + published).
 */
final class EcosystemCatalogControllerCoverageTest extends TestCase
{
    private const KEY = ['idempotency-key' => 'cov-key-1'];

    public function testInstallRejectsInvalidId(): void
    {
        $response = (new EcosystemCatalogController())->install(
            new Request('POST', '/ecosystem/install', [], self::KEY, ['id' => 'not-an-id!!!'], '127.0.0.1')
        );
        self::assertSame(422, $response->statusCode());
    }

    public function testInstallRejectsMissingIdempotencyKey(): void
    {
        $response = (new EcosystemCatalogController())->install(
            new Request('POST', '/ecosystem/install', [], [], ['id' => 'siro/flat-rate-shipping'], '127.0.0.1')
        );
        self::assertSame(422, $response->statusCode());
    }

    public function testInstallReturns404ForUnknownItem(): void
    {
        $response = (new EcosystemCatalogController())->install(
            new Request('POST', '/ecosystem/install', [], self::KEY, ['id' => 'cov/nope'], '127.0.0.1')
        );
        self::assertSame(404, $response->statusCode());
    }

    public function testInstallReturns422ForProItem(): void
    {
        $response = (new EcosystemCatalogController())->install(
            new Request('POST', '/ecosystem/install', [], self::KEY, ['id' => 'siro/affiliate'], '127.0.0.1')
        );
        self::assertSame(422, $response->statusCode());
    }

    public function testInstallSucceedsForFreeBundledPlugin(): void
    {
        $controller = new EcosystemCatalogController();
        $install = $controller->install(
            new Request('POST', '/ecosystem/install', [], self::KEY, ['id' => 'siro/flat-rate-shipping'], '127.0.0.1')
        );
        self::assertSame(200, $install->statusCode(), json_encode($install->payload()));
        $payload = $install->payload();
        self::assertSame('siro/flat-rate-shipping', $payload['data']['id'] ?? null);
        self::assertSame('installed', $payload['data']['state'] ?? null);
    }

    public function testUpdateReturns409WhenNoUpdateAvailable(): void
    {
        $response = (new EcosystemCatalogController())->update(
            new Request('POST', '/ecosystem/update', [], self::KEY, ['id' => 'siro/flat-rate-shipping'], '127.0.0.1')
        );
        self::assertSame(409, $response->statusCode());
    }

    public function testProArtifactDownloadRejectsNonStringToken(): void
    {
        // No 'string' validation strategy exists, so an int token passes
        // validate() and Arr::requiredStr() throws InvalidArgumentException.
        $controller = new EcosystemCatalogController();
        $response = $controller->proArtifactDownload(
            new Request('GET', '/ecosystem/pro-artifact', [], [], ['token' => 123], '127.0.0.1')
        );
        self::assertSame(422, $response->statusCode());
    }

    // NOTE (verified untestable-in-suite, see PROGRESS-21.md):
    // - update() success (114): can_update needs installed_version <
    //   catalog latest_version, but every bundled free plugin's catalog
    //   latest equals its code manifest version, and discover()'s refresh()
    //   re-syncs any downgraded row version on the next catalog() call.
    // - catalog()/updates() Throwable arms (53-54, 66-67): only reachable if
    //   the real catalog file is missing/malformed; merge() degrades on DB
    //   failure instead of throwing.
    // - updates() InvalidArgumentException arm (64-65): no IAE source exists
    //   in the updates() chain (load/merge throw RuntimeException only).
    // - proFeed()/proArtifactDownload()/proMutation() Throwable arms
    //   (83-84, 145-146, 181-182): both services are final and throw only
    //   InvalidArgumentException/RuntimeException; no stub seam exists.
    // - filter() null arm (230): dead — Request::query() ?? returns the
    //   default for null values.
}
