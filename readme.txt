=== Cartlum – Cart Recovery, Fake Order Protection & Automation for WooCommerce ===
Contributors: swadhinai
Tags: abandoned cart, fake order, cash on delivery, order sms, automation
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.54.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Win back abandoned carts by SMS, call and WhatsApp, stop fake orders before they ship, and automate order SMS. Phone-first, Bangla included.

== Description ==

Cartlum is for WooCommerce stores that sell cash on delivery, where customers check out with a phone number and rarely read email. It does three jobs in one plugin:

= 1. Cart recovery =

* **Captures the cart the moment a phone number is typed** at checkout — before "Place order" — on the classic checkout, the block checkout, and CartFlows.
* **Save-cart popup** (optional): asks shoppers with something in the cart for their number when they are about to leave or right after "Add to cart", so carts are saved even before checkout; the number can be made required.
* **One-tap cart link** in every message: refills the cart, applies the coupon and opens checkout.
* **SMS** through eSMS, BulkSMSBD, SSL Wireless, Alpha SMS, MiMSMS or Zend SMS (Bangladesh), Twilio, or any HTTP SMS API — no code needed.
* **Phone call list** for your team: call with one tap, log how it went.
* **WhatsApp**: opens a chat with the customer's number and a ready-written message.
* **Designed reminder emails**: your logo, the cart's products with photos, and a "Complete your order" button in your colour — or your WooCommerce email style.
* **One-time coupons** per cart, created only when you offer one.
* **Honest numbers**: an order only counts as *recovered* if you contacted the customer first. Customers who came back on their own are shown separately.
* **Most abandoned products** report, and **CSV export** of your carts.
* **Reports**: where each period's orders ended up (delivered, with the courier, not sent yet, cancelled before shipping, returned or refused), delivery success, fake orders stopped, confirmations, and why orders did not arrive.

= 2. Fake customer protection =

* **Orders to confirm**: every new order in one list, oldest first, with the customer's history and one tap to call or WhatsApp. Record the answer in one more tap: confirmed, no answer, call back, cancel with a reason, or fake (and block the number). Confirming never changes the order status, so courier plugins and order SMS work as before.
* **Fake-order protection** (optional): block numbers, IP addresses (and ranges) and devices, repeat-order and daily limits, bot trap, an SMS code for risky orders, and each number's order history for staff.
* **Phone-first checkout** (optional): mobile number first, then name, address and district. Accepts numbers typed in Bangla digits, checks Bangladeshi mobile numbers, and keeps WooCommerce's payments, delivery charges and coupons.
* **Log in with phone number** (optional): customers sign in to My Account with an SMS code and see every order placed with their number.

= 3. Easy automation =

* **Automatic reminder**: one SMS or email after a cart is abandoned, with quiet hours, a daily SMS limit and a test mode that sends to your own number first.
* **Order SMS and tracking** (optional): texts at each step of the order, and a progress bar with the courier's status in My Account.
* **Review requests by SMS** (optional): some days after an order or after delivery, the customer gets a private link to rate each product with stars and a few words, no login. Answers become WooCommerce product reviews marked "verified owner", held for your approval if you like. Or put {review_link} in your "delivered" SMS instead of sending one more message.
* **Webhooks** to Zapier, Make, Pabbly or your own system: cart saved, abandoned and recovered, signed and retried.

= Also included =

* **Buy now button** (optional): straight from the product page to checkout, with the chosen colour or size.
* **Order on WhatsApp and Call to order buttons** (optional) on product pages.
* **Sell through AI assistants** (optional): /llms.txt, a product feed with prices and order links (also in OpenAI's product feed format), delivery and return times in each product's data, order links that open your checkout, and orders from ChatGPT, Gemini, Claude, Grok, Perplexity or Kimi counted in Reports.
* **Order again** (optional): one tap puts an earlier order back in the cart and opens a filled-in checkout, from My Account or from {reorder_link} in an order SMS; returning guests find the checkout filled in from their last order.
* **Option buttons** (optional): colours and sizes as buttons instead of drop-down lists, with unavailable choices crossed out.
* **Cart page settings** (optional): choose where Add to cart leads (stay, cart or checkout), skip the cart page, ask for the mobile number on the cart page, and give free delivery from an amount with a "how much more" bar on the cart and checkout.
* **Gift wish card** (optional): an "Ask for it as a gift" button on product pages makes a cute card with the product, its price and a QR code that shoppers send to someone on Messenger or WhatsApp, asking them to buy it.
* **Thank-you page**: your message, the order, a video, "follow us" links and your own text after an order, in the order you choose.
* **Bangla included**, and a "Language for customers" setting to show shoppers Bangla while your admin stays in English.
* Unsubscribe link in every message, automatic data deletion, and WordPress privacy export/erase support.

Bundled library: qrcode-generator 2.0.4 by Kazuhiko Arase (MIT licence), which draws the QR code on the gift wish card.

== External services ==

Cartlum sends messages only through services you choose and configure. Nothing is sent until you set one up, and nothing is sent anywhere else.

* **cartlum.com (usage sharing, only if you agree)** — Cartlum asks once, on its Today screen. Only if you press "Yes, share" (or tick Settings → Privacy → Share usage with Cartlum), once a week your site address, store name, admin email, your WordPress, WooCommerce, PHP and Cartlum versions, theme, language, SMS gateway name and which Cartlum settings are switched on are sent to https://cartlum.com/. Never customers, orders, carts, messages or keys. When you deactivate Cartlum, an optional box asks why; only if you press "Send and deactivate" are your answer and versions sent (with your site address, name and email only if you agreed to share). Untick the setting to stop. Privacy: https://cartlum.com/privacy-policy/

* **eSMS (Bangladesh)** — when you choose it as your SMS gateway, the customer's phone number and the message text are sent to https://login.esms.com.bd/ each time an SMS is sent. Terms and privacy: https://esms.com.bd/tos/
* **BulkSMSBD (Bangladesh)** — when you choose it as your SMS gateway, the customer's phone number and the message text are sent to https://bulksmsbd.net/ each time an SMS is sent. BulkSMSBD publishes no terms or privacy pages; your account with them sets the terms: https://bulksmsbd.net/
* **SSL Wireless (Bangladesh)** — when you choose it as your SMS gateway, the customer's phone number and the message text are sent to https://smsplus.sslwireless.com/ each time an SMS is sent. Terms and privacy: as agreed in your SSL Wireless contract, https://www.sslwireless.com/
* **Alpha SMS (Bangladesh)** — when you choose it as your SMS gateway, the customer's phone number and the message text are sent to https://api.sms.net.bd/ each time an SMS is sent. Terms: https://sms.bd/Terms_Condition/
* **MiMSMS (Bangladesh)** — when you choose it as your SMS gateway, the customer's phone number and the message text are sent to https://api.mimsms.com/ each time an SMS is sent. Terms: https://www.mimsms.com/terms-of-service · Privacy: https://www.mimsms.com/privacy-policy
* **Zend SMS (Bangladesh)** — when you choose it as your SMS gateway, the customer's phone number and the message text are sent to https://api.zendsms.com/ each time an SMS is sent. Terms: https://zendsms.com/terms-and-conditions/ · Privacy: https://zendsms.com/privacy-policy/
* **Twilio** — when you choose it as your SMS gateway, the customer's phone number and the message text are sent to https://api.twilio.com/ each time an SMS is sent. Terms: https://www.twilio.com/legal/tos · Privacy: https://www.twilio.com/legal/privacy
* **Custom HTTP API** — when you configure it, the phone number and message are sent to the address you enter, under that provider's terms.
* **WhatsApp** — WhatsApp buttons open https://wa.me/ in the person's own browser or app: for staff, with the customer's number and a message filled in; for shoppers (the optional product page button), with the store's number and the product they are looking at. The site itself sends nothing to WhatsApp. Terms: https://www.whatsapp.com/legal/terms-of-service · Privacy: https://www.whatsapp.com/legal/privacy-policy

* **Webhooks** — when you enter a webhook URL, the cart's details (customer name, phone, email, products, total and cart link) are sent to that address for the events you tick, under the terms of the service that address belongs to.
* **Cartlum Cloud (only if you connect)** — when you paste a connection code from your own Cartlum Cloud business under Cartlum → Cartlum Cloud, each new or changed order (order number and status, customer name, phone, address, note, products, prices, delivery charge, discount, what was paid online and where the buyer came from, such as Facebook) your product list (names, SKUs, prices and stock), and each abandoned cart that has a phone number (cart number and status, name, phone, products, prices and total, when it was started) are sent to the Cartlum Cloud address in that code, so your team can confirm and send the orders there. Every 5 minutes the store also sends the numbers and statuses of its orders changed in the last 2 days and asks Cartlum Cloud what changed there, then writes those order statuses (with an order note), the calls your team logged on abandoned carts there (which stop that cart's automatic reminders once someone was reached) and, if you switch it on in Cartlum Cloud, the stock of linked products. With each of these the store sends its store funnel counts of the last 2 days (product views, adds to cart and checkouts started per product and source; no visitor details). Cartlum Cloud also sends the phone numbers your team blocked there for fake orders, which your checkout then refuses (only when that list changed). When Cartlum Cloud runs your products, it also sends their prices, names, descriptions, videos, pre-order dates and delivery days, and products made there are created on the store; their photos are downloaded from the Cartlum Cloud address. Nothing is sent before you connect; press Disconnect to stop. Privacy: https://cartlum.com/privacy-policy/
* **Microsoft Clarity (only if you enter a project ID)** — under Integrations → Microsoft Clarity. Shop pages then load Clarity's script from https://www.clarity.ms/, which records how visitors use the pages (clicks, scrolling, mouse movement, pages seen; form input masked by default) and sends it to Microsoft. Not loaded for the shop's own staff. Terms: https://clarity.microsoft.com/terms · Privacy: https://privacy.microsoft.com/privacystatement
* **Google Tag Manager (only if you enter a container ID)** — under Integrations → Google Tag Manager. Shop pages then load your container from https://www.googletagmanager.com/, which runs the tags you set up in it; what those send, and where, is up to you. Terms: https://marketingplatform.google.com/about/analytics/tag-manager/use-policy/ · Privacy: https://policies.google.com/privacy
* **Product videos (only if you add one)** — a product with a YouTube, Vimeo or Facebook video link shows that video in an embedded player loaded from youtube-nocookie.com, player.vimeo.com or facebook.com when a shopper opens the product page; the player is that service's own, under its terms (YouTube: https://www.youtube.com/t/terms · Vimeo: https://vimeo.com/terms · Facebook: https://www.facebook.com/terms.php). An MP4 file plays from the address you give.

Cart details are stored in your own WordPress database and are deleted automatically after the period you set (90 days by default).

The store funnel in Cartlum → Reports counts product views, adds to cart and checkouts in your own database, per day, product and source only. To know the source, Cartlum sets one first-party cookie, cartlum_src, holding a single word such as "facebook" or "direct" for 30 days; it holds nothing about the visitor. Counts older than about 13 months are deleted.

== Installation ==

1. Install and activate WooCommerce.
2. Install Cartlum from Plugins → Add New, or upload the zip, and activate it.
3. Open Cartlum → Today and follow "Set up Cartlum in 5 minutes": choose your SMS provider, send yourself a test SMS, then the checkout, order SMS and buy buttons.
4. Optional: turn on the automatic reminder under Incomplete Orders → Reminders. Set a test phone number first, so you receive the reminders yourself before customers do.

== Frequently Asked Questions ==

= When is a cart saved? =
As soon as the customer types a valid phone number or email on the checkout page. Nothing is saved for shoppers who never reach checkout.

= What counts as "recovered"? =
An order placed after you sent an SMS, WhatsApp message or email, had a call with the customer, or after they opened the cart link from one of your messages. Orders placed without any contact are counted as "Ordered", not recovered.

= How safe is phone login? =
A code is 6 digits, works once, expires after 10 minutes and is thrown away after 5 wrong tries. One number can get a code once a minute and 5 times an hour, one IP address 10 times an hour, and you set a daily maximum. Accounts that can edit the site (administrators, shop managers, editors) can never log in with a code. Guest orders are linked to an account only after its owner has proved the number with a code.

= Does it work with the block checkout? =
Yes. With the phone-first checkout on, a block checkout page shows Cartlum's checkout instead.

= Which SMS providers work? =

eSMS (Bangladesh) and Twilio are built in. Any other provider with an HTTP API can be added under Integrations → SMS → Custom HTTP API, without code.

= Will it slow down or block my checkout? =

No. Saving the cart happens in the background while the customer types, and every optional feature (popup, phone-first checkout, protection) can be turned off. Fake-order protection only asks risky orders for an SMS code.

= Does the phone-first checkout replace CartFlows? =
It can, for stores that only used CartFlows for a shorter checkout. CartFlows' global checkout is set aside for visitors who see Cartlum's checkout; CartFlows funnel pages keep their own checkout.

== Screenshots ==

1. Today: what needs you now (each job with its button), results with trends, money recovered per day, who to contact and what works.
2. A cart: the customer, what they left, one-tap call, WhatsApp, SMS and email, and the full history.
3. Phone-first checkout: mobile number first, then name, address and district.
4. The designed reminder email, with product photos and a button in your colour.
5. The save-cart popup on a phone, right after "Add to cart".
6. Integrations: every connected service with its status.

== Changelog ==

= 0.54.1 =
* Cartlum Cloud: each order sent to the Cloud also carries its ad campaign (from WooCommerce's order attribution), so the Cloud's order analysis can share each campaign's ad spend by its orders.

= 0.54.0 =
* Cartlum Cloud: once an hour the store also sends its marketing numbers to the Cloud, where Reports → Store funnel shows them: the save-cart popup (numbers saved, orders from them) and the gift wish card (cards made and shared, visits, orders). Only totals are sent, no shopper's details.

= 0.53.0 =
* The Cartlum menu lists each part of 30-Second Checkout on its own line (Easy checkout, Checkout fields, Cart page, Side cart, Thank-you page, Buy now & buttons, Customer login, AI assistants), as Offers already does, so each is one click away.

= 0.52.0 =
* Gift wish card (Offers → Gift wish card): an "Ask for it as a gift" button under Add to cart. Shoppers pick a design, who they are asking (husband, boyfriend, dad…) and a line to say, and get a picture card with the product's photo, price and a QR code, ready to share on Messenger or WhatsApp or to save. Whoever opens the link sees a note that someone asked them for this gift, and orders it cash on delivery. The card is made on the shopper's phone; nothing is uploaded. The tab counts cards made and shared, visits from cards and the orders they brought. Off by default.

= 0.51.0 =
* A saved cart keeps the address the customer typed at checkout. When the reminder link opens in another browser (often the case when the shopper used Facebook's own browser), the checkout is filled in with the name, number, address and district again, instead of only the name and number.
* The address is shown on the cart's page, in the carts CSV export and in WordPress's personal data export. The suggested privacy policy text says it is saved.

= 0.50.0 =
* Works with FunnelKit (Funnel Builder): when FunnelKit has a store checkout, the store's checkout page stays Cartlum's checkout instead of sending shoppers to FunnelKit's page. FunnelKit's own funnel checkout pages keep their own checkout, as CartFlows funnel pages already did.
* Astra: the payment and order button section of Cartlum's checkout is full width again (Astra squeezed it into a narrow bordered column), and the district list shows its arrow.
* Colour and size buttons on product pages: the option name now sits above its buttons on every theme (Twenty Twenty-Five showed it lower than the buttons, Hello Elementor drew grey table stripes behind them).

= 0.49.0 =
* Microsoft Clarity (Integrations → Microsoft Clarity): enter your project ID and Clarity records visits and draws heatmaps of every shop page, Cartlum's checkout included. Your own team's visits while logged in are left out.
* Google Tag Manager (Integrations → Google Tag Manager): enter your container ID and it loads on every shop page, for everyone, so Preview works while you are logged in.
* The suggested privacy policy text (Settings → Privacy in WordPress) mentions Clarity and Tag Manager while they are on.

= 0.48.0 =
* Product feeds (Integrations → Product feeds, off by default): one address each for Facebook and Instagram, Google Merchant Center and TikTok catalogs, with every product's photo, price, sale price, stock, description, category and link. Each product keeps its own ID, the one the Facebook and TikTok pixels send, so catalog ads can match.
* Health check on the same tab: how many products are in the feeds, which are left out and why (no photo, no price, hidden from the shop), and how many have no description or are out of stock.
* Integrations: a Google Analytics card and tab, filled by Cartlum Pro 0.33 and later.

= 0.47.0 =
* Store funnel in Reports: product views, adds to cart, checkouts started, orders and sales for the last 7, 30 or 90 days, with the share that went on at each step and a daily trend. Each visitor counts once per product a day (a checkout once a day), also behind a page cache; your own team is never counted.
* Where buyers came from: Facebook, Instagram, TikTok, Google, YouTube, WhatsApp, AI assistants, SMS, email or other websites, kept for 30 days in a cookie that holds only that word, and saved on each order.
* Cartlum Cloud gets the store funnel counts and each order's source with the 5-minute check.

= 0.46.0 =
* Fake-order protection with Cartlum Cloud: phone numbers blocked in your Cartlum Cloud business are refused at your checkout too, even when the store's own fake-order protection is off. The customer sees your blocked-order message, or Cartlum Cloud's. The list comes with the 5-minute check, so the checkout never waits for Cartlum Cloud and keeps working when it cannot be reached.
* Fixed: menu icons in Cartlum's admin showed only their first line (Today, Orders, Incomplete Orders, Customers and others looked broken).

Older versions: see changelog.txt in the plugin folder.
