<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AuthController;
use App\Modules\Auth\Application\AuthService;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Mailer;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Mail\NullMailProvider;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * AuthController gap coverage: Turnstile failures, adminLogin, the
 * mail-gated forgot/resend paths, me() unauthorized, updateProfile
 * validation, and the best-effort customer-profile provisioning.
 */
final class AuthControllerTest extends TestCase
{
    private AuthController $controller;

    private AuthService $auth;

    /** @var array<string, string|null> */
    private array $envBackup = [];

    private const ENV_KEYS = ['TURNSTILE_SECRET', 'ADMIN_LOGIN_CODE', 'STOREFRONT_URL', 'APP_URL'];

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        $this->auth = Container::getInstance()->make(AuthService::class);
        $this->controller = new AuthController($this->auth);
        foreach (self::ENV_KEYS as $key) {
            $value = getenv($key);
            $this->envBackup[$key] = $value === false ? null : $value;
        }
    }

    protected function tearDown(): void
    {
        Mailer::reset();
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function unsetEnv(string $key): void
    {
        unset($_ENV[$key]);
        putenv($key);
    }

    /** @param array<string, mixed> $body @param array<string, mixed>|null $user */
    private function req(array $body = [], ?array $user = null): Request
    {
        $request = new Request('POST', '/auth', [], [], $body);
        if ($user !== null) {
            $request->setUser($user);
        }
        return $request;
    }

    /** @return array<string, mixed> */
    private function registerUser(string $email, string $role = 'viewer'): array
    {
        return $this->auth->register(['name' => 'Test User', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
    }

    // ------------------------------------------------------------- Turnstile

    public function testRegisterTurnstileFail(): void
    {
        $this->setEnv('TURNSTILE_SECRET', 'test-secret-123');
        $response = $this->controller->register($this->req(['name' => 'A', 'email' => 'a@shop.test', 'password' => 'secret123']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Security check did not complete', (string) json_encode($response->payload()));
    }

    public function testLoginTurnstileFail(): void
    {
        $this->setEnv('TURNSTILE_SECRET', 'test-secret-123');
        $response = $this->controller->login($this->req(['email' => 'a@shop.test', 'password' => 'secret123']));
        self::assertSame(422, $response->statusCode());
    }

    public function testForgotPasswordTurnstileFail(): void
    {
        $this->setEnv('TURNSTILE_SECRET', 'test-secret-123');
        $response = $this->controller->forgotPassword($this->req(['email' => 'a@shop.test']));
        self::assertSame(422, $response->statusCode());
    }

    // -------------------------------------------------------- customer profile

    public function testRegisterCustomerProfileFailureIsSwallowed(): void
    {
        Database::connection()->exec('DROP TABLE customers');
        $response = $this->controller->register($this->req(['name' => 'A', 'email' => 'noprofile@shop.test', 'password' => 'secret123']));
        self::assertSame(201, $response->statusCode(), (string) json_encode($response->payload()));
    }

    // -------------------------------------------------------------- adminLogin

    public function testAdminLoginCodeNotConfigured(): void
    {
        $this->unsetEnv('ADMIN_LOGIN_CODE');
        $response = $this->controller->adminLogin($this->req(['email' => 'a@shop.test', 'password' => 'secret123', 'code' => '1234']));
        self::assertSame(503, $response->statusCode());
    }

    public function testAdminLoginWrongCode(): void
    {
        $this->setEnv('ADMIN_LOGIN_CODE', '1234');
        $response = $this->controller->adminLogin($this->req(['email' => 'a@shop.test', 'password' => 'secret123', 'code' => '9999']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Invalid admin access code', (string) json_encode($response->payload()));
    }

    public function testAdminLoginBadCredentials(): void
    {
        $this->setEnv('ADMIN_LOGIN_CODE', '1234');
        $response = $this->controller->adminLogin($this->req(['email' => 'ghost@shop.test', 'password' => 'secret123', 'code' => '1234']));
        self::assertSame(401, $response->statusCode());
    }

    public function testAdminLoginRejectsNonAdmin(): void
    {
        $this->registerUser('shopper@shop.test', 'viewer');
        $this->setEnv('ADMIN_LOGIN_CODE', '1234');
        $response = $this->controller->adminLogin($this->req(['email' => 'shopper@shop.test', 'password' => 'secret123', 'code' => '1234']));
        self::assertSame(403, $response->statusCode());
        self::assertStringContainsString('not allowed in the admin console', (string) json_encode($response->payload()));
    }

    public function testAdminLoginSucceedsForAdmin(): void
    {
        $this->registerUser('admin@shop.test', 'admin');
        $this->setEnv('ADMIN_LOGIN_CODE', '1234');
        $response = $this->controller->adminLogin($this->req(['email' => 'admin@shop.test', 'password' => 'secret123', 'code' => '1234']));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame('admin', $response->payload()['data']['user']['role']);
    }

    // --------------------------------------------------------------------- me

    public function testMeUnauthorized(): void
    {
        $response = $this->controller->me($this->req());
        self::assertSame(401, $response->statusCode());
    }

    // ------------------------------------------------------------ mail-gated

    public function testForgotPasswordSendsMailWhenConfigured(): void
    {
        $this->registerUser('reset@shop.test');
        Mailer::useProvider(new NullMailProvider());
        $response = $this->controller->forgotPassword($this->req(['email' => 'reset@shop.test']));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        // APP_ENV=testing exposes the raw token for E2E handoff.
        $token = $response->payload()['data']['reset_token'] ?? null;
        self::assertIsString($token);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
    }

    public function testResendVerificationThrowsForUnknownUser(): void
    {
        $response = $this->controller->resendVerificationEmail($this->req([], ['id' => 999999, 'email' => 'ghost@shop.test']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('could not be sent', (string) json_encode($response->payload()));
    }

    public function testResendVerificationSendsMailWhenConfigured(): void
    {
        $user = $this->registerUser('verify@shop.test');
        Mailer::useProvider(new NullMailProvider());
        $response = $this->controller->resendVerificationEmail($this->req([], $user));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        $token = $response->payload()['data']['verification_token'] ?? null;
        self::assertIsString($token);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
    }

    // ----------------------------------------------------------- updateProfile

    public function testUpdateProfileRejectsBadBirthdate(): void
    {
        $user = $this->registerUser('profile@shop.test');
        $response = $this->controller->updateProfile($this->req(['name' => 'New Name', 'birthdate' => 'not-a-date'], $user));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Birthdate must be a past YYYY-MM-DD date', (string) json_encode($response->payload()));
    }
}
