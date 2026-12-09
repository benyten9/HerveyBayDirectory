# Claim Listing MCP V1

The extension registers six tools through Directorist extension API 1. It uses the existing Directorist MCP connection, WordPress Abilities API, confirmation tokens, transactions and idempotency records. There is no separate connection UI or bulk tool.

| Tool suffix | Access and behavior |
| --- | --- |
| `get-schema` | Authenticated reader; effective listing policy, required bounded fields, native statuses and permitted operations. Review decisions appear only for administrators. |
| `get-listing-eligibility` | Authenticated reader; safe availability and a reference to the current account's pending claim. |
| `submit-claim` | Current account only; preview then create one pending native claim, or return a native checkout URL alongside the pending claim. |
| `list-claims` | Own scope by default; explicit `scope: admin` requires administration access. Directory, listing and status filters apply before pagination and totals. |
| `get-claim` | Claimant or authorized administrator. Listing ownership alone does not authorize another claimant's record. |
| `review-claim` | Administrator with native claim and listing edit capabilities; decisions are `approved` or `declined`. |

Prefix each suffix with `directorist-claim-listing-` for MCP, or `directorist/claim-listing-` for a WordPress ability. Claim IDs and listing IDs must be JSON integers. Client-selected authors, payment-proof flags, featured grants, arbitrary metadata and owner replacement fields are absent from the closed schemas.

## Submission and review

First call `submit-claim` with `dry_run: true`, a listing ID, `claimer_name`, `claimer_phone` and `claimer_details`. Their limits are 200, 50 and 5,000 characters. Optional `plan_id` and `order_id` are references resolved against native records. Preview creates no claim, checkout, notification, author marker or entitlement.

Confirm using the same arguments with `expected_version` from `changes.version`, the returned `confirm_token` and a fresh `idempotency_key`. The shared framework binds the current account, arguments, state and extension lifecycle. It rejects stale or expired confirmations and rechecks current access before replay. Submission results identify the claim; use `get-claim` for its safe listing reference.

An equivalent pending submission returns its existing claim. Conflicting evidence or purchase references are rejected. Contact data stays on the private claim record, rather than shared listing metadata. Submission does not change `_user_type`; validated approval sets the native `author` profile marker and changes no WordPress role or capability.

Approval preview names the stored claimant, old and new owner, listing, native plan/featured/status/expiration consequences, profile marker and safe notification roles. Execution rechecks policy, ownership baseline, visibility, payment and native quota under the shared advisory lock. Owner, claim state, listing markers, native entitlement and notification intents commit together. Declines affect only the pending claim. Repeated identical decisions are no-ops. Approved claims cannot be reversed through this API.

Frontend AJAX, REST, legacy helper calls, native claim-review saves, native listing-claim metabox saves and paid-plan callbacks use the same service. Listing admin/REST/frontend writers acquire the same lock before their native update flow. Claimant/listing references and evidence are read-only in the review metabox; a separate bounded review outcome is saved. Claim records are not publicly queryable WordPress posts.

## Native payment prerequisites

Free claims require no purchase. Static-fee claims require a matching purchaser/listing/purpose/currency/amount, a paid native order and sufficient paid payment-ledger entries. Refunds awaiting reconciliation prevent a grant. Checkout can occur after the pending claim exists; review resolves its matching paid purchase server-side.

Pricing-plan claims require an available plan from the listing's directory and a compatible active, unexpired, nonlegacy purchased package with verified settlement and remaining total/featured allowance. Native plan assignment applies expiration and listing-status policy. The existing Pricing Plans MCP payment-adapter restriction also applies; uncertified alternate engines require their native workflow. A supplied or listing-stored featured flag cannot create entitlement. Deactivating Pricing Plans does not convert a paid claim into a free claim.

The Pricing Plans outbox has one accompanying integration change: native plan-assignment events also defer while a Claim Listing transaction is active.

## Settings and widgets

Core `discover-settings`, `get-settings`, `update-settings` and `reset-settings` tools support all nine native Claim Listing configuration fields and the six claim email template fields. Labels, defaults, charging choices and conditional fee visibility come from the native field definitions. The complete native settings merge preserves omitted neighboring values.

| Settings keys | Type and constraints |
| --- | --- |
| `enable_claim_listing`, `admin_only_claimable`, `verified_badge` | JSON booleans. The enable toggle is labeled **Claim Listing** under Extensions → Extensions General. |
| `claim_widget_title`, `claim_now`, `verified_text` | Plain text, at most 200 characters. |
| `claim_widget_description` | Plain multiline text, at most 5,000 characters. |
| `claim_charge_by` | `free_claim`, `static_fee`, or `pricing_plan` when native Pricing Plans claiming is available. Availability is rechecked at execution. |
| `claim_listing_price` | Nonnegative exact decimal **string** in the site's currency, for example `"19.99"`. Native ledger precision and amount limits apply; negative, exponent, float and excess-precision inputs are rejected. |
| `email_sub_new_claim`, `email_sub_approved_claim`, `email_sub_declined_claim` | Plain text subjects, at most 200 characters. |
| `email_tmpl_new_claim`, `email_tmpl_approved_claim`, `email_tmpl_declined_claim` | Email bodies, at most 20,000 characters; WordPress post-safe HTML and native placeholders are preserved. |

All reads and mutations require administrator configuration access. Updates and resets use the existing preview, version, confirmation and idempotency flow. Policy updates affect subsequent eligibility/review checks; they do not transfer ownership or settle payments. Email settings saves do not send mail. Licensing credentials and remote activation/deactivation actions remain outside the generic settings interface.

The native `claim_listing` section and `verified_badge` card widget have typed builder adapters. Supported display labels and custom block ID/classes use core builder serialization. Submission requirements stay in the claim schema. No independent directory claim-enable switch is introduced.

## Delivery and recovery

Non-autoloaded `_directorist_claim_mail_*` options persist notification intents inside the mutation transaction. Claimant/reviewer messages honor native notification preferences and templates. A short scheduled attempt plus an hourly recovery sweep delivers after commit. Failures retain the same intent for a five-minute retry. Successful mail drops the personal payload and retains a deduplication tombstone. Retrying delivery never repeats ownership, entitlement or profile changes.

The native insertion and paid-approval hooks are deferred until after commit; email produced by its listeners is captured as separate durable intents. A hook whose process dies during dispatch retains a `dispatching` record for administrator reconciliation and is not blindly replayed. Native listing-status mail is captured during approval; Pricing Plans retains its own durable assignment event.

SMTP delivery is at least once: a process failure after mail acceptance but before recording success can duplicate delivery. Logical notification intents remain unique. Pending intents contain contact data and should be included in the site's ordinary privacy/retention management. Delivery requires working WP-Cron.

## Compatibility and verification

Existing claims without `_dcl_owner` and `_dcl_policy` lack a reliable ownership/payment baseline. They remain readable and declinable; approval fails closed with instructions to submit a new claim. This implementation does not infer an original owner, force an entitlement or migrate old claims silently. Existing listing plans require a validated replacement entitlement before ownership changes.

The regression scripts remain local under the `/tests` ignore rule and are excluded from commits. With those local scripts available, run on a disposable database named `codex_claim_*`, with current Directorist, MCP Adapter and this extension active:

```sh
wp --path=/path/to/disposable/site eval-file /path/to/directorist-claim-listing/tests/mcp-settings.php
wp --path=/path/to/disposable/site eval-file /path/to/directorist-claim-listing/tests/mcp-integration.php
python3 /path/to/directorist-claim-listing/tests/concurrent-review.py /path/to/disposable/site
```

The integration suite creates test users, listings, claims and ledger fixtures, intercepts outbound mail, and intentionally refuses ordinary databases. Run once with Pricing Plans inactive and once active. It exercises all six tools, alternate abilities, native REST/review/listing saves, payment-proof rejection, refund/owner changes after preview, atomic rollback, privacy/filtered totals, settings/builder preservation, mail recovery and current lifecycle/capability checks. The two-process test verifies exactly one competing native approval wins.

The settings expansion passed 41 focused assertions with Pricing Plans active and inactive, plus the existing integration suite (63 assertions with Pricing Plans, 53 without) on an isolated database using the native payment path. The connected MCP discovery also returned all 15 fields as writable and resettable. PHP syntax and whitespace checks passed.

The original local verification passed 53 assertions without Pricing Plans, 63 with Pricing Plans, and the two-process competing-approval check. Local checks used WordPress 7.1.3, Directorist 8.10.5, MCP Adapter 0.7.1, Claim Listing 2.6.1 and Pricing Plans 4.2.0. PHP syntax and whitespace checks passed. Browser-based admin/badge/dashboard comparison, real gateway settlement and the full external-client/extension compatibility matrix remain release checks. The PRD's linked `docs/mcp/extension-prds.md` is absent from this checkout; the available Directorist extension API and architecture guides governed integration.
