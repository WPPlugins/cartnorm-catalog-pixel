=== Cartnorm Catalog & Pixel ===
Contributors: cartnorm
Tags: conversions api, meta pixel, product feed, catalog, gdpr
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Meta Pixel, Conversions API and a product catalog feed for WooCommerce. Purchases counted once, consent first, no slowdown.

== Description ==

Cartnorm Catalog & Pixel connects your WooCommerce shop to Meta ads (Facebook and Instagram): the Pixel in the browser, the Conversions API from your server, and a catalog feed for dynamic product ads and shops. It is built for the problems shop owners report with other solutions: double-counted or unpaid purchases, a slow site, a connection that never finishes, and tracking that ignores the cookie banner.

= Purchases you can trust =

* **Purchase is sent once per paid order**, from the server, with an event ID derived from the order. The browser on the "Thank you" page uses the same ID, so Meta counts it once.
* **Unpaid orders are not purchases.** Bank transfer or cash on delivery orders are reported when you mark them paid, with the visitor data saved at checkout.
* **Subscription renewals are not counted as new purchases** (Cartnorm Subscriptions and WooCommerce Subscriptions). New subscriptions send Subscribe, trials send StartTrial.
* Orders you create in the admin or that other systems create through the API are not reported as ad conversions (Pro can include them).

= Browser + server events (Conversions API) =

* PageView, ViewContent, ViewCategory, Search, AddToCart, InitiateCheckout, AddPaymentInfo, Purchase, CompleteRegistration, Subscribe and StartTrial.
* Every event has an event ID shared by the browser and the server copy, so nothing is counted twice.
* **Works with page caching:** visitor-specific data never goes into cached HTML.
* **Works when the Pixel is blocked:** the server copy still reaches Meta; the ad cookies (_fbp, _fbc from the ad click) are set by the shop itself, without any third-party script.
* Email, phone, name and address are normalised and hashed (SHA-256) before they leave your site, for a better Event Match Quality.
* Prices, currency and products always come from your shop data, never from the browser.
* Events go out in the background in batches. Network problems are retried with growing pauses, and an invalid access token keeps events waiting until you fix it — up to Meta's limit of 7 days.
* Classic and block cart and checkout, AJAX and block "Add to cart" buttons.

= Consent first =

* **Nothing is tracked without consent:** the Pixel and server events always wait until the visitor agrees to marketing cookies, wherever your shop is.
* **Only a real answer counts:** an explicit "allow" from the visitor. Banners in opt-out mode, which report consent before anyone answers, are never treated as consent.
* While waiting, the Pixel script is not loaded at all and the server sends nothing. Events of the current page go out the moment the visitor agrees.
* Works with **Complianz, CookieYes, Cookiebot, iubenda and others through the WP Consent API**, and directly with **Borlabs Cookie**, **Real Cookie Banner**, Complianz and CookieYes, or any cookie you name.
* Purchases are reported only when the customer agreed to marketing cookies — before or during checkout, or on the order confirmation page.
* Optional Limited Data Use for US states with privacy laws.

= A catalog feed that does not slow your shop =

* XML or CSV, built in the background 200 products at a time and swapped in only when complete. Nothing runs when you save a product.
* One row per variation with item_group_id, colors and sizes from your attributes (recognised in many languages), sale prices with their dates, gallery images, GTIN from WooCommerce's own field, brand from WooCommerce Brands or an attribute, shipping costs from your zones, Google product categories per product category.
* **Catalog check inside WordPress:** every item is checked against Meta's rules while the file is built. You see which products are left out and why (no image, no price, hidden …) and which have problems (small images, invalid GTIN, missing brand or category), with links to fix them.
* See when Meta last fetched your catalog.
* Unlimited products.

= Easy setup, easy switch =

* No Facebook login and no app approval: paste your Pixel ID and an access token from Events Manager, press "Check connection".
* **Switching from Meta for WooCommerce:** import its Pixel ID and default category, Google categories set there are read automatically, and the product IDs match (including the older ID format), so your catalog and audiences keep working.
* Health overview: Pixel, server events of the last 24 hours, consent, background jobs, catalog, Meta's last fetch, and other plugins that also load a Pixel.
* Event log with Meta's answers and a support report you can copy.

= Pro =

Catalog & Pixel Pro adds language and country feeds (WPML, Polylang, TranslatePress and currency switchers), extra feeds with filters, custom labels, per-product feed fields, unit prices, email alerts when the catalog or events stop, several pixels, and purchase rules for renewals and order statuses.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to **WooCommerce → Catalog & Pixel**.
3. **Pixel & events:** paste your Pixel (dataset) ID from Meta Events Manager.
4. In Events Manager, open your dataset → Settings → Conversions API → **Generate access token**. Paste it and press **Check connection**.
5. **Consent:** check that your cookie banner is found (or name the cookie it sets).
6. **Catalog:** copy the feed URL. In Commerce Manager → Catalog → Data sources, add a data feed with a scheduled URL (hourly or daily).

== Frequently Asked Questions ==

= Do I need a Facebook app or a Meta login in WordPress? =

No. You create the access token yourself in Events Manager. Nothing goes through our servers.

= Can I run it next to Meta for WooCommerce? =

Only while switching. Running two Pixels counts events twice. Import the settings in Tools, then deactivate the other plugin. The health overview warns you about other plugins that load a Pixel.

= Why does nothing show in Events Manager? =

Events start only after a visitor agrees to marketing cookies in your cookie banner; without a banner nothing is tracked. Shop managers are not tracked by default; add a test event code (Events Manager → Test events) to see your own visits.

= Does it work with page caching? =

Yes. The page events are the same for every visitor and get their event ID in the browser.

= Where is the access token stored? =

In its own database option that is not loaded on every page, and never shown again in full. You can also define it in wp-config.php: `define( 'CARTNORM_CP_CAPI_TOKEN', '…' );`

= Is the feed URL secret? =

It contains a random secret. If it was shared by mistake, create a new one with "New secret URL" and update it in Commerce Manager.

== External services ==

This plugin connects to Meta Platforms, Inc. services, only after you entered your Pixel ID (and, for server events, your access token):

* **Meta Pixel** (connect.facebook.net and facebook.com): the Pixel script is loaded in your visitors' browsers and sends the events of the page they view (page, product IDs, prices, cart value, order value) together with Meta's cookies. Where consent is needed, it is loaded only after the visitor agreed to marketing cookies.
* **Conversions API** (graph.facebook.com): your server sends the same events, with the visitor's IP address, browser, Meta cookies (_fbp, _fbc) and — if "matching" is on and the visitor agreed — hashed email, phone, name and address. It is also used when you press "Check connection".
* **Catalog feed:** Meta fetches the feed file from your site at the URL you entered in Commerce Manager; the file contains your public product data.

Meta terms: https://www.facebook.com/legal/terms/businesstools — Meta privacy policy: https://www.facebook.com/privacy/policy/

The Google product taxonomy (product category list) is included in the plugin; no request is made to Google.

== Privacy ==

Customer data is removed from each stored event once it was sent. Sent events are kept 7 days, refused ones 30 days, as a diagnostic log. Mention Meta Pixel and the Conversions API in your privacy policy.

== Screenshots ==

1. Health overview: Pixel, server events, consent, catalog and Meta's last fetch at a glance.
2. Pixel & events: Pixel ID, access token, events and matching.
3. Consent: tracking waits for marketing consent; choose your cookie banner.
4. Catalog check: every product checked against Meta's rules, with links to fix them.
5. Event log with Meta's answers.
6. Catalog feed URL, build status and Meta's last fetch.
7. Google product category search on product categories.

== Changelog ==

= 1.0.0 =
* First release.
