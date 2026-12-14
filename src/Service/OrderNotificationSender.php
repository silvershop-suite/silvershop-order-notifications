<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Service;

use Psr\Log\LoggerInterface;
use SilverShop\Checkout\ShopEmailSender;
use SilverShop\Model\Order;
use SilverShop\Model\OrderStatusLog;
use SilverShop\OrderNotifications\Model\OrderNotification;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\View\SSViewer;

/**
 * Renders and sends the customer / admin email for one {@link OrderNotification} against one {@link Order}.
 *
 * Reuses core 6.2's building blocks instead of inventing new machinery: the {@link ShopEmailSender} trait
 * (From address + display name), the shared {@link OrderEmailHeader}/{@link OrderEmailFooter} shell (via the
 * template), and the frontend theme-stack swap (so the email renders in the storefront theme, not the admin
 * theme). Every email is stamped with the X-SilverShop-Notification-Key / X-SilverShop-Order-ID header tags
 * so silvershop-suite/notification-log records and attributes it.
 *
 * Soft-deps are guarded and degrade to a silent skip: the invoice PDF attaches only when
 * silvershop-suite/invoicing is present and an issued invoice exists; tracking surfaces only when
 * silvershop-suite/shipping-labels is present. Sending never throws — a failure is logged, so it can never
 * break the order write that triggered it.
 */
class OrderNotificationSender
{
    use Injectable;
    use Configurable;
    use ShopEmailSender;

    public const HEADER_KEY = 'X-SilverShop-Notification-Key';
    public const HEADER_ORDER_ID = 'X-SilverShop-Order-ID';
    public const HEADER_LABEL = 'X-SilverShop-Notification-Label';

    private const HTML_TEMPLATE = 'SilverShop/OrderNotifications/Email/OrderNotificationEmail';

    /**
     * Optional explicit From address, read by {@see ShopEmailSender::senderEmail()}. Null = fall back to the
     * store-profile contact / framework admin email.
     */
    private static ?string $from_email = null;

    private static array $dependencies = [
        'Logger' => '%$' . LoggerInterface::class,
    ];

    protected ?LoggerInterface $logger = null;

    public function setLogger(LoggerInterface $logger): static
    {
        $this->logger = $logger;
        return $this;
    }

    /**
     * Send the notification to each enabled audience. Returns true when at least one email went out. Writes a
     * customer-visible {@link OrderStatusLog} once, on a successful send, so the account "order updates", the
     * order-admin timeline and notification-log all see the event. Never throws.
     *
     * @param bool $toCustomer False: leave the customer out (another module sends the customer its own email for this
     *                         order), only the admin copy goes when that is on.
     */
    public function sendNotification(OrderNotification $notification, Order $order, bool $toCustomer = true): bool
    {
        if (!$notification->shouldSend() || !$order->exists()) {
            return false;
        }

        $sentAny = false;
        $sentToCustomer = false;

        // Emails must render in the storefront theme, not the admin theme (mirrors
        // OrderEmailNotifier::sendStatusChange). Swap the stack for the send and always restore it.
        $previousThemes = SSViewer::get_themes();
        SSViewer::set_themes(SSViewer::config()->uninherited('themes'));

        try {
            if ($toCustomer && $notification->NotifyCustomer) {
                $recipient = (string) $order->getLatestEmail();
                if ($recipient !== '' && $this->buildAndSend($notification, $order, $recipient, false)) {
                    $sentAny = true;
                    $sentToCustomer = true;
                }
            }

            if ($notification->NotifyAdmin) {
                $admin = $this->adminEmail();
                if ($admin !== '' && $this->buildAndSend($notification, $order, $admin, true)) {
                    $sentAny = true;
                }
            }
        } finally {
            SSViewer::set_themes($previousThemes);
        }

        if ($sentAny) {
            $this->recordStatusLog($notification, $order, $sentToCustomer);
        }

        return $sentAny;
    }

    /**
     * Build the fully-formed email (templates, data, header tags, optional invoice attachment) for one
     * recipient. Exposed (not private) so the header-stamping / token-rendering is unit-testable without
     * actually sending.
     */
    public function buildEmail(
        OrderNotification $notification,
        Order $order,
        string $recipient,
        bool $isAdminCopy = false
    ): Email {
        $resolver = OrderNotificationTokenResolver::create();
        $subject = $resolver->renderSubject((string) $notification->Subject, $order);
        $bodyHtml = $resolver->renderBody((string) $notification->Body, $order);

        if ($subject === '') {
            $subject = 'Order ' . $order->getReference();
        }

        $data = [
            'Heading' => $subject,
            'Body' => DBHTMLText::create()->setValue($bodyHtml),
            'Order' => $order,
            'IsAdminCopy' => $isAdminCopy,
        ];

        if ($notification->IncludeTracking) {
            $code = $resolver->trackingCode($order);
            if ($code !== '') {
                $data['TrackingCode'] = $code;
                $data['TrackingUrl'] = $resolver->trackingUrl($order);
            }
        }

        $email = Email::create()
            ->setFrom($this->senderEmail(), $this->senderName())
            ->setTo($recipient)
            ->setSubject($subject)
            ->setHTMLTemplate(self::HTML_TEMPLATE)
            ->setPlainTemplate(self::HTML_TEMPLATE . 'Plain')
            ->setData($data);

        $headers = $email->getHeaders();
        $headers->addTextHeader(self::HEADER_KEY, $notification->notificationKey());
        $headers->addTextHeader(self::HEADER_ORDER_ID, (string) $order->ID);
        if ((string) $notification->Title !== '') {
            $headers->addTextHeader(self::HEADER_LABEL, (string) $notification->Title);
        }

        if ($this->shouldAttachInvoice($notification)) {
            $this->attachInvoice($email, $order);
        }

        return $email;
    }

    private function buildAndSend(
        OrderNotification $notification,
        Order $order,
        string $recipient,
        bool $isAdminCopy
    ): bool {
        try {
            $this->buildEmail($notification, $order, $recipient, $isAdminCopy)->send();
            return true;
        } catch (\Throwable $throwable) {
            $this->log('order-notifications: send failed for ' . $notification->notificationKey() . ': '
                . $throwable->getMessage());
            return false;
        }
    }

    /**
     * Whether the row's "Attach the invoice PDF" applies: not when silvershop-suite/invoicing already emails the
     * invoice to the customer when it is issued, or the customer would get the same PDF twice.
     */
    public function shouldAttachInvoice(OrderNotification $notification): bool
    {
        return (bool) $notification->AttachInvoice && !self::invoicingEmailsTheInvoice();
    }

    /**
     * True when silvershop-suite/invoicing emails the invoice to the customer when it is issued (its "Email the
     * invoice to the customer when it is issued" setting).
     */
    public static function invoicingEmailsTheInvoice(): bool
    {
        $config = SiteConfig::current_site_config();

        return $config->hasField('InvoiceEmailOnIssue') && (bool) $config->getField('InvoiceEmailOnIssue');
    }

    /**
     * Attach the latest issued invoice PDF, when silvershop-suite/invoicing is installed and one exists. All
     * access is guarded (method/class existence) and dynamic so the module analyses and runs without invoicing.
     */
    private function attachInvoice(Email $email, Order $order): void
    {
        $method = 'CustomerInvoices';
        if (!$order->hasMethod($method)) {
            return;
        }

        $rendererClass = 'SilverShop\\Invoicing\\PdfRenderer';
        if (!class_exists($rendererClass)) {
            return;
        }

        try {
            $invoices = $order->{$method}();
            if (!$invoices instanceof DataList) {
                return;
            }

            $invoice = $invoices->sort('Created', 'DESC')->first();
            if (!$invoice instanceof DataObject) {
                return;
            }

            $html = (string) $invoice->forTemplate();
            if ($html === '') {
                return;
            }

            $pdf = call_user_func($rendererClass . '::pdf', $html);
            if (!is_string($pdf) || $pdf === '') {
                return;
            }

            $number = $invoice->getField('Number');
            $name = (is_scalar($number) && (string) $number !== '')
                ? (string) $number
                : ('invoice-' . $order->ID);

            $email->addAttachmentFromData($pdf, $name . '.pdf', 'application/pdf');
        } catch (\Throwable $throwable) {
            $this->log('order-notifications: invoice attach skipped: ' . $throwable->getMessage());
        }
    }

    private function recordStatusLog(OrderNotification $notification, Order $order, bool $sentToCustomer): void
    {
        try {
            $log = OrderStatusLog::create();
            $log->Title = _t(
                self::class . '.LOG_TITLE',
                'Notification sent: {label}',
                ['label' => (string) $notification->Title ?: $notification->getStatusLabel()]
            );
            $log->Note = OrderNotificationTokenResolver::create()
                ->renderSubject((string) $notification->Subject, $order);
            $log->OrderID = $order->ID;
            // write() bypasses OrderStatusLog's canCreate=false by design.
            $log->SentToCustomer = $sentToCustomer;
            $log->VisibleToCustomer = true;
            $log->write();
        } catch (\Throwable $throwable) {
            $this->log('order-notifications: status-log write skipped: ' . $throwable->getMessage());
        }
    }

    private function adminEmail(): string
    {
        $admin = Email::config()->get('admin_email');
        if (is_array($admin)) {
            $admin = array_key_first($admin) ?: '';
        }

        return (string) $admin;
    }

    private function log(string $message): void
    {
        if ($this->logger instanceof LoggerInterface) {
            $this->logger->warning($message);
        }
    }
}
