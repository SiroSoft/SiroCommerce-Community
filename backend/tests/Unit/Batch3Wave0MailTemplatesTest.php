<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Support\Mailer;
use PHPUnit\Framework\TestCase;
use Siro\Core\Mail\MailProvider;

/**
 * Batch 3 Wave-0 W0-G3 + W0-G4: the five new built-in templates.
 * Variable lists are the specs' verbatim lists (SPEC-gift-cards §6.1,
 * SPEC-gdpr-requests §7.1); registry goes 7 → 12. No default event
 * bindings are registered here — the gift-cards plugin binds
 * `gift-cards.issued` / `gift-cards.resent` and the gdpr-requests plugin
 * binds `gdpr-requests.received` / `verify` / `export-ready` / `closed`
 * in their own boot().
 */
final class Batch3Wave0MailTemplatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MailTemplateRegistry::reset();
        Mailer::reset();
    }

    protected function tearDown(): void
    {
        MailTemplateRegistry::reset();
        Mailer::reset();
        parent::tearDown();
    }

    public function testTemplateVariableListsMatchTheSpecs(): void
    {
        self::assertSame(
            ['recipient_name', 'sender_name', 'code', 'amount_minor', 'currency', 'message', 'redeem_url', 'expires_at'],
            MailTemplateRegistry::variablesFor('gift_card_delivery')
        );
        self::assertSame(
            ['customer_name', 'request_type', 'request_id', 'due_date', 'manage_url'],
            MailTemplateRegistry::variablesFor('gdpr_request_received')
        );
        self::assertSame(
            ['customer_name', 'verify_url', 'expires_at'],
            MailTemplateRegistry::variablesFor('gdpr_identity_verify')
        );
        self::assertSame(
            ['customer_name', 'download_url', 'expires_at', 'request_id'],
            MailTemplateRegistry::variablesFor('gdpr_export_ready')
        );
        self::assertSame(
            ['customer_name', 'request_type', 'outcome', 'reason', 'request_id'],
            MailTemplateRegistry::variablesFor('gdpr_request_closed')
        );
    }

    public function testExistingSevenTemplatesAreUnchanged(): void
    {
        self::assertSame(['customer_name', 'cart_url', 'lines', 'coupon_code'], MailTemplateRegistry::variablesFor('abandoned_cart'));
        self::assertSame(['customer_name', 'coupon_code'], MailTemplateRegistry::variablesFor('welcome'));
        self::assertSame(['customer_name', 'product_name', 'review_url', 'coupon_note'], MailTemplateRegistry::variablesFor('review_request'));
        self::assertSame(['customer_name', 'product_name', 'expected_date', 'order_number', 'order_url'], MailTemplateRegistry::variablesFor('preorder_confirmed'));
        self::assertSame(['customer_name', 'product_name', 'old_date', 'new_date', 'order_number', 'order_url'], MailTemplateRegistry::variablesFor('preorder_date_changed'));
        self::assertSame(['customer_name', 'product_name', 'order_number', 'order_url'], MailTemplateRegistry::variablesFor('preorder_ready'));
        self::assertSame(['customer_name', 'product_name', 'cancel_reason', 'order_number', 'order_url'], MailTemplateRegistry::variablesFor('preorder_cancelled'));
        $rendered = MailTemplateRegistry::render('abandoned_cart', [
            'customer_name' => 'Lan', 'cart_url' => 'https://shop.test/cart/recover/abc',
            'lines' => [['name' => 'Silk dress', 'qty' => 1]], 'coupon_code' => 'COME10',
        ]);
        self::assertSame('Your cart is waiting for you', $rendered['subject']);
    }

    public function testNoDefaultBindingsForThePluginEvents(): void
    {
        // Platform registers the templates only; the plugins own the
        // bindings (SPEC-gift-cards §6.1, SPEC-gdpr-requests §7.1).
        foreach (['gift-cards.issued', 'gift-cards.resent', 'gdpr-requests.received', 'gdpr-requests.verify', 'gdpr-requests.export-ready', 'gdpr-requests.closed'] as $event) {
            self::assertNull(MailTemplateRegistry::templateFor($event), 'platform must not bind ' . $event);
        }
    }

    public function testGiftCardDeliveryRendersAllVariablesAndSubjectContainsAmount(): void
    {
        $rendered = MailTemplateRegistry::render('gift_card_delivery', [
            'recipient_name' => 'Mai',
            'sender_name' => 'An',
            'code' => 'GIFT-ABCD-1234',
            'amount_minor' => 500000,
            'currency' => 'VND',
            'message' => 'Happy birthday!',
            'redeem_url' => 'https://shop.test/checkout?gift=GIFT-ABCD-1234',
            'expires_at' => '2027-11-29',
        ]);
        self::assertStringContainsString('500,000 VND', $rendered['subject']);
        self::assertStringContainsString('Hi Mai', $rendered['body']);
        self::assertStringContainsString('A gift from An', $rendered['body']);
        // Bare code on its own line (text-only email, no HTML anchor).
        self::assertStringContainsString("\nGIFT-ABCD-1234\n", $rendered['body']);
        self::assertStringContainsString('500,000 VND', $rendered['body']);
        self::assertStringContainsString('Happy birthday!', $rendered['body']);
        self::assertStringContainsString('2027-11-29', $rendered['body']);
        self::assertStringContainsString("\nhttps://shop.test/checkout?gift=GIFT-ABCD-1234\n", $rendered['body']);
        self::assertStringContainsString('Or open checkout and enter the code in the gift-code field', $rendered['body']);
        // Transactional classification (SPEC-gift-cards §7): no marketing
        // content whatsoever — no upsell, no newsletter signup, no coupon.
        $lower = strtolower($rendered['body']);
        self::assertStringNotContainsString('newsletter', $lower);
        self::assertStringNotContainsString('subscribe', $lower);
        self::assertStringNotContainsString('discount', $lower);
        self::assertStringNotContainsString('coupon', $lower);
        self::assertStringNotContainsString('sale', $lower);
    }

    public function testGiftCardDeliveryFormatsUsdMinorAndNoExpiry(): void
    {
        $rendered = MailTemplateRegistry::render('gift_card_delivery', [
            'recipient_name' => 'Lan',
            'sender_name' => 'Minh',
            'code' => 'GIFT-USD-0001',
            'amount_minor' => 5000,
            'currency' => 'USD',
            'message' => '',
            'redeem_url' => 'https://shop.test/checkout',
            'expires_at' => '',
        ]);
        self::assertStringContainsString('50.00 USD', $rendered['subject']);
        self::assertStringContainsString('50.00 USD', $rendered['body']);
        self::assertStringContainsString('does not expire', $rendered['body']);
    }

    public function testGiftCardDeliveryHandlesMissingOptionalVariables(): void
    {
        $rendered = MailTemplateRegistry::render('gift_card_delivery', ['recipient_name' => 'Lan']);
        self::assertStringContainsString('Hi Lan', $rendered['body']);
        self::assertStringContainsString('gift card', strtolower($rendered['body']));
        self::assertStringContainsString('does not expire', $rendered['body']);
    }

    public function testGdprRequestReceivedRendersTypeIdDueDateAndManageUrl(): void
    {
        $rendered = MailTemplateRegistry::render('gdpr_request_received', [
            'customer_name' => 'An',
            'request_type' => 'export',
            'request_id' => 'gdpr-req-1',
            'due_date' => '2026-12-29',
            'manage_url' => 'https://shop.test/account#privacy',
        ]);
        self::assertStringContainsString('export', $rendered['subject']);
        self::assertStringContainsString('Hi An', $rendered['body']);
        self::assertStringContainsString('export', $rendered['body']);
        self::assertStringContainsString('gdpr-req-1', $rendered['body']);
        self::assertStringContainsString('2026-12-29', $rendered['body']);
        self::assertStringContainsString("\nhttps://shop.test/account#privacy\n", $rendered['body']);
    }

    public function testGdprIdentityVerifyRendersBareUrlAndExpiry(): void
    {
        $url = 'https://shop.test/api/ext/gdpr-requests/public/verify?token=abc123';
        $rendered = MailTemplateRegistry::render('gdpr_identity_verify', [
            'customer_name' => 'Guest',
            'verify_url' => $url,
            'expires_at' => '2026-12-06',
        ]);
        self::assertStringContainsString('Verify your data request', $rendered['subject']);
        self::assertStringContainsString('Hi Guest', $rendered['body']);
        self::assertStringContainsString("\n" . $url . "\n", $rendered['body']);
        self::assertStringContainsString('2026-12-06', $rendered['body']);
    }

    public function testGdprExportReadySubjectContainsRequestIdAndBodyStatesSevenDayExpiry(): void
    {
        $url = 'https://shop.test/api/ext/gdpr-requests/public/download?token=def456';
        $rendered = MailTemplateRegistry::render('gdpr_export_ready', [
            'customer_name' => 'An',
            'download_url' => $url,
            'expires_at' => '2026-12-06',
            'request_id' => 'gdpr-req-2',
        ]);
        self::assertStringContainsString('gdpr-req-2', $rendered['subject']);
        self::assertStringContainsString('Hi An', $rendered['body']);
        self::assertStringContainsString('gdpr-req-2', $rendered['body']);
        self::assertStringContainsString("\n" . $url . "\n", $rendered['body']);
        self::assertStringContainsString('7 days', $rendered['body']);
        self::assertStringContainsString('2026-12-06', $rendered['body']);
    }

    public function testGdprRequestClosedRendersOutcomeAndReason(): void
    {
        $rendered = MailTemplateRegistry::render('gdpr_request_closed', [
            'customer_name' => 'An',
            'request_type' => 'erasure',
            'outcome' => 'rejected',
            'reason' => 'Gift-credit balance must be spent first.',
            'request_id' => 'gdpr-req-3',
        ]);
        self::assertStringContainsString('erasure', $rendered['subject']);
        self::assertStringContainsString('rejected', $rendered['subject']);
        self::assertStringContainsString('Hi An', $rendered['body']);
        self::assertStringContainsString('erasure', $rendered['body']);
        self::assertStringContainsString('rejected', $rendered['body']);
        self::assertStringContainsString('Gift-credit balance must be spent first.', $rendered['body']);
        self::assertStringContainsString('gdpr-req-3', $rendered['body']);
    }

    public function testGdprRequestClosedOmitsReasonWhenFulfilled(): void
    {
        $rendered = MailTemplateRegistry::render('gdpr_request_closed', [
            'customer_name' => 'An',
            'request_type' => 'export',
            'outcome' => 'fulfilled',
            'reason' => '',
            'request_id' => 'gdpr-req-4',
        ]);
        self::assertStringContainsString('fulfilled', $rendered['subject']);
        self::assertStringNotContainsString('Reason:', $rendered['body']);
    }

    /** Plugin binding + send path, as the lanes do in boot(). */
    public function testSendGiftCardDeliveryViaPluginBinding(): void
    {
        MailTemplateRegistry::register('gift-cards.issued', 'gift_card_delivery', ['recipient_name', 'sender_name', 'code', 'amount_minor', 'currency', 'message', 'redeem_url', 'expires_at']);
        $sent = [];
        Mailer::useProvider(new class($sent) implements MailProvider {
            /** @var list<array<string, mixed>> */
            public array $sent;
            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent) { $this->sent = &$sent; }
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { $this->sent[] = $mail; return true; }
        });
        self::assertTrue(MailTemplateRegistry::send('gift-cards.issued', 'mai@test.local', [
            'recipient_name' => 'Mai', 'sender_name' => 'An', 'code' => 'GIFT-ABCD-1234',
            'amount_minor' => 500000, 'currency' => 'VND', 'message' => 'Happy birthday!',
            'redeem_url' => 'https://shop.test/checkout', 'expires_at' => '2027-11-29',
        ]));
        self::assertCount(1, $sent);
        self::assertSame('mai@test.local', $sent[0]['to'] ?? null);
        self::assertStringContainsString('500,000 VND', (string) ($sent[0]['subject'] ?? ''));
        self::assertStringContainsString('GIFT-ABCD-1234', (string) ($sent[0]['body'] ?? ''));
    }

    /** Plugin binding + send path, as the GDPR lane does in boot(). */
    public function testSendGdprNotificationsViaPluginBindings(): void
    {
        MailTemplateRegistry::register('gdpr-requests.received', 'gdpr_request_received', ['customer_name', 'request_type', 'request_id', 'due_date', 'manage_url']);
        MailTemplateRegistry::register('gdpr-requests.verify', 'gdpr_identity_verify', ['customer_name', 'verify_url', 'expires_at']);
        MailTemplateRegistry::register('gdpr-requests.export-ready', 'gdpr_export_ready', ['customer_name', 'download_url', 'expires_at', 'request_id']);
        MailTemplateRegistry::register('gdpr-requests.closed', 'gdpr_request_closed', ['customer_name', 'request_type', 'outcome', 'reason', 'request_id']);
        $sent = [];
        Mailer::useProvider(new class($sent) implements MailProvider {
            /** @var list<array<string, mixed>> */
            public array $sent;
            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent) { $this->sent = &$sent; }
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { $this->sent[] = $mail; return true; }
        });
        self::assertTrue(MailTemplateRegistry::send('gdpr-requests.received', 'an@test.local', [
            'customer_name' => 'An', 'request_type' => 'export', 'request_id' => 'gdpr-req-1',
            'due_date' => '2026-12-29', 'manage_url' => '',
        ]));
        self::assertTrue(MailTemplateRegistry::send('gdpr-requests.verify', 'guest@test.local', [
            'customer_name' => 'Guest', 'verify_url' => 'https://shop.test/verify?token=x', 'expires_at' => '2026-12-06',
        ]));
        self::assertTrue(MailTemplateRegistry::send('gdpr-requests.export-ready', 'an@test.local', [
            'customer_name' => 'An', 'download_url' => 'https://shop.test/download?token=y',
            'expires_at' => '2026-12-06', 'request_id' => 'gdpr-req-2',
        ]));
        self::assertTrue(MailTemplateRegistry::send('gdpr-requests.closed', 'an@test.local', [
            'customer_name' => 'An', 'request_type' => 'export', 'outcome' => 'fulfilled',
            'reason' => '', 'request_id' => 'gdpr-req-2',
        ]));
        self::assertCount(4, $sent);
        self::assertStringContainsString('export', (string) ($sent[0]['subject'] ?? ''));
        self::assertStringContainsString('Verify your data request', (string) ($sent[1]['subject'] ?? ''));
        self::assertStringContainsString('gdpr-req-2', (string) ($sent[2]['subject'] ?? ''));
        self::assertStringContainsString('fulfilled', (string) ($sent[3]['subject'] ?? ''));
    }
}
