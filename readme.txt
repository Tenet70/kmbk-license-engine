=== KMBK License Engine — Self-Hosted License Server ===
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

* **Unlimited Products, Licenses & Activations:** Create unlimited products, issue unlimited license keys, and configure customizable per-license domain seat limits and expiration dates.
* **Tiers & Feature Entitlements:** Assign tiers (`pro`, `agency`, `lifetime`) and comma-separated feature flags (e.g., `pro, analytics, webhooks`) per product or per license key.
* **Core REST API (`/wp-json/kmbk-license-engine/v1/`):**
  * `POST /activate` — Activate a license on a domain (enforces per-license site seat limits)
  * `POST /deactivate` — Free up a seat on a domain
  * `POST /verify` — Validate status, expiration, tier, and entitlements
* **Manual Key Issuance & Email Delivery:** Generate keys inside Admin, email them to customers with customizable merge-tag templates, inspect active domains, and revoke or reactivate seats anytime.
* **Drop-In PHP Client SDK (`sdk/KMBKLicenseEngineClient.php`):** Copy a single MIT-licensed file into any distributed plugin to get `$license->is_pro()`, `$license->has_feature(...)`, a drop-in license activation box, and 72-hour offline grace caching.

= Extend with KMBK License Engine Pro =

Install the companion KMBK License Engine Pro add-on alongside KMBK License Engine Core to add protected `.zip` release hosting, WooCommerce integration, direct Stripe and PayPal webhooks, a `[kmbk_license_engine_portal]` customer self-service page, bulk key generation with CSV export, programmatic key issuance, and API activity audit logs.

== Installation ==

1. Upload the `kmbk-license-engine` folder to `/wp-content/plugins/` or upload `kmbk-license-engine.zip` via **Plugins -> Add New -> Upload Plugin**.
2. Activate the plugin through the **Plugins** menu.
3. Go to **KMBK License Engine -> Products -> Add New Product** and set your default tier, seat limit, and feature flags.
4. Copy `sdk/KMBKLicenseEngineClient.php` into your distributed plugin and wire up `$license->is_pro()` and `$license->render_license_form()`.
5. Issue and manage keys under **KMBK License Engine -> Licenses**.

== Frequently Asked Questions ==

= Are there any limits on products or license keys in KMBK License Engine Free? =

No. KMBK License Engine Free supports unlimited products, unlimited license keys, and unlimited domain activations (with optional per-license seat limits that you configure per key or product).

= Can I use the Client SDK in commercial plugins? =

Yes. While the KMBK License Engine plugin is licensed under GPLv2 or later, the drop-in `sdk/KMBKLicenseEngineClient.php` file is additionally licensed under the MIT License.

= Does KMBK License Engine remove its tables on uninstall? =

Only if you explicitly enable **Delete all KMBK License Engine database tables and settings when uninstalled** under **KMBK License Engine -> Settings**.

== Changelog ==

= 1.0.0 =
* Initial release of KMBK License Engine Free Core.
* Added product management, license key generation, domain activation limits, REST API (`/activate`, `/deactivate`, `/verify`), delivery email templates, and the drop-in `KMBKLicenseEngineClient` PHP SDK.
