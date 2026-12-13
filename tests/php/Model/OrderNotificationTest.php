<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Tests\Model;

use SilverShop\OrderNotifications\Model\OrderNotification;
use SilverStripe\Dev\SapphireTest;

/**
 * The seeded defaults, the status lookup and the small helpers on the notification model.
 */
class OrderNotificationTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function reseed(): void
    {
        OrderNotification::get()->removeAll();
        OrderNotification::singleton()->requireDefaultRecords();
    }

    public function testSeedsOneRowPerCoreStatus(): void
    {
        $this->reseed();

        $this->assertSame(
            count(OrderNotification::CORE_STATUSES),
            OrderNotification::get()->count(),
            'one notification row is seeded per core status'
        );

        foreach (OrderNotification::CORE_STATUSES as $code) {
            $this->assertTrue(
                OrderNotification::get()->filter('StatusCode', $code)->exists(),
                "a row exists for status {$code}"
            );
        }
    }

    public function testSeededDefaultTogglesMatchThePlan(): void
    {
        $this->reseed();

        // Paid, Unpaid and Cart are seeded customer-OFF (Paid is covered by core's receipt).
        foreach (['Paid', 'Unpaid', 'Cart'] as $code) {
            $row = OrderNotification::forStatus($code);
            $this->assertInstanceOf(OrderNotification::class, $row);
            $this->assertFalse((bool) $row->NotifyCustomer, "{$code} does not email the customer by default");
        }

        // The milestones email the customer by default.
        foreach (['Processing', 'Sent', 'Complete', 'AdminCancelled', 'MemberCancelled'] as $code) {
            $row = OrderNotification::forStatus($code);
            $this->assertInstanceOf(OrderNotification::class, $row);
            $this->assertTrue((bool) $row->NotifyCustomer, "{$code} emails the customer by default");
        }

        // Tracking defaults on for the shipped milestone only.
        $this->assertTrue((bool) OrderNotification::forStatus('Sent')->IncludeTracking);
        $this->assertFalse((bool) OrderNotification::forStatus('Processing')->IncludeTracking);
    }

    public function testSeedIsIdempotent(): void
    {
        $this->reseed();
        $firstCount = OrderNotification::get()->count();

        // Running again must not duplicate (table-empty guard).
        OrderNotification::singleton()->requireDefaultRecords();

        $this->assertSame($firstCount, OrderNotification::get()->count(), 'reseeding a seeded table is a no-op');
    }

    public function testForStatusOnlyReturnsActiveRows(): void
    {
        OrderNotification::get()->removeAll();

        $row = OrderNotification::create();
        $row->StatusCode = 'Processing';
        $row->Active = false;
        $row->NotifyCustomer = true;
        $row->write();

        $this->assertNull(OrderNotification::forStatus('Processing'), 'an inactive row is not returned');

        $row->Active = true;
        $row->write();

        $this->assertInstanceOf(OrderNotification::class, OrderNotification::forStatus('Processing'));
    }

    public function testNotificationKeyIsStableAndLowercase(): void
    {
        $row = OrderNotification::create();
        $row->StatusCode = 'Sent';

        $this->assertSame('order.status.sent', $row->notificationKey());
    }

    public function testShouldSendRequiresActiveAndAnAudience(): void
    {
        $row = OrderNotification::create();
        $row->StatusCode = 'Sent';
        $row->Active = true;
        $row->NotifyCustomer = false;
        $row->NotifyAdmin = false;
        $this->assertFalse($row->shouldSend(), 'active but no audience does not send');

        $row->NotifyCustomer = true;
        $this->assertTrue($row->shouldSend());

        $row->Active = false;
        $this->assertFalse($row->shouldSend(), 'inactive never sends');
    }

    /**
     * The body goes into customer mail as HTML: only staff with access to the order emails section may write it, not
     * every CMS user.
     */
    public function testOnlyStaffOfTheOrderEmailsSectionMayEdit(): void
    {
        $row = OrderNotification::create();

        $this->logInWithPermission('CMS_ACCESS_SilverStripe\\CMS\\Controllers\\CMSMain');
        $this->assertFalse($row->canView());
        $this->assertFalse($row->canEdit());
        $this->assertFalse($row->canCreate());
        $this->assertFalse($row->canDelete());

        $this->logInWithPermission('CMS_ACCESS_SilverShop\\OrderNotifications\\Admin\\OrderNotificationAdmin');
        $this->assertTrue($row->canView());
        $this->assertTrue($row->canEdit());
        $this->assertTrue($row->canCreate());
        $this->assertTrue($row->canDelete());
    }
}
