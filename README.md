# KMBK License Engine — Self-Hosted License Server

Run your own full-featured software licensing server directly on any standard **cPanel / PHP WordPress site** — no FOSSBilling, no Docker containers, and no recurring third-party licensing fees. Works for WordPress plugins, themes, all-access bundles, and custom PHP applications.

## Free Core Features (v1.1.2)

- **Unlimited Products, Bundles, Licenses & Activations:** Manage plugins, themes, PHP apps, and **Product Bundles / All-Access Pass** master keys with custom key format patterns (`{PREFIX}-XXXX-XXXX-XXXX-XXXX`), customizable seat limits, expiration dates, and self-service **Free Trials** (`trial_days`).
- **Staging & Local Domain Exemptions + Multisite Support:** Automatically exempts local & staging domains (`localhost`, `*.local`, `*.test`, `staging.*`, `dev.*`, `*.wpengine.com`, `*.kinsta.cloud`, etc., plus custom wildcard patterns) from consuming paid seats, and preserves WordPress Multisite subdirectory paths.
- **Cryptographic Offline Response Signing (Ed25519 / HMAC):** Signs `/activate` and `/verify` payloads with an Ed25519 keypair (via `ext-sodium`, with HMAC-SHA256 fallback) so distributed plugins can verify offline cached state and resist `wp_options` tampering.
- **Security & Proxy Controls:** Domain/IP wildcard blocklist, per-IP rate limiting, and optional Cloudflare / reverse-proxy header trust (`CF-Connecting-IP`, `X-Forwarded-For`).
- **Core REST API (`/wp-json/kmbk-license-engine/v1/`):**
  - `POST /activate` — Activate a license (staging-aware, bundle-aware, returns `instance_id` & Ed25519 signature)
  - `POST /deactivate` — Free up a seat by domain or `instance_id`
  - `POST|GET /verify` — Validate status, tier, entitlements, bundle coverage & signature
  - `POST /trial` — Self-service one-time free trial provisioning per domain/email
  - `POST /feedback` — Opt-in plugin deactivation feedback collection
- **Full Admin License Management & WP-CLI:** Edit existing licenses (quick `+30d/+90d/+1yr` renew, notes, entitlements, beta opt-in), filter by product/status/type/expiring, paginate, run bulk actions, and manage keys from the terminal with `wp kmbk-license` (`list`, `generate`, `info`, `activate`, `revoke`, `extend`, `sync-github`).
- **Automated Delivery & Expiry Reminder Emails:** Customizable delivery emails PLUS scheduled renewal reminder emails (e.g. `30, 7, 0, -7` days around expiration) with `{renewal_url}` and `{days_remaining}` merge tags.
- **Unified WordPress SDK & Standalone PHP SDK (MIT Licensed — 1-Click Download in WP Admin):**
  - [`sdk/KMBKLicenseEngineClient.php.txt`](sdk/KMBKLicenseEngineClient.php.txt) (downloads as `KMBKLicenseEngineClient.php` from **Dashboard** or **Products**): Supports both **Plugins and Themes**, native WordPress Auto-Updates (`no_update`), fresh signed URL refresh & SHA-256 verification on `upgrader_pre_download`, Ed25519 signature verification, `start_trial()`, and opt-in deactivation feedback modal (`enable_deactivation_feedback()`).
  - [`sdk/KMBKLicenseClientStandalone.php.txt`](sdk/KMBKLicenseClientStandalone.php.txt) (downloads as `KMBKLicenseClientStandalone.php`): Zero-WordPress-dependency PHP client with JSON file cache, 72h offline grace, and Ed25519 verification.

## Extend with KMBK License Engine Pro (`kmbk-license-engine-pro` v1.2.0)

- **Protected `.zip` & S3 / Cloudflare R2 Auto-Update Server:** Serve 1-click plugin & theme updates with Beta/Pre-release channels, version history rollbacks, SHA-256 checksums, rich WP modal icons/banners/upgrade notices, Nginx guidance, and optional SigV4 S3/R2 pre-signed URL offload.
- **GitHub Release Sync (Stable & Beta):** Sync public or private GitHub Releases (including optional prereleases into Beta channel) via webhook, WP-Cron, or manual Sync Now.
- **WooCommerce Variations, Subscriptions & My Account Tab:** Map WooCommerce Variable Products to per-tier seats/validity/entitlements, handle full WooCommerce Subscriptions lifecycles (renewal, on-hold, cancel, expire, plan switches), and embed a native **My Account → Licenses** tab.
- **Hardened Direct Stripe & PayPal Lifecycle Webhooks + Outbound Webhooks:** Mandatory cryptographic signature verification (including PayPal's official Verify Webhook Signature API), subscription renewals, refunds/disputes, and HMAC-signed Outbound Webhooks for CRMs/Zapier/Slack.
- **Passwordless Magic-Link Customer Portal (`[kmbk_license_engine_portal]`):** Guest buyers sign in via 30-minute email magic link, copy keys, manage/pre-register domains, download rollbacks/betas/bundle plugins, and click Renew/Upgrade.
- **Full Authenticated Admin CRUD REST API, CSV Import/Export, Analytics & Filtered Audit Logs:** Manage `/licenses`, `/products`, and `/activations` via API, import keys from EDD/Freemius/LMFWC CSVs, and track version adoption, PHP/WP telemetry, and deactivation feedback.

## License

KMBK License Engine Free is licensed under `GPL-2.0-or-later`. Both drop-in SDK templates ([`sdk/KMBKLicenseEngineClient.php.txt`](sdk/KMBKLicenseEngineClient.php.txt) and [`sdk/KMBKLicenseClientStandalone.php.txt`](sdk/KMBKLicenseClientStandalone.php.txt)) are additionally licensed under the **MIT License**.
