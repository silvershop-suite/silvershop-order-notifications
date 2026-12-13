<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Tests\Service;

use SilverShop\Model\Order;
use SilverShop\OrderNotifications\Service\OrderNotificationTokenResolver;
use SilverStripe\Dev\SapphireTest;

/**
 * The curated token map: substitution, the XSS-safe escaping contract, and the soft-dep token fallbacks.
 */
class OrderNotificationTokenResolverTest extends SapphireTest
{
    protected $usesDatabase = true;

    private function makeOrder(string $firstName = 'Casey', string $surname = 'Customer'): Order
    {
        $order = Order::create();
        $order->Reference = 'NL-TEST-9';
        $order->FirstName = $firstName;
        $order->Surname = $surname;
        $order->Email = 'customer@example.com';
        $order->Status = 'Processing';
        $order->Total = 42.5;
        $order->write();

        return $order;
    }

    public function testSubjectSubstitutesScalarTokens(): void
    {
        $resolver = OrderNotificationTokenResolver::create();
        $order = $this->makeOrder();

        $this->assertSame(
            'Your order NL-TEST-9 update',
            $resolver->renderSubject('Your order {OrderReference} update', $order)
        );
    }

    /**
     * A subject is one line: a line break in the template or a value becomes a space.
     */
    public function testSubjectIsOneLine(): void
    {
        $resolver = OrderNotificationTokenResolver::create();
        $order = $this->makeOrder("Casey\r\nBcc: x@example.com");

        $subject = $resolver->renderSubject("Order {OrderReference}\nfor {CustomerName}", $order);

        $this->assertStringNotContainsString("\n", $subject);
        $this->assertStringNotContainsString("\r", $subject);
        $this->assertStringStartsWith('Order NL-TEST-9 for Casey', $subject);
    }

    public function testBodyEscapesTokenValues(): void
    {
        $resolver = OrderNotificationTokenResolver::create();
        // A hostile customer name must not be able to inject markup through a token.
        $order = $this->makeOrder('<script>alert(1)</script>', '');

        $body = $resolver->renderBody('<p>Hello {CustomerName}</p>', $order);

        $this->assertStringNotContainsString('<script>', $body, 'raw markup from a token value is never emitted');
        $this->assertStringContainsString('&lt;script&gt;', $body, 'the token value is HTML-escaped');
        $this->assertStringContainsString('<p>Hello', $body, 'the trusted body markup is left intact');
    }

    public function testBodyLeavesAuthoredMarkupIntact(): void
    {
        $resolver = OrderNotificationTokenResolver::create();
        $order = $this->makeOrder();

        $body = $resolver->renderBody('<p><strong>{OrderReference}</strong></p>', $order);

        $this->assertStringContainsString('<strong>NL-TEST-9</strong>', $body);
    }

    public function testTrackingTokensAreEmptyWithoutShippingLabels(): void
    {
        $resolver = OrderNotificationTokenResolver::create();
        $order = $this->makeOrder();

        // shipping-labels is not installed in the clean-room, so the Order has no getTrackingNumber().
        $this->assertSame('', $resolver->trackingCode($order));
        $this->assertSame('', $resolver->trackingUrl($order));

        $tokens = $resolver->scalarTokens($order);
        $this->assertSame('', $tokens['{TrackingCode}']);
        $this->assertSame('', $tokens['{TrackingLink}']);
    }

    public function testScalarTokensCoverTheWhitelist(): void
    {
        $resolver = OrderNotificationTokenResolver::create();
        $tokens = $resolver->scalarTokens($this->makeOrder());

        $this->assertSame('NL-TEST-9', $tokens['{OrderReference}']);
        $this->assertSame('Casey Customer', $tokens['{CustomerName}']);
        $this->assertSame('customer@example.com', $tokens['{CustomerEmail}']);
        $this->assertNotSame('', $tokens['{Total}'], 'Total is currency-formatted');
    }

    public function testTokenReferenceListsEveryToken(): void
    {
        $html = OrderNotificationTokenResolver::tokenReferenceHtml();
        foreach (OrderNotificationTokenResolver::TOKENS as $token) {
            $this->assertStringContainsString($token, $html);
        }
    }
}
