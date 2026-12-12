<?php
/**
 * Private guest media storage for hosts that restrict filesystem access.
 *
 * @package Directorist
 */

defined( 'ABSPATH' ) || exit;

final class ATBDP_Guest_Listing_Media_Storage {
    const CHUNK_BYTES = 128 * KB_IN_BYTES;
    const POST_TYPE = 'directorist_media';
    const POST_STATUS = 'directorist_blob';
    const RECORD_PREFIX = 'record_';
    const CHUNK_PREFIX = 'chunk_';
    const LEGACY_INSTALLED = 'directorist_guest_media_storage_installed';

    private $legacy_table;

    private $lock;

    public function __construct() {
        global $wpdb;
        $table = $wpdb->prefix . 'directorist_guest_media';
        // Preserve staged and permanent files from sites already using the dedicated table.
        $this->legacy_table = get_option( self::LEGACY_INSTALLED ) ? $table : '';
        $this->lock         = 'directorist_guest_media_' . md5( DB_NAME . ':' . $table );
    }

    public function available() {
        global $wpdb;
        $previous = $wpdb->suppress_errors();
        $result   = $this->legacy_table ? $wpdb->query( "SELECT storage_key FROM `{$this->legacy_table}` LIMIT 1" )
            : $wpdb->query( "SELECT ID FROM `{$wpdb->posts}` LIMIT 1" );
        $wpdb->suppress_errors( $previous );
        return false !== $result;
    }

    public function uninstall() {
        global $wpdb;
        $wpdb->delete( $wpdb->posts, [ 'post_type' => self::POST_TYPE, 'post_status' => self::POST_STATUS ], [ '%s', '%s' ] );
        if ( $this->legacy_table && false !== $wpdb->query( "DROP TABLE IF EXISTS `{$this->legacy_table}`" ) ) {
            delete_option( self::LEGACY_INSTALLED );
        }
    }

    public function acquire() {
        global $wpdb;
        return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->lock ) );
    }

    public function release() {
        global $wpdb;
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock ) );
    }

    public function within_quota( $bytes, $count, $limit ) {
        global $wpdb;
        if ( $this->legacy_table ) {
            $usage = $wpdb->get_row(
                "SELECT COALESCE(SUM(bytes), 0) AS bytes, COUNT(*) AS files
                FROM `{$this->legacy_table}` WHERE storage_key LIKE 'stage-%' AND part = 0"
            );
        } else {
            $usage = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COALESCE(SUM(CAST(SUBSTRING_INDEX(post_content, ':', 1) AS UNSIGNED)), 0) AS bytes, COUNT(*) AS files
                    FROM `{$wpdb->posts}` WHERE post_type = %s AND post_status = %s AND post_name LIKE %s",
                    self::POST_TYPE,
                    self::POST_STATUS,
                    $wpdb->esc_like( self::RECORD_PREFIX . 'stage-' ) . '%'
                )
            );
        }
        return $usage && $bytes + (int) $usage->bytes <= $limit && $count + (int) $usage->files <= 5000;
    }

    public function write( $key, $path, $bytes ) {
        $file = fopen( $path, 'rb' );
        if ( ! $file ) {
            return false;
        }
        try {
            // Reserve the bytes before writing chunks. The caller claims the key only after success.
            if ( ! $this->write_record( $key, $bytes ) ) {
                return false;
            }

            $written = 0;
            $part    = 1;
            while ( $written < $bytes ) {
                $chunk = fread( $file, min( self::CHUNK_BYTES, $bytes - $written ) );
                if ( false === $chunk || '' === $chunk || ! $this->write_chunk( $key, $part, $chunk ) ) {
                    $this->delete( $key );
                    return false;
                }
                $written += strlen( $chunk );
                ++$part;
            }

            return true;
        } finally {
            fclose( $file );
        }
    }

    private function write_record( $key, $bytes ) {
        global $wpdb;
        if ( $this->legacy_table ) {
            return $wpdb->insert(
                $this->legacy_table,
                [ 'storage_key' => $key, 'part' => 0, 'bytes' => $bytes, 'created_at' => time() ],
                [ '%s', '%d', '%d', '%d' ]
            );
        }
        return $this->insert_row( self::RECORD_PREFIX . $key, $bytes . ':' . time() );
    }

    private function write_chunk( $key, $part, $chunk ) {
        global $wpdb;
        if ( $this->legacy_table ) {
            return $wpdb->query(
                $wpdb->prepare(
                    "INSERT INTO `{$this->legacy_table}` (storage_key, part, contents) VALUES (%s, %d, UNHEX(%s))",
                    $key,
                    $part,
                    bin2hex( $chunk )
                )
            );
        }
        return $this->insert_row( self::CHUNK_PREFIX . $key . ':' . $part, base64_encode( $chunk ) );
    }

    private function insert_row( $name, $value ) {
        global $wpdb;
        // Internal rows use an unregistered type and status. Bypass publication hooks and post caches.
        return $wpdb->insert(
            $wpdb->posts,
            [
                'post_type'             => self::POST_TYPE,
                'post_status'           => self::POST_STATUS,
                'post_name'             => $name,
                'post_content'          => $value,
                'post_title'            => '',
                'post_excerpt'          => '',
                'comment_status'        => 'closed',
                'ping_status'           => 'closed',
                'to_ping'               => '',
                'pinged'                => '',
                'post_content_filtered' => '',
                'post_date'             => current_time( 'mysql' ),
                'post_date_gmt'         => current_time( 'mysql', true ),
                'post_modified'         => current_time( 'mysql' ),
                'post_modified_gmt'     => current_time( 'mysql', true ),
            ]
        );
    }

    private function get_row_value( $name ) {
        global $wpdb;
        return $wpdb->get_var(
            $wpdb->prepare(
                "SELECT post_content FROM `{$wpdb->posts}` WHERE post_type = %s AND post_status = %s AND post_name = %s",
                self::POST_TYPE,
                self::POST_STATUS,
                $name
            )
        );
    }

    private function chunk_pattern( $key ) {
        global $wpdb;
        return $wpdb->esc_like( self::CHUNK_PREFIX . $key . ':' ) . '%';
    }

    public function size( $key ) {
        global $wpdb;
        if ( $this->legacy_table ) {
            return (int) $wpdb->get_var( $wpdb->prepare( "SELECT bytes FROM `{$this->legacy_table}` WHERE storage_key = %s AND part = 0", $key ) );
        }
        $record = explode( ':', (string) $this->get_row_value( self::RECORD_PREFIX . $key ), 2 );
        return (int) $record[0];
    }

    public function move( $key, $destination ) {
        global $wpdb;
        if ( $this->legacy_table ) {
            return (bool) $wpdb->update( $this->legacy_table, [ 'storage_key' => $destination ], [ 'storage_key' => $key ], [ '%s' ], [ '%s' ] );
        }
        // Move the record and its chunks together so cleanup never sees a partial promotion.
        return (bool) $wpdb->query(
            $wpdb->prepare(
                "UPDATE `{$wpdb->posts}` SET post_name = REPLACE(post_name, %s, %s)
                WHERE post_type = %s AND post_status = %s AND (post_name = %s OR post_name LIKE %s)",
                $key,
                $destination,
                self::POST_TYPE,
                self::POST_STATUS,
                self::RECORD_PREFIX . $key,
                $this->chunk_pattern( $key )
            )
        );
    }

    public function delete( $key ) {
        global $wpdb;
        if ( $this->legacy_table ) {
            $wpdb->delete( $this->legacy_table, [ 'storage_key' => $key ], [ '%s' ] );
            return;
        }
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM `{$wpdb->posts}` WHERE post_type = %s AND post_status = %s AND (post_name = %s OR post_name LIKE %s)",
                self::POST_TYPE,
                self::POST_STATUS,
                self::RECORD_PREFIX . $key,
                $this->chunk_pattern( $key )
            )
        );
    }

    private function read_chunk( $key, $part ) {
        global $wpdb;
        if ( $this->legacy_table ) {
            return $wpdb->get_var( $wpdb->prepare( "SELECT contents FROM `{$this->legacy_table}` WHERE storage_key = %s AND part = %d", $key, $part ) );
        }
        $value = $this->get_row_value( self::CHUNK_PREFIX . $key . ':' . $part );
        return is_string( $value ) ? base64_decode( $value, true ) : false;
    }

    public function stream( $key, $bytes ) {
        for ( $part = 1; $bytes > 0; ++$part ) {
            $chunk = $this->read_chunk( $key, $part );
            if ( ! is_string( $chunk ) || '' === $chunk ) {
                return;
            }
            echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary response after the listing permission check.
            $bytes -= strlen( $chunk );
        }
    }

    public function stale_keys( $cutoff ) {
        global $wpdb;
        if ( $this->legacy_table ) {
            return $wpdb->get_col( $wpdb->prepare( "SELECT storage_key FROM `{$this->legacy_table}` WHERE part = 0 AND created_at < %d", $cutoff ) );
        }
        return $wpdb->get_col(
            $wpdb->prepare(
                "SELECT SUBSTRING(post_name, %d) FROM `{$wpdb->posts}`
                WHERE post_type = %s AND post_status = %s AND post_name LIKE %s
                AND CAST(SUBSTRING_INDEX(post_content, ':', -1) AS UNSIGNED) < %d",
                strlen( self::RECORD_PREFIX ) + 1,
                self::POST_TYPE,
                self::POST_STATUS,
                $wpdb->esc_like( self::RECORD_PREFIX ) . '%',
                $cutoff
            )
        );
    }
}
