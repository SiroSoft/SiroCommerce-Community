<?php

declare(strict_types=1);

namespace App\Controllers;

use Siro\Core\Controller;
use Siro\Core\Response;

/**
 * Serves the shipped OpenAPI contract over the API surface itself.
 *
 * The document also lives as a static file (`public/openapi.json`, served by
 * the front controller at `/openapi.json`), but production nginx routes only
 * `/api/*` to the backend — `/openapi.json` lands on the storefront and
 * 404s, which broke the admin API reference. This route makes the contract
 * reachable in every deployment shape. It is the same public document the
 * repository ships; it contains no secrets, so it needs no auth.
 */
final class OpenApiController extends Controller
{
    public function document(): Response
    {
        $path = dirname(__DIR__, 2) . '/public/openapi.json';
        $document = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($document) || $document === '') {
            return Response::json([
                'success' => false,
                'message' => 'OpenAPI document is not available.',
            ], 404);
        }

        return Response::raw($document, 'application/json; charset=utf-8')
            ->header('Cache-Control', 'public, max-age=300');
    }
}
