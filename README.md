# KMBK License Engine — Self-Hosted License Server

Run your own software licensing server directly on any standard **cPanel / PHP WordPress site** — no FOSSBilling, no Docker containers, and no recurring third-party licensing fees. Works for WordPress plugins, themes, and custom PHP applications.

## Free Core Features

- **Unlimited Products, Licenses & Activations:** Create unlimited products, issue unlimited license keys, and enforce customizable per-license domain seat limits (`max_sites`) and expiration dates.
- **Tiers & Feature Entitlements:** Assign tiers (`pro`, `agency`, `lifetime`) and comma-separated feature flags (e.g. `pro, analytics, webhooks`) per product or per license key.
- **Core REST API (`/wp-json/kmbk-license-engine/v1/`):**
  - `POST /activate` — Activate a license on a domain (enforces per-license site seat limits)
  - `POST /deactivate` — Free up a seat on a domain
  - `POST /verify` — Validate status, expiration, tier & entitlements
- **Manual Key Issuance & Email Delivery:** Generate keys inside WP Admin, email them to customers with customizable merge-tag templates, inspect active domains, and revoke or reactivate seats anytime.
- **Drop-In PHP Client SDK (`sdk/KMBKLicenseEngineClient.php`):** Copy a single file into any WordPress plugin you distribute to get `$license->is_pro()`, `$license->has_feature(...)`, a drop-in license activation box, and 72-hour offline grace caching.

## Extend with KMBK License Engine Pro (`kmbk-license-engine-pro`)

Install the companion **KMBK License Engine Pro** add-on alongside KMBK License Engine Core to add:

- **Protected `.zip` Auto-Update Server:** Host Pro releases privately (`wp-content/uploads/kmbk-license-engine-releases/`) and serve 1-click WordPress updates via `GET /update-check` and 15-minute HMAC-signed `GET /download` URLs.
- **WooCommerce Integration:** Auto-generate keys on order completion, display keys on Thank You pages and order emails, and auto-revoke on refund or cancellation.
- **Direct Stripe & PayPal Webhooks (No WooCommerce Needed):** Point Stripe Payment Links or PayPal webhooks to `/wp-json/kmbk-license-engine/v1/webhooks/stripe` or `/webhooks/paypal`.
- **Customer Self-Service Portal (`[kmbk_license_engine_portal]`):** Buyers log in to view/copy keys, deactivate old staging domains, and download the latest `.zip` release.
- **Bulk Key Generator, CSV Export & Programmatic Issuance API:** Generate 1–100 keys at once, export licenses to CSV, and create keys via `POST /wp-json/kmbk-license-engine/v1/licenses` with `X-KMBK-License-Engine-Secret`.
- **API Activity Audit Logs:** Inspect activations, verifications, update checks, downloads, domains, and IP addresses inside WP Admin.

## Quick Start

1. Upload `kmbk-license-engine.zip` via **Plugins → Add New → Upload Plugin** and activate it on your licensing WordPress site.
2. Go to **KMBK License Engine → Products → Add New Product** (e.g. `My Plugin Pro`, slug `my-plugin-pro`) and set your default tier, seat limit, and feature flags.
3. Copy `sdk/KMBKLicenseEngineClient.php` into your distributed plugin and wire up `$license->is_pro()` / `$license->render_license_form()`.
4. Generate keys under **KMBK License Engine → Licenses**, or install **KMBK License Engine Pro** to automate checkout delivery, updates, and customer self-service.

## License

KMBK License Engine Free is open-source software licensed under the [GNU General Public License v2.0 or later](LICENSE) (`GPL-2.0-or-later`). The drop-in client SDK ([`sdk/KMBKLicenseEngineClient.php`](sdk/KMBKLicenseEngineClient.php)) is additionally licensed under the **MIT License** so you can embed it in both open-source and commercial projects.
