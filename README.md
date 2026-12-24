<p align="center">
  <a href="https://checkoutchief.com/"><img src=".wordpress-org/banner-772x250.png" alt="CheckoutChief: AI connector for WooCommerce" width="772"></a>
</p>

<h1 align="center">CheckoutChief</h1>

<p align="center">
  <strong>Run your WooCommerce store from Claude, ChatGPT and other AI apps.<br>Every change waits for your approval, and you can undo it.</strong>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/WordPress-6.9%2B-21759b?logo=wordpress&logoColor=white" alt="WordPress 6.9 or newer">
  <img src="https://img.shields.io/badge/WooCommerce-required-7f54b3?logo=woocommerce&logoColor=white" alt="Requires WooCommerce">
  <img src="https://img.shields.io/badge/PHP-8.1%2B-777bb4?logo=php&logoColor=white" alt="PHP 8.1 or newer">
  <img src="https://img.shields.io/badge/MCP-server-4e4bf8" alt="MCP server">
  <img src="https://img.shields.io/badge/license-GPLv2%20or%20later-blue" alt="License: GPLv2 or later">
</p>

<p align="center">
  <a href="https://wordpress.org/plugins/checkoutchief/">WordPress.org</a> ·
  <a href="https://checkoutchief.com/">Website</a> ·
  <a href="https://checkoutchief.com/docs/getting-started/">Getting started</a> ·
  <a href="https://checkoutchief.com/docs/">Docs</a> ·
  <a href="https://github.com/blocklayouts/checkoutchief/issues">Report an issue</a>
</p>

---

CheckoutChief turns your WooCommerce store into an MCP (Model Context Protocol) server. Ask about sales, stock, orders and customers in plain language, and let the AI prepare changes that you approve with one click.

It is built for store owners who want AI help without giving up control.

## Features

- **One-click connect.** Paste one address into your AI app, sign in to your store and approve. A full OAuth 2.1 sign-in, so there are no API keys or application passwords to copy.
- **You approve every change.** The AI shows the old and new value and waits. You approve on an approval page on your own site, signed in to WordPress, so no AI app can approve for you.
- **Activity log and undo.** Every request is logged: what was read, what changed, which app asked and who approved it. Product and order status changes undo in one click.
- **Private by default.** Customer emails and phone numbers are masked. Only name, city and country are shared unless you choose otherwise.
- **Read-only mode.** Block every change during a sale, an audit or while you try things out.
- **Built for real hosting.** A connection check finds hidden sign-in headers, blocked addresses, caching and missing https, and tells you how to fix each one.
- **Runs inside WordPress.** No servers in the middle. Your AI app talks straight to your store, and nothing is sent to us.

## How it works

1. **Copy your connector address** from **CheckoutChief → Overview**:
   ```
   https://yourstore.com/wp-json/checkoutchief/v1/mcp
   ```
2. **Add it to your AI app** as a custom connector (also called an MCP server), then sign in to your store.
3. **Choose what the app may do:** read only, or read and change. Then ask away.

```text
You:     Put the Classic Tee on sale for $41.
Claude:  Here's the change. Approve it on your site to apply.
         ┌────────────────────────────────────────────┐
         │ Approve this change?                       │
         │ Sale price   —  →  $41.00                  │
         │ [ Approve on your site ]  [ Deny ]         │
         └────────────────────────────────────────────┘
```

## Works with

| App | How it connects |
| --- | --- |
| Claude (web, desktop and mobile) | Settings → Connectors → Add custom connector |
| ChatGPT | Settings → Connectors → Create (developer mode may be needed) |
| Claude Code | `claude mcp add --transport http checkoutchief <your address>` |
| Cursor, VS Code | Add a remote (HTTP) MCP server |
| Any MCP app | Any client that supports remote MCP servers with OAuth |

Step-by-step guides for each app are in the [docs](https://checkoutchief.com/docs/).

## Tools

| Read | Change, with your approval |
| --- | --- |
| Search products, product details | Update a product: name, price, sale price, stock, status |
| Low stock report | Change an order's status |
| Search orders, order details | Add an order note |
| Search customers | |
| Sales summary for a period | |

Reading is always allowed for a connected app. Changes only work for apps you allowed to make changes, and only after you approve each one. Order status changes never email your customers unless you ask for it.

## Requirements

- WordPress 6.9 or newer
- WooCommerce (HPOS and the classic order storage are both supported)
- PHP 8.1 or newer
- A public https address for web AI apps like Claude.ai and ChatGPT (local sites need a tunnel)

## Installation

1. Install and activate WooCommerce.
2. In WordPress, go to **Plugins → Add New**, search for **CheckoutChief**, then install and activate it. You can also download it from [WordPress.org](https://wordpress.org/plugins/checkoutchief/).
3. Open **CheckoutChief → Overview**.
4. Follow [Getting started](https://checkoutchief.com/docs/getting-started/) to connect your first AI app.

If an app cannot connect, run **CheckoutChief → Overview → Connection check** first.

## Privacy

CheckoutChief stores, in your WordPress database: the AI apps you connected, hashed access tokens, approval requests and the activity log (kept 90 days by default). It sends nothing to the plugin authors or any third party. What you ask through an AI app is processed by that app's provider under their terms. More in [Privacy and data](https://checkoutchief.com/docs/privacy-and-data/).

Deleting the plugin removes everything it stored.

## Contributing

Bug reports and ideas are welcome in [issues](https://github.com/blocklayouts/checkoutchief/issues). Please include your WordPress, WooCommerce and PHP versions and the result of the connection check.

Found a security problem? Please report it privately with **Security → Report a vulnerability**, not in a public issue.

## Releasing

1. Set the new version in `checkoutchief.php` (header and `CHECKOUTCHIEF_VERSION`) and in `readme.txt` (**Stable tag** and changelog), then push to `main`.
2. Publish a GitHub release whose tag is that version, for example `1.1.0`. The [deploy workflow](.github/workflows/deploy.yml) sends it to WordPress.org and attaches the zip to the release.

To update only the readme or the images in `.wordpress-org`, run **Actions → Update WordPress.org readme and assets**.

## License

[GPLv2 or later](https://www.gnu.org/licenses/gpl-2.0.html). Made by [BlockLayouts](https://blocklayouts.com/).
