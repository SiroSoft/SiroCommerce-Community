<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Middleware\CorsMiddleware;
use Siro\Core\Request;
use Siro\Core\Response;

/**
 * CORS_ALLOWED_ORIGINS contract: wildcard keeps legacy behaviour, a whitelist
 * reflects only known origins, and credentials are never sent with `*`.
 */
final class CorsConfigurationTest extends TestCase
{
    private mixed $previousEnv = null;
    private mixed $previousGetenv = null;
    private mixed $previousHeadersEnv = null;
    private mixed $previousHeadersGetenv = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = $_ENV['CORS_ALLOWED_ORIGINS'] ?? null;
        $this->previousGetenv = getenv('CORS_ALLOWED_ORIGINS');
        $this->previousHeadersEnv = $_ENV['CORS_ALLOWED_HEADERS'] ?? null;
        $this->previousHeadersGetenv = getenv('CORS_ALLOWED_HEADERS');
    }

    protected function tearDown(): void
    {
        if ($this->previousEnv === null) {
            unset($_ENV['CORS_ALLOWED_ORIGINS']);
        } else {
            $_ENV['CORS_ALLOWED_ORIGINS'] = $this->previousEnv;
        }
        if ($this->previousGetenv === false) {
            putenv('CORS_ALLOWED_ORIGINS');
        } else {
            putenv('CORS_ALLOWED_ORIGINS=' . $this->previousGetenv);
        }
        if ($this->previousHeadersEnv === null) {
            unset($_ENV['CORS_ALLOWED_HEADERS']);
        } else {
            $_ENV['CORS_ALLOWED_HEADERS'] = $this->previousHeadersEnv;
        }
        if ($this->previousHeadersGetenv === false) {
            putenv('CORS_ALLOWED_HEADERS');
        } else {
            putenv('CORS_ALLOWED_HEADERS=' . $this->previousHeadersGetenv);
        }
        parent::tearDown();
    }

    private function configure(string $origins): void
    {
        putenv('CORS_ALLOWED_ORIGINS=' . $origins);
        $_ENV['CORS_ALLOWED_ORIGINS'] = $origins;
    }

    private function response(string $method, string $origin): Response
    {
        $middleware = new CorsMiddleware();
        $request = new Request($method, '/api/auth/me', [], ['origin' => $origin]);
        $result = $middleware->handle($request, static fn (): Response => Response::success(['ok' => true]));
        self::assertInstanceOf(Response::class, $result);

        return $result;
    }

    public function testWildcardPreservesLegacyBehaviour(): void
    {
        $this->configure('*');
        $response = $this->response('GET', 'https://any.example.com');
        self::assertSame('*', $response->getHeader('Access-Control-Allow-Origin'));
        self::assertSame('false', $response->getHeader('Access-Control-Allow-Credentials'));
        self::assertSame('Origin', $response->getHeader('Vary'));
    }

    public function testWhitelistedOriginIsReflected(): void
    {
        $this->configure('https://app.example.com,https://admin.example.com');
        $response = $this->response('GET', 'https://admin.example.com');
        self::assertSame('https://admin.example.com', $response->getHeader('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->getHeader('Access-Control-Allow-Credentials'));
        self::assertSame('Origin', $response->getHeader('Vary'));
    }

    public function testUnknownOriginIsBlocked(): void
    {
        $this->configure('https://app.example.com');
        $response = $this->response('GET', 'https://evil.example.com');
        self::assertNull($response->getHeader('Access-Control-Allow-Origin'));
        self::assertSame('Origin', $response->getHeader('Vary'));
    }

    public function testPreflightWhitelistedOrigin(): void
    {
        $this->configure('https://app.example.com');
        $response = $this->response('OPTIONS', 'https://app.example.com');
        self::assertSame(204, $response->statusCode());
        self::assertSame('https://app.example.com', $response->getHeader('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->getHeader('Access-Control-Allow-Credentials'));
        self::assertSame('Origin', $response->getHeader('Vary'));
    }

    public function testPreflightUnknownOriginIsBlocked(): void
    {
        $this->configure('https://app.example.com');
        $response = $this->response('OPTIONS', 'https://evil.example.com');
        self::assertSame(204, $response->statusCode());
        self::assertNull($response->getHeader('Access-Control-Allow-Origin'));
    }

    /**
     * PLATFORM-BUG-4 (C1 REVERIFY-REPORT §5.1): the browser burn form sends
     * X-Cart-Token, but the front-door preflight in backend/public/index.php
     * short-circuits ALL OPTIONS requests before route middleware, so the
     * route-level CorsMiddleware never sees the preflight. The front-door
     * allowlist must include X-Cart-Token or the burn POST is blocked by
     * the browser before it reaches the server.
     */
    public function testFrontDoorPreflightAllowlistIncludesCartToken(): void
    {
        $frontController = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        self::assertNotSame('', $frontController);
        $matched = preg_match("/\\\$safeHeaders\\s*=\\s*\\[([^\\]]+)\\]/", $frontController, $matches);
        self::assertSame(1, $matched, 'The front-door $safeHeaders list must exist in backend/public/index.php');
        $headers = array_map('trim', explode(',', $matches[1]));
        self::assertContains("'X-Cart-Token'", $headers);
    }

    /**
     * PLATFORM-BUG-4: the shipped `.env.example` value is the effective
     * CORS_ALLOWED_HEADERS for deployments (and the route-level middleware
     * default for responses), so it must list X-Cart-Token too — otherwise
     * a fresh deploy re-introduces the preflight block for the burn form
     * even with the front-door fix.
     */
    public function testShippedEnvExampleAllowsCartTokenHeader(): void
    {
        $envExample = (string) file_get_contents(dirname(__DIR__, 2) . '/.env.example');
        self::assertNotSame('', $envExample);
        $matched = preg_match('/^CORS_ALLOWED_HEADERS=(.*)$/m', $envExample, $matches);
        self::assertSame(1, $matched, 'CORS_ALLOWED_HEADERS must be present in backend/.env.example');
        $headers = array_map('trim', explode(',', $matches[1]));
        self::assertContains('X-Cart-Token', $headers);
    }

    /**
     * PLATFORM-BUG-4: with the shipped `.env.example` header list
     * configured, the route-level preflight echoes X-Cart-Token in
     * Access-Control-Allow-Headers (the value actual responses carry).
     */
    public function testPreflightWithShippedHeaderListAllowsCartToken(): void
    {
        $envExample = (string) file_get_contents(dirname(__DIR__, 2) . '/.env.example');
        preg_match('/^CORS_ALLOWED_HEADERS=(.*)$/m', $envExample, $matches);
        $configured = trim($matches[1] ?? '');
        self::assertNotSame('', $configured);
        putenv('CORS_ALLOWED_HEADERS=' . $configured);
        $_ENV['CORS_ALLOWED_HEADERS'] = $configured;
        $this->configure('https://app.example.com');
        $response = $this->response('OPTIONS', 'https://app.example.com');
        self::assertSame(204, $response->statusCode());
        self::assertStringContainsString('X-Cart-Token', (string) $response->getHeader('Access-Control-Allow-Headers'));
    }
}
