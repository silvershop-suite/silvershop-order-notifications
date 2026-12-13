<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Extension;

use SilverShop\Model\OrderItem;
use SilverStripe\Core\Extension;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;

/**
 * Applied to {@link OrderItem}. The details of a line for the {ItemsTable} of a status email, below its title and size
 * or colour: what the customer typed (silvershop-suite/personalisation). Other modules add theirs (a bundle's contents,
 * a measure) through `updateOrderNotificationLineDetails(array &$details)`.
 *
 * @extends Extension<OrderItem>
 */
class OrderItemNotificationExtension extends Extension
{
    /**
     * @return ArrayList<ArrayData> one `Text` per detail, printed escaped
     */
    public function OrderNotificationLineDetails(): ArrayList
    {
        $item = $this->getOwner();
        $details = [];
        if ($item->hasMethod('PersonalisationSummary')) {
            foreach ($item->PersonalisationSummary() as $entry) {
                $value = (string) $entry->Value;
                if ($value !== '') {
                    $details[] = $entry->Label . ': ' . ($entry->Type === 'Text' ? '“' . $value . '”' : $value);
                }
            }
        }
        $item->extend('updateOrderNotificationLineDetails', $details);

        return ArrayList::create(array_map(
            static fn (string $text): ArrayData => ArrayData::create(['Text' => $text]),
            array_values(array_filter(array_map('strval', $details), static fn (string $text): bool => $text !== ''))
        ));
    }
}
