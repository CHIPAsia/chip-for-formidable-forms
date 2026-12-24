# Threat model: CHIP for Formidable Forms
<!-- threat-model-format: 1 -->

## System
CHIP for Formidable Forms is a WordPress plugin that registers CHIP as a payment gateway on Formidable Forms' shared payments layer (`frm_payment_gateways`). It creates hosted-checkout purchases, records pending payments and subscriptions in Formidable's `frm_payments` / `frm_subscriptions` tables, settles them from the browser return and CHIP server callbacks, issues refunds, and runs a renewal cron against saved card tokens. It runs inside the merchant's WordPress site and talks to `https://gate.chip-in.asia`; the repository ships the plugin only (tests, examples, and release tooling do not ship in the plugin zip). Deployment assumed for this draft: one WordPress site per install, internet-exposed public forms, WordPress admin protected by WordPress authentication, Formidable Forms 6.35+ active, and one global CHIP credential pair per site. (assumed)

## Principals
- P1 Anonymous visitor / payer: submits a public Formidable form, pays on CHIP checkout, returns through a browser URL, and can open an emailed card-update link. Controls form field values, the return URL query (`frmchip`, `frmchipst`, `frmchip_card`, `frmchip_key`), and callback requests to `?frmchip_callback=1`; trusted for nothing beyond their own payment.
- P2 CHIP gateway: external payment provider and callback sender. Controls API responses, callback bodies, and the `X-Signature` header; semi-trusted peer whose payload is trusted only after signature verification or an API re-fetch.
- P3 Merchant administrator: authenticated WordPress user with Formidable management capabilities. Controls CHIP settings (`frm_chip_options`), payment actions, refunds, subscription retry/renew/cancel actions, and card-update emails; trusted operator for the site's configuration and payments, subject to nonce and capability checks.
- P4 Other authenticated WordPress user: a logged-in user without the Formidable management capability. Controls only requests to admin AJAX endpoints that accept general WordPress logins; trusted for nothing.
- P5 Contributor / third-party code in the site: a plugin or theme able to call WordPress hooks/filters. Trusted platform boundary for this model; not treated as an attacker unless it exposes a public route. (assumed)

## Assets
- A1 CHIP merchant credentials: stored secret key and brand ID; disclosure allows an attacker to create, query, charge, refund, or cancel purchases as the merchant.
- A2 Payment and order integrity: the mapping between an entry, a payment row, a CHIP purchase, its amount, currency, and status; corruption can fulfil unpaid orders, double-charge, or hide money.
- A3 Recurring token / subscription control: saved-card purchase reference and subscription state; misuse can charge a payer's card, cancel a subscription, or revive a cancelled one.
- A4 Payer and merchant PII: billing email, name, phone, address, and entry/payment history held in Formidable tables and sent to CHIP.
- A5 Public site availability and reputation: public form submission, callback endpoint, return handler, and the renewal cron. (assumed)

## Wanted
- W1 A principal other than the merchant changes a payment or subscription state without authority: marks a payment complete, fails/cancels it, activates or cancels a subscription, or replaces a card token. Where: S1, S2, S3, S6. Why: state changes drive fulfilment and future charges.
- W2 A forged, unsigned, replayed, or wrong-company callback settles or cancels a payment, or a callback accepts payload fields without binding them to the recorded payment and amount. Where: S1, S2. Why: the public callback and return URLs are the trust boundary for money.
- W3 An anonymous visitor or lower-privileged WordPress user reaches a merchant action (refund, retry, renew, cancel, settings, subscription list, card update) through missing or bypassable nonce/capability checks. Where: S2, S3, S4. Why: these actions move money or expose customer data.
- W4 The stored CHIP secret key, public key, card-update key, or recurring token leaks through HTML, JavaScript, logs, redirects, or a cross-account cache/option key. Where: S3, S4, S5, S6. Why: credential or token disclosure crosses the merchant boundary.
- W5 Amount, currency, entry, or purchase mismatch lets a payer settle an order for a different amount or payment (underpayment, cross-entry confusion, partial capture treated as complete). Where: S1, S2, S5. Why: direct monetary loss.
- W6 Script or unsafe output runs in the WordPress admin or frontend from form fields, settings, API messages, or callback/return data (XSS/CSRF/redirect). Where: S2, S3, S4, S5. Why: merchant browser has payment authority.
- W7 The renewal cron charges a cancelled, inactive, non-CHIP, or wrong subscription; retries bypass card-network/consecutive-failure limits; a pending charge is double-settled or never settled. Where: S6. Why: unauthorized card charges and disputed transactions.
- W8 A public callback or renewal/refund path lets an unauthenticated request cause a persistent denial of service or corrupt a shared lock/option. Where: S1, S3, S6. Why: availability of checkout and renewals.

## Not wanted
- No owner-authored exclusions are recorded in this repository yet. (assumed: reviewers should report a concrete boundary violation rather than generic best-practice hardening.)

## Validation
- V1 A finding names the principal, the request/input they control, the exact handler path and the concrete security result (state changed, data disclosed, charge made, or code run), with file and symbol.
- V2 A callback or return finding shows whether the path used signature verification or API re-fetch, why the payload/purchase is bound to the payment row (purchase id, amount/currency, entry), and what happens on a missing/invalid signature.
- V3 A WordPress admin finding shows the reachable request, the missing or bypassable nonce/capability/ownership check, and the resulting money or data effect; an action only an authenticated merchant can do to their own site is not a cross-boundary finding unless a lower principal can trigger it.
- V4 Findings relying on a fact outside the repository (for example CHIP's callback signing policy, proxy/CDN behavior, or a host plugin hook) must state that fact explicitly; unit review is source-only and does not execute code or probe live services.
- V5 No live payment endpoint, credential, or production site is probed; evidence is source traces and the repository's release-metadata/lint checks where relevant.

## Surfaces
### S1 Server callback endpoint
- paths: `includes/controllers/class-chip-callback-controller.php`, `includes/class-chip-settlement.php`
- reached by: P1, P2
- input: raw POST body (`php://input`), `X-Signature` header, `?frmchip_callback=1`, and payload fields `id`, `status`, `purchase.total`, `purchase.currency`, `transaction_data.payment_method`.
- invariants:
  - I1 A callback with a signature header must verify the base64-decoded RSA-SHA256 signature over the raw body with the cached company public key; a missing/unusable key or signature mismatch falls back to a server-side `get_purchase()` lookup or rejects the request (`FrmChipCallbackController::verify_signature`, `FrmChipSettlement::verify_and_settle`).
  - I2 The purchase id from the callback is matched to an existing `frm_payments.receipt_id` before any status change; `apply()` refuses a purchase whose `id` differs from `payment->receipt_id` (`FrmChipSettlement::get_payment_by_purchase`, `FrmChipSettlement::apply`).
  - I3 A paid purchase whose total is below the payment's expected amount is recorded as `pending` and marked `chip_mismatch`, not `complete` (`FrmChipSettlement::amount_matches`, `FrmChipSettlement::apply`).
  - I4 Settlement runs under a per-purchase advisory lock, re-reads the payment under the lock, and returns a retryable error when the lock is busy (`FrmChipSettlement::verify_and_settle`, `acquire_lock`).
  - I5 Public return and callback requests are rate limited per client and per unsettled entry/purchase before outbound CHIP verification calls (`FrmChipHelper::allow_rate_limit`, `FrmChipCallbackController::handle`).
- sinks: `FrmTransLitePaymentsController::change_payment_status()`, payment success/failure triggers, subscription activation, renewal schedule advance.

### S2 Browser return and card-update entry
- paths: `includes/controllers/class-chip-return-controller.php`, `includes/class-chip-renewals.php`
- reached by: P1, P2
- input: query args `frmchip`, `frmchipst`, `frmchip_card`, `frmchip_key`; referral/return URL; card-update link; CHIP purchase status returned by API.
- invariants:
  - I1 The return handler never trusts `frmchipst`; it re-fetches and settles each unsettled CHIP payment for the entry through `FrmChipSettlement::verify_and_settle()` (`FrmChipReturnController::maybe_show_result`, `settle_all`).
  - I2 Card-update links require `hash_equals()` against a site-secret-derived key bound to the subscription id and token id, and refuse cancelled/future-cancel subscriptions before opening checkout (`FrmChipRenewals::card_update_key`, `verify_card_update_key`, `resolve_card_update_request`).
  - I3 Replacing a card requires the new purchase to be `paid`/`preauthorized` and to carry `is_recurring_token` before the subscription token is changed (`FrmChipReturnController::finish_card_update`, `FrmChipRenewals::replace_token`).
  - I4 A return request acts only on a payment whose random per-payment token matches the query token, with a legacy unsettled fallback; confirmation actions run once per payment (`FrmChipReturnController::find_return_payment`, `render_success`).
- sinks: payment settlement and subscription activation, new CHIP checkout creation and token replacement, redirect to CHIP checkout.

### S3 Admin payment and subscription actions
- paths: `includes/controllers/class-chip-payments-controller.php`, `includes/controllers/class-chip-subscriptions-controller.php`, `includes/controllers/class-chip-settings-controller.php`, `includes/controllers/class-chip-hooks-controller.php`
- reached by: P3, P4
- input: `payment_id`, `sub`, `mode`, AJAX nonce, settings POST fields, admin page filters/sort/search parameters.
- invariants:
  - I1 A CHIP refund requires a valid `frm_trans_ajax` nonce, `frm_edit_entries` permission, a `complete` payment with a `receipt_id`, and refunds enabled in settings before calling CHIP (`FrmChipPaymentsController::maybe_handle_refund`).
  - I2 Retry/renew requires a valid `frm_chip_retry_renewal` nonce and `frm_change_settings` permission; cancelled subscriptions are refused and the server maps `mode` to retry vs early renew (`FrmChipSubscriptionsController::maybe_handle_retry`, `can_retry`, `can_renew_now`).
  - I3 Cancel requires a valid `frm_trans_ajax` nonce and `frm_edit_entries` permission, deletes the CHIP recurring token first, then marks the subscription `future_cancel` (`FrmChipSubscriptionsController::maybe_handle_cancel`).
  - I4 Settings updates occur only through Formidable's `frm_update_settings` action and sanitize secret key, brand ID, timing, and payment-method selections before storing (`FrmChipSettingsController::process_form`, `FrmChipSettings::update`).
- sinks: CHIP refund API, subscription status writes, recurring-token deletion, credential/public-key update, merchant-facing AJAX responses.

### S4 Credentials, public key cache, and API client
- paths: `includes/models/class-chip-settings.php`, `includes/controllers/class-chip-app-controller.php`, `includes/class-chip-api.php`
- reached by: P3, P1 (indirectly), P2
- input: merchant-configured `secret_key`, `brand_id`, `test_mode`, `refund`, `due_strict`, whitelist settings; API responses and company UID.
- invariants:
  - I1 API requests are made to the fixed `CHIP_FRM_API_ROOT_URL` with the stored credential as a bearer token; TLS verification defaults to true and only the `frm_chip_sslverify` filter can disable it (`FrmChipApi::request`).
  - I2 The callback public key is cached per company UID under `frm_chip_public_key_<uid>` and refreshed when settings change credentials (`FrmChipAppController::get_public_key`, `FrmChipSettingsController::refresh_public_key`).
  - I3 Credentials and brand ID are stored in the `frm_chip_options` option and read through `FrmChipSettings::get_settings()`; no per-form credentials are supported (`FrmChipSettings::default_options`, `FrmChipAppController::api`).
- sinks: outbound CHIP API calls with bearer credentials, cached public key used for callback verification, admin account-status probe.

### S5 Checkout start and purchase creation
- paths: `includes/controllers/class-chip-actions-controller.php`, `includes/helpers/class-chip-helper.php`, `includes/helpers/class-chip-payment-methods.php`
- reached by: P1, P3
- input: public form submission values, action configuration (amount source, currency, billing field mappings, recurring interval, product name, reference), payment-method whitelist, filters.
- invariants:
  - I1 Amount is computed server-side in minor units from the configured payment action/form entry and a non-positive amount is refused before calling CHIP (`FrmChipHelper::get_amount_in_minor_units`, `FrmChipActionsController::trigger_gateway`).
  - I2 A purchase payload uses the configured brand, server-computed price, fixed currency, `send_receipt=false`, the callback URL `?frmchip_callback=1`, and return URLs built from the stored referer with the `frm_chip_return_url` filter (`FrmChipActionsController::build_purchase_params`, `get_return_url`, `get_callback_url`).
  - I3 A recurring purchase forces `force_recurring=true` and a card-only whitelist; a conflicting non-card whitelist is refused (`FrmChipActionsController::build_purchase_params`, `FrmChipPaymentMethods::CARD_GROUP`).
- sinks: creates CHIP purchase, sends payer PII to CHIP, records pending `frm_payments`/`frm_subscriptions` rows, redirects payer to hosted checkout.

### S6 Renewal engine and cron
- paths: `includes/class-chip-renewals.php`, `includes/class-chip-notifications.php`, `includes/class-chip-install.php`
- reached by: P3, P2 (callback settlement), WordPress cron
- input: subscription rows and `meta_value`, saved token id, next-bill date, retry counters, CHIP charge API response, card-update purchase status.
- invariants:
  - I1 The cron selects only CHIP `active` subscriptions with a valid non-zero due date, and charge attempts are bounded by consecutive-failure and rolling 15-attempt/30-day card-network limits (`FrmChipRenewals::get_due_subscriptions`, `check_retry_allowed`, `count_recent_attempts`).
  - I2 A per-subscription charge lock is acquired before charging and released in `finally`; a busy lock skips without charging (`FrmChipRenewals::charge`, `acquire_charge_lock`, `release_charge_lock`).
  - I3 A renewal creates a new purchase and charges it with the saved token; a `pending_charge` is recorded as `pending` and settled by callback, while the schedule advances only after paid settlement (`FrmChipRenewals::create_renewal_purchase`, `record_payment`, `FrmChipSettlement::advance_renewal`).
  - I4 A cancelled subscription cannot be charged early or through a card-update link, and deactivation clears the renewal cron (`FrmChipRenewals::charge_early`, `resolve_card_update_request`, `FrmChipInstall::deactivate`).
  - I5 An unresolved renewal charge is recorded before the charge request and blocks another charge until settlement or reconciliation confirms its outcome (`FrmChipRenewals::charge_locked`, `reconcile_pending_charge`, `FrmChipSettlement::apply`).
- sinks: CHIP charge API calls, payment row creation, subscription status/date updates, payer and merchant notification emails.

## Global invariants
- G1 Every state-changing admin AJAX handler for CHIP payments/subscriptions verifies a nonce and the relevant Formidable capability before changing state (`FrmChipPaymentsController::maybe_handle_refund`, `FrmChipSubscriptionsController::maybe_handle_retry`, `maybe_handle_cancel`).
- G2 Payment status changes come from a server-side CHIP API lookup or a signature-verified callback and are idempotent via a per-payment lock and current-status check; query/return hints are not trusted (`FrmChipSettlement::verify_and_settle`, `FrmChipReturnController::maybe_show_result`).
- G3 Payment and subscription rows stay tied to the CHIP purchase id used to create them; settlement compares the purchase id and amount before marking complete (`FrmChipSettlement::apply`, `FrmChipSettlement::amount_matches`).
- G4 The plugin registers only CHIP's gateway slug and hooks; it does not create its own payment/subscription tables (`FrmChipHooksController::load_hooks`, `FrmChipAppController::add_gateway`).
