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
 * there is no double send. When a more specific module sends the customer its own email for the order (a pickup order
 * that click-and-collect tells it is ready, see {@link OrderNotification::deferredTo()}), only the admin copy goes.
 *
 * @extends Extension<Order>
 */
class OrderNotificationExtension extends Extension
{
    /**
     * Per order: the status its current save changes to, sent once that save is stored. Silverstripe shares one
     * extension instance between all orders, so this is kept per order object: the save of one order may never send
     * the email of another (one whose save failed, or one saved inside this save).
     *
     * @var \WeakMap<Order, string>|null
     */
    private ?\WeakMap $pendingStatus = null;

    /**
     * A new save starts clean: a status noted by an earlier save of this order that failed is not sent with this one.
     * Runs before core's status transition (Order::onBeforeWrite calls the extensions first).
     */
    public function onBeforeWrite(): void
    {
        $pending = $this->pending();
        unset($pending[$this->getOwner()]);
    }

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
        $pending = $this->pending();
        if ($to === '' || (string) $fromStatus === $to) {
            unset($pending[$this->getOwner()]);
            return;
        }
        $pending[$this->getOwner()] = $to;
    }

    /**
     * The status change is stored: send its email. Soft-dep reads (invoice / tracking) are defensive, and the normal
     * operational order is: issue the invoice / create the label BEFORE advancing to the emailing status.
     */
    public function onAfterWrite(): void
    {
        $pending = $this->pending();
        $owner = $this->getOwner();
        $to = $pending[$owner] ?? null;
        unset($pending[$owner]);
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

        // The customer gets the more specific module's email instead, when one sends it for this order.
        $toCustomer = $notification->deferredTo($order) === null;
        OrderNotificationSender::create()->sendNotification($notification, $order, $toCustomer);
    }

    /**
     * @return \WeakMap<Order, string>
     */
    private function pending(): \WeakMap
    {
        return $this->pendingStatus ??= new \WeakMap();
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
