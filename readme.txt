=== CheckoutChief – AI Connector for WooCommerce ===
Contributors: blocklayouts, qarayahya
Tags: woocommerce, ai, mcp, claude, chatgpt
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Requires Plugins: woocommerce
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run your WooCommerce store from Claude, ChatGPT and other AI apps. Every change waits for your approval, and you can undo it.

== Description ==

CheckoutChief connects your WooCommerce store to AI apps such as Claude and ChatGPT. Ask about sales, stock, orders and customers in plain language, and let the AI prepare changes that you approve with one click.

It is built for store owners who want AI help without giving up control.

= One-click connect =

Paste one address into your AI app, sign in to your store and approve. CheckoutChief is a complete MCP (Model Context Protocol) server with OAuth 2.1 sign-in, so there are no API keys or application passwords to copy. It works with Claude (web, desktop and mobile), ChatGPT, Claude Code, Cursor and other MCP clients.

= You approve every change =

The AI can never change your store on its own. When it wants to edit a product or an order, you see exactly what will change, from the old value to the new one, and approve or deny:

* You approve on an approval page on your own site, signed in to WordPress, so no AI app can approve for you.
* In AI apps that support interactive cards, an approval card shows the changes right in the chat. Its Approve button opens that page, and you can deny from the chat.
* Everywhere else, you get a link to the approval page.

Nothing changes until you approve. If the store changed after the AI asked, the request is refused instead of overwriting newer edits.

= Activity log and undo =

Every request from an AI app is logged: what it looked at, what it asked to change, and who approved it. Product changes and order status changes can be undone in one click.

= Privacy by default =

Customer emails and phone numbers are masked, and only name, city and country are shared, unless you choose otherwise. Order status changes never email your customers unless you ask for it.

= Built for real hosting =

A connection check finds the usual reasons AI apps cannot connect (hidden sign-in headers, blocked addresses, caching, missing https) and tells you how to fix each one.

= Tools in this version =

* Read: search products, product details, low stock report, search orders, order details, search customers, sales summary.
* Change (with your approval): update a product (name, price, sale price, stock, status), change an order's status, add an order note.

== Installation ==

1. Install and activate WooCommerce.
2. Install CheckoutChief from Plugins → Add New, or upload the plugin folder to `/wp-content/plugins/`, then activate it.
3. Open CheckoutChief → Overview, pick your AI app under Connect an AI app and follow its steps.
4. In your AI app, add a custom connector (also called an MCP server) and paste the address.
5. Sign in to your store when asked, choose read only or read and change, and approve.

Your site needs a public https address for web AI apps such as Claude.ai and ChatGPT. Run CheckoutChief → Overview → Connection check if an app cannot connect.

== Frequently Asked Questions ==

= Does my store data go through a CheckoutChief server? =

No. The AI app talks directly to your store. CheckoutChief runs entirely inside your WordPress site and does not send data to any CheckoutChief service.

= What data does the AI app receive? =

Only what the AI asks for through the tools you allowed: products, orders, customers and sales summaries. Customer emails and phone numbers are masked unless you turn on Settings → Customer privacy → Share customer contact details. The data is then processed by the AI provider you chose (for example Anthropic or OpenAI) under their terms.

= Can the AI change my store without asking? =

No. Every change needs your approval on the approval page on your site, while you are signed in to your store. Neither the AI nor the AI app can approve for you. You can also turn on read-only mode to block all changes.

= Who can connect an AI app? =

Only Shop Managers and Administrators. The AI app acts as the user who approved the connection and has the same permissions.

= How do I disconnect an AI app? =

Go to CheckoutChief → Connected apps and click Disconnect. Its access ends immediately.

= Why can't Claude.ai or ChatGPT reach my site? =

Web AI apps connect over the internet and need a public https address. Local development sites need a tunnel. Run the connection check on the Overview page for other causes.

= Why do I get a link instead of an approval card? =

Not every AI app can show interactive cards yet. The link opens the same approval page the card's Approve button opens.

== Screenshots ==

1. Overview: your connector address and activity at a glance.
2. Connecting an AI app: you choose read only, or read and change.
3. The approval card in the chat: what will change. Approve opens the approval page on your site.
4. The approval page on your site, for apps without cards.
5. Activity log with undo.
6. Settings: read-only mode, customer privacy and troubleshooting.

== External services ==

CheckoutChief does not call any outside service by itself. It answers requests from AI apps that you connect, and the data in each answer goes to that app and to the company that runs it.

= AI apps you connect =

* What is sent: the answers to what you ask in the app, using only the tools you allow. This can include product details, order details, sales totals, and customer names with their city, region and country. Customer emails, phone numbers and street addresses are masked unless you turn on Settings → Customer privacy → Share customer contact details.
* When: only after you connect the app and approve it on your site, and only when the app calls a tool. You can disconnect an app, limit it to reading, or turn off tools at any time.
* Who receives it: the provider of the app you connect, under their terms and privacy policy. For the apps the plugin has setup steps for:
  * Claude and Claude Code, by Anthropic: [Terms of Service](https://www.anthropic.com/legal/consumer-terms), [Commercial Terms](https://www.anthropic.com/legal/commercial-terms), [Privacy Policy](https://www.anthropic.com/legal/privacy)
  * ChatGPT, by OpenAI: [Terms of Use](https://openai.com/policies/terms-of-use/), [Privacy Policy](https://openai.com/policies/privacy-policy/)
  * Cursor, by Anysphere: [Terms of Service](https://cursor.com/terms-of-service), [Privacy Policy](https://cursor.com/privacy)
  * VS Code with GitHub Copilot, by Microsoft: [VS Code license](https://code.visualstudio.com/license), [GitHub Copilot terms](https://docs.github.com/en/site-policy/github-terms/github-terms-for-additional-products-and-features), [Microsoft Privacy Statement](https://www.microsoft.com/en-us/privacy/privacystatement)
  * Any other MCP app you connect: see that app's own terms and privacy policy.

= Setup buttons =

On CheckoutChief → Overview, the setup buttons for Claude, ChatGPT, Cursor and VS Code open that app. The Cursor and VS Code buttons pass your store's connector address (your site address followed by /wp-json/checkoutchief/v1/mcp) to the app, so it can be added for you. Nothing is sent until you click a button, and no store data is included.

= Connection check =

The connection check on CheckoutChief → Overview sends test requests from your site to your own site's address, to find hosting problems. It does not contact any outside service.

== Privacy ==

CheckoutChief stores, in your WordPress database:

* Registered AI apps (name and sign-in return address).
* Hashed access tokens for connected apps.
* An activity log of AI requests and changes, kept for the number of days you choose (90 by default).
* Change requests waiting for approval.
* Optional: a troubleshooting log of AI app requests, only while you have it turned on.

CheckoutChief has no servers of its own and never sends data to the plugin authors. Store data leaves your site only when an AI app you connected asks for it, as described under External services.

== Changelog ==

= 1.1.1 =
* New: a sidebar on the Overview, Connected apps and Settings pages, with your store's MCP URL and a copy button, plus links to the docs, support and changelog.
* New: a short overview of what CheckoutChief Pro adds, in the same sidebar.

= 1.1.0 =
* New: "Connect an AI app" on the Overview page, with step-by-step setup for Claude, ChatGPT, Claude Code, Cursor, VS Code and other MCP apps, and one-click links for Claude, Cursor and VS Code.
* New: Tools page. Turn off any tool you do not want AI apps to use. Turned-off tools are hidden from AI apps and refused if called.
* Changed: the connector address now appears in each app's setup steps instead of its own card.

= 1.0.0 =
* Initial release
