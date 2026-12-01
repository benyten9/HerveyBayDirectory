<?php
/**
 * Deterministic visitor replies for the simplest fully structured field reads.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\Orchestration;

use DirectoristAIPro\Capabilities\Context;

// phpcs:disable Squiz.Commenting.FunctionComment,Squiz.Commenting.VariableComment,Squiz.Commenting.FunctionCommentThrowTag -- Closed native visitor producer contract.

/**
 * Compose the visitor message for one listing's verified field reads without a model call.
 *
 * Eligibility is deliberately narrow. The plan must be the server's own strict-pattern reference shortcut (never a
 * model-authored plan), the delivered evidence must be one successful single-listing read of fields whose wording is
 * fully determined by their value, and the conversation's reply language must be English or have installed
 * translations of every sentence used. Anything else returns null and the ordinary response writer runs unchanged.
 * The returned reply still passes VisitorReply::validate, the signed proof and the history verifier, exactly like a
 * model reply; this class never alters a fact value.
 */
final class VisitorFastAnswer {
	/** Fields whose reply wording is fixed by their native value. */
	private const FIELDS = array( 'title', 'address', 'phone', 'email', 'website', 'price', 'pricing', 'hours', 'open_now', 'rating', 'review_count', 'description' );
	/** Longest scalar published value spoken in a sentence. */
	private const MAX_VALUE = 300;

	/**
	 * Build a validated-by-caller reply, or null when the writer must answer.
	 *
	 * @param array   $run      Owned run whose checkpoint carries the visitor site profile.
	 * @param object  $delivery Prepared grounded delivery (kind, input, response, facts).
	 * @param object  $policy   Conversation language policy for this turn.
	 * @param Context $context  Actual visitor identity.
	 * @return object|null Closed reply with message, used_facts and listing_ids.
	 */
	public static function reply( array $run, object $delivery, object $policy, Context $context ): ?object {
		$read = self::read( $delivery );
		if ( null === $read ) {
			return null;
		}
		$facts = $delivery->facts ?? null;
		if ( ! is_array( $facts ) || ! $facts ) {
			return null;
		}
		$locale = self::locale( $policy );
		if ( null === $locale ) {
			return null;
		}
		$english = 'en' === ( $policy->reply->base ?? '' );
		$work    = static function () use ( $run, $delivery, $policy, $context, $read, $facts, $locale, $english ): ?object {
			$direction = $policy->reply->direction ?? 'ltr';
			$words     = self::sentences();
			if ( ! $english && self::untranslated( $words ) ) {
				return null;
			}
			return self::compose( $run, $delivery, $context, $read, $facts, $words, $locale, 'rtl' === $direction, $english );
		};
		return $english ? self::in_english( $work ) : self::in_locale( $locale, $work );
	}

	/** Public wording this class can speak, used by tests and translators. */
	public static function sentences(): array {
		return array(
			/* translators: %1$s is the listing name, %2$s its published address. */
			'address'        => __( 'The address of %1$s is %2$s.', 'directorist-ai' ),
			/* translators: %1$s is the listing name, %2$s its published phone number. */
			'phone'          => __( 'The phone number of %1$s is %2$s.', 'directorist-ai' ),
			/* translators: %1$s is the listing name, %2$s its published email address. */
			'email'          => __( 'The email address of %1$s is %2$s.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'website'        => __( 'The website of %s is shown in its listing details.', 'directorist-ai' ),
			/* translators: %1$s is the listing name, %2$s its formatted price with currency. */
			'price'          => __( 'The price of %1$s is %2$s.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'open'           => __( '%s is open now.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'closed'         => __( '%s is closed now.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'always_open'    => __( '%s is always open.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'hours'          => __( 'The published opening hours of %s are shown in its listing details.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'description'    => __( 'The description of %s is shown in its listing details.', 'directorist-ai' ),
			/* translators: %1$s is the listing name, %2$s its published average rating. */
			'rating'         => __( 'The average rating of %1$s is %2$s.', 'directorist-ai' ),
			/* translators: %1$s is the listing name, %2$s the number of published reviews. */
			'reviews'        => _n( '%1$s has %2$s review.', '%1$s has %2$s reviews.', 2, 'directorist-ai' ),
			/* translators: %1$s is the listing name, %2$s the number of published reviews. */
			'reviews_single' => _n( '%1$s has %2$s review.', '%1$s has %2$s reviews.', 1, 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'no_address'     => __( 'No address is published for %s.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'no_phone'       => __( 'No phone number is published for %s.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'no_email'       => __( 'No email address is published for %s.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'no_website'     => __( 'No website is published for %s.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'no_price'       => __( 'No price is published for %s.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'no_hours'       => __( 'No opening hours are published for %s.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'no_rating'      => __( 'No rating is published for %s.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'no_reviews'     => __( 'No review count is published for %s.', 'directorist-ai' ),
			/* translators: %s is the listing name. */
			'no_description' => __( 'No description is published for %s.', 'directorist-ai' ),
		);
	}

	/**
	 * Resolve the WordPress locale whose installed translations may speak this conversation's reply language.
	 *
	 * English is the source language and always qualifies (en_US marks it; no translation lookup happens). Any other
	 * language qualifies only when WordPress itself has that locale installed (core language pack) and this plugin has
	 * an installed translation pack for it; the caller then also requires every sentence to be translated. Chinese is
	 * matched by script (Hans or Hant) before language, and a missing script pack never borrows the other script. A
	 * language without a pack returns null, so a non-English visitor is never answered in English by this path.
	 */
	public static function locale( object $policy ): ?string {
		$reply = $policy->reply ?? null;
		$base  = is_object( $reply ) && is_string( $reply->base ?? null ) ? $reply->base : '';
		$code  = is_object( $reply ) && is_string( $reply->code ?? null ) ? $reply->code : $base;
		if ( '' === $base ) {
			return null;
		}
		if ( 'en' === $base ) {
			return 'en_US';
		}
		if ( ! function_exists( 'wp_get_installed_translations' ) || ! function_exists( 'get_available_languages' ) ) {
			return null;
		}
		$installed = array_keys( wp_get_installed_translations( 'plugins' )['directorist-ai'] ?? array() );
		$core      = get_available_languages();
		$wanted    = array();
		if ( is_string( $reply->locale ?? null ) ) {
			$wanted[] = str_replace( '-', '_', $reply->locale );
		}
		if ( 'zh' === $base ) {
			// Script decides: Traditional is Taiwan/Hong Kong/Macau, Simplified is mainland China/Singapore.
			$traditional = array( 'zh_TW', 'zh_HK', 'zh_MO' );
			$simplified  = array( 'zh_CN', 'zh_SG' );
			$script      = preg_match( '/Hant|[-_](?:TW|HK|MO)\b/', $code ) ? $traditional : ( preg_match( '/Hans|[-_](?:CN|SG)\b/', $code ) ? $simplified : array() );
			$wanted      = array_values( array_unique( array_merge( array_intersect( $wanted, $script ), $script ) ) );
		} else {
			$aliases = array(
				'no'  => array( 'nb_NO' ),
				'he'  => array( 'he_IL' ),
				'fil' => array( 'fil' ),
			);
			$wanted  = array_merge( $wanted, $aliases[ $base ] ?? array() );
			foreach ( $installed as $candidate ) {
				if ( strtolower( explode( '_', $candidate )[0] ) === strtolower( $base ) ) {
					$wanted[] = $candidate;
				}
			}
		}
		foreach ( $wanted as $candidate ) {
			if ( in_array( $candidate, $installed, true ) && in_array( $candidate, $core, true ) ) {
				return $candidate;
			}
		}
		return self::bundled_locale( $base, $reply );
	}

	/** Locales this plugin ships a compiled pack for in its own languages directory. */
	public static function bundled_locales(): array {
		$files = glob( self::languages_dir() . '/directorist-ai-*.mo' );
		return array_values( array_filter( array_map( static fn( string $file ): string => substr( basename( $file, '.mo' ), strlen( 'directorist-ai-' ) ), is_array( $files ) ? $files : array() ), static fn( string $locale ): bool => 1 === preg_match( '/^[a-z]{2,3}(?:_[A-Za-z0-9]{2,8})?$/D', $locale ) ) );
	}

	private static function languages_dir(): string {
		return dirname( __DIR__, 2 ) . '/languages';
	}

	/** A bundled locale for the reply language, used when no installed language pack plus core locale qualifies. */
	private static function bundled_locale( string $base, object $reply ): ?string {
		if ( 'zh' === $base ) {
			return null;
		}
		$bundled = self::bundled_locales();
		$exact   = is_string( $reply->locale ?? null ) ? str_replace( '-', '_', $reply->locale ) : '';
		if ( '' !== $exact && in_array( $exact, $bundled, true ) ) {
			return $exact;
		}
		foreach ( $bundled as $candidate ) {
			if ( strtolower( explode( '_', $candidate )[0] ) === strtolower( $base ) ) {
				return $candidate;
			}
		}
		return null;
	}

	/** Whether this locale is served from a pack file instead of a WordPress locale switch (no installed core locale). */
	private static function needs_pack_file( string $locale ): bool {
		$installed = function_exists( 'wp_get_installed_translations' ) ? array_keys( wp_get_installed_translations( 'plugins' )['directorist-ai'] ?? array() ) : array();
		return ! ( in_array( $locale, $installed, true ) && in_array( $locale, get_available_languages(), true ) );
	}

	/**
	 * Speak a closed set of plugin sentences in a conversation's reply language, or null when it cannot be done natively.
	 *
	 * Non-English languages need a translation of every returned sentence; English is the source text.
	 *
	 * @param object   $policy Conversation language policy.
	 * @param callable $work   Returns an array of translatable sentences.
	 * @return array|null Sentences in the reply language.
	 */
	public static function speak( object $policy, callable $work ): ?array {
		$locale = self::locale( $policy );
		if ( null === $locale ) {
			return null;
		}
		if ( 'en' === ( $policy->reply->base ?? '' ) ) {
			$result = self::in_english( $work );
			return is_array( $result ) ? $result : null;
		}
		$result  = self::in_locale( $locale, $work );
		$english = self::in_english( $work );
		if ( ! is_array( $result ) || ! is_array( $english ) ) {
			return null;
		}
		foreach ( $result as $key => $text ) {
			if ( ! is_string( $text ) || '' === $text || ( $english[ $key ] ?? null ) === $text ) {
				return null;
			}
		}
		return $result;
	}

	/** Whether any sentence still equals its English source, so this locale's pack does not translate it. */
	private static function untranslated( array $words ): bool {
		$source = self::in_english( static fn(): array => self::sentences() );
		if ( ! is_array( $source ) ) {
			return true;
		}
		foreach ( $words as $key => $text ) {
			if ( ! is_string( $text ) || '' === $text || ( $source[ $key ] ?? null ) === $text ) {
				return true;
			}
		}
		return false;
	}

	/** Run work with the source sentences, whatever translation or locale this request loaded. */
	private static function in_english( callable $work ) {
		$single = static fn( $translation, $text, $domain ) => 'directorist-ai' === $domain ? $text : $translation;
		$plural = static fn( $translation, $one, $other, $number, $domain ) => 'directorist-ai' === $domain ? ( 1 === (int) $number ? $one : $other ) : $translation;
		add_filter( 'gettext', $single, PHP_INT_MAX, 3 );
		add_filter( 'ngettext', $plural, PHP_INT_MAX, 5 );
		try {
			return $work();
		} finally {
			remove_filter( 'gettext', $single, PHP_INT_MAX );
			remove_filter( 'ngettext', $plural, PHP_INT_MAX );
		}
	}

	/** Run work in another request translation locale and always restore the active one. */
	private static function in_locale( string $locale, callable $work ) {
		if ( self::needs_pack_file( $locale ) ) {
			return self::in_pack( $locale, $work );
		}
		$switched = false;
		try {
			// REST and AJAX workers resolve their locale from the request, so compare with that, not the site option.
			if ( str_replace( '-', '_', determine_locale() ) !== $locale ) {
				$switched = switch_to_locale( $locale );
				if ( ! $switched ) {
					return null;
				}
			}
			return $work();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/** Run work with a pack file loaded for the plugin domain; an installed language pack wins over the bundled one. */
	private static function in_pack( string $locale, callable $work ) {
		$domain = 'directorist-ai';
		$file   = defined( 'WP_LANG_DIR' ) && is_readable( WP_LANG_DIR . "/plugins/$domain-$locale.mo" ) ? WP_LANG_DIR . "/plugins/$domain-$locale.mo" : self::languages_dir() . "/$domain-$locale.mo";
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$previous = $GLOBALS['l10n'][ $domain ] ?? null;
		unload_textdomain( $domain, true );
		try {
			return load_textdomain( $domain, $file, $locale ) ? $work() : null;
		} finally {
			unload_textdomain( $domain, true );
			if ( null !== $previous ) {
				$GLOBALS['l10n'][ $domain ] = $previous;
			}
		}
	}

	/** Reduce a delivery to one listing's requested rows, or null when it is not an eligible plain read. */
	private static function read( object $delivery ): ?object {
		if ( 'grounded' !== ( $delivery->kind ?? null ) || ! is_object( $delivery->response ?? null ) ) {
			return null;
		}
		$response = $delivery->response;
		if ( 'results' !== ( $response->status ?? null ) || 'compare' !== ( $response->task->kind ?? null ) || 'listing' !== ( $response->task->family ?? null ) || ! empty( $response->cards ) || ! empty( $response->evidence ) || isset( $response->native_actions ) ) {
			return null;
		}
		$sets = ! empty( $response->comparisons ) ? $response->comparisons : ( isset( $response->comparison ) && is_object( $response->comparison ) ? array( $response->comparison ) : array() );
		if ( 1 !== count( $sets ) || ! is_array( $sets[0]->listing_ids ?? null ) || 1 !== count( $sets[0]->listing_ids ) || ! is_int( $sets[0]->listing_ids[0] ) || ! is_array( $sets[0]->rows ?? null ) ) {
			return null;
		}
		$id    = $sets[0]->listing_ids[0];
		$cells = array();
		foreach ( $sets[0]->rows as $row ) {
			$field = $row->field_id ?? null;
			if ( ! is_string( $field ) || ! in_array( $field, self::FIELDS, true ) || isset( $cells[ $field ] ) || ! is_array( $row->cells ?? null ) || 1 !== count( $row->cells ) || ( $row->cells[0]->listing_id ?? null ) !== $id ) {
				return null;
			}
			$cells[ $field ] = $row->cells[0];
		}
		// Every field the plan asked for is answered, and nothing else was read.
		$input   = $delivery->input ?? null;
		$planned = $input->comparisons[0]->fields ?? $input->compare->fields ?? null;
		if ( ! is_array( $planned ) || array_diff( $planned, array_keys( $cells ) ) || array_diff( array_keys( $cells ), $planned ) ) {
			return null;
		}
		$title = $cells['title'] ?? null;
		if ( ! is_object( $title ) || 'known' !== $title->state || ! is_string( $title->value ) || '' === trim( $title->value ) || mb_strlen( $title->value ) > 200 || count( $cells ) < 2 ) {
			return null;
		}
		return (object) array(
			'id'           => $id,
			'cells'        => $cells,
			'directory_id' => $sets[0]->directory_id ?? null,
		);
	}

	private static function compose( array $run, object $delivery, Context $context, object $read, array $facts, array $words, string $locale, bool $rtl, bool $english ): ?object {
		$id      = $read->id;
		$subject = 'listing:' . $id;
		$by      = array();
		foreach ( $facts as $fact ) {
			$fact = (array) $fact;
			if ( ( $fact['subject'] ?? null ) === $subject && is_string( $fact['id'] ?? null ) && is_string( $fact['field'] ?? null ) ) {
				$by[ $fact['field'] ] = $fact;
			}
		}
		foreach ( array_keys( $read->cells ) as $field ) {
			if ( ! isset( $by[ $field ] ) ) {
				return null;
			}
		}
		$isolate = static fn( string $value ): string => $rtl ? "\u{2068}" . $value . "\u{2069}" : $value;
		$name    = trim( $read->cells['title']->value );
		$shown   = $isolate( $name );
		$used    = array( $by['title']['id'] );
		$lines   = array();
		$text    = static fn( string $key, ...$args ): string => sprintf( $words[ $key ], ...$args );
		$scalar  = static function ( $value ): ?string {
			return is_string( $value ) && '' !== trim( $value ) && mb_strlen( trim( $value ) ) <= self::MAX_VALUE && ! preg_match( '/[\x00-\x1f\x7f<>]/', $value ) ? trim( $value ) : null;
		};
		$known   = static fn( string $field ): bool => 'known' === $read->cells[ $field ]->state;
		foreach ( array( 'address', 'phone', 'email' ) as $field ) {
			if ( ! isset( $read->cells[ $field ] ) ) {
				continue;
			}
			if ( ! $known( $field ) ) {
				$lines[] = $text( 'no_' . $field, $shown );
				$used[]  = $by[ $field ]['id'];
				continue;
			}
			$value = $scalar( $read->cells[ $field ]->value );
			if ( null === $value ) {
				return null;
			}
			$lines[] = $text( $field, $shown, $isolate( $value ) );
			$used[]  = $by[ $field ]['id'];
		}
		foreach ( array( 'website', 'description' ) as $field ) {
			if ( ! isset( $read->cells[ $field ] ) ) {
				continue;
			}
			// The link and the description text belong to the native listing details, never to prose.
			if ( $known( $field ) && ( ! is_string( $read->cells[ $field ]->value ) || '' === trim( $read->cells[ $field ]->value ) ) ) {
				return null;
			}
			$lines[] = $known( $field ) ? $text( $field, $shown ) : $text( 'no_' . $field, $shown );
			$used[]  = $by[ $field ]['id'];
		}
		if ( isset( $read->cells['price'] ) || isset( $read->cells['pricing'] ) ) {
			$price = self::price_line( $run, $delivery, $context, $read, $facts, $locale, $words, $shown, $isolate );
			if ( null === $price ) {
				return null;
			}
			$lines[] = $price;
			foreach ( array( 'price', 'pricing' ) as $field ) {
				if ( isset( $by[ $field ] ) && isset( $read->cells[ $field ] ) ) {
					$used[] = $by[ $field ]['id'];
				}
			}
		}
		$hours = self::hours( $read, $words, $shown );
		if ( null === $hours ) {
			return null;
		}
		foreach ( array( 'hours', 'open_now' ) as $field ) {
			if ( isset( $read->cells[ $field ] ) ) {
				$used[] = $by[ $field ]['id'];
			}
		}
		$lines = array_merge( $lines, $hours );
		foreach ( array( 'rating', 'review_count' ) as $field ) {
			if ( ! isset( $read->cells[ $field ] ) ) {
				continue;
			}
			if ( ! $known( $field ) ) {
				$lines[] = $text( 'rating' === $field ? 'no_rating' : 'no_reviews', $shown );
				$used[]  = $by[ $field ]['id'];
				continue;
			}
			$value = $read->cells[ $field ]->value;
			if ( 'rating' === $field ) {
				$number = is_int( $value ) || is_float( $value ) ? self::number( (float) $value, $locale, false ) : null;
				if ( null === $number || $value < 0 || $value > 5 ) {
					return null;
				}
				$lines[] = $text( 'rating', $shown, $number );
			} else {
				if ( ! is_int( $value ) || $value < 0 ) {
					return null;
				}
				// The plural form is chosen by the active translation, never by English rules.
				/* translators: %1$s is the listing name, %2$s the number of published reviews. */
				$template = _n( '%1$s has %2$s review.', '%1$s has %2$s reviews.', $value, 'directorist-ai' );
				/* translators: %1$s is the listing name, %2$s the number of published reviews. */
				$source = self::in_english( static fn(): string => _n( '%1$s has %2$s review.', '%1$s has %2$s reviews.', $value, 'directorist-ai' ) );
				// The plural form for this very count must itself be translated, not only the forms for one and two.
				if ( '' === $template || ( ! $english && $template === $source ) ) {
					return null;
				}
				$lines[] = sprintf( $template, $shown, (string) $value );
			}
			$used[] = $by[ $field ]['id'];
		}
		if ( ! $lines ) {
			return null;
		}
		return (object) array(
			'message'     => implode( ' ', $lines ),
			'used_facts'  => array_values( array_unique( $used ) ),
			'listing_ids' => array( $id ),
		);
	}

	/** Open-now status and the existence of a published schedule; the schedule itself stays in native hours. */
	private static function hours( object $read, array $words, string $shown ): ?array {
		$hours = $read->cells['hours'] ?? null;
		$open  = $read->cells['open_now'] ?? null;
		if ( ! is_object( $hours ) && ! is_object( $open ) ) {
			return array();
		}
		$schedule = false;
		$always   = false;
		$now      = null;
		if ( is_object( $hours ) && 'known' === $hours->state ) {
			if ( ! is_object( $hours->value ) ) {
				return null;
			}
			$always   = true === ( $hours->value->always_open ?? false );
			$schedule = ! $always && is_array( $hours->value->schedule ?? null ) && (bool) $hours->value->schedule;
			$now      = is_bool( $hours->value->open_now ?? null ) ? $hours->value->open_now : null;
		}
		if ( is_object( $open ) && 'known' === $open->state ) {
			if ( ! is_bool( $open->value ) || ( null !== $now && $now !== $open->value ) ) {
				return null;
			}
			$now = $open->value;
		}
		// Always-open overrides the stored week; a contradictory closed status is never spoken.
		if ( $always && false === $now ) {
			return null;
		}
		$status = $always ? sprintf( $words['always_open'], $shown ) : ( null === $now ? null : sprintf( $words[ $now ? 'open' : 'closed' ], $shown ) );
		$lines  = array();
		if ( null !== $status ) {
			$lines[] = $status;
		}
		if ( $schedule ) {
			$lines[] = sprintf( $words['hours'], $shown );
		}
		if ( ! $lines ) {
			// Known but empty hours cannot be described; unknown ones are honestly not published.
			if ( ( is_object( $hours ) && 'known' === $hours->state ) || ( is_object( $open ) && 'known' === $open->state ) ) {
				return null;
			}
			$lines[] = sprintf( $words['no_hours'], $shown );
		}
		return $lines;
	}

	/**
	 * One price sentence from the active pricing branch, or null whenever the evidence is not exact.
	 *
	 * A separate scalar price field never speaks for the pricing field: an unknown scalar alone is not proof that nothing
	 * is published, a range or unclear pricing branch is left to the writer, and two known amounts must agree.
	 */
	private static function price_line( array $run, object $delivery, Context $context, object $read, array $facts, string $locale, array $words, string $shown, callable $isolate ): ?string {
		$pricing = $read->cells['pricing'] ?? null;
		$scalar  = $read->cells['price'] ?? null;
		$amounts = array();
		foreach ( array( $pricing, $scalar ) as $cell ) {
			if ( is_object( $cell ) && 'known' === $cell->state ) {
				$amount = self::amount( $cell->value );
				if ( null === $amount ) {
					return null;
				}
				$amounts[] = $amount;
			}
		}
		if ( count( array_unique( $amounts ) ) > 1 ) {
			return null;
		}
		if ( ! $amounts ) {
			// Only an unknown pricing branch can establish that no price is published.
			return is_object( $pricing ) ? sprintf( $words['no_price'], $shown ) : null;
		}
		if ( is_object( $pricing ) && 'known' !== $pricing->state ) {
			return null;
		}
		// A published billing basis must be spoken with its amount; this path cannot bind it, so the writer answers.
		if ( \DirectoristAIPro\Chat\VisitorPriceUnitDisplay::fields( $context, $delivery->response, $delivery->input ?? null ) ) {
			return null;
		}
		$effective = null;
		foreach ( VisitorEvidencePolicy::price_currencies( $facts, $run['checkpoint']->visitor_site->currency ?? null ) as $price ) {
			if ( ( $price['listing_id'] ?? null ) === $read->id ) {
				$effective = in_array( $price['source'] ?? null, array( 'listing_currency', 'configured_site_default' ), true ) ? $price['effective_currency'] : null;
			}
		}
		if ( ! is_string( $effective ) || ! preg_match( '/^[A-Z]{3}$/D', $effective ) ) {
			return null;
		}
		$formatted = self::currency( $amounts[0], $effective, $locale );
		return null === $formatted ? null : sprintf( $words['price'], $shown, $isolate( $formatted ) );
	}

	/** A non-negative decimal amount of at most fifteen digits, as the exact numeric string; null for ranges or anything else. */
	private static function amount( $value ): ?string {
		if ( is_object( $value ) ) {
			if ( 'price' !== ( $value->type ?? null ) || array_diff( array_keys( get_object_vars( $value ) ), array( 'type', 'price' ) ) ) {
				return null;
			}
			$value = $value->price ?? null;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			$value = is_float( $value ) ? rtrim( rtrim( sprintf( '%.6F', $value ), '0' ), '.' ) : (string) $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^\d{1,12}(?:\.\d{1,6})?$/D', $value ) || strlen( preg_replace( '/\D/', '', $value ) ) > 15 ) {
			return null;
		}
		return str_contains( $value, '.' ) ? rtrim( rtrim( $value, '0' ), '.' ) : $value;
	}

	/**
	 * Format an amount in its effective currency, accepting the result only if it parses back to exactly that amount and currency.
	 *
	 * Currency minor units are applied by ICU for the given currency, so a formatting that would round (JPY 12.4 shown as 12)
	 * is rejected rather than reasoned about.
	 */
	private static function currency( string $amount, string $currency, string $locale ): ?string {
		if ( ! class_exists( \NumberFormatter::class ) ) {
			return null;
		}
		$formatter = new \NumberFormatter( self::icu( $locale ), \NumberFormatter::CURRENCY );
		$formatter->setAttribute( \NumberFormatter::GROUPING_USED, str_starts_with( $locale, 'en' ) ? 1 : 0 );
		$formatted = $formatter->formatCurrency( (float) $amount, $currency );
		if ( ! is_string( $formatted ) || '' === $formatted ) {
			return null;
		}
		$parsed_currency = '';
		$parsed          = $formatter->parseCurrency( $formatted, $parsed_currency );
		if ( false === $parsed || $parsed_currency !== $currency || abs( $parsed - (float) $amount ) > 1e-9 ) {
			return null;
		}
		return trim( $formatted );
	}

	/** Locale-formatted decimal using Latin digits; accepted only when it parses back to exactly the supplied number. */
	private static function number( float $value, string $locale, bool $group ): ?string {
		if ( ! class_exists( \NumberFormatter::class ) ) {
			return null;
		}
		$formatter = new \NumberFormatter( self::icu( $locale ), \NumberFormatter::DECIMAL );
		$formatter->setAttribute( \NumberFormatter::MAX_FRACTION_DIGITS, 2 );
		$formatter->setAttribute( \NumberFormatter::GROUPING_USED, $group ? 1 : 0 );
		$formatted = $formatter->format( $value );
		$parsed    = is_string( $formatted ) && '' !== $formatted ? $formatter->parse( $formatted ) : false;
		if ( false === $parsed || abs( $parsed - $value ) > 1e-9 ) {
			return null;
		}
		return $formatted;
	}

	/** ICU identity with Latin digits; language and region keep their own separators and symbols. */
	private static function icu( string $locale ): string {
		return $locale . '@numbers=latn';
	}
}
