=== Directorist AI ===
Tags: directorist, ai, directory, listings, chatbot
Requires at least: 7.0
Requires PHP: 8.0
Tested up to: 7.1
Stable tag: 1.0.4
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI listing creation, directory imports, visitor chat and native layout assistance for Directorist.

== Description ==

Directorist AI works with your site's saved directory fields, listings and available capabilities. It provides listing assistance, reviewed imports, visitor answers, public listing readiness and native builder workflows.

Directorist is required. Layout generation also requires the matching Directorist Gutenberg, Elementor or Divi integration and a supported native editor version. See the compatibility matrix supplied with each release for the combinations actually verified.

Managed AI requires a Directorist AI license and available credits. The production store and service identity is supplied with the package. Site owners enter their license key, not service credentials. Existing explicitly configured WordPress provider routes remain available.

== Installation ==

1. Install and activate the compatible Directorist core release.
2. Install the directorist-ai ZIP and activate Directorist AI on the intended site.
3. Connect the site's license in the Directorist AI settings.
4. Install the relevant native builder and Directorist integration if layout assistance is required.

An earlier directorist-ai-pro beta installation can coexist during installation. Activating the new canonical plugin retires the old per-site activation. Saved settings, conversations, usage and license records retain their existing storage identities. No uninstall operation is required. Network activation is unsupported.

== External services ==

Managed requests send the relevant prompt and permitted site context to the configured Directorist AI service. Service requests use the linked credit account. A site administrator may explicitly configure an alternative WordPress AI provider. Static interface translations do not require a visitor model request.

== Changelog ==

= 1.0.4 =
* Compatibility: Fix a fatal error that stopped every Reviewed Import on Directorist 8.12.1 and later. Import, listing generation and visitor chat now use each directory's own configurable price ranges, including deprecated values that core still keeps on saved listings.
* Compatibility: Keep visitor chat reviews and the fast native listing search working on Directorist 8.9.4 through 8.12.2 (each audited release), instead of switching them off on any version other than 8.9.4.
* Visitor chat privacy: Answer only from what the public single listing shows. Fields that are absent from the listing layout, hidden by conditional logic, hidden maps and coordinates, map-only addresses and fields that a pricing plan removes from that listing are no longer released in cards, comparisons, direct answers or history. Agent Readiness uses the same disclosure rules.
* Visitor chat accuracy: Report an unset switch or an unticked option as not listed, never as a confirmed "No". Replies that state such a value as a definite negative are rejected and repaired, and earlier answers recorded under the old behavior are withheld rather than replayed.
* Layout generation: Retry oversized initial builder requests with a smaller supported control set, and acquire builder catalog locks in a consistent order to prevent contention.
* AI routing: Require an explicit provider and model for new own-provider assignments. Existing automatic own-provider assignments keep working and show as ready, and resetting every task to the default saves again. Connection and service errors use clearer wording.
* Reliability: Conversation retention and privacy erasure keep progressing even when many chats were left waiting for input. Abandoned waiting runs expire after a configurable grace period, approvals stay available while their operation is unresolved, erasure also cancels reserved approvals, and an interrupted first install recovers automatically.
* Reliability: Prevent deadlocks when the builder catalog cache is prepared concurrently, and retry transient database deadlocks for safe operations.
* Visitor chat speed: Answer simple questions about a listing (address, contact, hours, price, rating) instantly from the listing itself, with no model call, in English and in the bundled Swedish, Arabic, French, German and Spanish translations.
* Visitor chat answers: Say clearly when a site does not list a detail and suggest the next step, give comparisons and broad searches one distinguishing fact per listing, and keep comparisons visible while scrolling.
* Visitor chat: When a request cannot be answered as asked, offer "Did you mean" or "Try asking" suggestions built from the site's own directories, categories and field labels. Status chips are accessible, and workflow details and failure messages are localized.
* Visitor chat privacy: Builder-designed single listing pages in Gutenberg, Elementor and Divi now decide which fields chat may disclose, the same as the native layout. Agent Readiness follows the same rules.
* Quality: Managed AI uses the full output and context the selected model supports for layouts, listings and chat, instead of a fixed 8,192-token limit. Larger pages and longer listings are no longer cut short.
* Layout generation: Faster builder runs that skip repeated catalog validation and duplicate reads, and recover when discovery stalls.
* Price ranges: Keep every configured range, normalize aliases and keep large prices exact.
* AI routing: Check an own-provider connection before saving, with a cached readiness preflight. The grace period for abandoned waiting runs can be configured.
* Licensing: License checks keep working when the store no longer returns a site token.
* Layout generation: Builder guidance now matches the blocks and settings each builder accepts. A rejected draft explains which settings to change, and a single stalled response no longer ends the run.
* AI routing: Own-provider requests can take up to 150 seconds for chat, 180 seconds for layouts and 120 seconds for images (previously 25, 60 and 25), so reasoning models and large layouts finish instead of timing out.
* Compatibility: Verified with Elementor 4.4.2 and with MySQL 9.6.

= 1.0.1 =
* Layout generation: Apply a combined heading, search button and listing card redesign as one native editor change while preserving the page's directory, search fields and pagination.
* Contextual editing: Change the card surface and listing title colors together. Preserve unrequested controls, saved variants and dynamic bindings.
* Gutenberg: Resolve natural-language requests for a uniquely identified block and report when a block locator must be refreshed. Recover preparation after a native autosave.
* Elementor: Preserve the selected widget when supported scalar settings still use defaults. Use the native editor's verified defaults and bindings to decide which settings can change.
* Visitor chat: Keep broad search introductions concise while rendering the matching cards. Retain the evidence needed for ranking, requested details, comparisons and follow-up questions.
* Visitor chat: Improve pricing and currency accuracy, use the listing's verified contact destination and ground suggested follow-ups in the current conversation.
* Listing generation: Improve term and field guidance, preserve the native form during failures and show relevant recovery actions in the conversation.
* Directory generation and import: Improve proposal validation and preserve the destination directory's saved schema and native settings when applying supported changes.
* Visitor chat: Show the welcome state immediately for new visitors. Refresh initial suggestions and validate saved history after the chat opens.
* Visitor chat: Restore recent verified conversations from a browser snapshot scoped to the site, account, session, directory and language. Retain typed drafts during synchronization and keep history clearing in sync across tabs.
* Visitor chat: Open listings and other destinations in a new tab while keeping the conversation visible. Close the selected-listings menu when starting a comparison.
* Credits: Select a credit pack in Directorist AI and open its checkout in a new tab.
* Installation and updates: Detect the canonical plugin when uploading the ZIP and receive licensed updates through the Directorist store.

= 1.0.0 =
* Adopt the Directorist AI product identity while preserving beta storage compatibility.
* Add managed AI, multilingual visitor chat, reviewed imports, readiness and contextual native layout assistance.
* Preserve saved conversations and native permissions across compatible catalog changes.
