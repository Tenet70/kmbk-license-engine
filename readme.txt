=== KeyForge — Self-Hosted License Server ===
Contributors: tenet70
Tags: licensing, license manager, license server, software licensing, rest api
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Self-hosted software licensing server for plugins, themes, and PHP apps with domain seat limits, REST API, email delivery, and a drop-in PHP SDK.

== Description ==

Run your own software licensing server directly on any standard PHP hosting setup — no external containers and no recurring third-party licensing fees. Works for plugins, themes, and custom PHP applications.

= Free Core Features =

* **Up to 3 Licenses & 3 Active License Uses:** Issue up to 3 license keys and activate up to 3 active domains across your server (delete unused keys or deactivate sites anytime to test freely).
* **Unlimited Products & Feature Entitlements:** Assign tiers (`pro`, `agency`, `lifetime`) and comma-separated feature flags (e.g., `pro, analytics, webhooks`) per product or per license key.
* **Core REST API (`/wp-json/keyforge/v1/`):**
  * `POST /activate` — Activate a license on a domain (enforces site seat limits and Free edition cap)
  * `POST /deactivate` — Free up a seat on a domain
  * `POST /verify` — Validate status, expiration, tier, and entitlements
* **Manual Key Issuance & Email Delivery:** Generate keys inside Admin, email them to customers with customizable merge-tag templates, inspect active domains, and revoke or reactivate seats anytime.
* **Drop-In PHP Client SDK (`sdk/KeyForgeClient.php`):** Copy a single MIT-licensed file into any distributed plugin to get `$license->is_pro()`, `$license->has_feature(...)`, a drop-in license activation box, and 72-hour offline grace caching.

= Extend with KeyForge Pro =

Install the companion KeyForge Pro add-on alongside KeyForge Core to unlock unlimited licenses and active installs, protected `.zip` release hosting, WooCommerce integration, direct Stripe and PayPal webhooks, a `[keyforge_portal]` customer self-service page, bulk key generation with CSV export, programmatic key issuance, and API activity audit logs.

== Installation ==

1. Upload the `keyforge` folder to `/wp-content/plugins/` or upload `keyforge.zip` via **Plugins -> Add New -> Upload Plugin**.
2. Activate the plugin through the **Plugins** menu.
3. Go to **KeyForge -> Products -> Add New Product** and set your default tier, seat limit, and feature flags.
4. Copy `sdk/KeyForgeClient.php` into your distributed plugin and wire up `$license->is_pro()` and `$license->render_license_form()`.
5. Issue and manage keys under **KeyForge -> Licenses**.

== Frequently Asked Questions ==

= What are the limits of KeyForge Free? =

KeyForge Free supports unlimited products, up to 3 license keys, and up to 3 active domain activations simultaneously. You can deactivate domains or delete unused keys anytime.

= Can I use the Client SDK in commercial plugins? =

Yes. While the KeyForge plugin is licensed under GPLv2 or later, the drop-in `sdk/KeyForgeClient.php` file is additionally licensed under the MIT License.

= Does KeyForge remove its tables on uninstall? =

Only if you explicitly enable **Delete all KeyForge database tables and settings when uninstalled** under **KeyForge -> Settings**.

== Changelog ==

= 1.0.0 =
* Initial release of KeyForge Free Core.
* Added product management, license key generation, domain activation limits, REST API (`/activate`, `/deactivate`, `/verify`), delivery email templates, and the drop-in `KeyForgeClient` PHP SDK.
