<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Tests\Service;

use SilverShop\Model\Order;
use SilverShop\OrderNotifications\Model\OrderNotification;
use SilverShop\OrderNotifications\Service\OrderNotificationSender;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The sender: header stamping (the notification-log contract), subject rendering, and the guarded soft-deps
 * degrading to a silent skip.
 */
class OrderNotificationSenderTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $required_extensions = [
        SiteConfig::class => [InvoiceSettingsTestExtension::class],
    ];

    private function makeOrder(): Order
    {
        $order = Order::create();
        $order->Reference = 'NL-TEST-5';
        $order->FirstName = 'Casey';
        $order->Email = 'customer@example.com';
        $order->Status = 'Sent';
        $order->Total = 10;
        $order->write();

        return $order;
    }

    private function makeNotification(): OrderNotification
    {
        $row = OrderNotification::create();
        $row->StatusCode = 'Sent';
        $row->Title = 'Order shipped';
        $row->Subject = 'Your order {OrderReference} is on its way';
        $row->Body = '<p>Hello {CustomerName}</p>';
        $row->NotifyCustomer = true;
        $row->Active = true;
        $row->write();

        return $row;
    }

    private function headerValue(\SilverStripe\Control\Email\Email $email, string $name): string
    {
        $headers = $email->getHeaders();
        if (!$headers->has($name)) {
            return '';
        }
        $header = $headers->get($name);

        return $header ? trim((string) $header->getBodyAsString()) : '';
    }

    public function testBuildEmailStampsTheNotificationLogHeaders(): void
    {
        $order = $this->makeOrder();
        $notification = $this->makeNotification();

        $email = OrderNotificationSender::create()->buildEmail($notification, $order, 'customer@example.com');

        $this->assertSame(
            'order.status.sent',
            $this->headerValue($email, OrderNotificationSender::HEADER_KEY),
            'the stable notification key is stamped'
        );
        $this->assertSame(
            (string) $order->ID,
            $this->headerValue($email, OrderNotificationSender::HEADER_ORDER_ID),
            'the order id is stamped for attribution'
        );
        $this->assertSame('Order shipped', $this->headerValue($email, OrderNotificationSender::HEADER_LABEL));
    }

    public function testBuildEmailRendersSubjectAndRecipient(): void
    {
        $order = $this->makeOrder();
        $notification = $this->makeNotification();

        $email = OrderNotificationSender::create()->buildEmail($notification, $order, 'customer@example.com');

        $this->assertSame('Your order NL-TEST-5 is on its way', (string) $email->getSubject());
        $this->assertSame('customer@example.com', $email->getTo()[0]->getAddress());
    }

    public function testAttachInvoiceIsSilentlySkippedWithoutInvoicing(): void
    {
        $order = $this->makeOrder();
        $notification = $this->makeNotification();
        $notification->AttachInvoice = true;
        $notification->write();

        // invoicing is not installed in the clean-room: must build cleanly, no attachment, no error.
        $email = OrderNotificationSender::create()->buildEmail($notification, $order, 'customer@example.com');

        $this->assertSame('Your order NL-TEST-5 is on its way', (string) $email->getSubject());
    }

    public function testTheInvoiceIsLeftOutWhenInvoicingAlreadyEmailsIt(): void
    {
        $notification = $this->makeNotification();
        $notification->AttachInvoice = true;
        $sender = OrderNotificationSender::create();
        $config = SiteConfig::current_site_config();

        $config->setField('InvoiceEmailOnIssue', false);
        $config->write();
        $this->assertTrue($sender->shouldAttachInvoice($notification));

        $config->setField('InvoiceEmailOnIssue', true);
        $config->write();
        $this->assertTrue(OrderNotificationSender::invoicingEmailsTheInvoice());
        $this->assertFalse($sender->shouldAttachInvoice($notification), 'the customer gets the PDF from invoicing');

        $notification->AttachInvoice = false;
        $config->setField('InvoiceEmailOnIssue', false);
        $config->write();
        $this->assertFalse($sender->shouldAttachInvoice($notification));
    }

    public function testBuildEmailWithTrackingOnButAbsentDoesNotFail(): void
    {
        $order = $this->makeOrder();
        $notification = $this->makeNotification();
        $notification->IncludeTracking = true;
        $notification->write();

        $email = OrderNotificationSender::create()->buildEmail($notification, $order, 'customer@example.com');

        // No tracking data without shipping-labels, but the email still builds.
        $this->assertNull($email->getData()->TrackingCode ?? null);
    }
}
