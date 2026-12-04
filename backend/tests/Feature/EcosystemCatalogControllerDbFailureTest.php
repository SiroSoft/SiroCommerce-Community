<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\EcosystemCatalogController;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * Lane-A round 21: EcosystemCatalogController install() fails closed when the
 * extensions table is gone (discovery degrades, item not installable -> 422).
 * Own file: it drops the table.
 */
final class EcosystemCatalogControllerDbFailureTest extends TestCase
{
    // NOTE: mutationFailure() 500 arm (223) is unforceable in-suite — see
    // PROGRESS-21.md: with the extensions table gone, discovery degrades
    // first and install fails closed 422; reaching save() requires a
    // mid-request DB failure.
    public function testInstallFailsClosedWhenExtensionsTableIsGone(): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS extensions');
        $response = (new EcosystemCatalogController())->install(
            new Request('POST', '/ecosystem/install', [], ['idempotency-key' => 'cov-key-1'], ['id' => 'siro/flat-rate-shipping'], '127.0.0.1')
        );
        // Discovery degrades (no manifests) so the item is not installable.
        self::assertSame(422, $response->statusCode());
    }
}
