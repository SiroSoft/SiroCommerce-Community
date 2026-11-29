<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Mail\Application\MailTemplateRegistry;
use Tests\TestCase;

/**
 * W0-5d — the four preorder transactional templates (SPEC-pre-order §7).
 * Same registration/render pattern as the two built-ins: variables are the
 * spec's verbatim lists, bodies are text-only, and the default bindings
 * let the C3 lane send them by emitting preorder.* events.
 */
final class PreorderMailTemplatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MailTemplateRegistry::reset();
    }

    protected function tearDown(): void
    {
        MailTemplateRegistry::reset();
        parent::tearDown();
    }

    public function testTemplateVariableListsMatchTheSpec(): void
    {
        self::assertSame(
            ['customer_name', 'product_name', 'expected_date', 'order_number', 'order_url'],
            MailTemplateRegistry::variablesFor('preorder_confirmed')
        );
        self::assertSame(
            ['customer_name', 'product_name', 'old_date', 'new_date', 'order_number', 'order_url'],
            MailTemplateRegistry::variablesFor('preorder_date_changed')
        );
        self::assertSame(
            ['customer_name', 'product_name', 'order_number', 'order_url'],
            MailTemplateRegistry::variablesFor('preorder_ready')
        );
        self::assertSame(
            ['customer_name', 'product_name', 'cancel_reason', 'order_number', 'order_url'],
            MailTemplateRegistry::variablesFor('preorder_cancelled')
        );
    }

    public function testDefaultBindingsExistForThePreorderEvents(): void
    {
        self::assertSame('preorder_confirmed', MailTemplateRegistry::templateFor('preorder.confirmed'));
        self::assertSame('preorder_date_changed', MailTemplateRegistry::templateFor('preorder.date_changed'));
        self::assertSame('preorder_ready', MailTemplateRegistry::templateFor('preorder.ready'));
        self::assertSame('preorder_cancelled', MailTemplateRegistry::templateFor('preorder.cancelled'));
    }

    public function testConfirmedRendersExpectedDateAndOrderNumber(): void
    {
        $rendered = MailTemplateRegistry::render('preorder_confirmed', [
            'customer_name' => 'An',
            'product_name' => 'Future Widget',
            'expected_date' => '2027-01-15',
            'order_number' => 'ORD-1',
            'order_url' => 'https://shop.test/orders/1',
        ]);
        self::assertStringContainsString('Future Widget', $rendered['subject']);
        self::assertStringContainsString('Hi An', $rendered['body']);
        self::assertStringContainsString('2027-01-15', $rendered['body']);
        self::assertStringContainsString('ORD-1', $rendered['body']);
        self::assertStringContainsString('https://shop.test/orders/1', $rendered['body']);
        // The confirmation never promises a delivery date.
        self::assertStringNotContainsString('will arrive', strtolower($rendered['body']));
        self::assertStringNotContainsString('delivery date', strtolower($rendered['body']));
    }

    public function testDateChangedRendersOldAndNewDates(): void
    {
        $rendered = MailTemplateRegistry::render('preorder_date_changed', [
            'customer_name' => 'An',
            'product_name' => 'Future Widget',
            'old_date' => '2027-01-15',
            'new_date' => '2027-02-01',
            'order_number' => 'ORD-1',
            'order_url' => 'https://shop.test/orders/1',
        ]);
        self::assertStringContainsString('2027-01-15', $rendered['body']);
        self::assertStringContainsString('2027-02-01', $rendered['body']);
    }

    public function testDateChangedRendersTbcWhenDateIsCleared(): void
    {
        $rendered = MailTemplateRegistry::render('preorder_date_changed', [
            'customer_name' => 'An',
            'product_name' => 'Future Widget',
            'old_date' => '2027-01-15',
            'new_date' => 'to be confirmed',
            'order_number' => 'ORD-1',
            'order_url' => '',
        ]);
        self::assertStringContainsString('to be confirmed', $rendered['body']);
    }

    public function testReadyNeverPromisesADeliveryDate(): void
    {
        $rendered = MailTemplateRegistry::render('preorder_ready', [
            'customer_name' => 'An',
            'product_name' => 'Future Widget',
            'order_number' => 'ORD-1',
            'order_url' => 'https://shop.test/orders/1',
        ]);
        self::assertStringContainsString('allocated and being prepared', $rendered['body']);
        self::assertStringNotContainsString('will arrive', strtolower($rendered['body']));
        self::assertStringNotContainsString('delivery date', strtolower($rendered['body']));
    }

    public function testCancelledStatesTheRefundPathAndReason(): void
    {
        $rendered = MailTemplateRegistry::render('preorder_cancelled', [
            'customer_name' => 'An',
            'product_name' => 'Future Widget',
            'cancel_reason' => 'The product will not be restocked.',
            'order_number' => 'ORD-1',
            'order_url' => 'https://shop.test/orders/1',
        ]);
        self::assertStringContainsString('will not be restocked', $rendered['body']);
        self::assertStringContainsString('refund', strtolower($rendered['body']));
    }

    public function testUnknownTemplateStillFailsFast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown mail template: preorder_nope');
        MailTemplateRegistry::render('preorder_nope', []);
    }
}
