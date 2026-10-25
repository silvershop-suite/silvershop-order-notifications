<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Admin;

use SilverShop\OrderNotifications\Model\OrderNotification;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Forms\GridField\GridFieldConfig;
use Symbiote\GridFieldExtensions\GridFieldOrderableRows;

/**
 * CMS admin for the per-status order-email definitions. One screen, drag-sortable when
 * symbiote/silverstripe-gridfieldextensions is installed (it ships with silvershop/core); otherwise the Sort
 * field on each record keeps the order editable.
 */
class OrderNotificationAdmin extends ModelAdmin
{
    private static string $url_segment = 'order-emails';

    private static string $menu_title = 'Order emails';

    private static string $menu_icon_class = 'font-icon-p-mail';

    private static array $managed_models = [
        OrderNotification::class,
    ];

    protected function getGridFieldConfig(): GridFieldConfig
    {
        $config = parent::getGridFieldConfig();

        if (class_exists(GridFieldOrderableRows::class)) {
            $config->addComponent(GridFieldOrderableRows::create('Sort'));
        }

        return $config;
    }
}
