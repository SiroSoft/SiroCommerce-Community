<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Turnstile;
use PHPUnit\Framework\TestCase;

final class TurnstileTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    /** @var array<string, string|false> */
    private array $proxyBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['TURNSTILE_SECRET', 'TURNSTILE_SITE_KEY'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? false;
            unset($_ENV[$key]);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                putenv($key . '=' . $value);
            }
        }
        $this->restoreProxy();
        parent::tearDown();
    }

    public function testIsConfiguredAndSiteKey(): void
    {
        self::assertFalse(Turnstile::isConfigured());
        self::assertSame('', Turnstile::siteKey());

        $_ENV['TURNSTILE_SECRET'] = '  secret  ';
        $_ENV['TURNSTILE_SITE_KEY'] = '  site-key  ';
        self::assertTrue(Turnstile::isConfigured());
        self::assertSame('site-key', Turnstile::siteKey());
    }

    public function testFailureMessageDistinguishesMissingToken(): void
    {
        self::assertSame(
            'Security check did not complete. Please wait for the human-verification box and try again.',
            Turnstile::failureMessage(''),
        );
        self::assertSame('Human verification failed. Please try again.', Turnstile::failureMessage('tok'));
    }

    public function testVerifyFailOpenWithoutSecret(): void
    {
        self::assertTrue(Turnstile::verify(''));
        self::assertTrue(Turnstile::verify('any-token'));
    }

    public function testVerifyRejectsEmptyTokenWhenConfigured(): void
    {
        $_ENV['TURNSTILE_SECRET'] = 'secret';
        self::assertFalse(Turnstile::verify(''));
        self::assertFalse(Turnstile::verify('   '));
    }

    public function testVerifyReturnsFalseWhenTransportFails(): void
    {
        $_ENV['TURNSTILE_SECRET'] = 'secret';
        // Point curl at a dead local proxy so the siteverify POST fails
        // fast instead of reaching Cloudflare.
        $this->breakProxy();
        self::assertFalse(Turnstile::verify('some-token'));
    }

    public function testVerifyReturnsFalseForAnInvalidToken(): void
    {
        // Network-agnostic: with a dummy secret Cloudflare answers
        // success:false, and without network the transport throws — both
        // map to false.
        $_ENV['TURNSTILE_SECRET'] = 'dummy-secret-for-tests';
        self::assertFalse(Turnstile::verify('invalid-token'));
    }

    public function testVerifyReturnsTrueWithCloudflarePassingTestKey(): void
    {
        // Cloudflare's documented test secret 1x... always passes; the
        // 2xx success:true path is the only way to reach the final return.
        $this->requireSiteverifyReachable();
        $_ENV['TURNSTILE_SECRET'] = '1x0000000000000000000000000000000AA';
        self::assertTrue(Turnstile::verify('x'));
    }

    public function testVerifyReturnsFalseWithCloudflareFailingTestKey(): void
    {
        // Documented test secret 2x... always fails with a 2xx
        // success:false body.
        $this->requireSiteverifyReachable();
        $_ENV['TURNSTILE_SECRET'] = '2x0000000000000000000000000000000AA';
        self::assertFalse(Turnstile::verify('x'));
    }

    private function requireSiteverifyReachable(): void
    {
        try {
            \Siro\Core\Http::post('https://challenges.cloudflare.com/turnstile/v0/siteverify', ['secret' => 'probe', 'response' => 'probe'], ['Content-Type' => 'application/x-www-form-urlencoded']);
        } catch (\Throwable) {
            self::markTestSkipped('Cloudflare siteverify is unreachable from this environment.');
        }
    }

    private function breakProxy(): void
    {
        foreach (['https_proxy', 'HTTPS_PROXY', 'http_proxy', 'HTTP_PROXY', 'all_proxy', 'ALL_PROXY'] as $key) {
            $value = getenv($key);
            $this->proxyBackup[$key] = $value === false ? false : $value;
            putenv($key . '=http://127.0.0.1:1');
            $_ENV[$key] = 'http://127.0.0.1:1';
        }
    }

    private function restoreProxy(): void
    {
        foreach ($this->proxyBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        $this->proxyBackup = [];
    }
}
