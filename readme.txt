=== KMBK License Engine — Self-Hosted License Server ===
Contributors: tenet70
Tags: licensing, license manager, license server, software licensing, rest api
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Self-hosted software licensing server for plugins, themes, bundles, and PHP apps with staging exemptions, Ed25519 signing, trials, and WP-CLI.

== Description ==

Run your own software licensing server directly on any standard PHP hosting setup — no external containers and no recurring third-party licensing fees. Works for plugins, themes, all-access bundles, and custom PHP applications.

= Free Core Features =

* **Unlimited Products, Bundles, Licenses & Activations:** Manage plugins, themes, PHP apps, and all-access bundles with custom key formats, seat limits, expiration dates, and free trials.
* **Staging & Local Domain Exemptions + Multisite:** Local and staging domains (`localhost`, `*.local`, `*.test`, `staging.*`, `*.wpengine.com`, `*.kinsta.cloud`, plus custom patterns) are automatically exempt from paid seats.
* **Cryptographic Offline Signing (Ed25519 / HMAC):** Signed `/activate` and `/verify` payloads protect distributed plugins against local `wp_options` cache tampering.
* **Core REST API (`/wp-json/kmbk-license-engine/v1/`):** `/activate`, `/deactivate`, `/verify`, `/trial`, and `/feedback`.
* **Full Admin License Management, Expiry Reminders & WP-CLI:** Edit licenses in place, filter/paginate, run bulk actions, send automated renewal reminders (`30, 7, 0, -7` days), and manage keys via `wp kmbk-license`.
* **MIT-Licensed Drop-In SDKs:** Download ready-to-use `KMBKLicenseEngineClient.php` (WordPress plugins/themes) and `KMBKLicenseClientStandalone.php` (standalone PHP apps) in one click from **Dashboard** or **Products** (stored as `sdk/*.php.txt` templates).

= Extend with KMBK License Engine Pro =

Install KMBK License Engine Pro for protected `.zip` & S3/Cloudflare R2 auto-updates, Beta channels & version history rollbacks, GitHub Release Sync, WooCommerce Variations/Subscriptions/My Account tab, hardened Stripe & PayPal lifecycle webhooks, Outbound Webhooks, Passwordless Magic-Link Customer Portal, full Admin CRUD REST API, CSV Import/Export, Analytics & Telemetry, and filtered Audit Logs.

== Installation ==

1. Upload the `kmbk-license-engine` folder to `/wp-content/plugins/` or upload `kmbk-license-engine.zip` via **Plugins -> Add New -> Upload Plugin**.
2. Activate the plugin through the **Plugins** menu.
3. Go to **KMBK License Engine -> Products -> Add New Product** and configure your product, key format, and feature flags.
4. Click **Download WP SDK (`KMBKLicenseEngineClient.php`)** on **Dashboard** or **Products -> Edit** and drop it into your plugin or theme (or download `KMBKLicenseClientStandalone.php` for custom PHP apps).

== Changelog ==

= 1.1.2 =
* Packaged client SDK templates as `sdk/*.php.txt` with 1-click `.php` download buttons in **Dashboard** and **Products** for full WordPress.org Plugin Check compliance.
* Replaced SQL clause interpolation in `ActivationRepository` and `LicenseRepository` with parameterized `$wpdb->prepare()` `%i` and `%s` placeholders.
* Hardened input unslashing/sanitization in `LicensesPage` and `ProductsPage` and added inline JS/URL escaping and translator comments in the client SDK template.
* Tested with WordPress 7.2.

= 1.1.1 =
* Added `kmbk_license_engine_products_toolbar_extra` and `kmbk_license_engine_products_before_table` admin hooks for WooCommerce product importing.

= 1.1.0 =
* Added local/staging domain exemptions (with custom patterns), subdirectory WordPress Multisite path support, and domain/IP blocklists.
* Added Product Bundles / All-Access Pass keys, Theme product type, custom key format patterns, and self-service Free Trials (`POST /trial`).
* Added Ed25519 cryptographic response signing (`CryptoSigner`) with public key copy & keypair regeneration in Settings.
* Added full Edit License screen, quick renew buttons, product/status/type filters, pagination, and bulk actions.
* Added automated scheduled expiration & renewal reminder emails (`30, 7, 0, -7` days) and magic-link email support.
* Added opt-in deactivation feedback endpoint (`POST /feedback`), WP-CLI commands (`wp kmbk-license`), trusted proxy IP header support, unified WordPress plugin/theme SDK, and zero-dependency standalone PHP SDK.

= 1.0.0 =
* Initial release of KMBK License Engine Free Core.
