<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Extension;

use SilverShop\Model\Order;
use SilverShop\OrderNotifications\Model\OrderNotification;
use SilverShop\OrderNotifications\Service\OrderNotificationSender;
use SilverStripe\Core\Extension;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Applied to {@link Order}. Fires the configurable status email on the core `onStatusChange($from,$to)`
 * extension hook ({@link Order::statusTransition()}), NOT by enabling core's `log_status` path — which emails
 * on every logged change with a fixed template. This module supersedes that: it looks up the active
 * {@link OrderNotification} for the target status and, if one is configured to send, hands it to the sender.
 *
 * It never touches `log_status`, and it deliberately leaves the Paid-state receipt to core
 * ({@link \SilverShop\Checkout\OrderEmailNotifier::sendReceipt()}) — the seeded Paid row is customer-OFF, so
 * there is no double send.
 *
 * @extends Extension<Order>
 */
class OrderNotificationExtension extends Extension
{
    /**
     * React to an order status transition. Runs inside Order::onBeforeWrite (the order is already in the DB
     * and its Status is the new value), so soft-dep reads (invoice / tracking) are defensive and the normal
     * operational order is: issue the invoice / create the label BEFORE advancing to the emailing status.
     *
     * @param string $fromStatus
     * @param string $toStatus
     */
    public function onStatusChange($fromStatus, $toStatus): void
    {
        $to = (string) $toStatus;
        if ($to === '' || (string) $fromStatus === $to) {
            return;
        }

        if (!$this->notificationsEnabled()) {
            return;
        }

        $notification = OrderNotification::forStatus($to);
        if (!$notification instanceof OrderNotification || !$notification->shouldSend()) {
            return;
        }

        $order = $this->getOwner();
        if (!$order instanceof Order) {
            return;
        }

        OrderNotificationSender::create()->sendNotification($notification, $order);
    }

    /**
     * The SiteConfig global kill-switch. Enabled by default (the field defaults to on); when this module's
     * SiteConfig extension is not applied for some reason, default to enabled.
     */
    private function notificationsEnabled(): bool
    {
        $config = SiteConfig::current_site_config();
        if ($config->hasExtension(OrderNotificationsSiteConfigExtension::class)) {
            return (bool) $config->getField('OrderNotificationsEnabled');
        }

        return true;
    }
}
