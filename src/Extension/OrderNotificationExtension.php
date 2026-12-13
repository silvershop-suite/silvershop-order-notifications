<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Extension;

use SilverShop\Model\Order;
use SilverShop\OrderNotifications\Model\OrderNotification;
use SilverShop\OrderNotifications\Service\OrderNotificationSender;
use SilverStripe\Core\Extension;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Applied to {@link Order}. Sends the configurable status email after a status change is saved: the core
 * `onStatusChange($from,$to)` hook ({@link Order::statusTransition()}) runs inside the save, before anything is stored,
 * so it only notes the new status, and `onAfterWrite` sends. A save that fails sends nothing. NOT by enabling core's
 * `log_status` path — which emails on every logged change with a fixed template. This module supersedes that: it looks
 * up the active {@link OrderNotification} for the target status and, if one is configured to send, hands it to the
 * sender.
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
     * The status this save changes to, sent after the save. Null: nothing to send.
     */
    private ?string $pendingStatus = null;

    /**
     * Note an order status transition. Runs inside Order::onBeforeWrite, before the order is stored: sending here would
     * email the customer about a status that a failing save never stores (and put a slow mail server inside the save).
     *
     * @param string $fromStatus
     * @param string $toStatus
     */
    public function onStatusChange($fromStatus, $toStatus): void
    {
        $to = (string) $toStatus;
        $this->pendingStatus = ($to === '' || (string) $fromStatus === $to) ? null : $to;
    }

    /**
     * The status change is stored: send its email. Soft-dep reads (invoice / tracking) are defensive, and the normal
     * operational order is: issue the invoice / create the label BEFORE advancing to the emailing status.
     */
    public function onAfterWrite(): void
    {
        $to = $this->pendingStatus;
        $this->pendingStatus = null;
        if ($to === null) {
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
