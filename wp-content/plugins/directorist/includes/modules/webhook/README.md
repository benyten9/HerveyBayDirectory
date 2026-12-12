# Directorist outbound webhooks

Start at **`init.php`**. It explicitly loads the module files in dependency order;
`class-module.php` is the composition root. Dependencies are passed through
constructors. Domain adapters, storage, payload handling, delivery, and admin/REST
interfaces each have their own classes. `events/exports/` contains separate listing,
author, directory-field, and order exporters; providers add the captured business context to events.

## Administration

Enable **Directorist → Settings → Other → Enable Webhooks**, then save changes.
The **Directorist → Webhook** menu appears immediately. The feature defaults to disabled. Only users with `manage_options` can manage feeds,
view payloads, send synthetic tests, or reveal/rotate signing secrets.

A feed has a name, enabled status, public HTTP/HTTPS destination, event selection,
optional directory scope, HTTP method, request format, custom headers, and either
all available fields or selected mappings. New feeds default to disabled. All
available fields refers to the registered export schema, never raw metadata.

The Webhook Feeds screen provides inline enable switches, event trigger badges,
and edit/delete actions. Select **Add Webhook** to open the feed editor. Custom
headers and selected payload fields reveal repeatable mapping rows. Payload
values use grouped menus with readable field names; stored field paths stay
unchanged. Event triggers use domain groups, checkmarks, and removable chips.
**Directory Scope** appears directly below **Event Trigger** in the main form.
Saved feeds also expose **Test Delivery & Signing**. **Directorist →
Settings → Other → Webhooks → Enable Delivery History** controls history recording.
This separate toggle defaults to on and uses the normal Save changes flow.
An explicitly saved off setting remains off.
When enabled, **Delivery History** opens from the feed screen navigation.

Supported methods: POST (default), GET, PUT, PATCH, DELETE. Formats: JSON (default)
and URL-encoded form. GET puts URL-encoded fields in the query and has no body.
Request bodies are limited to 256 KiB; final URLs to 8 KiB; headers to 50 (8 KiB/value, 64 KiB total); selected
mappings to 100. Selected Fields lists the complete registered catalogue, grouped
by Listings, Listing Owner, Orders, Contact Forms, and Reviews. Directory-defined
fields have their own Listing Form Fields and Listing Custom Fields groups, with
their saved labels and directory names. A registered field may be mapped even when
some selected events do not supply it: missing or unrelated values become null.
Unknown fields are rejected. Literal values are sent exactly as configured.

Tests use synthetic samples and the last saved configuration. They set `is_test`
to true even for mapped payloads. A disabled individual feed can be tested while
the global feature is enabled. No real listing, order, or review is changed.

Delivery History provides feed/event/status/date/test filters, pagination, request
payloads, redacted headers, response excerpts, attempt timing, and manual retry.
Dates are UTC. Header values and signing secrets are masked in regular API
responses. Query values are redacted from history destination URLs. The editor
shows the configured URL to an authorized administrator.

With history off, history navigation and its list/detail/manual-retry API routes
are unavailable. Deliveries still run asynchronously with automatic retries.
The queue temporarily stores the request snapshot and retry counters; it does not
write attempt records or retain response details. Terminal requests are cleared,
and their temporary records are removed in bounded background cleanup. A minimal
idempotency marker survives until event fan-out has checkpointed, preventing
interrupted fan-out from creating another delivery for the same feed/event. Completed event snapshots are
also removed while history is off. Pending work and active worker leases are
protected. Previously recorded history keeps its existing 30-day retention;
turning history on does not restore discarded results.

Editing or rotating a feed increments its revision and cancels unsent work from
older revisions. Disabling/deleting a feed cancels its unsent work. Disabling the
global feature stops event capture and delivery and cancels the backlog; re-enable
captures new events only. Requests already transmitted can complete. Configurations
and history remain until retention/uninstall policy removes them.

## Events and payloads

| Domain | Events |
| --- | --- |
| Listing | `listing.created`, `listing.updated`, `listing.status_changed`, `listing.deleted` |
| Order | `order.created`, `order.updated`, `order.status_changed` |
| Review | `review.created`, `review.updated`, `review.status_changed`, `review.deleted` |
| Contact form | `contact.submitted` |

`contact.submitted` fires once after a listing contact form completes successfully,
after all configured owner/admin notifications succeed. Failed nonce checks,
disabled email notifications, and failed sends do not emit it. The existing
`atbdp_listing_contact_owner_submitted` action now receives a sanitized submission
array (`listing_id`, `sender_name`, `sender_email`, `message`); callbacks that take
no arguments continue to work. The webhook provider does not observe individual
email notifications, so sending to both recipients does not duplicate the event.

Fields under `data.contact` are `id` (a submission UUID), `listing_id`,
`sender_name`, `sender_email`, `message`, and
`submitted_at` (UTC ISO 8601). The original plain-text message is exported, rather
than the rendered notification email. The sender name may be empty when the form
hides that field. Directory scope matches the contacted listing. Separate
submissions receive separate IDs, even if their contents match; retries retain the
original snapshot. No submission database table is added. Contact fields appear
under **Contact Forms** in the event and payload selectors and synthetic tests use
only the registered example data.

This event intentionally includes the contact sender's email and message for lead
integrations. Recipient addresses, email headers, visitor IP, authentication
data, and arbitrary POST fields are excluded. Choose selected mappings if a
receiver only needs part of the submission.

WordPress and Directorist hooks feed a collector. It retains the earliest state
and compares it with final persisted data at shutdown, after metadata and terms
are saved. Notifications for the same entity in one request are coalesced. These
are final-state events: intermediate transitions within one request are not replayed.
Autosaves, revisions, auto-drafts, no-op writes, and review replies are excluded.
Creation does not also emit an update. Permanent deletions use a pre-delete snapshot.

Automatic events now have two background stages. The originating operation only
captures an allowlisted snapshot and inserts one row in `directorist_webhook_events`;
it does not scan feeds, resolve extension fields, run delivery-decision/payload
filters, or make HTTP requests. WP-Cron restores that snapshot, resolves fields,
then prepares matching deliveries in batches of at most 25 feeds with a 20-second
time budget. The existing delivery worker performs signed HTTP transmission.
Minimal snapshot capture and a durable database write remain synchronous so an
accepted event cannot disappear between the business operation and background work.

Feed configurations created or revised after capture do not receive the earlier
event. A routing cursor, atomic lease, persisted resolved fields, and the unique
feed/event delivery key let interrupted jobs resume without replacing already
prepared requests. Preparation failures retry after 1, 5, and 30 minutes; invalid
snapshots are terminal. Global disable cancels both queues. Synthetic management
tests still validate their payload immediately, while their HTTP requests are queued.

`status_changed` includes the previous status inside the affected entity object.
Listings additionally expose `listing_status` and `previous_listing_status` for
expiration state. Order events observe the current order repository, including
`directorist_order_before_silent_update`. Previous status values are included in
All Data status-change payloads but are not selectable Request Body mappings.
Direct SQL writes by extensions require an explicit event provider.

The event envelope contains event identity, occurrence time, site URL, test flag,
and canonical entity objects:

```json
{
  "event_id": "uuid",
  "event": "listing.created",
  "occurred_at": "2026-10-27T10:00:00Z",
  "site_url": "https://example.com",
  "is_test": false,
  "data": {
    "listing": {
      "id": 123,
      "title": "Example listing",
      "directory_id": 12,
      "directory_type_slug": "restaurant",
      "is_featured": false,
      "custom_fields": { "custom-url": "https://example.com/booking" }
    },
    "author": { "id": 1, "display_name": "Example author" }
  }
}
```

The event registry is the field catalogue; query `/webhooks/events` for its current
mapping paths. Core providers export each entity once:

| Event | Objects under `data` |
| --- | --- |
| Listing | `listing`, `author` |
| Order | `order`, `author` |
| Contact form | `contact`, `listing`, `author` |
| Review | `review`, `listing`, `author` |

`listing` always includes `id`, `title`, `url`, `slug`, `content`, `excerpt`,
`author_id`, `directory_id`, `directory_type_slug`, `directory_name`, `status`,
`listing_status`, `created_at`, `updated_at`, `is_featured`, `latitude`, `longitude`,
`categories`, `locations`, `tags`, `thumbnails`, and `custom_fields`.
Taxonomies are arrays of `{id, name, slug}` objects; coordinates are numbers or null;
thumbnails are deduplicated `{id, url, alt, width, height}` image objects.

Additional presets registered in the directory builder appear directly under
`listing`, using their saved `field_key`: for example `data.listing.phone` or
`data.listing.pricing`. Pricing is one object containing `pricing_type`, `price`,
`price_range`, and `price_unit`. Presets already represented by the required core
properties (title, content, excerpt, featured state, map coordinates, taxonomies,
and images) are not emitted a second time under their form-widget keys. Unregistered
presets and unrelated post metadata are not exported.

All configured custom fields, including administrator-only and category-specific
fields, appear under `listing.custom_fields` using their exact saved field keys.
Mapping path segments percent-encode special characters (`custom.key` becomes
`custom%2Ekey`); the JSON field key itself remains unchanged. Zeroes, arrays,
booleans, and missing null values preserve their types.

`author` contains the listing author's profile and Directorist business contact
fields. `order` contains every column in the current orders table, with decimal
amounts retained as strings; the associated listing is identified by `order.listing_id`
and its full data is not captured or exported for order events. Directory matching
uses private routing context resolved from that listing. Native table columns are
exported as data without additional order-source adapters. `contact` contains the
submission UUID, listing ID, sender name/email, message, and submission time. `review` contains review
identity, listing/author references, author name/URL, content, rating, type, parent,
moderation status, and dates. Orders without a listing have null author
context and match only All directories.

Each field has one canonical mapping path; for example `data.listing.title`,
`data.author.email`, `data.order.amount`, `data.contact.message`, and
`data.review.rating`. Selected mappings can use the full catalogue; unrelated
or missing values become null. Unknown paths are rejected. Whole objects may
also be mapped. Selected mappings replace the envelope; event IDs remain available
in the signing headers.

Snapshots retain the captured builder values, directory slug, and author details
through background processing, retries, and deletion. Routing directory context
is stored privately in the event inbox, outside the outbound body. Core capture
does not enumerate all directories or query table schemas; catalogue discovery
runs only for management requests. Reviewer email/IP, account credentials, session
tokens, edit locks, and unrelated plugin metadata are excluded. View-counter and
edit-lock writes alone do not emit listing events.

## Delivery and recovery

The four site-prefixed tables are the durable source of truth. WP-Cron schedules
immediate processing and a one-minute recovery sweep. Each bounded worker batch
claims rows atomically with a unique lease; stale workers cannot finalize newer
claims. Expired leases record an unknown transmission outcome and retry safely.

HTTP requests time out after 20 seconds. HTTP 2xx succeeds. Network/DNS failures,
408, 425, 429 and 5xx retry after 1, 5 and 30 minutes (four automatic attempts total).
A longer valid Retry-After is honored up to 24 hours. Validation failures, redirects
and other responses are terminal. Failed prepared requests can be retried manually
only when the original feed revision is still current and enabled; this starts a
new bounded retry cycle and preserves the delivery ID and historical attempts.
When history is enabled, payload-preparation failures remain visible and cannot be retried as an
empty request. Fix the configuration and send a new test instead.

Delivery is **at least once**, with no ordering guarantee. Receivers should enforce
idempotency using `X-Directorist-Delivery-ID`. An event shared by multiple feeds has
one event ID and a distinct delivery ID per feed. Payload snapshots are built once;
retrying does not reload a more recent entity. WP-Cron is traffic-dependent: a site
needing predictable execution should run WordPress cron from a system scheduler.
An admin notice identifies work overdue by more than ten minutes.

Recorded completed/failed/cancelled history expires after 30 days, in daily bounded cleanup
batches. Pending/processing/retrying rows are not removed by retention. Tables and
queues are site-specific on multisite.

## Storage installation

The module creates four site-prefixed tables for feeds, captured events, deliveries,
and attempts. The idempotent installer records an installed flag only after the
required tables, columns, indexes, and timestamp precision are verified. Failed
installation is reported to administrators and retried on enablement. Deactivation
clears cron schedules; disabling cancels unsent work while retaining configuration
and history. Uninstall removes these tables when Directorist's existing
`enable_uninstall` preference permits it.

## Transport protections and receiver verification

Save-time and send-time URL validation rejects credentials in URLs, fragments,
private/loopback/link-local/reserved IPs and unsafe IPv6 transition destinations.
Every resolved address must be public. URLs are normalized with the WordPress Requests IRI parser before snapshotting and signing, so path/query bytes match the actual HTTP request. The cURL connection is pinned to an approved
address to prevent DNS rebinding. Redirects and proxy forwarding are disabled; TLS
verification stays enabled. If safe address pinning is unavailable, delivery fails
with an administrative error rather than using an unpinned transport. No option
allows requests to internal destinations.

WordPress REST cookie authentication requires the normal REST nonce. Application
passwords can use the same API under a user with `manage_options`. Regular REST
responses never reveal the signing secret; explicit reveal/rotation is private and
non-cacheable. Database snapshots include required integration credentials and
payloads: protect database access and backups as you would WordPress credentials.

Requests carry:

- `X-Directorist-Event`
- `X-Directorist-Event-ID`
- `X-Directorist-Delivery-ID`
- `X-Directorist-Timestamp` (Unix seconds)
- `X-Directorist-Signature` (`v1=` plus lowercase HMAC-SHA256 hex)

Verify against the exact incoming method, encoded request path/query, and raw body:

```php
$timestamp = (int) $_SERVER['HTTP_X_DIRECTORIST_TIMESTAMP'];
$target = $_SERVER['REQUEST_URI']; // Exact path and query, preserving encoding/order.
$body = file_get_contents( 'php://input' ); // Empty for GET.
$message = $timestamp . "\n" . strtoupper( $_SERVER['REQUEST_METHOD'] ) . "\n" . $target . "\n" . $body;
$expected = 'v1=' . hash_hmac( 'sha256', $message, $signing_secret );
$valid = abs( time() - $timestamp ) <= 300
    && hash_equals( $expected, $_SERVER['HTTP_X_DIRECTORIST_SIGNATURE'] ?? '' );
```

Reject invalid or old signatures before processing, then atomically deduplicate
delivery IDs. Each retry receives a fresh timestamp/signature. Rotation invalidates
pending work; update the receiver with the new secret. Request filters run before
final URL/header validation and signing. Transport/signing headers are reserved.

## Extension API

### Optional extension hooks

Core contains no integration ownership or service-specific policies. The third
argument of `directorist_webhook_ready` advertises supported optional hook names;
existing callbacks accepting two arguments continue to work.

- `directorist_webhook_validated_feed_config` filters the validated configuration
  and receives the original input. Extensions validate and append their own
  metadata; they must not bypass validation of core fields.
- `directorist_webhook_should_deliver` (existing) controls event preparation.
- `directorist_webhook_can_send` filters `true` immediately before transmission,
  receiving the delivery and current feed. Return a boolean; only `true` allows
  transmission. Core cancellation, revision and enabled checks still apply.
- `directorist_webhook_response_secrets` filters the array of response-redaction
  secrets, receiving the delivery, feed and final request arguments.
- `directorist_webhook_feed_presentation` filters the API representation,
  receiving the feed and reveal-secret flag.
- `directorist_webhook_delivery_presentation` filters delivery history output,
  receiving the delivery. The stored request is not included in the output.
- `directorist_webhook_event_prepared` receives a cloned resolved event in the
  background before feed routing, even without matching feeds. It may run again
  during recovery; observers must deduplicate by event ID. Observer errors are
  reported without blocking feed routing.

Filters preserve existing behavior when no extension is listening. Extensions
own activation, deactivation, credential checks, metadata, and redaction policy.

Use `Directorist\Modules\Webhook` namespaces. Interfaces and DTOs use PHP 7.4 native
types. WordPress callbacks that must preserve mixed values document that boundary.
Register extensions before `init` priority 20.

| Hook | Arguments / return |
| --- | --- |
| `directorist_webhook_register_events` | Action: `Event_Registry` |
| `directorist_webhook_register_providers` | Action: `Provider_Registry`; call `register(Event_Provider)` |
| `directorist_webhook_ready` | Action: `Event_Dispatcher`, `Event_Registry` |
| `directorist_webhook_payload` | Filter: array payload, `Event`, `Feed`; return array |
| `directorist_webhook_should_deliver` | Filter: bool, `Event`, `Feed`; return bool |
| `directorist_webhook_request_args` | Filter: request array, `Delivery`; return array |
| `directorist_webhook_before_delivery` | Action: `Delivery` |
| `directorist_webhook_after_delivery` | Action: `Delivery`, `Delivery_Result` |
| `directorist_webhook_error` | Action: exception class name only; no secrets/payloads |

Field resolvers, delivery-decision filters, and payload filters run in background
preparation for automatic events. They receive captured event data and must not
read the original request's `$_POST`, `$_REQUEST`, current user, or other mutable
request context. Register and capture any additional required fields in an event
provider. A persisted resolved snapshot is reused after worker restarts.
Payload filters execute before each matched feed's request snapshot is persisted;
recovery skips stored requests. A crash before persistence can repeat a filter, so
callbacks must tolerate repeated execution. Request
filters execute for each attempt. Before/after actions observe delivery attempts;
after-action failures cannot cause a successful delivery to be retried. Invalid
filter output fails safely and is visible in history/administrative diagnostics.

Register and emit a new event without modifying core:

```php
add_action( 'directorist_webhook_register_events', static function(
    \Directorist\Modules\Webhook\Events\Event_Registry $events
): void {
    $events->register( 'booking.reservation_created', 'Reservation created',
        [ 'booking' => 'object' ],
        [ 'booking' => [ 'id' => 123, 'listing_id' => 456 ] ]
    );
} );

add_action( 'directorist_webhook_ready', static function(
    \Directorist\Modules\Webhook\Events\Event_Dispatcher $dispatcher
): void {
    add_action( 'my_booking_saved', static function( int $id, int $listing_id, int $directory_id ) use ( $dispatcher ): void {
        $dispatcher->dispatch( 'booking.reservation_created',
            [ 'booking' => [ 'id' => $id, 'listing_id' => $listing_id ] ], $directory_id
        );
    }, 10, 3 );
} );
```

For a reusable domain adapter, implement `Contracts\Event_Provider` with
`register_events(Event_Registry): void` and
`register_hooks(Event_Dispatcher): void`, then register it with the provider registry.

Add fields to an existing event so they appear in the payload mapper:

```php
add_action( 'directorist_webhook_register_events', static function(
    \Directorist\Modules\Webhook\Events\Event_Registry $events
): void {
    foreach ( [ 'listing.created', 'listing.updated' ] as $name ) {
        $events->register_fields( $name, [ 'inventory_code' => 'string' ],
            static function( array $data ): array {
                return [ 'inventory_code' => (string) get_post_meta( (int) $data['listing']['id'], '_inventory_code', true ) ];
            }, [ 'inventory_code' => 'EXAMPLE-123' ]
        );
    }
} );
```

Resolvers are invoked in background preparation, before matching feeds; synthetic tests
use samples and do not query real entities. Adding a field does not create a new
mutation observer: providers should emit their own event when their custom data
changes independently of core export fields. Field types are string, integer,
number, boolean, array or object; missing optional fields are null. Duplicate event
names and core field replacements are rejected.

## Management REST API

All routes use `directorist/v1` and require an enabled feature and `manage_options`.

| Methods | Path |
| --- | --- |
| GET | `/webhooks/events` (events and available directories) |
| GET / POST | `/webhooks` (50 feeds/page; create) |
| GET / PATCH / DELETE | `/webhooks/{id}` |
| GET | `/webhooks/{id}?reveal_secret=1` (explicit secret reveal) |
| POST | `/webhooks/{id}/rotate-secret` |
| POST | `/webhooks/{id}/test` (`event` body key) |
| GET | `/webhooks/deliveries` (25/page) |
| GET | `/webhooks/deliveries/{id}` |
| POST | `/webhooks/deliveries/{id}/retry` |

Feed bodies use `{name, enabled, revision, config}`. Config keys: `url`, `method`,
`format` (`json`/`form`), `events`, `directories` (empty = all), `headers` (object),
`payload_mode` (`all`/`selected`) and `mappings` (`{key,type,value}` rows; type is
`field`/`literal`). An unchanged masked header preserves its stored value. Sending
a stale revision returns HTTP 409; successful edits increment the revision.
History filters: `feed_id`, `event`, `status`, `is_test` (0/1), `after`, `before`
(YYYY-MM-DD UTC, inclusive), and `page`. Feature-disabled access returns HTTP 403.

## Local development checks

`tests/` is ignored and is not distributed with the repository. When the local QA
scripts are available, run the following checks against a development database:

```sh
php tests/php/webhook/run.php
wp eval-file tests/wp-cli/webhook-async-smoke.php --skip-themes
wp eval-file tests/wp-cli/webhook-export-fields-smoke.php --skip-themes
node tests/webhook-payload-options-smoke.cjs
node tests/webhook-settings-layout-smoke.mjs
wp eval-file tests/wp-cli/webhook-smoke.php --skip-themes
wp eval-file tests/wp-cli/webhook-contact-smoke.php success --skip-themes
```

The WordPress suite uses transactions, synthetic fixtures, and intercepted HTTP;
it never sends event data to an external endpoint and restores settings/cron state.
The contact suite exercises the production AJAX callback in separate processes
because that callback terminates the request. Run it with each scenario: `success`,
`owner-only`, `admin-only`, `owner-failure`, `admin-failure`, `invalid-nonce`,
`emails-disabled`, `no-recipients`, `webhooks-disabled`, `feed-disabled`, `mapped`,
`anonymous` (hidden name field), and `invalid-listing`. Contact tests intercept
both mail and HTTP and roll back their fixtures at shutdown.
Run it on a development database. Build the React entry with the existing default
webpack configuration; settings assets use the separate Vue build configuration. Compiled
bundles and dependency manifests are committed alongside their sources.
