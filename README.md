# SilverShop Order Notifications

Configurable, CMS-editable **per-status order emails** for [SilverShop](https://github.com/silvershop/silvershop-core)
on SilverStripe CMS 6.

Core sends a single order receipt when an order is paid. This module adds the *other* status emails: a small,
editable list where **each order status drives one email** — subject + body with safe tokens, toggled per
status for the customer and/or the shop admin, fired automatically when an order changes status. It optionally
attaches the invoice PDF and surfaces the shipping tracking code.

It **augments** core, it does not replace it:

- it never touches core's `Order.Status` enum, the order processor or the `canCancel()` / `canPay()` logic;
- it fires on the core `onStatusChange($from, $to)` extension hook, **not** by enabling core's `log_status`
  status-email path (which it supersedes);
- it leaves the Paid-state receipt to core — the seeded *Paid* row is customer-OFF, so there is no double send.

## Requirements

- `silverstripe/framework` ^6
- `silverstripe/cms` ^6
- `silvershop/core` ^6.2 (the shared email shell + the `ShopEmailSender` trait live here)

## Installation

```bash
composer require silvershop-suite/order-notifications
```

Then run `dev/build?flush=all`. This seeds one notification row per core order status (eight rows). The
*Processing*, *Sent*, *Complete*, *Admin cancelled* and *Member cancelled* rows email the customer by default;
*Unpaid*, *Paid* and *Cart* are seeded off. Edit everything under **CMS → Order emails**.

A global on/off lives under **Settings → Shop → Send configurable order-status emails**.

## How it works

1. An order changes status (checkout, admin, or code).
2. Core calls the `onStatusChange` hook; this module looks up the **active** `OrderNotification` whose
   `StatusCode` matches the new status.
3. If that row is active and set to notify the customer and/or admin, the sender renders its subject + body
   (token substitution), drops the body into the shared shop-email shell, and sends — in the storefront theme.
4. Every email is stamped with `X-SilverShop-Notification-Key: order.status.<code>` and `X-SilverShop-Order-ID`
   so [`silvershop-suite/notification-log`](https://github.com/silvershop-suite/silvershop-notification-log)
   can record and attribute it. A customer-visible `OrderStatusLog` is written on send.

## Tokens

Subjects and bodies are rendered with a **curated, XSS-safe token map** (not raw SSViewer over a DB string):
token *values* are HTML-escaped, the merchant-authored body HTML is trusted, and there is no template execution.

| Token | Value |
|---|---|
| `{OrderReference}` | The order reference |
| `{OrderStatus}` | The localized status label |
| `{CustomerName}` | The customer's name |
| `{CustomerEmail}` | The customer's email |
| `{Total}` / `{SubTotal}` | Currency-formatted totals |
| `{OrderLink}` | Absolute link to the order (account / checkout) |
| `{OrderDate}` | The date the order was placed |
| `{ShopName}` | The shop / store-profile name |
| `{ItemsTable}` | A rendered order-line summary table |
| `{TrackingCode}` / `{TrackingLink}` | The shipment tracking (shipping-labels) |

## Optional integrations

All are `suggest`-level and guarded — the module works with or without them:

- **silvershop-suite/invoicing** — the `AttachInvoice` option attaches the latest issued invoice PDF.
- **silvershop-suite/shipping-labels** — the `IncludeTracking` option fills `{TrackingCode}` / `{TrackingLink}`.
- **silvershop-suite/notification-log** — captures and attributes every email via the header tags above.
- **silvershop-suite/order-admin** — adds the status pill / quick-change UX and an activity timeline.
- **tractorcow/silverstripe-fluent** — localises the per-status `Title` / `Subject` / `Body` copy.

## Configuration

Override the From address (otherwise the store-profile contact / framework admin email is used):

```yaml
SilverShop\OrderNotifications\Service\OrderNotificationSender:
  from_email: 'shop@example.com'
```

## Credits

Developed by Remy Vaartjes and the SilverShop-Suite Contributors. Licensed under BSD-3-Clause.
