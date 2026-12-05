# FirmVera for Clientexec

Keeps [FirmVera](https://firmvera.com) up to date with Clientexec through the FirmVera Workspace Billing API.

Built by [K & K Web Services](https://knkws.com) for FirmVera.

## What it sends

| Clientexec | FirmVera |
|---|---|
| Clients (not staff) | Companies, with the client as the main contact |
| Invoices once they are issued (drafts are sent when they are issued) | Issued invoices, in the invoice currency |
| Voided invoices | Cancelled (only when nothing has been paid) |
| Accepted payments, including Mark Paid | Settled payments |
| Refunds and invoices marked refunded | Settled refunds against the invoice's payments |
| Active, suspended and pending-cancellation packages and domains | Services (monthly price) |
| Next bill dates of recurring packages | Renewals |
| New support tickets and orders (optional) | Timeline events |

Sync is one way, from Clientexec to FirmVera.

## Requirements

- Clientexec 7.3 or newer, PHP 8.3 or 8.4 with cURL
- The Clientexec cron running every minute
- A FirmVera workspace with the Billing module
- A FirmVera API key with these permissions: Read billing customer records, Create and update company records, Create and update customer contacts, Import invoices and synchronize their issue or cancellation, Record confirmed payments received outside FirmVera, Record confirmed refunds completed outside FirmVera, Synchronize customer services, Synchronize renewal records, Record customer timeline events

## Install

1. Upload the zip to your Clientexec root folder and extract it. The files go into `plugins/snapin/firmvera` and `plugins/services/firmverasync`.
2. In Clientexec go to Settings, Plugins, Snapins, choose **FirmVera** and turn it on.
3. Go to Settings, Plugins, Automation Services, choose **FirmVera Sync**, make sure it is enabled and click Update Settings. It runs every 2 minutes.
4. Open Billing, FirmVera. Under Settings, enter your workspace address (for example `yourcompany.firmvera.com`) and the API key, choose what to send, and save.
5. Click **Test connection**.
6. Use the buttons under **Send existing data** once to send what you already have. New changes are sent automatically.

## Updating

Upload the new zip and extract it over the old files. Your settings and sync history are kept.

## How it works

- Clientexec has no events a plugin can hook into, so the FirmVera Sync service looks for changes on each run: new clients, profile changes, new and issued invoices, voids, payments, refunds, package changes from Clientexec's event log, new tickets and orders.
- Each run sends up to 25 records, in order: clients, contacts, services, renewals, invoices, payments, refunds, timeline events.
- FirmVera allows 30 writes a minute per key. If it asks the plugin to slow down (HTTP 429), sending pauses for the time FirmVera gives.
- Records that haven't changed are skipped without an API call.
- Every record uses a permanent external ID built from its Clientexec ID, for example `clientexec-client-12` or `clientexec-invoice-1042`.
- If FirmVera already has a matching company or contact (HTTP 409), the item waits under **Needs your attention**. Enter the FirmVera ID to link it, or remove it.
- Failed items are retried with growing delays, up to 8 times, then wait for you to click Retry.
- The API key is stored encrypted (AES-256 with a tamper check).
- The admin page's forms post to `api.php` with a signed staff token that expires after two hours, and the plugin checks the user is still staff before doing anything.

## Things to know

- Use a separate FirmVera API key (connection) for each install.
- FirmVera invoice numbers are unique per workspace. If another billing system also sends invoices to the same workspace, set an invoice number prefix (for example `CE-`).
- A FirmVera refund belongs to one payment, so a refund of an invoice paid in parts is split across its payments.
- FirmVera invoice lines can't be negative. Discount lines are taken off the items. Totals still match.
- FirmVera uses one tax rate per invoice. When only some lines are taxed, the plugin sends the effective rate, which can differ by a cent. The log notes any difference.
- Once an invoice is issued in FirmVera its amounts are fixed, so later line edits are not sent. Payments and refunds still are.
- New invoices and payments are sent from the day the plugin is first opened. Use the backfill buttons for older ones.

## License

MIT. See LICENSE.
