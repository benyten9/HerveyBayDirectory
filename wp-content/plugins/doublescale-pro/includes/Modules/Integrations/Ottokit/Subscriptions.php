<?php
/**
 * Where each event is sent.
 *
 * A subscription is one OttoKit webhook address listening to one trigger.
 * OttoKit adds and removes its own (source "ottokit") when a workflow is
 * switched on or off; a team member can also paste an address by hand on
 * the settings screen (source "manual").
 *
 * @package DoubleScale\Pro\Modules\Integrations\Ottokit
 */

namespace DoubleScale\Pro\Modules\Integrations\Ottokit;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Subscription storage.
 */
final class Subscriptions {

	public const OPTION = 'doublescale_ottokit_subscriptions';

	/**
	 * Keeps the option small: it is read on every event.
	 */
	public const MAX = 200;

	/**
	 * Failed deliveries in a row before a subscription is paused.
	 */
	public const PAUSE_AFTER_FAILURES = 25;

	public const SOURCE_OTTOKIT = 'ottokit';

	public const STATUS_ACTIVE = 'active';
	public const STATUS_PAUSED = 'paused';

	/**
	 * Every subscription, keyed by id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		$rows = get_option( self::OPTION, array() );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Every subscription, read from the database, not this request's cache.
	 *
	 * A delivery runs for up to 15 seconds; writing back what it read at the
	 * start would bring back a connection removed (or undo one added) since.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function fresh(): array {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return self::all();
	}

	/**
	 * Save every subscription. Not autoloaded: only events and the settings
	 * screen need it.
	 *
	 * @param array<string, array<string, mixed>> $rows Rows.
	 */
	private static function save( array $rows ): void {
		if ( array() === $rows ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $rows, false );
	}

	/**
	 * One subscription, or null.
	 *
	 * @param string $id Subscription id.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		$rows = self::all();
		return isset( $rows[ $id ] ) && is_array( $rows[ $id ] ) ? $rows[ $id ] : null;
	}

	/**
	 * Active subscriptions for one trigger.
	 *
	 * @param string $trigger Trigger key.
	 * @return array<string, array<string, mixed>>
	 */
	public static function active_for( string $trigger ): array {
		$out = array();
		foreach ( self::all() as $id => $row ) {
			if ( ( $row['trigger'] ?? '' ) === $trigger && self::STATUS_ACTIVE === ( $row['status'] ?? '' ) ) {
				$out[ $id ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Add a subscription.
	 *
	 * @param string               $trigger Trigger key.
	 * @param string               $url     Webhook address.
	 * @param array<string, mixed> $filters Raw filters.
	 * @param string               $label   Optional workflow name OttoKit sends.
	 * @return array<string, mixed>|WP_Error The stored row.
	 */
	public static function add( string $trigger, string $url, array $filters, string $label = '' ) {
		if ( ! Triggers::exists( $trigger ) ) {
			return new WP_Error(
				'doublescale_ottokit_unknown_trigger',
				__( 'That trigger does not exist.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		if ( ! Triggers::is_available( $trigger ) ) {
			return new WP_Error(
				'doublescale_ottokit_trigger_unavailable',
				__( 'That trigger belongs to a feature that is switched off on this site.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		$url = self::validate_url( $url );
		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$rows = self::fresh();

		// OttoKit may subscribe the same workflow again (after its filters
		// changed, or to restart it): keep one row, with the new filters,
		// sending again.
		foreach ( $rows as $row_id => $row ) {
			if ( ( $row['trigger'] ?? '' ) === $trigger && ( $row['url'] ?? '' ) === $url ) {
				$row['filters']  = self::clean_filters( $trigger, $filters );
				$row['status']   = self::STATUS_ACTIVE;
				$row['failures'] = 0;
				if ( '' !== $label ) {
					$row['label'] = substr( sanitize_text_field( $label ), 0, 120 );
				}
				$rows[ $row_id ] = $row;
				self::save( $rows );
				return $row;
			}
		}

		if ( count( $rows ) >= self::MAX ) {
			return new WP_Error(
				'doublescale_ottokit_too_many_subscriptions',
				__( 'This site already has the most OttoKit connections it can keep. Remove one you no longer use and try again.', 'doublescale' ),
				array( 'status' => 400 )
			);
		}

		$id  = wp_generate_uuid4();
		$row = array(
			'id'              => $id,
			'trigger'         => $trigger,
			'url'             => $url,
			'filters'         => self::clean_filters( $trigger, $filters ),
			'source'          => self::SOURCE_OTTOKIT,
			'label'           => substr( sanitize_text_field( $label ), 0, 120 ),
			'status'          => self::STATUS_ACTIVE,
			'failures'        => 0,
			'last_error'      => '',
			'last_error_at'   => '',
			'last_success_at' => '',
			'created_at'      => gmdate( 'c' ),
			'created_by'      => get_current_user_id(),
		);

		$rows[ $id ] = $row;
		self::save( $rows );

		return $row;
	}

	/**
	 * Remove a subscription.
	 *
	 * @param string $id Subscription id.
	 * @return bool Whether one was removed.
	 */
	public static function remove( string $id ): bool {
		$rows = self::fresh();
		if ( ! isset( $rows[ $id ] ) ) {
			return false;
		}

		unset( $rows[ $id ] );
		self::save( $rows );
		return true;
	}

	/**
	 * Remove every subscription and drop the deliveries still waiting.
	 */
	public static function remove_all(): void {
		delete_option( self::OPTION );
		Delivery::cancel_all();
	}

	/**
	 * A delivery reached OttoKit.
	 *
	 * @param string $id Subscription id.
	 */
	public static function mark_success( string $id ): void {
		// Every event would otherwise rewrite the whole list. Write only when
		// there are failures to clear, or the last recorded success is old.
		$row  = self::get( $id );
		$last = $row && ! empty( $row['last_success_at'] ) ? strtotime( (string) $row['last_success_at'] ) : false;
		if ( $row && 0 === (int) ( $row['failures'] ?? 0 ) && false !== $last && time() - $last < 10 * MINUTE_IN_SECONDS ) {
			return;
		}

		self::change(
			$id,
			static function ( array $row ): array {
				$row['failures']        = 0;
				$row['last_success_at'] = gmdate( 'c' );
				return $row;
			}
		);
	}

	/**
	 * A delivery failed. Pauses the subscription after too many in a row.
	 *
	 * @param string $id    Subscription id.
	 * @param string $error What went wrong, for the settings screen.
	 * @return bool Whether the subscription is now paused.
	 */
	public static function mark_failure( string $id, string $error ): bool {
		$paused = false;
		self::change(
			$id,
			static function ( array $row ) use ( $error, &$paused ): array {
				$row['failures']      = (int) ( $row['failures'] ?? 0 ) + 1;
				$row['last_error']    = substr( sanitize_text_field( $error ), 0, 300 );
				$row['last_error_at'] = gmdate( 'c' );
				if ( $row['failures'] >= self::PAUSE_AFTER_FAILURES ) {
					$row['status'] = self::STATUS_PAUSED;
					$paused        = true;
				}
				return $row;
			}
		);
		return $paused;
	}

	/**
	 * Whether an event matches a subscription's filters.
	 *
	 * @param array<string, mixed> $subscription Subscription row.
	 * @param array<string, mixed> $payload      Event payload.
	 */
	public static function matches( array $subscription, array $payload ): bool {
		$filters = is_array( $subscription['filters'] ?? null ) ? $subscription['filters'] : array();
		$trigger = (string) ( $subscription['trigger'] ?? '' );

		if ( ! empty( $filters['tag_ids'] ) ) {
			$field   = 'contact_tags_removed' === $trigger ? 'tags_removed' : 'tags_applied';
			$changed = self::ids_of( $payload[ $field ] ?? array() );
			if ( array() === array_intersect( array_map( 'intval', (array) $filters['tag_ids'] ), $changed ) ) {
				return false;
			}
		}

		if ( ! empty( $filters['list_ids'] ) ) {
			$field   = 'contact_lists_removed' === $trigger ? 'lists_removed' : 'lists_applied';
			$changed = self::ids_of( $payload[ $field ] ?? array() );
			if ( array() === array_intersect( array_map( 'intval', (array) $filters['list_ids'] ), $changed ) ) {
				return false;
			}
		}

		if ( ! empty( $filters['pipeline_id'] ) && (int) ( $payload['pipeline_id'] ?? 0 ) !== (int) $filters['pipeline_id'] ) {
			return false;
		}

		if ( ! empty( $filters['stage_id'] ) ) {
			$stage = isset( $payload['new_stage_id'] ) ? (int) $payload['new_stage_id'] : (int) ( $payload['stage_id'] ?? 0 );
			if ( $stage !== (int) $filters['stage_id'] ) {
				return false;
			}
		}

		if ( ! Triggers::window_matches( $trigger, $filters, $payload ) ) {
			return false;
		}

		if ( ! empty( $filters['form_id'] ) && (int) ( $payload['form_id'] ?? 0 ) !== (int) $filters['form_id'] ) {
			return false;
		}

		if ( ! empty( $filters['owner_id'] ) ) {
			$owner = isset( $payload['new_owner_id'] ) ? (int) $payload['new_owner_id'] : (int) ( $payload['owner_id'] ?? 0 );
			if ( $owner !== (int) $filters['owner_id'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Keep only the filters this trigger understands, as integers.
	 *
	 * @param string               $trigger Trigger key.
	 * @param array<string, mixed> $filters Raw filters.
	 * @return array<string, int|int[]>
	 */
	public static function clean_filters( string $trigger, array $filters ): array {
		$row = Triggers::get( $trigger );
		$out = array();
		if ( null === $row ) {
			return $out;
		}

		foreach ( $row['filters'] as $key ) {
			if ( ! isset( $filters[ $key ] ) || '' === $filters[ $key ] ) {
				continue;
			}

			if ( 'tag_ids' === $key || 'list_ids' === $key ) {
				$ids = Ids::parse( $filters[ $key ] );
				if ( array() !== $ids ) {
					$out[ $key ] = $ids;
				}
				continue;
			}

			$id = is_scalar( $filters[ $key ] ) ? absint( $filters[ $key ] ) : 0;
			if ( $id > 0 ) {
				$out[ $key ] = $id;
			}
		}

		return $out;
	}

	/**
	 * A webhook address OttoKit can be reached on: https, a public host.
	 *
	 * @param string $url Address.
	 * @return string|WP_Error The address.
	 */
	public static function validate_url( string $url ) {
		$url = trim( $url );
		$url = '' === $url ? '' : self::normalize_url( $url );
		if ( '' === $url || strlen( $url ) > 2000 ) {
			return new WP_Error( 'doublescale_ottokit_invalid_url', __( 'Enter the webhook address OttoKit gave you.', 'doublescale' ), array( 'status' => 400 ) );
		}

		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return new WP_Error( 'doublescale_ottokit_invalid_url', __( 'The webhook address must start with https://.', 'doublescale' ), array( 'status' => 400 ) );
		}

		if ( ! wp_http_validate_url( $url ) || ! self::host_is_public( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
			return new WP_Error( 'doublescale_ottokit_invalid_url', __( 'That webhook address cannot be reached from this site.', 'doublescale' ), array( 'status' => 400 ) );
		}

		return $url;
	}

	/**
	 * An address as it is stored, so the same address always compares equal.
	 *
	 * @param string $url Address.
	 */
	public static function normalize_url( string $url ): string {
		return esc_url_raw( trim( $url ) );
	}

	/**
	 * Whether a host is somewhere else on the public internet.
	 *
	 * The WordPress URL check looks at one IPv4 lookup and lets the site's own
	 * host through. This also refuses the site's own host and any IPv4 or IPv6
	 * address of the host that is private or reserved.
	 *
	 * @param string $host Host name.
	 */
	public static function host_is_public( string $host ): bool {
		$host = strtolower( trim( $host, '[]' ) );
		if ( '' === $host ) {
			return false;
		}

		foreach ( array( home_url(), site_url() ) as $own ) {
			if ( strtolower( (string) wp_parse_url( $own, PHP_URL_HOST ) ) === $host ) {
				return false;
			}
		}

		$ips = array();
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips[] = $host;
		} elseif ( function_exists( 'dns_get_record' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup is handled by wp_http_validate_url().
			$records = @dns_get_record( $host, DNS_A | DNS_AAAA );
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( ! empty( $record['ip'] ) ) {
					$ips[] = (string) $record['ip'];
				}
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = (string) $record['ipv6'];
				}
			}
		}

		foreach ( $ips as $ip ) {
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Apply a change to one row.
	 *
	 * @param string   $id     Subscription id.
	 * @param callable $change Receives and returns the row.
	 * @return bool Whether the row exists.
	 */
	private static function change( string $id, callable $change ): bool {
		$rows = self::fresh();
		if ( ! isset( $rows[ $id ] ) || ! is_array( $rows[ $id ] ) ) {
			return false;
		}

		$rows[ $id ] = $change( $rows[ $id ] );
		self::save( $rows );
		return true;
	}

	/**
	 * Ids out of a list of {id, name} rows.
	 *
	 * @param mixed $rows Rows.
	 * @return int[]
	 */
	private static function ids_of( $rows ): array {
		$ids = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) ) {
				$ids[] = (int) $row['id'];
			}
		}
		return $ids;
	}
}
