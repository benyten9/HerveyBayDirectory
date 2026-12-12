<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Delivery;

use Directorist\Modules\Webhook\Contracts\Transport;
use Directorist\Modules\Webhook\Data\Delivery;
use Directorist\Modules\Webhook\Data\Delivery_Result;
use Directorist\Modules\Webhook\Feeds\Feed_Validator;
use Directorist\Modules\Webhook\Security\Url_Validator;
use Directorist\Modules\Webhook\Security\Dns_Resolution_Exception;
use Directorist\Modules\Webhook\Settings\Settings;
use Directorist\Modules\Webhook\Settings\Settings_Read_Exception;
use Directorist\Modules\Webhook\Storage\Feed_Repository;
use Directorist\Modules\Webhook\Storage\Delivery_Repository;

defined( 'ABSPATH' ) || exit();

final class Http_Transport implements Transport {
    private Url_Validator $urls;

    private Request_Signer $signer;

    private Feed_Repository $feeds;

    private Delivery_Repository $deliveries;

    public function __construct(
        Url_Validator $urls,
        Request_Signer $signer,
        Feed_Repository $feeds,
        Delivery_Repository $deliveries
    ) {
        $this->urls       = $urls;
        $this->signer     = $signer;
        $this->feeds      = $feeds;
        $this->deliveries = $deliveries;
    }

    public function send( Delivery $delivery ): Delivery_Result {
        $start = microtime( true );

        $pin = null;

        try {
            $args = apply_filters(
                'directorist_webhook_request_args',
                $delivery->request,
                $delivery,
            );

            if ( ! is_array( $args ) ||
                ! is_string( $args['url'] ?? null ) ||
                ! is_string( $args['body'] ?? null ) ||
                ! is_array( $args['headers'] ?? null ) ||
                ! in_array(
                    $args['method'] ?? '',
                    ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
                    true,
                ) ||
                ! in_array( $args['format'] ?? '', ['json', 'form'], true )
            ) {
                throw new \InvalidArgumentException(
                    'Invalid webhook request arguments.',
                );
            }
            Feed_Validator::validate_headers( $args['headers'] );

            if ( strlen( $args['body'] ) > 262144 ||
                strlen( $args['url'] ) > 8192 ||
                ( 'GET' === $args['method'] && '' !== $args['body'] )
            ) {
                throw new \InvalidArgumentException(
                    'Webhook request exceeds transport limits.',
                );
            }
            $this->urls->check( $args['url'] );
            $args['url'] = Url_Validator::normalize( $args['url'] );
            $ips         = $this->urls->check( $args['url'] );

            $resolve = $this->urls->resolve_entry( $args['url'], $ips );

            $curl_class = class_exists( '\WpOrg\Requests\Transport\Curl' )
                ? '\WpOrg\Requests\Transport\Curl'
                : '\Requests_Transport_cURL';

            if ( ! class_exists( $curl_class ) ||
                ! $curl_class::test(
                    [
                        'ssl' => 0 === stripos( $args['url'], 'https://' ),
                    ]
                )
            ) {
                throw new \RuntimeException(
                    'PHP cURL is required for safe webhook delivery.',
                );
            }
            if ( class_exists( '\WP_HTTP_Proxy' ) ) {
                $proxy = new \WP_HTTP_Proxy();

                if ( $proxy->is_enabled() &&
                    $proxy->send_through_proxy( $args['url'] )
                ) {
                    throw new \RuntimeException(
                        'Webhook delivery cannot safely pin a destination through the configured proxy.',
                    );
                }
            }
            $current = $this->deliveries->find( $delivery->id() );
            if ( ! $current || in_array( $current->row['status'], ['cancelled', 'discarded'], true ) ) {
                return new Delivery_Result(
                    0,
                    'Webhook delivery was cancelled before transmission.',
                    '',
                    0.0,
                    0,
                    false,
                );
            }
            $feed = $this->feeds->find( (int) $delivery->row['feed_id'] );

            if ( ! $feed ||
                true !== apply_filters( 'directorist_webhook_can_send', true, $delivery, $feed ) ||
                (int) $delivery->row['queue_generation'] !== Settings::active_generation( true ) ||
                $feed->revision !== (int) $delivery->row['feed_revision'] ||
                ( ! $feed->enabled && ! $delivery->row['is_test'] )
            ) {
                return new Delivery_Result(
                    0,
                    'Webhook delivery was cancelled before transmission.',
                    '',
                    0.0,
                    0,
                    false,
                );
            }
            $timestamp = time();

            $headers = $args['headers'];

            $headers['Content-Type'] =
                'json' === $args['format']
                    ? 'application/json; charset=utf-8'
                    : 'application/x-www-form-urlencoded; charset=utf-8';

            $headers['X-Directorist-Event'] = $delivery->row['event'];

            $headers['X-Directorist-Event-ID'] = $delivery->row['event_id'];

            $headers['X-Directorist-Delivery-ID'] =
                $delivery->row['delivery_id'];

            $headers['X-Directorist-Timestamp'] = (string) $timestamp;

            $headers['X-Directorist-Signature'] = $this->signer->sign(
                $args['url'],
                $args['method'],
                $args['body'],
                $feed->secret,
                $timestamp,
            );

            $pin = static function (
                $handle,
                array $http_args,
                string $url
            ) use ( $args, $resolve ): void {
                if ( $url !== $args['url'] ) {
                    throw new \RuntimeException( 'Webhook URL changed during transmission.' );
                }
                if ( $resolve && ! curl_setopt( $handle, CURLOPT_RESOLVE, [ $resolve ] ) ) {
                    throw new \RuntimeException( 'Unable to pin the approved webhook address.' );
                }
                if ( ! curl_setopt( $handle, CURLOPT_PROXY, '' ) || ! curl_setopt( $handle, CURLOPT_FOLLOWLOCATION, false ) ) {
                    throw new \RuntimeException( 'Unable to enforce safe webhook transport options.' );
                }
            };

            add_action( 'http_api_curl', $pin, PHP_INT_MAX, 3 );

            $response = wp_remote_request(
                $args['url'], [
                    'method'              => $args['method'],
                    'headers'             => $headers,
                    'body'                => $args['body'],
                    'timeout'             => 20,
                    'redirection'         => 0,
                    'sslverify'           => true,
                    'blocking'            => true,
                    'limit_response_size' => 4096,
                    'cookies'             => [],
                    'data_format'         => 'body',
                ]
            );

            if ( is_wp_error( $response ) ) {
                return new Delivery_Result(
                    0,
                    'HTTP transport failed (' . sanitize_key( $response->get_error_code() ) . ').',
                    '',
                    microtime( true ) - $start,
                );
            }
            $code = (int) wp_remote_retrieve_response_code( $response );

            $retry = (string) wp_remote_retrieve_header(
                $response,
                'retry-after',
            );

            $retry_after = ctype_digit( $retry )
                ? (int) $retry
                : max( 0, (int) strtotime( $retry ) - time() );

            // Endpoint responses may echo request credentials. Redact every configured value.
            $excerpt = substr(
                wp_strip_all_tags( wp_remote_retrieve_body( $response ) ),
                0,
                2048,
            );

            $secrets = array_values( $headers );

            $query = wp_parse_url( $args['url'], PHP_URL_QUERY );

            if ( is_string( $query ) ) {
                parse_str( $query, $query_values );

                array_walk_recursive(
                    $query_values, static function (
                    $value
                    ) use ( &$secrets ): void {
                        if ( is_scalar( $value ) ) {
                            $secrets[] = (string) $value;
                        }
                    }
                );
            }
            $secrets[] = $feed->secret;
            // Extensions may add credentials that an endpoint could echo in its response.
            $secrets = apply_filters( 'directorist_webhook_response_secrets', $secrets, $delivery, $feed, $args );

            foreach ( $secrets as $secret ) {
                if ( '' !== (string) $secret ) {
                    $excerpt = str_replace(
                        [(string) $secret, rawurlencode( (string) $secret )],
                        '[redacted]',
                        $excerpt,
                    );
                }
            }
            return new Delivery_Result(
                $code,
                '',
                $excerpt,
                microtime( true ) - $start,
                min( 86400, $retry_after ),
            );
        } catch ( Dns_Resolution_Exception $error ) {
            return new Delivery_Result(
                0,
                'Destination DNS resolution failed.',
                '',
                microtime( true ) - $start,
            );
        } catch ( Settings_Read_Exception $error ) {
            return new Delivery_Result(
                0,
                'Webhook settings could not be read.',
                '',
                microtime( true ) - $start,
            );
        } catch ( \InvalidArgumentException $error ) {
            return new Delivery_Result(
                0,
                $error->getMessage(),
                '',
                microtime( true ) - $start,
                0,
                false,
            );
        } catch ( \Throwable $error ) {
            return new Delivery_Result(
                0,
                'Webhook transport is unavailable. Check PHP cURL, proxy settings, and extension request filters.',
                '',
                microtime( true ) - $start,
                0,
                false,
            );
        } finally {
            if ( $pin ) {
                remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
            }
        }
    }
}
