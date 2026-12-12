<?php
/**
 * Directorist outbound webhooks.
 *
 * @package Directorist\Modules\Webhook
 */
namespace Directorist\Modules\Webhook\Feeds;

use Directorist\Modules\Webhook\Data\Feed;
use Directorist\Modules\Webhook\Storage\Feed_Repository;
use Directorist\Modules\Webhook\Storage\Delivery_Repository;
use Directorist\Modules\Webhook\Settings\Settings;

defined( 'ABSPATH' ) || exit();

final class Feed_Service {
    public const MASK = '••••••••';

    private Feed_Repository $feeds;

    private Delivery_Repository $deliveries;

    private Feed_Validator $validator;

    public function __construct(
        Feed_Repository $feeds,
        Delivery_Repository $deliveries,
        Feed_Validator $validator
    ) {
        $this->feeds      = $feeds;
        $this->deliveries = $deliveries;
        $this->validator  = $validator;
    }

    public function get( int $id ): Feed {
        $feed = $this->feeds->find( $id );

        if ( ! $feed ) {
            throw new \RuntimeException( 'Webhook not found.', 404 );
        }
        return $feed;
    }

    public function save( array $input, int $id = 0 ): Feed {
        $old = $id ? $this->get( $id ) : null;

        if ( $old &&
            isset( $input['revision'] ) &&
            (int) $input['revision'] !== $old->revision
        ) {
            throw new \RuntimeException(
                'This webhook changed in another session. Reload before saving.',
                409,
            );
        }
        $name = sanitize_text_field(
            (string) ( $input['name'] ?? ( $old ? $old->name : '' ) ),
        );

        if ( '' === $name || strlen( $name ) > 190 ) {
            throw new \InvalidArgumentException(
                'Provide a webhook name of at most 190 bytes.',
            );
        }
        if ( isset( $input['config'] ) && ! is_array( $input['config'] ) ) {
            throw new \InvalidArgumentException(
                'Webhook configuration must be an object.',
            );
        }
        $config = array_replace(
            $old ? $old->config : [],
            $input['config'] ?? [],
        );

        if ( isset( $config['headers'] ) && is_array( $config['headers'] ) ) {
            foreach ( $config['headers'] as $key => $value ) {
                if ( self::MASK === $value ) {
                    if ( ! $old || ! isset( $old->config['headers'][$key] ) ) {
                        throw new \InvalidArgumentException(
                            'Enter a value for new headers.',
                        );
                    }
                    $config['headers'][$key] = $old->config['headers'][$key];
                }
            }
        }
        $enabled = filter_var(
            $input['enabled'] ?? ( $old ? $old->enabled : false ),
            FILTER_VALIDATE_BOOLEAN,
        );
        // Pausing an unchanged integration must work even when its destination is unavailable.
        $disabling = $old && array_key_exists( 'enabled', $input ) && ! $enabled && $config === $old->config;
        $feed = new Feed(
            [
                'id'       => $id,
                'name'     => $name,
                'enabled'  => $enabled,
                'revision' => $old ? $old->revision + 1 : 1,
                'secret'   => $old ? $old->secret : bin2hex( random_bytes( 32 ) ),
                'config'   => $disabling ? $old->config : $this->validator->validate( $config ),
            ]
        );

        $feed = $this->feeds->save( $feed );
        $this->deliveries->cancel( $feed->id, $feed->revision );

        return $feed;
    }

    public function delete( int $id ): void {
        $this->get( $id );
        $this->feeds->delete( $id );
        $this->deliveries->cancel( $id );
    }

    public function rotate( int $id ): Feed {
        $feed         = $this->get( $id );
        $feed->secret = bin2hex( random_bytes( 32 ) );
        ++$feed->revision;

        $this->feeds->save( $feed );
        $this->deliveries->cancel( $id, $feed->revision );
        return $feed;
    }

    public function present( Feed $feed, bool $reveal = false ): array {
        $config = $feed->config;

        $config['headers'] = array_map(
            static function (): string {
                return self::MASK;
            }, $config['headers']
        );

        $history = Settings::history_enabled() ? $this->deliveries->search( ['feed_id' => $feed->id] ) : [];
        $latest  = $history['items'][0] ?? null;

        return apply_filters(
            'directorist_webhook_feed_presentation', [
                'id'            => $feed->id,
                'name'          => $feed->name,
                'enabled'       => $feed->enabled,
                'revision'      => $feed->revision,
                'config'        => $config,
                'secret'        => $reveal ? $feed->secret : self::MASK,
                'latest_result' => $latest
                 ? [
                     'status'        => $latest->row['status'],
                     'response_code' => (int) $latest->row['response_code'],
                     'created_at'    => $latest->row['created_at'],
                 ]
                 : null,
            ], $feed, $reveal
        );
    }
}
