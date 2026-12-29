=== Business Bloomer Subscriptions for WooCommerce Stripe Payment Gateway ===
Contributors: businessbloomer
Tags: subscriptions, woocommerce, stripe, payments, payment gateway
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Enable subscriptions in 1 click for WooCommerce Stripe Payment Gateway. Stripe charges renewals, WooCommerce gets a paid order each time.

== Description ==

Business Bloomer Subscriptions adds subscriptions to WooCommerce Stripe Payment Gateway, the official Stripe plugin by WooCommerce. Tick one box and any product or variation becomes a subscription, for free.

The customer pays the first order at your normal checkout, the official WooCommerce Stripe plugin saves their card, and Stripe charges every renewal from then on. Each paid renewal becomes a WooCommerce order, so your reports, emails and stock work as usual.

**Good to know: automatic renewals run on Stripe Billing, which Stripe charges at 0.7% of each automatic renewal, on top of the normal card fee. The first payment and manual renewals have no extra fee. In return, renewals keep running even when your site is down, with Smart Retries, 3D Secure and a Stripe-hosted card update page. See the FAQ for examples.**

= Features =

* Subscription checkbox on simple products and on each variation.
* Billing period next to the price: daily, weekly, monthly, every 3 months or yearly.
* Automatic renewals: Stripe charges the saved card and the plugin creates the paid renewal order.
* Manual renewals: a pending renewal order and a pay link email, paid with any payment method. Unpaid after a number of days you choose, the subscription ends.
* My Account: customers see their subscriptions, cancel, resume and update their card.
* Admin list of subscriptions with status, next payment and actions, and a link to each subscription in your Stripe dashboard.
* Guests can create an account at checkout when the cart has a subscription.
* Works with High-Performance Order Storage (HPOS).
* Ready for AI: abilities to set up subscription products, list and view subscriptions, change renewals and read or update settings.

= For developers =

Add-ons can build on these hooks. Actions: bbss_loaded, bbss_subscription_started, bbss_subscription_updated, bbss_renewal_paid, bbss_renewal_due, bbss_renewal_failed, bbss_subscription_ended, bbss_stripe_event, bbss_product_fields, bbss_variation_fields, bbss_product_saved, bbss_account_action. Filters: bbss_periods, bbss_period_settings, bbss_is_subscription, bbss_stripe_subscription_args, bbss_account_buttons, bbss_account_endpoint, bbss_admin_actions, bbss_admin_action, bbss_settings_fields. Each hook is documented where it runs in the code.

= Requirements =

* WooCommerce.
* The official WooCommerce Stripe Payment Gateway plugin, connected to your Stripe account. This plugin uses its API keys.

== Installation ==

1. Install and activate WooCommerce and the WooCommerce Stripe Payment Gateway, and connect Stripe.
2. Install and activate this plugin.
3. Go to WooCommerce > Settings > Products > Subscriptions and choose automatic or manual renewals.
4. For automatic renewals, open the Subscriptions screen and click "Create it in Stripe" to set up the webhook.
5. Edit a product, tick Subscription and pick the billing period.

== Frequently Asked Questions ==

= Do I need Stripe Billing? Does it cost extra? =

Automatic renewals use Stripe subscriptions, part of Stripe Billing. There is nothing to sign up for: Stripe turns it on when the first subscription starts.

Stripe Billing adds 0.7% of each automatic renewal on top of the normal card fee, which you pay anyway. Some examples:

* First order at checkout, any amount: no extra fee.
* Manual renewal (pending order + pay link email, any payment method): no extra fee.
* Automatic renewal of $9.99: about $0.07 extra.
* Automatic renewal of $19: about $0.13 extra.
* Automatic renewal of $49: about $0.34 extra.
* Automatic renewal of $100: $0.70 extra.
* Automatic renewal of $500: $3.50 extra.

So a $19 monthly subscription costs you about $1.43 a year in Billing fees (11 automatic renewals after the first payment). Check stripe.com/billing/pricing for the current rate in your country.

Why the plugin uses Stripe Billing for automatic renewals:

* Stripe charges every renewal on time, even if your website is down, slow or its scheduled tasks stop running.
* Smart Retries: when a card is declined, Stripe retries it at the moments most likely to work, so you lose fewer renewals.
* Bank checks such as 3D Secure are handled by Stripe, with a secure page where the customer confirms the payment.
* Customers update their card in a secure page hosted by Stripe, so card details never touch your website.
* You see recurring revenue, churn and upcoming renewals in your Stripe dashboard.
* Less code runs on your website, so there are fewer ways for a renewal to be missed or charged twice.

For most stores the 0.7% costs less than a paid subscriptions plugin. For example, WooCommerce Subscriptions costs $279 a year, the same as 0.7% of about $40,000 in yearly renewals.

= Does it work with WooPayments? =

No. Automatic renewals need the official WooCommerce Stripe Payment Gateway plugin.

= Can I use it next to WooCommerce Subscriptions? =

Yes. While WooCommerce Subscriptions is active, this plugin's My Account page moves to /my-account/bb-subscriptions/ so the two don't clash, and it goes back to /my-account/subscriptions/ once WooCommerce Subscriptions is deactivated. Only tick Subscription on products that WooCommerce Subscriptions doesn't already sell as subscriptions.

= What happens if I deactivate the plugin? =

Existing subscriptions stay in Stripe and keep charging. Cancel them in your Stripe dashboard if you want them to stop.

= What does deleting the plugin remove? =

Its settings and scheduled tasks. Subscription records are kept, because their Stripe subscriptions keep billing until you cancel them in Stripe.

== External services ==

This plugin connects to the Stripe API (api.stripe.com) to run automatic renewals. It uses the secret key saved by the WooCommerce Stripe Payment Gateway plugin.

* When the first order of a subscription is paid, it attaches the saved card to the Stripe customer and creates the subscription in Stripe. It sends the Stripe customer ID, the saved payment method ID, the product name and ID, the price, currency and billing period, and, as reference, your site address and the WooCommerce order and item IDs.
* When Stripe reports a renewal, or you click "Refresh from Stripe", it reads that invoice and subscription back from Stripe.
* When the customer or the store owner cancels or resumes a subscription, it sends the change to Stripe.
* When the customer updates their card, the plugin opens Stripe's secure billing page for that customer, so the card details go to Stripe and never through your site. The first time, it sets up that billing page in your Stripe account.
* When you click to create the webhook, it sends your site's webhook URL to Stripe. Stripe then sends renewal events (paid and failed invoices, subscription changes) to that URL on your site.

Nothing is sent to Stripe for manual renewals.

Stripe terms: https://stripe.com/legal/ssa
Stripe privacy policy: https://stripe.com/privacy

== Changelog ==

= 1.0.0 =
* First release.
