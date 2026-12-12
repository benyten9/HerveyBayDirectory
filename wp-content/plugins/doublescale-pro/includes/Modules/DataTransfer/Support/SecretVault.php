<?php
/**
 * Saved passwords and API keys in an export.
 *
 * DoubleScale stores them encrypted with the site's SECURE_AUTH_KEY
 * (Settings::encrypt_value), which another site cannot read. On export each
 * one is swapped in the data for a placeholder; the job keeps only the
 * still-encrypted value. The last step decrypts them and writes
 * secrets.json encrypted with the passphrase the admin typed (AES-256-GCM,
 * key from PBKDF2-SHA256). The passphrase is sent with each step and never
 * stored. Without one nothing is written: the placeholders import as empty
 * values to fill in again.
 *
 * On import the passphrase opens the vault and every value is encrypted
 * again with the new site's key before it is stored.
 *
 * @package DoubleScale\Pro\Modules\DataTransfer\Support
 */

namespace DoubleScale\Pro\Modules\DataTransfer\Support;

defined( 'ABSPATH' ) || exit;

use DoubleScale\Core\Settings\Settings;

final class SecretVault {

	public const PLACEHOLDER = 'dsx-secret:';

	private const ITERATIONS = 200000;

	/** @var array<int, string> Values collected on export, still encrypted with this site's key. */
	private $secrets = array();

	/**
	 * @param array<int, string> $secrets Already collected values (resumed job).
	 */
	public function __construct( array $secrets = array() ) {
		$this->secrets = $secrets;
	}

	/**
	 * Swap an encrypted secret for a placeholder. Other text is returned as is.
	 *
	 * @param string $leaf Text leaf.
	 */
	public function capture( string $leaf ): string {
		if ( null === self::try_decrypt( $leaf ) ) {
			return $leaf;
		}
		$index = array_search( $leaf, $this->secrets, true );
		if ( false === $index ) {
			$index                   = count( $this->secrets );
			$this->secrets[ $index ] = $leaf;
		}
		return self::PLACEHOLDER . $index;
	}

	/**
	 * @return array<int, string>
	 */
	public function all(): array {
		return $this->secrets;
	}

	public function count(): int {
		return count( $this->secrets );
	}

	/**
	 * Plain text of a value encrypted by Settings::encrypt_value() on this
	 * site, or null when the text is not such a value.
	 *
	 * @param string $value Candidate.
	 */
	public static function try_decrypt( string $value ): ?string {
		$len = strlen( $value );
		// IV (16 bytes) + at least one base64 cipher block, base64 again.
		if ( $len < 44 || $len > 16384 || ! preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/', $value ) ) {
			return null;
		}
		$decoded = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $decoded || strlen( $decoded ) < 17 ) {
			return null;
		}
		$offset = ( strlen( $decoded ) >= 18 && '::' === substr( $decoded, 16, 2 ) ) ? 18 : 16;
		$inner  = substr( $decoded, $offset );
		// encrypt_value() keeps openssl's own base64 output after the IV.
		if ( ! preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/', $inner ) ) {
			return null;
		}
		if ( ! defined( 'SECURE_AUTH_KEY' ) || ! class_exists( Settings::class ) ) {
			return null;
		}
		$plain = Settings::decrypt_value( $value );
		if ( $plain === $value || '' === $plain || ! wp_check_invalid_utf8( $plain ) ) {
			return null;
		}
		return $plain;
	}

	/**
	 * Encrypt the collected values with a passphrase.
	 *
	 * @param string $passphrase Passphrase.
	 * @return array<string, string> Vault file contents.
	 */
	public function seal( string $passphrase ): array {
		$salt = random_bytes( 16 );
		$iv   = random_bytes( 12 );
		$key  = hash_pbkdf2( 'sha256', $passphrase, $salt, self::ITERATIONS, 32, true );
		$tag  = '';
		$plain = array();
		foreach ( $this->secrets as $index => $encrypted ) {
			$plain[ $index ] = (string) self::try_decrypt( $encrypted );
		}
		$data = openssl_encrypt( (string) wp_json_encode( $plain ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $data ) {
			throw new \RuntimeException( esc_html__( 'Could not encrypt the saved passwords.', 'doublescale' ) );
		}
		return array(
			'cipher'     => 'aes-256-gcm',
			'kdf'        => 'pbkdf2-sha256',
			'iterations' => (string) self::ITERATIONS,
			'salt'       => base64_encode( $salt ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'iv'         => base64_encode( $iv ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'tag'        => base64_encode( $tag ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'data'       => base64_encode( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);
	}

	/**
	 * Open a vault and encrypt each value with this site's key.
	 *
	 * @param array<string, string> $vault      Vault file contents.
	 * @param string                $passphrase Passphrase.
	 * @return array<int, string> Index => value encrypted for this site.
	 * @throws \RuntimeException On a wrong passphrase.
	 */
	public static function open_for_this_site( array $vault, string $passphrase ): array {
		$salt = base64_decode( (string) ( $vault['salt'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$iv   = base64_decode( (string) ( $vault['iv'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$tag  = base64_decode( (string) ( $vault['tag'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$data = base64_decode( (string) ( $vault['data'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$iter = max( 1, (int) ( $vault['iterations'] ?? self::ITERATIONS ) );
		if ( false === $salt || false === $iv || false === $tag || false === $data ) {
			throw new \RuntimeException( esc_html__( 'The saved passwords in this file are damaged.', 'doublescale' ) );
		}
		$key   = hash_pbkdf2( 'sha256', $passphrase, $salt, $iter, 32, true );
		$plain = openssl_decrypt( $data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $plain ) {
			throw new \RuntimeException( esc_html__( 'Wrong passphrase: it does not open the saved passwords in this file.', 'doublescale' ) );
		}
		$values = json_decode( $plain, true );
		$out    = array();
		foreach ( (array) $values as $index => $value ) {
			$out[ (int) $index ] = Settings::encrypt_value( (string) $value );
		}
		return $out;
	}

	/**
	 * Put the site-encrypted values (or '' without them) back in a leaf.
	 *
	 * @param string             $leaf    Text leaf.
	 * @param array<int, string> $secrets Index => encrypted value.
	 * @param int                $dropped Counts placeholders without a value.
	 */
	public static function restore( string $leaf, array $secrets, int &$dropped ): string {
		if ( 0 !== strpos( $leaf, self::PLACEHOLDER ) || ! preg_match( '/^dsx-secret:(\d+)$/', $leaf, $m ) ) {
			return $leaf;
		}
		$index = (int) $m[1];
		if ( isset( $secrets[ $index ] ) ) {
			return $secrets[ $index ];
		}
		++$dropped;
		return '';
	}
}
