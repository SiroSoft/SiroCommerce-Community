<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ExtensionAdminController;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * Lane-A round 21: ExtensionAdminController health() InvalidArgumentException
 * arm (335). No 'string' validator strategy exists, so an int id passes
 * validate() and Arr::requiredStr() throws.
 *
 * VERIFIED UNTESTABLE (see PROGRESS-21.md):
 * - verifyPackage/qitPackage/installPackage success lines (189-191, 203-205,
 *   217-221, 224-225): UploadedFile::isValid() requires is_uploaded_file(),
 *   always false in CLI — the .zip/install paths stay 422 here (same verdict
 *   as the existing ExtensionAdminControllerTest docblock).
 * - describe() Throwable arm (383): discover() runs the same
 *   Extension::query() first; the catch can only fire on a mid-request
 *   table drop, which is unforceable in a single-threaded test.
 */
final class ExtensionAdminControllerCoverageTest extends TestCase
{
    public function testHealthRejectsNonStringId(): void
    {
        $response = (new ExtensionAdminController())->health(
            new Request('POST', '/admin/extensions/health', [], [], ['id' => 123], '127.0.0.1')
        );
        self::assertSame(422, $response->statusCode());
    }
}
