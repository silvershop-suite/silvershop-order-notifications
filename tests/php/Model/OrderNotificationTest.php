<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Tests\Model;

use SilverShop\Model\Order;
use SilverShop\OrderNotifications\Model\OrderNotification;
use SilverShop\OrderNotifications\Tests\Extension\DeferringTestExtension;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;

/**
 * The seeded defaults, the status lookup and the small helpers on the notification model.
 */
class OrderNotificationTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $required_extensions = [
        Order::class => [DeferringTestExtension::class],
    ];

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

    /**
     * The shipped rules: on Sent, pickup orders go to click-and-collect and orders already out for delivery to
     * delivery-scheduling; on MemberCancelled, a withdrawal goes to the withdrawal module. Without those modules (as
     * here) no rule counts, so a shop without them gets this module's email.
     */
    public function testShippedRulesLeaveTheEmailToTheMoreSpecificModuleOnlyWhenInstalled(): void
    {
        $rules = OrderNotification::config()->get('deferred_to');
        $this->assertSame(
            'SilverShop\\ClickAndCollect\\Extension\\OrderPickupExtension',
            $rules['Sent']['click-and-collect']['extension']
        );
        $this->assertSame('IsPickup', $rules['Sent']['click-and-collect']['method']);
        $this->assertSame(
            'SilverShop\\DeliveryScheduling\\Extension\\OrderSchedulingExtension',
            $rules['Sent']['delivery-scheduling']['extension']
        );
        $this->assertSame('IsOutForDelivery', $rules['Sent']['delivery-scheduling']['method']);
        $this->assertSame(
            'SilverShop\\Withdrawal\\Extension\\OrderWithdrawalExtension',
            $rules['MemberCancelled']['withdrawal']['extension']
        );
        $this->assertSame('HasConfirmedWithdrawal', $rules['MemberCancelled']['withdrawal']['method']);

        $this->reseed();
        $this->assertSame([], OrderNotification::forStatus('Sent')->activeDeferrals());
        $this->assertNull(OrderNotification::forStatus('Sent')->deferredTo(Order::create()));
    }

    /**
     * The texts are in the site's default language, not in that of whoever runs dev/build.
     */
    public function testTheEmailsAreWrittenInTheSitesDefaultLanguage(): void
    {
        i18n::config()->set('default_locale', 'nl_NL');
        $locale = i18n::get_locale();
        i18n::set_locale('en_US');
        try {
            $this->reseed();
            $this->assertSame('nl_NL', OrderNotification::seedLocale());
            $this->assertSame(
                'Bestelling #{OrderReference} is onderweg',
                OrderNotification::forStatus('Sent')->Subject
            );
            $this->assertSame('en_US', i18n::get_locale(), 'the language of the request is left as it was');
        } finally {
            i18n::set_locale($locale);
        }
    }

    public function testSubjectsCarryTheHashLikeTheOtherShopEmails(): void
    {
        $this->reseed();
        foreach (OrderNotification::get() as $row) {
            $this->assertStringContainsString('#{OrderReference}', (string) $row->Subject, (string) $row->StatusCode);
        }
    }

    public function testTheEditFormSaysWhenTheCustomerGetsAnotherEmailInstead(): void
    {
        OrderNotification::config()->set('deferred_to', [
            'Sent' => [
                'click-and-collect' => [
                    'extension' => DeferringTestExtension::class,
                    'method' => 'IsHandledElsewhere',
                ],
            ],
        ]);
        $this->reseed();

        $sent = OrderNotification::forStatus('Sent')->getCMSFields()->dataFieldByName('NotifyCustomer');
        $this->assertStringContainsString(
            'Pickup orders get the "ready to collect" email',
            (string) $sent->getDescription()
        );

        $paid = OrderNotification::forStatus('Paid')->getCMSFields()->dataFieldByName('NotifyCustomer');
        $this->assertStringContainsString('already sends the receipt', (string) $paid->getDescription());

        $processing = OrderNotification::forStatus('Processing')->getCMSFields()->dataFieldByName('NotifyCustomer');
        $this->assertSame('', (string) $processing->getDescription());
    }
}
