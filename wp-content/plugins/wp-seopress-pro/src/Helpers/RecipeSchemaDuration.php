<?php
namespace SEOPressPro\Helpers;

defined( 'ABSPATH' ) || exit;

/** Build the ISO 8601 durations of a Recipe schema, for the automatic and manual outputs. */
class RecipeSchemaDuration {
	/**
	 * Resolve prepTime, cookTime and totalTime from the times set on a recipe.
	 *
	 * The values can come from a custom field, so they can hold anything. A time is
	 * either a number of minutes, with or without a minute unit, or an ISO 8601
	 * duration. An empty time, or a time of zero, means there is no such step.
	 *
	 * Google asks for totalTime alone, or for prepTime and cookTime together. So
	 * both steps print the three properties, and a single step prints totalTime only.
	 * A time that is filled in but cannot be read leaves the total unknown, and
	 * nothing is printed rather than a total that leaves that step out.
	 *
	 * @param mixed $prep_time Preparation time.
	 * @param mixed $cook_time Cooking time.
	 *
	 * @return array{prepTime: string, cookTime: string, totalTime: string} An empty string means the property has no value.
	 */
	public static function resolve( $prep_time, $cook_time ) {
		$durations = array(
			'prepTime'  => '',
			'cookTime'  => '',
			'totalTime' => '',
		);

		$prep = self::read( $prep_time );
		$cook = self::read( $cook_time );

		if ( null === $prep || null === $cook ) {
			return $durations;
		}

		if ( 0.0 < $prep['minutes'] && 0.0 < $cook['minutes'] ) {
			$durations['prepTime']  = $prep['duration'];
			$durations['cookTime']  = $cook['duration'];
			$durations['totalTime'] = self::format_minutes( $prep['minutes'] + $cook['minutes'] );
		} elseif ( 0.0 < $prep['minutes'] ) {
			$durations['totalTime'] = $prep['duration'];
		} elseif ( 0.0 < $cook['minutes'] ) {
			$durations['totalTime'] = $cook['duration'];
		}

		return $durations;
	}

	/**
	 * Read a time.
	 *
	 * @param mixed $value The raw value.
	 *
	 * @return array{duration: string, minutes: float}|null The duration to print and its length, empty and 0 when there is no such step, null when the value cannot be read.
	 */
	private static function read( $value ) {
		$none = array(
			'duration' => '',
			'minutes'  => 0.0,
		);

		if ( null === $value ) {
			return $none;
		}

		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}

		$value = (string) $value;

		// French typography puts a non-breaking space between a number and its unit ("30 min"), and neither trim() nor \s matches it.
		$spaced = preg_replace( '/[\x{00A0}\x{2007}\x{2009}\x{202F}]/u', ' ', $value );
		$value  = trim( null === $spaced ? $value : $spaced );

		if ( '' === $value ) {
			return $none;
		}

		// The unit is matched loosely for its translations ("30 Minuten", "30 Min.", the French "30 mn") and for "30m", but only a minute unit: "1 hour" is not 1 minute, and "30 months" is not 30 minutes.
		if ( 1 === preg_match( '/^(\d+(?:\.\d+)?)(?:\s*(?:min[a-z]*|mn|m)\.?)?$/iD', $value, $matches ) ) {
			$duration = sprintf( 'PT%sM', $matches[1] );
			$minutes  = (float) $matches[1];
		} else {
			$duration = $value;
			$minutes  = self::iso_minutes( $value );

			if ( null === $minutes ) {
				return null;
			}
		}

		if ( 0.0 >= $minutes ) {
			return $none;
		}

		return array(
			'duration' => $duration,
			'minutes'  => $minutes,
		);
	}

	/**
	 * Read the length of an ISO 8601 duration. Years and months have no fixed length, so they are not durations a recipe can add up.
	 *
	 * @param string $value The raw value.
	 *
	 * @return float|null The minutes, null when the value is not a valid duration.
	 */
	private static function iso_minutes( $value ) {
		$number = '(\d+(?:\.\d+)?)';

		if ( 1 !== preg_match( "/^P(?:{$number}D)?(?:T(?:{$number}H)?(?:{$number}M)?(?:{$number}S)?)?$/D", $value, $matches ) ) {
			return null;
		}

		// "P" and "PT" hold no component, and only the smallest component can hold a fraction.
		if ( 'P' === $value || 'T' === substr( $value, -1 ) || 1 === preg_match( '/\.\d+[A-Z]./', $value ) ) {
			return null;
		}

		$matches = array_pad( $matches, 5, 0 );

		return (float) $matches[1] * 1440 + (float) $matches[2] * 60 + (float) $matches[3] + (float) $matches[4] / 60;
	}

	/**
	 * Print a number of minutes as an ISO 8601 duration, keeping the seconds exact: 110 seconds is "PT1M50S", not "PT1.83M".
	 *
	 * @param float $minutes The minutes, more than 0.
	 *
	 * @return string The duration.
	 */
	private static function format_minutes( $minutes ) {
		$seconds = round( $minutes * 60, 2 );
		if ( 0.0 >= $seconds ) {
			return '';
		}

		$whole = (int) floor( $seconds / 60 );
		$rest  = round( $seconds - $whole * 60, 2 );

		$duration = 'PT';
		if ( 0 < $whole ) {
			$duration .= $whole . 'M';
		}
		if ( 0.0 < $rest ) {
			// number_format() never prints an exponent.
			$duration .= rtrim( rtrim( number_format( $rest, 2, '.', '' ), '0' ), '.' ) . 'S';
		}

		return $duration;
	}
}
