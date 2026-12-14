<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Model;

use SilverShop\Model\Order;
use SilverShop\OrderNotifications\Admin\OrderNotificationAdmin;
use SilverShop\OrderNotifications\Service\OrderNotificationTokenResolver;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\i18n\i18n;
use SilverStripe\Security\Permission;

/**
 * One editable "when the order enters this status, send this email" definition, keyed by the core
 * {@link Order}::$Status value ({@link $StatusCode}). This is an AUGMENT layer: it never changes core's
 * status enum, processor or canX() logic — it only decides whether, and with what copy, a customer / admin
 * email goes out when an order transitions into the given status (see {@link OrderNotificationExtension}).
 *
 * v1 seeds exactly one row per core status (see {@link requireDefaultRecords()}); the subject + body are
 * rendered with a safe whitelist token-map ({@link OrderNotificationTokenResolver}), not raw SSViewer. The
 * genuinely-new custom statuses (Magento-style state-vs-status mapping) are a v2 concern.
 *
 * Managed under CMS → Order emails ({@link \SilverShop\OrderNotifications\Admin\OrderNotificationAdmin}).
 *
 * @property string $StatusCode
 * @property string $Title
 * @property bool $NotifyCustomer
 * @property bool $NotifyAdmin
 * @property string $Subject
 * @property string $Body
 * @property bool $AttachInvoice
 * @property bool $IncludeTracking
 * @property bool $Active
 * @property int $Sort
 */
class OrderNotification extends DataObject
{
    /**
     * The eight core Order.Status values. v1 maps one notification row onto each of these.
     */
    public const CORE_STATUSES = [
        'Unpaid',
        'Paid',
        'Processing',
        'Sent',
        'Complete',
        'AdminCancelled',
        'MemberCancelled',
        'Cart',
    ];

    /**
     * Statuses whose customer email is ON out of the box. Paid is intentionally OFF — core already sends the
     * receipt on payment, so emailing here would double up. Unpaid and Cart are not customer-facing milestones.
     */
    private const DEFAULT_NOTIFY_CUSTOMER = [
        'Processing',
        'Sent',
        'Complete',
        'AdminCancelled',
        'MemberCancelled',
    ];

    private static string $table_name = 'SilverShop_OrderNotification';

    /**
     * Per status, the more specific modules that send the customer their own email for some orders, so this module's
     * customer email is left out for those orders (the admin copy still goes):
     * `StatusCode => [name => ['extension' => <extension class on Order>, 'method' => <Order method>]]`. A rule counts
     * only when that extension is on Order (the module is installed) and the method returns true for the order. The
     * defaults are in _config/order-notifications.yml; set a rule to false to send this module's email as well.
     *
     * @var array<string, array<string, array{extension: string, method: string}|false>>
     */
    private static array $deferred_to = [];

    private static array $db = [
        'StatusCode' => 'Varchar(50)',
        'Title' => 'Varchar(100)',
        'NotifyCustomer' => 'Boolean',
        'NotifyAdmin' => 'Boolean',
        'Subject' => 'Varchar(255)',
        'Body' => 'HTMLText',
        'AttachInvoice' => 'Boolean',
        'IncludeTracking' => 'Boolean',
        'Active' => 'Boolean(1)',
        'Sort' => 'Int',
    ];

    private static array $indexes = [
        'StatusCode' => true,
    ];

    private static string $default_sort = '"Sort" ASC, "ID" ASC';

    private static array $searchable_fields = ['Title', 'StatusCode', 'Active'];

    /**
     * The active notification definition for a core status value, or null when none is configured / active.
     * Picks the lowest-sorted active row so a (v2) duplicate never sends twice.
     */
    public static function forStatus(string $statusCode): ?OrderNotification
    {
        if ($statusCode === '') {
            return null;
        }

        /** @var OrderNotification|null $row */
        $row = static::get()
            ->filter(['StatusCode' => $statusCode, 'Active' => true])
            ->sort('Sort', 'ASC')
            ->first();

        return $row;
    }

    /**
     * The stable notification key for this row, e.g. "order.status.sent". Shared by the X-SilverShop-*
     * header tag (notification-log) and any future preview-gallery / resend, so one email has one id.
     */
    public function notificationKey(): string
    {
        return 'order.status.' . strtolower((string) $this->StatusCode);
    }

    /**
     * The rules of {@link $deferred_to} for this row's status whose module is installed: `name => rule`.
     *
     * @return array<string, array{extension: string, method: string}>
     */
    public function activeDeferrals(): array
    {
        $byStatus = static::config()->get('deferred_to');
        $rules = is_array($byStatus) ? ($byStatus[(string) $this->StatusCode] ?? []) : [];
        $active = [];
        foreach (is_array($rules) ? $rules : [] as $name => $rule) {
            $extension = is_array($rule) ? (string) ($rule['extension'] ?? '') : '';
            $method = is_array($rule) ? (string) ($rule['method'] ?? '') : '';
            if ($extension !== '' && $method !== '' && class_exists($extension) && Order::has_extension($extension)) {
                $active[(string) $name] = ['extension' => $extension, 'method' => $method];
            }
        }

        return $active;
    }

    /**
     * The more specific module that sends the customer its own email for this order and status (the name of its rule
     * in {@link $deferred_to}), or null: then this row's customer email goes.
     */
    public function deferredTo(Order $order): ?string
    {
        foreach ($this->activeDeferrals() as $name => $rule) {
            if ($order->hasMethod($rule['method']) && $order->{$rule['method']}()) {
                return $name;
            }
        }

        return null;
    }

    /**
     * True when this row would send to at least one audience if its status fired right now.
     */
    public function shouldSend(): bool
    {
        return (bool) $this->Active && ((bool) $this->NotifyCustomer || (bool) $this->NotifyAdmin);
    }

    /**
     * Localised label for the mapped core status (falls back to the raw code for a v2 custom status).
     */
    public function getStatusLabel(): string
    {
        $options = self::coreStatusOptions();

        return (string) ($options[$this->StatusCode] ?? $this->StatusCode);
    }

    /**
     * Human audience summary for the admin list column.
     */
    public function getAudienceSummary(): string
    {
        $parts = [];
        if ($this->NotifyCustomer) {
            $parts[] = _t(self::class . '.audience_customer', 'Customer');
        }
        if ($this->NotifyAdmin) {
            $parts[] = _t(self::class . '.audience_admin', 'Admin');
        }
        if ($parts === []) {
            return _t(self::class . '.audience_none', '—');
        }

        return implode(' + ', $parts);
    }

    public function getStatusSummary(): string
    {
        return $this->Active
            ? _t(self::class . '.status_active', 'Active')
            : _t(self::class . '.status_inactive', 'Inactive');
    }

    /**
     * The `code => localised label` map of the core statuses, used for the StatusCode dropdown and labels.
     * Prefers core's own option list (localised) and falls back to the raw codes if core is unavailable.
     *
     * @return array<string, string>
     */
    public static function coreStatusOptions(): array
    {
        /** @var array<string, string> $options */
        $options = Order::get_order_status_options();
        if ($options !== []) {
            return $options;
        }

        return array_combine(self::CORE_STATUSES, self::CORE_STATUSES);
    }

    public function fieldLabels($includerelations = true): array
    {
        $labels = parent::fieldLabels($includerelations);
        $labels['StatusCode'] = _t(self::class . '.db_StatusCode', 'Order status');
        $labels['Title'] = _t(self::class . '.db_Title', 'Label');
        $labels['NotifyCustomer'] = _t(self::class . '.db_NotifyCustomer', 'Email the customer');
        $labels['NotifyAdmin'] = _t(self::class . '.db_NotifyAdmin', 'Email the admin');
        $labels['Subject'] = _t(self::class . '.db_Subject', 'Email subject');
        $labels['Body'] = _t(self::class . '.db_Body', 'Email body');
        $labels['AttachInvoice'] = _t(self::class . '.db_AttachInvoice', 'Attach the invoice PDF');
        $labels['IncludeTracking'] = _t(self::class . '.db_IncludeTracking', 'Include the shipping tracking');
        $labels['Active'] = _t(self::class . '.db_Active', 'Active');
        $labels['Sort'] = _t(self::class . '.db_Sort', 'Sort');

        return $labels;
    }

    public function summaryFields(): array
    {
        return [
            'Title' => _t(self::class . '.col_Title', 'Label'),
            'StatusLabel' => _t(self::class . '.col_Status', 'Order status'),
            'AudienceSummary' => _t(self::class . '.col_Audience', 'Sends to'),
            'StatusSummary' => _t(self::class . '.col_Active', 'Active'),
        ];
    }

    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();

        // Drag-sort (when gridfieldextensions is present) owns the order; otherwise keep the Sort field.
        if (class_exists(\Symbiote\GridFieldExtensions\GridFieldOrderableRows::class)) {
            $fields->removeByName('Sort');
        }

        // StatusCode is the core status this row drives. On an existing (seeded) row it is fixed — show it
        // read-only; on a new row offer the core statuses so a v2 row can be mapped. Never shown as a raw code.
        if ($this->isInDB()) {
            $fields->replaceField(
                'StatusCode',
                ReadonlyField::create('StatusCodeLabel', $this->fieldLabel('StatusCode'), $this->getStatusLabel())
            );
        } else {
            $fields->replaceField(
                'StatusCode',
                DropdownField::create('StatusCode', $this->fieldLabel('StatusCode'), self::coreStatusOptions())
                    ->setEmptyString(_t(self::class . '.ChooseStatus', '(choose a status)'))
                    ->setDescription(_t(
                        self::class . '.StatusCodeDesc',
                        'The order status that triggers this email when an order enters it.'
                    ))
            );
        }

        // Say when the customer gets another email for this status instead, so a merchant sees why one does not go.
        $notes = [];
        if ($this->StatusCode === 'Paid') {
            $notes[] = _t(
                self::class . '.PaidReceiptNote',
                'The shop already sends the receipt when an order is paid. Switching this on sends the customer a'
                . ' second email.'
            );
        }
        foreach (array_keys($this->activeDeferrals()) as $name) {
            $notes[] = self::deferralNote($name);
        }
        if ($notes !== []) {
            $fields->dataFieldByName('NotifyCustomer')?->setDescription(implode(' ', $notes));
        }

        $fields->dataFieldByName('Subject')
            ?->setDescription(_t(self::class . '.SubjectDesc', 'Plain text. Tokens below are substituted.'));

        $fields->dataFieldByName('Body')
            ?->setDescription(_t(
                self::class . '.BodyDesc',
                'The email body, dropped into the shared shop-email shell. Tokens below are substituted; token'
                . ' values are escaped automatically.'
            ));

        $fields->dataFieldByName('AttachInvoice')
            ?->setDescription(_t(
                self::class . '.AttachInvoiceDesc',
                'Attaches the latest issued invoice PDF when silvershop-suite/invoicing is installed and one exists.'
                . ' Left out when invoicing already emails the invoice to the customer, and silently skipped'
                . ' otherwise.'
            ));

        $fields->dataFieldByName('IncludeTracking')
            ?->setDescription(_t(
                self::class . '.IncludeTrackingDesc',
                'Surfaces the shipment tracking code / link when silvershop-suite/shipping-labels is installed'
                . ' and a label exists. Silently skipped otherwise.'
            ));

        // Inline reference of the tokens a merchant may use in the subject / body.
        $fields->insertAfter(
            'Body',
            LiteralField::create(
                'TokenReference',
                '<div class="message notice"><p><strong>'
                . _t(self::class . '.TokensTitle', 'Available tokens')
                . '</strong></p><p>' . OrderNotificationTokenResolver::tokenReferenceHtml() . '</p></div>'
            )
        );

        return $fields;
    }

    public function requireDefaultRecords(): void
    {
        parent::requireDefaultRecords();

        // Table-empty guard: only seed when there are no rows at all (mirrors the suite's seeders).
        if (static::get()->exists()) {
            return;
        }

        // Written in the site's own default language, not in that of whoever runs dev/build (the command line's, or a
        // visitor's language picked by Fluent).
        i18n::with_locale(self::seedLocale(), static function (): void {
            $sort = 0;
            foreach (self::CORE_STATUSES as $code) {
                $notifyCustomer = in_array($code, self::DEFAULT_NOTIFY_CUSTOMER, true);

                $row = self::create();
                $row->StatusCode = $code;
                $row->Title = _t(self::class . '.seed_' . $code . '_title', self::defaultTitle($code));
                $row->Subject = _t(self::class . '.seed_' . $code . '_subject', self::defaultSubject($code));
                $row->Body = _t(self::class . '.seed_' . $code . '_body', self::defaultBody($code));
                $row->NotifyCustomer = $notifyCustomer;
                $row->NotifyAdmin = false;
                $row->AttachInvoice = false;
                // Default the tracking surfacing on for the "Sent" (shipped) milestone.
                $row->IncludeTracking = $code === 'Sent';
                $row->Active = true;
                $row->Sort = ++$sort;
                $row->write();
            }
        });

        DB::alteration_message('Seeded ' . count(self::CORE_STATUSES) . ' order-status notifications', 'created');
    }

    /**
     * The language the default emails are written in: the site's default language, that is Fluent's default locale when
     * Fluent is installed, else `i18n.default_locale`.
     */
    public static function seedLocale(): string
    {
        $fluentLocale = 'TractorCow\\Fluent\\Model\\Locale';
        if (class_exists($fluentLocale)) {
            try {
                $default = call_user_func([$fluentLocale, 'getDefault']);
                $code = $default instanceof DataObject ? $default->getField('Locale') : null;
                if (is_string($code) && $code !== '') {
                    return $code;
                }
            } catch (\Throwable) {
                // No locales yet: fall back to the site's i18n default.
            }
        }

        $locale = i18n::config()->get('default_locale');

        return is_string($locale) && $locale !== '' ? $locale : i18n::get_locale();
    }

    /**
     * What a merchant reads under "Email the customer" for a rule of {@link $deferred_to}.
     */
    private static function deferralNote(string $name): string
    {
        return match ($name) {
            'click-and-collect' => _t(
                self::class . '.DeferredToClickAndCollect',
                'Pickup orders get the "ready to collect" email instead, with the pickup place.'
            ),
            'delivery-scheduling' => _t(
                self::class . '.DeferredToDeliveryScheduling',
                'An order already marked out for delivery has had the "out for delivery" email with its delivery time,'
                . ' so it does not get this one. Mark orders out for delivery before setting them to Sent, or the'
                . ' customer gets both.'
            ),
            'withdrawal' => _t(
                self::class . '.DeferredToWithdrawal',
                'After a withdrawal on the order page the customer gets the confirmation of the withdrawal instead.'
            ),
            default => _t(
                self::class . '.DeferredToOther',
                'Some orders get the email of {module} instead.',
                ['module' => $name]
            ),
        };
    }

    private static function defaultTitle(string $code): string
    {
        return match ($code) {
            'Unpaid' => 'Awaiting payment',
            'Paid' => 'Payment received',
            'Processing' => 'Order processing',
            'Sent' => 'Order shipped',
            'Complete' => 'Order complete',
            'AdminCancelled' => 'Order cancelled (by the shop)',
            'MemberCancelled' => 'Order cancelled (by the customer)',
            'Cart' => 'Cart',
            default => $code,
        };
    }

    private static function defaultSubject(string $code): string
    {
        return match ($code) {
            'Unpaid' => 'Your order #{OrderReference} — awaiting payment',
            'Paid' => 'Your order #{OrderReference} — payment received',
            'Processing' => 'Your order #{OrderReference} is being processed',
            'Sent' => 'Your order #{OrderReference} is on its way',
            'Complete' => 'Your order #{OrderReference} is complete',
            'AdminCancelled', 'MemberCancelled' => 'Your order #{OrderReference} has been cancelled',
            'Cart' => 'Your cart #{OrderReference}',
            default => 'Your order #{OrderReference}',
        };
    }

    private static function defaultBody(string $code): string
    {
        $intro = match ($code) {
            'Unpaid' => 'We have received your order and are waiting for payment to be completed.',
            'Paid' => 'Thank you — we have received your payment.',
            'Processing' => 'Good news: we are now preparing your order.',
            'Sent' => 'Your order is on its way.',
            'Complete' => 'Your order is complete. Thank you for shopping with us.',
            'AdminCancelled', 'MemberCancelled' => 'Your order has been cancelled. If you have any questions, '
                . 'just reply to this email.',
            default => 'There is an update on your order.',
        };

        return '<p>Hello {CustomerName},</p>'
            . '<p>' . $intro . '</p>'
            . '<p>Order <strong>{OrderReference}</strong> — status: <strong>{OrderStatus}</strong>.</p>'
            . '<p>Kind regards,<br />{ShopName}</p>';
    }

    /**
     * Only staff with access to the order emails section: the body goes into customer mail as HTML, so not every CMS
     * user may write it.
     */
    public function canView($member = null)
    {
        return self::canManage($member);
    }

    public function canEdit($member = null)
    {
        return self::canManage($member);
    }

    public function canCreate($member = null, $context = [])
    {
        return self::canManage($member);
    }

    public function canDelete($member = null)
    {
        return self::canManage($member);
    }

    private static function canManage($member = null): bool
    {
        return Permission::check('CMS_ACCESS_' . OrderNotificationAdmin::class, 'any', $member);
    }
}
