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
- it leaves the Paid-state receipt to core — the seeded *Paid* row is customer-OFF, so there is no double send;
- when a more specific module sends the customer its own email for an order (the pickup place, the delivery time, a
  withdrawal), that email wins and this module's customer email is left out for that order. See
  [Who sends which email](#who-sends-which-email).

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

The texts are written in the site's default language: Fluent's default locale when Fluent is installed, else
`i18n.default_locale` (so set that before the first `dev/build`). Subjects read "Your order #ORD-…", like the other
shop emails.

A global on/off lives under **Settings → Shop → Send configurable order-status emails**.

## How it works

1. An order changes status (checkout, admin, or code).
2. Core calls the `onStatusChange` hook; this module looks up the **active** `OrderNotification` whose
   `StatusCode` matches the new status.
3. If that row is active and set to notify the customer and/or admin, the sender renders its subject + body
   (token substitution), drops the body into the shared shop-email shell, and sends — in the storefront theme. This
   happens once the order is saved: a save that fails sends nothing. The customer is left out when a more specific
   module emails them for this order and status (see below); the admin copy still goes.
4. Every email is stamped with `X-SilverShop-Notification-Key: order.status.<code>` and `X-SilverShop-Order-ID`
   so [`silvershop-suite/notification-log`](https://github.com/silvershop-suite/silvershop-notification-log)
   can record and attribute it. A customer-visible `OrderStatusLog` is written on send.

## Who sends which email

One email per moment. With the default rows and the suite's other modules installed, the customer gets:

| Moment | Email | Sent by |
|---|---|---|
| Order placed | Order confirmation (when switched on) | core, or `silvershop-suite/order-confirmation` |
| Order with a delivery time is certain (paid, or payment arranged) | "Your order is scheduled" | `silvershop-suite/delivery-scheduling` |
| **Paid** | Receipt | core, or order-confirmation ("payment received"). This module's *Paid* row is off. |
| Invoice issued | The invoice PDF (when "Email the invoice" is on) | `silvershop-suite/invoicing` |
| **Processing** | "Your order is being processed" | this module |
| Ready for pickup (Pickup tab) | "Your order is ready to collect", with the pickup place | `silvershop-suite/click-and-collect` |
| Out for delivery (Scheduling tab) | "Your order is on its way", with the delivery time | delivery-scheduling |
| **Sent** | "Your order is on its way" (+ tracking) | this module, except: a **pickup order** (click-and-collect's "ready to collect" email) and an **order already marked out for delivery** (it had delivery-scheduling's "out for delivery" email: mark orders out for delivery before setting them to Sent, or the customer gets both) |
| **Complete** | "Your order is complete" | this module |
| **Cancelled by the shop** | "Your order has been cancelled" | this module (+ a credit memo from invoicing for an unpaid invoiced order, when invoices are emailed) |
| **Cancelled by the customer** | "Your order has been cancelled" | this module, except after a **withdrawal** on the order page (`cancel_order_on_withdrawal`): the customer has `silvershop-suite/withdrawal`'s confirmation |
| Unpaid, Cart | nothing (rows off) | |

Each exception counts only when that module is installed: a shop without click-and-collect or delivery-scheduling gets
this module's *Sent* email for every order. The row's edit form says which exceptions apply, under "Email the customer".
The rules are config, per status (`deferred_to`); to send this module's email as well, set a rule to false:

```yaml
---
Name: app-order-notifications
After: '#silvershop-order-notifications'
---
SilverShop\OrderNotifications\Model\OrderNotification:
  deferred_to:
    Sent:
      delivery-scheduling: false
```

A rule of your own names an extension on `Order` and a method of it that returns true for the orders it emails itself:
`deferred_to: { Sent: { my-module: { extension: 'My\Extension\OrderExtension', method: 'IsMine' } } }`.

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

- **silvershop-suite/invoicing** — the `AttachInvoice` option attaches the latest issued invoice PDF. It is left out
  when invoicing already emails the invoice ("Email the invoice to the customer when it is issued"), so the customer
  never gets the same PDF twice.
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
