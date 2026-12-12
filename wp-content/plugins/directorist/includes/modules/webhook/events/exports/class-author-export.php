<?php
/** Listing author business profile export. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Events\Exports;

defined( 'ABSPATH' ) || exit();

final class Author_Export {
    private const PROFILE_META = [
        'phone' => 'atbdp_phone', 'address' => 'address', 'facebook' => 'atbdp_facebook',
        'twitter' => 'atbdp_twitter', 'linkedin' => 'atbdp_linkedin', 'youtube' => 'atbdp_youtube',
    ];

    public static function fields(): array {
        return [
            'id' => 'integer', 'username' => 'string', 'display_name' => 'string',
            'first_name' => 'string', 'last_name' => 'string', 'nickname' => 'string',
            'email' => 'string', 'website' => 'string', 'description' => 'string',
            'registered_at' => 'string', 'profile_url' => 'string', 'slug' => 'string',
            'phone' => 'string', 'address' => 'string', 'facebook' => 'string',
            'twitter' => 'string', 'linkedin' => 'string', 'youtube' => 'string',
        ];
    }

    public static function snapshot( int $id ): ?array {
        $user = get_userdata( $id );
        if ( ! $user ) {
            return null;
        }
        $data = [
            'id' => $id, 'username' => (string) $user->user_login,
            'display_name' => (string) $user->display_name,
            'first_name' => (string) $user->first_name, 'last_name' => (string) $user->last_name,
            'nickname' => (string) $user->nickname, 'email' => (string) $user->user_email,
            'website' => (string) $user->user_url, 'description' => (string) $user->description,
            'registered_at' => (string) $user->user_registered,
            'profile_url' => (string) get_author_posts_url( $id ),
            'slug' => (string) $user->user_nicename,
        ];
        foreach ( self::PROFILE_META as $field => $key ) {
            $value = get_user_meta( $id, $key, true );
            $data[$field] = is_scalar( $value ) ? (string) $value : '';
        }
        return $data;
    }
}
