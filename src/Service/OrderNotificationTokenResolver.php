<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Service;

use SilverShop\Model\Order;
use SilverStripe\Control\Director;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\FieldType\DBCurrency;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Builds the curated, XSS-safe token map for an {@link Order} and substitutes it into a merchant-authored
 * subject / body. This is the deliberate alternative to running SSViewer over a DB string (which would
 * execute arbitrary template logic from a CMS field): there is no template execution here, only a fixed
 * whitelist of `{Token}` → value replacements.
 *
 * Escaping contract:
 * - scalar token VALUES are {@link Convert::raw2xml()}-escaped before they go into the HTML body, so a
 *   customer-supplied value (name, email, …) can never inject markup;
 * - the body template itself is trusted CMS-author content and is not escaped;
 * - composite HTML tokens ({ItemsTable}) are pre-rendered by a template (so already SSViewer-escaped) and
 *   injected raw;
 * - the subject is plain text: scalars substituted raw, any HTML token dropped, tags stripped.
 */
class OrderNotificationTokenResolver
{
    use Injectable;

    /**
     * The whitelist of tokens a merchant may use. Shown in the admin ({@see tokenReferenceHtml()}).
     */
    public const TOKENS = [
        '{OrderReference}',
        '{OrderStatus}',
        '{CustomerName}',
        '{CustomerEmail}',
        '{Total}',
        '{SubTotal}',
        '{OrderLink}',
        '{OrderDate}',
        '{ShopName}',
        '{ItemsTable}',
        '{TrackingCode}',
        '{TrackingLink}',
    ];

    /**
     * Composite tokens that resolve to pre-rendered HTML (never valid in a plain-text subject).
     */
    private const HTML_TOKEN_KEYS = ['{ItemsTable}'];

    /**
     * Render a plain-text subject: raw scalar substitution, HTML tokens dropped, tags stripped, line breaks made spaces
     * (a subject is one line; a value with a line break must not start a new header line).
     */
    public function renderSubject(string $template, Order $order): string
    {
        $map = $this->scalarTokens($order);
        foreach (self::HTML_TOKEN_KEYS as $htmlToken) {
            $map[$htmlToken] = '';
        }

        return trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', strip_tags(strtr($template, $map))));
    }

    /**
     * Render the HTML body: scalar values escaped, composite HTML tokens injected raw. The body template is
     * trusted CMS content and is left intact.
     */
    public function renderBody(string $template, Order $order): string
    {
        $map = [];
        foreach ($this->scalarTokens($order) as $token => $value) {
            $map[$token] = Convert::raw2xml($value);
        }
        foreach ($this->htmlTokens($order) as $token => $value) {
            $map[$token] = $value;
        }

        return strtr($template, $map);
    }

    /**
     * The raw (un-escaped) scalar token values for an order.
     *
     * @return array<string, string>
     */
    public function scalarTokens(Order $order): array
    {
        return [
            '{OrderReference}' => (string) $order->getReference(),
            '{OrderStatus}' => $this->statusLabel($order),
            '{CustomerName}' => $this->customerName($order),
            '{CustomerEmail}' => (string) $order->getLatestEmail(),
            '{Total}' => $this->currency($order->Total()),
            '{SubTotal}' => $this->currency($order->SubTotal()),
            '{OrderLink}' => $this->orderLink($order),
            '{OrderDate}' => $this->placed($order),
            '{ShopName}' => $this->shopName(),
            '{TrackingCode}' => $this->trackingCode($order),
            '{TrackingLink}' => $this->trackingUrl($order),
        ];
    }

    /**
     * The shipment tracking number, or empty string when shipping-labels is absent / no label exists.
     */
    public function trackingCode(Order $order): string
    {
        return $this->trackingValue($order, 'getTrackingNumber');
    }

    /**
     * The shipment tracking URL, or empty string when shipping-labels is absent / no label exists.
     */
    public function trackingUrl(Order $order): string
    {
        return $this->trackingValue($order, 'getTrackingUrl');
    }

    /**
     * Composite, pre-rendered HTML tokens (already escaped by their template).
     *
     * @return array<string, string>
     */
    public function htmlTokens(Order $order): array
    {
        return [
            '{ItemsTable}' => $this->renderItemsTable($order),
        ];
    }

    /**
     * An inline `<code>` list of the available tokens, for the admin reference field.
     */
    public static function tokenReferenceHtml(): string
    {
        $codes = array_map(static fn(string $token): string => '<code>' . $token . '</code>', self::TOKENS);

        return implode(' ', $codes);
    }

    private function statusLabel(Order $order): string
    {
        if ($order->hasMethod('getStatusI18N')) {
            return (string) $order->getStatusI18N();
        }

        return (string) $order->Status;
    }

    private function customerName(Order $order): string
    {
        $name = trim((string) $order->FirstName . ' ' . (string) $order->Surname);
        if ($name !== '') {
            return $name;
        }

        $member = $order->Member();
        if ($member && $member->exists()) {
            return trim((string) $member->FirstName . ' ' . (string) $member->Surname);
        }

        return '';
    }

    private function currency(mixed $value): string
    {
        return (string) DBCurrency::create()->setValue($value)->Nice();
    }

    private function orderLink(Order $order): string
    {
        try {
            $link = (string) $order->Link();
        } catch (\Throwable) {
            return '';
        }

        return $link === '' ? '' : (string) Director::absoluteURL($link);
    }

    private function placed(Order $order): string
    {
        $field = $order->dbObject('Placed');

        return $field ? (string) $field->Nice() : '';
    }

    private function shopName(): string
    {
        $config = SiteConfig::current_site_config();
        if ($config->hasMethod('StoreProfileName')) {
            $name = (string) $config->StoreProfileName();
            if ($name !== '') {
                return $name;
            }
        }

        return (string) $config->Title;
    }

    /**
     * Read a guarded shipping-labels tracking accessor off the Order, or empty string when the module (and
     * therefore the method) is absent. Never throws.
     */
    private function trackingValue(Order $order, string $method): string
    {
        if (!$order->hasMethod($method)) {
            return '';
        }

        try {
            $value = $order->{$method}();
        } catch (\Throwable) {
            return '';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    private function renderItemsTable(Order $order): string
    {
        if (!$order->Items()->exists()) {
            return '';
        }

        return (string) $order->renderWith('SilverShop/OrderNotifications/Includes/ItemsTable');
    }
}
