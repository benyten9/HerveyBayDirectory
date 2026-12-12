<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Security;

defined( 'ABSPATH' ) || exit();

/** Checks all DNS answers; the transport must connect to one of these exact IPs. */
final class Url_Validator {
    private const BLOCKED = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::1/128',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
        '2001:db8::/32',
        '2001::/32',
        '64:ff9b:1::/48',
    ];

    /** Match WordPress Requests normalization before freezing/signing URL bytes. */
    public static function normalize( string $url ): string {
        $class = class_exists( '\WpOrg\Requests\Iri' ) ? '\WpOrg\Requests\Iri' : '\Requests_IRI';
        return class_exists( $class ) ? (string) new $class( $url ) : $url;
    }

    public function check( string $url ): array {
        if ( preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ||
            ! filter_var( $url, FILTER_VALIDATE_URL )
        ) {
            throw new \InvalidArgumentException(
                'Provide a valid public HTTP or HTTPS URL.',
            );
        }
        $parts = wp_parse_url( $url );

        if ( ! is_array( $parts ) ||
            ! in_array(
                strtolower( $parts['scheme'] ?? '' ),
                ['http', 'https'],
                true,
            ) ||
            empty( $parts['host'] ) ||
            isset( $parts['user'] ) ||
            isset( $parts['pass'] ) ||
            isset( $parts['fragment'] )
        ) {
            throw new \InvalidArgumentException(
                'Webhook URLs must use HTTP/HTTPS without credentials or fragments.',
            );
        }
        $host = trim( strtolower( $parts['host'] ), '[].' );

        if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
            $ips = [$host];
        } else {
            $ips = gethostbynamel( $host ) ?: [];

            if ( function_exists( 'dns_get_record' ) ) {
                foreach ( (array) @dns_get_record( $host, DNS_AAAA ) as $record ) {
                    if ( ! empty( $record['ipv6'] ) ) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }
        if ( ! $ips ) {
            throw new Dns_Resolution_Exception(
                'The webhook destination could not be resolved.',
            );
        }
        foreach ( $ips as $ip ) {
            if ( self::blocked( $ip ) ) {
                throw new \InvalidArgumentException(
                    'Webhook destinations must resolve exclusively to public IP addresses.',
                );
            }
        }
        return array_values( array_unique( $ips ) );
    }

    public static function blocked( string $ip ): bool {
        if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
            return true; }
        $packed = @inet_pton( $ip );

        if ( false === $packed ) {
            return true;
        }
        if ( 16 === strlen( $packed ) ) {
            $prefix = substr( $packed, 0, 12 );

            if ( str_repeat( "\0", 10 ) . "\xff\xff" === $prefix ||
                "\x00\x64\xff\x9b" . str_repeat( "\0", 8 ) === $prefix
            ) {
                return self::blocked( inet_ntop( substr( $packed, 12 ) ) );
            }
            if ( "\x20\x02" === substr( $packed, 0, 2 ) ) {
                return true;
            } // Disable 6to4 tunnels.
            // Only global unicast IPv6 is eligible; reject other transition/special-use spaces.
            if ( ( ord( $packed[0] ) & 0xe0 ) !== 0x20 ) {
                return true;
            }
        }
        foreach ( self::BLOCKED as $range ) {
            [$subnet, $bits] = explode( '/', $range );

            $network = inet_pton( $subnet );

            if ( strlen( $network ) !== strlen( $packed ) ) {
                continue;
            }
            $bytes     = intdiv( (int) $bits, 8 );
            $remaining = (int) $bits % 8;

            if ( substr( $packed, 0, $bytes ) !== substr( $network, 0, $bytes ) ) {
                continue;
            }
            if ( ! $remaining ||
                ( ord( $packed[$bytes] ) & ( 0xff << 8 - $remaining ) ) ===
                    ( ord( $network[$bytes] ) & ( 0xff << 8 - $remaining ) )
            ) {
                return true;
            }
        }
        return false;
    }

    public function resolve_entry( string $url, array $ips ): ?string {
        $parts = wp_parse_url( $url );

        $host = strtolower( trim( (string) $parts['host'], '[]' ) );

        if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
            return null;
        }
        $ip = $ips[0];

        if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
            $ip = '[' . $ip . ']';
        }
        $port =
            $parts['port'] ??
            ( 'https' === strtolower( $parts['scheme'] ) ? 443 : 80 );

        return $host . ':' . $port . ':' . $ip;
    }
}
