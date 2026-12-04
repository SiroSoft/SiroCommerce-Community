<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Mails\OrderNotificationMail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderNotificationMailTest extends TestCase
{
    /** @return list<array{0: string, 1: string, 2: string}> template, subject, body message */
    public static function templates(): array
    {
        return [
            ['order_placed', 'Order ORD-1 received', 'We received your order.'],
            ['payment_captured', 'Payment received for order ORD-1', 'Your payment was captured successfully.'],
            ['payment_failed', 'Payment could not be completed for order ORD-1', 'Your payment could not be completed. Please try again or choose another payment method.'],
            ['shipment_shipped', 'Order ORD-1 has shipped', 'Your order is on its way.'],
            ['shipment_delivered', 'Order ORD-1 was delivered', 'Your order was marked as delivered.'],
            ['pickup_ready', 'Order ORD-1 is ready for pickup', 'Your order is staged at the counter and ready for pickup.'],
            ['pickup_collected', 'Order ORD-1 was collected', 'Your pickup was completed. Thank you for shopping with us.'],
            ['refund_completed', 'Refund issued for order ORD-1', 'A refund has been completed.'],
            ['refund_issued', 'Refund issued for order ORD-1', 'A refund has been completed.'],
            ['credit_memo_issued', 'Refund issued for order ORD-1', 'A refund has been completed.'],
            ['return_resolved', 'Return completed for order ORD-1', 'Your return has been resolved.'],
            ['rma_completed', 'Return completed for order ORD-1', 'Your return has been resolved.'],
            ['back_in_stock', 'Back in stock at SiroCommerce', 'An item you asked about is back in stock.'],
            ['price_drop', 'Price drop at SiroCommerce', 'An item you asked about has dropped in price.'],
            ['preorder_ready', 'Available for preorder at SiroCommerce', 'An item you asked about is now available for preorder.'],
            ['unknown_template', 'Order update for ORD-1', 'There is an update to your order.'],
        ];
    }

    #[DataProvider('templates')]
    public function testSubjectAndBodyForEveryTemplate(string $template, string $subject, string $message): void
    {
        $mail = new OrderNotificationMail();
        self::assertSame($subject, $mail->subject($template, ['number' => 'ORD-1']));

        $html = $mail->build($template, ['number' => 'ORD-1']);
        self::assertStringContainsString('<strong>ORD-1</strong>', $html);
        self::assertStringContainsString(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), $html);
    }

    public function testNumberFallsBackWhenMissingOrNonScalar(): void
    {
        $mail = new OrderNotificationMail();
        self::assertSame('Order order received', $mail->subject('order_placed', []));
        self::assertSame('Order order received', $mail->subject('order_placed', ['number' => ['x']]));
        self::assertStringContainsString('<strong></strong>', $mail->build('order_placed', []));
    }

    public function testNumberIsHtmlEscaped(): void
    {
        $mail = new OrderNotificationMail();
        self::assertSame('Order &lt;b&gt;1&lt;/b&gt; received', $mail->subject('order_placed', ['number' => '<b>1</b>']));
        self::assertStringContainsString('<strong>&lt;b&gt;1&lt;/b&gt;</strong>', $mail->build('order_placed', ['number' => '<b>1</b>']));
    }
}
