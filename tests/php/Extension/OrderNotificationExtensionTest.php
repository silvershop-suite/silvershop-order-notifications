<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Tests\Extension;

use SilverShop\Model\Order;
use SilverShop\Model\OrderStatusLog;
use SilverShop\OrderNotifications\Model\OrderNotification;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The firing behaviour: an order status change into a configured status sends the email and writes a status
 * log; the Paid milestone stays with core (no double send); the kill-switch and the active/toggle gates stop it.
 */
class OrderNotificationExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $required_extensions = [
        Order::class => [FailingStatusChangeExtension::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        OrderNotification::get()->removeAll();
        $this->clearEmails();

        // Keep core's own receipt out of these assertions; this module never touches it.
        Order::config()->set('send_receipt', false);

        $config = SiteConfig::current_site_config();
        $config->OrderNotificationsEnabled = true;
        $config->write();
    }

    private function makeOrder(string $status = 'Unpaid'): Order
    {
        $order = Order::create();
        $order->Reference = 'NL-FIRE-1';
        $order->FirstName = 'Casey';
        $order->Email = 'customer@example.com';
        $order->Status = $status;
        $order->Total = 20;
        $order->write();

        return $order;
    }

    private function activeRow(string $code, bool $customer = true, bool $admin = false): OrderNotification
    {
        $row = OrderNotification::create();
        $row->StatusCode = $code;
        $row->Title = $code;
        $row->Subject = 'Order {OrderReference} — ' . $code;
        $row->Body = '<p>Hello {CustomerName}</p>';
        $row->NotifyCustomer = $customer;
        $row->NotifyAdmin = $admin;
        $row->Active = true;
        $row->write();

        return $row;
    }

    /**
     * The email goes after the status is stored: a save that fails sends nothing.
     */
    public function testFailedSaveSendsNothing(): void
    {
        $this->activeRow('Processing');
        $order = $this->makeOrder('Unpaid');

        FailingStatusChangeExtension::$fail = true;
        try {
            $order->Status = 'Processing';
            $order->write();
            $this->fail('The save should fail');
        } catch (\RuntimeException) {
        } finally {
            FailingStatusChangeExtension::$fail = false;
        }

        $this->assertNull($this->findEmail('customer@example.com'));
        $this->assertSame('Unpaid', (string) Order::get()->byID($order->ID)->Status);
    }

    public function testStatusChangeSendsTheEmailAndWritesAStatusLog(): void
    {
        $this->activeRow('Processing');
        $order = $this->makeOrder('Unpaid');

        $order->Status = 'Processing';
        $order->write();

        $this->assertEmailSent('customer@example.com', null, 'Order NL-FIRE-1 — Processing');

        $this->assertTrue(
            OrderStatusLog::get()->filter('OrderID', $order->ID)->exists(),
            'a customer-visible OrderStatusLog is written on send'
        );
    }

    public function testPaidMilestoneDoesNotDoubleSend(): void
    {
        // The seeded Paid row is customer-OFF, so this module sends nothing on Paid (core owns the receipt).
        OrderNotification::singleton()->requireDefaultRecords();
        $order = $this->makeOrder('Unpaid');

        $order->Status = 'Paid';
        $order->write();

        $this->assertNull(
            $this->findEmail('customer@example.com'),
            'no order-notification email is sent on the Paid milestone'
        );
    }

    public function testKillSwitchStopsSending(): void
    {
        $config = SiteConfig::current_site_config();
        $config->OrderNotificationsEnabled = false;
        $config->write();

        $this->activeRow('Processing');
        $order = $this->makeOrder('Unpaid');

        $order->Status = 'Processing';
        $order->write();

        $this->assertNull($this->findEmail('customer@example.com'), 'the global kill-switch suppresses the email');
    }

    public function testInactiveRowDoesNotSend(): void
    {
        $row = $this->activeRow('Processing');
        $row->Active = false;
        $row->write();

        $order = $this->makeOrder('Unpaid');
        $order->Status = 'Processing';
        $order->write();

        $this->assertNull($this->findEmail('customer@example.com'), 'an inactive status row does not send');
    }

    public function testNoRowForStatusDoesNothing(): void
    {
        // Only a Processing row exists; transitioning to Complete must not send.
        $this->activeRow('Processing');
        $order = $this->makeOrder('Unpaid');

        $order->Status = 'Complete';
        $order->write();

        $this->assertNull($this->findEmail('customer@example.com'), 'a status with no configured row sends nothing');
    }
}
