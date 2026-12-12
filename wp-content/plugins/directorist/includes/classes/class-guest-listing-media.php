<?php
/**
 * Request-bound media for the guest listing form.
 *
 * @package Directorist
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-guest-listing-media-storage.php';

final class ATBDP_Guest_Listing_Media {
    const META = '_directorist_guest_media';
    const FIELD = '_directorist_guest_media_field';
    const READY = '_directorist_guest_media_ready';
    const DATABASE = '_directorist_guest_media_database';
    const MAX_BYTES = 20 * MB_IN_BYTES;
    const MAX_FILES = 50;
    const STAGING_BYTES = 512 * MB_IN_BYTES;

    private $files = [];

    private $validated = [];

    private $staged = [];

    private $attachments = [];

    private $listing_id = 0;

    private $lock;

    private $directory;

    private $database;

    private $limits;

    private $manifest = false;

    private $batch_files = [];

    public static function request_limits() {
        $php_post_limit = wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) );
        $request_limit  = $php_post_limit > 0 ? min( $php_post_limit, self::MAX_BYTES + MB_IN_BYTES ) : self::MAX_BYTES + MB_IN_BYTES;
        // Leave room for the listing fields and multipart headers.
        $overhead = min( MB_IN_BYTES, intdiv( $request_limit, 16 ) );
        $total    = min( self::MAX_BYTES, $request_limit - $overhead );
        $upload   = wp_convert_hr_to_bytes( ini_get( 'upload_max_filesize' ) );
        $wp_limit = (int) wp_max_upload_size();
        if ( $wp_limit > 0 ) {
            $upload = min( $upload, $wp_limit );
        }

        $request_count = min( self::MAX_FILES, max( 0, (int) ini_get( 'max_file_uploads' ) ) );
        $file_count    = $request_count ? self::MAX_FILES : 0;
        $per_file      = max( 0, min( $upload, $total ) );
        return [
            'count'         => $file_count,
            'total'         => min( self::STAGING_BYTES, $per_file * $file_count ),
            'per_file'      => $per_file,
            'request'       => $request_limit,
            'request_count' => $request_count,
            'request_total' => $total,
        ];
    }

    public static function field_limits( $field, array $limits ) {
        if ( 'image_upload' === $field->type ) {
            $count    = min( $field->get_total_upload_limit() ?: $limits['count'], $limits['count'] );
            $per_file = min( $field->get_per_image_upload_size() ?: $limits['per_file'], $limits['per_file'] );
            $configured_total = (float) $field->max_total_image_limit > 0 ? $field->get_total_upload_size() : $limits['total'];
            $total    = min( $configured_total, $limits['total'], $per_file * $count );
        } else {
            $count    = min( 1, $limits['count'] );
            $per_file = min( $field->get_file_size() ?: 2 * MB_IN_BYTES, $limits['per_file'] );
            $total    = $per_file;
        }

        return [ 'count' => $count, 'total' => $total, 'per_file' => $per_file ];
    }

    public static function form_limits( array $sections ) {
        $limits = self::request_limits();
        $count  = 0;
        $total  = 0;
        foreach ( $sections as $section ) {
            foreach ( $section['fields'] as $settings ) {
                $field = \Directorist\Fields\Fields::create( $settings );
                if ( $field->is_admin_only() || ! in_array( $field->type, [ 'image_upload', 'file' ], true ) ) {
                    continue;
                }
                $field_limits = self::field_limits( $field, $limits );
                $count       += $field_limits['count'];
                $total       += $field_limits['total'];
            }
        }

        return [ 'count' => min( $count, $limits['count'] ), 'total' => min( $total, $limits['total'] ) ];
    }

    public function __construct( array $upload, $expected_count ) {
        $this->limits = self::request_limits();
        $request_size = isset( $_SERVER['CONTENT_LENGTH'] ) ? absint( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : 0;
        if ( $request_size > $this->limits['request'] ) {
            throw new RuntimeException( __( 'The listing submission is too large.', 'directorist' ), 413 );
        }

        $size = 0;
        $count = 0;
        foreach ( (array) ( $upload['error'] ?? [] ) as $key => $errors ) {
            if ( ! is_array( $errors ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', $key ) ) {
                throw self::invalid_file();
            }
            foreach ( $errors as $index => $error ) {
                if ( UPLOAD_ERR_NO_FILE === $error ) {
                    continue;
                }
                $path = $upload['tmp_name'][ $key ][ $index ] ?? null;
                $name = $upload['name'][ $key ][ $index ] ?? null;
                if ( UPLOAD_ERR_OK !== $error || ! is_string( $path ) || ! is_string( $name ) || ! is_uploaded_file( $path ) ) {
                    throw self::invalid_file();
                }
                $bytes = filesize( $path );
                if ( ! $bytes || ++$count > $this->limits['request_count'] || ( $size += $bytes ) > $this->limits['request_total'] ) {
                    throw new RuntimeException( __( 'The selected files exceed the listing upload limit.', 'directorist' ), 413 );
                }
                $this->files[ $key ][] = [ 'path' => $path, 'name' => $name, 'bytes' => $bytes ];
            }
        }
        if ( $count !== $expected_count ) {
            throw new RuntimeException( __( 'The server did not receive all selected files. Please check your upload limits and retry.', 'directorist' ), 413 );
        }
    }

    public function describe( $manifest, $expected_count ) {
        $items = is_string( $manifest ) && strlen( $manifest ) <= 64 * KB_IN_BYTES ? json_decode( $manifest, true ) : null;
        if ( ! is_array( $items ) || ! $expected_count || $expected_count > $this->limits['count'] || count( $items ) !== $expected_count ) {
            throw self::invalid_file();
        }

        $this->manifest = true;
        $total = 0;
        foreach ( array_values( $items ) as $index => $item ) {
            $field = $item['field'] ?? null;
            $name  = $item['name'] ?? null;
            $bytes = $item['bytes'] ?? null;
            if ( ! is_string( $field ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', $field ) || ! is_string( $name ) || ! is_int( $bytes )
                || $bytes <= 0 || $bytes > $this->limits['per_file'] || ( $total += $bytes ) > $this->limits['total'] ) {
                throw self::invalid_file();
            }
            $this->files[ $field ][] = [ 'index' => $index, 'name' => sanitize_file_name( $name ), 'bytes' => $bytes ];
        }
    }

    public function has_files() {
        return ! empty( $this->files );
    }

    public function validate_field( $field ) {
        $key = $field->get_key();
        $files = $this->files[ $key ] ?? [];
        unset( $this->files[ $key ] );

        if ( ! $files ) {
            return false;
        }

        $gallery = 'image_upload' === $field->type;
        $limits = self::field_limits( $field, $this->limits );
        if ( count( $files ) > $limits['count'] || array_sum( array_column( $files, 'bytes' ) ) > $limits['total'] ) {
            throw new RuntimeException( __( 'The selected files exceed this field’s upload limit.', 'directorist' ), 200 );
        }

        $groups = directorist_get_supported_file_types_groups();
        $group = $gallery ? 'image' : $field->get_file_types();
        $extensions = $gallery ? directorist_get_mime_types( 'image', 'extension' ) : ( $groups[ $group ] ?? ( $group && ! in_array( $group, [ 'all_types', 'all' ], true ) ? [ $group ] : directorist_get_supported_file_types() ) );
        $mimes = array_filter(
            get_allowed_mime_types(),
            static function ( $mime, $ext ) use ( $extensions ) {
                return ! in_array( $mime, [ 'image/svg+xml', 'text/html', 'application/xhtml+xml' ], true ) && array_intersect( explode( '|', $ext ), $extensions );
            },
            ARRAY_FILTER_USE_BOTH
        );
        if ( ! $mimes ) {
            throw self::invalid_file();
        }

        foreach ( $files as $file ) {
            if ( $this->manifest ) {
                $this->validated[ $key ][] = $file + [ 'settings' => $field->get_props() ];
                continue;
            }
            // Only the transfer handler can supply this record, after checking the PHP upload.
            $verified = $file['verified'] ?? null;
            $type = $verified ? wp_check_filetype( 'upload.' . $verified['ext'], $mimes )
                : wp_check_filetype_and_ext( $file['path'], $file['name'], $mimes );
            if ( $file['bytes'] > $limits['per_file'] || empty( $type['ext'] ) || empty( $type['type'] ) || ! preg_match( '/^[a-z0-9]+$/D', $type['ext'] ) ) {
                throw self::invalid_file();
            }
            if ( $verified && $verified['type'] !== $type['type'] ) {
                throw self::invalid_file();
            }

            $is_image = 0 === strpos( $type['type'], 'image/' );
            $image = $verified ? $verified['image'] : ( $is_image ? @getimagesize( $file['path'] ) : false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid images receive a field error.
            if ( $is_image && ( ! $image || $type['type'] !== ( $image['mime'] ?? '' ) || $image[0] * $image[1] > 40000000 ) ) {
                throw self::invalid_file();
            }
            if ( ! $is_image && ( $gallery || ! extension_loaded( 'fileinfo' ) ) ) {
                throw self::invalid_file();
            }

            $file['type'] = $type['type'];
            $file['ext'] = $type['ext'];
            $file['image'] = $image;
            $file['gallery'] = $gallery;
            $this->validated[ $key ][] = $file;
        }
        return true;
    }

    public function start( $attempt_key, $rate_limit = true ) {
        $this->directory = self::directory( true );
        $staging = $this->directory ? self::staging_directory( $this->directory, true ) : false;
        if ( $staging && is_writable( $staging ) ) {
            $this->lock = @fopen( $this->directory . '/.lock', 'c' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An inaccessible lock file triggers private database storage.
        }
        if ( $this->lock ) {
            $locked = flock( $this->lock, LOCK_EX | LOCK_NB );
        } else {
            $database = new ATBDP_Guest_Listing_Media_Storage();
            if ( ! $database->available() ) {
                throw new RuntimeException( __( 'Private listing upload storage is unavailable.', 'directorist' ), 503 );
            }
            $locked = $database->acquire();
            if ( $locked ) {
                $this->database = $database;
            }
        }
        if ( ! $locked ) {
            throw new RuntimeException( __( 'Uploads are busy. Please try again.', 'directorist' ), 429 );
        }

        register_shutdown_function( [ $this, 'rollback' ] );
        $cached = $attempt_key ? get_transient( $attempt_key ) : false;
        if ( is_array( $cached ) ) {
            return $cached;
        }

        if ( ! $rate_limit ) {
            return false;
        }
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        $rate_key = 'directorist_guest_media_rate_' . hash_hmac( 'sha256', $ip, wp_salt() );
        $rate = get_transient( $rate_key );
        $now = time();
        if ( ! is_array( $rate ) || $rate['expires'] <= $now ) {
            $rate = [ 'attempts' => 0, 'expires' => $now + 10 * MINUTE_IN_SECONDS ];
        }
        if ( $rate['attempts'] >= 20 ) {
            throw new RuntimeException( __( 'Too many upload attempts. Please try again later.', 'directorist' ), 429 );
        }
        ++$rate['attempts'];
        if ( ! set_transient( $rate_key, $rate, $rate['expires'] - $now ) ) {
            throw new RuntimeException( __( 'Upload limits could not be checked. Please try again.', 'directorist' ), 503 );
        }

        return false;
    }

    private static function batch_key( $attempt_key ) {
        return 'directorist_guest_batch_' . hash( 'sha256', $attempt_key );
    }

    public function begin_batch( $attempt_key, $draft ) {
        if ( $this->files ) {
            throw self::invalid_file();
        }
        $items = [];
        foreach ( $this->validated as $key => $files ) {
            foreach ( $files as $file ) {
                $items[ $file['index'] ] = $file + [ 'field' => $key ];
            }
        }
        ksort( $items );
        // A new validation attempt replaces any unfinished transfer for this submission.
        $key   = self::batch_key( $attempt_key );
        $prior = get_transient( $key );
        if ( is_array( $prior ) && get_current_user_id() === $prior['user'] ) {
            $this->discard_batch( $key, $prior );
        }
        $batch = [
            'draft'   => $draft,
            'user'    => get_current_user_id(),
            'ticket'  => wp_generate_password( 32, false ),
            'expires' => time() + 15 * MINUTE_IN_SECONDS,
            'items'   => $items,
            'files'   => [],
            'database' => (bool) $this->database,
        ];
        if ( ! set_transient( $key, $batch, 15 * MINUTE_IN_SECONDS ) ) {
            throw self::storage_error();
        }

        return $batch['ticket'];
    }

    private function batch( $attempt_key, $ticket ) {
        $batch = get_transient( self::batch_key( $attempt_key ) );
        if ( ! is_array( $batch ) || get_current_user_id() !== $batch['user'] || $batch['expires'] <= time()
            || ! is_string( $ticket ) || ! hash_equals( $batch['ticket'], $ticket )
            || (bool) ( $batch['database'] ?? false ) !== (bool) $this->database ) {
            throw new RuntimeException( __( 'The listing upload session expired. Please submit the form again.', 'directorist' ), 409 );
        }
        return $batch;
    }

    public function upload_batch_file( $attempt_key, $ticket, $index ) {
        $batch = $this->batch( $attempt_key, $ticket );
        $key   = self::batch_key( $attempt_key );
        try {
            $item = $batch['items'][ $index ] ?? null;
            $file = $item ? ( $this->files[ $item['field'] ][0] ?? null ) : null;
            if ( ! $file || $file['bytes'] !== $item['bytes'] || sanitize_file_name( $file['name'] ) !== $item['name'] ) {
                throw self::invalid_file();
            }
            if ( isset( $batch['files'][ $index ] ) ) {
                return;
            }

            $this->validate_field( \Directorist\Fields\Fields::create( $item['settings'] ) );
            $this->stage();
            $path = array_key_first( $this->staged );
            $batch['files'][ $index ] = $this->database ? [
                'key'      => $path,
                'verified' => array_intersect_key( $this->staged[ $path ]['file'], array_flip( [ 'ext', 'type', 'image' ] ) ),
            ] : basename( $path );
            if ( ! set_transient( $key, $batch, max( 1, $batch['expires'] - time() ) ) ) {
                throw self::storage_error();
            }
            // This file belongs to the batch until the final submission claims it.
            unset( $this->staged[ $path ] );
        } catch ( RuntimeException $error ) {
            $this->discard_batch( $key, $batch );
            throw $error;
        }
    }

    private function discard_batch( $key, array $batch ) {
        if ( (bool) ( $batch['database'] ?? false ) === (bool) $this->database ) {
            foreach ( $batch['files'] as $file ) {
                $path = $this->batch_file_path( $this->database ? $file['key'] : $file );
                if ( $path ) {
                    $this->delete_staged( $path );
                }
            }
        }
        delete_transient( $key );
    }

    public function finish_batch( $attempt_key, $ticket, $draft, $expected_count ) {
        $batch = $this->batch( $attempt_key, $ticket );
        if ( ! hash_equals( $batch['draft'], $draft ) || $expected_count !== count( $batch['items'] )
            || count( $batch['files'] ) !== $expected_count ) {
            throw self::invalid_file();
        }

        foreach ( $batch['items'] as $index => $item ) {
            $file = $batch['files'][ $index ] ?? null;
            $path = $this->batch_file_path( $this->database ? ( $file['key'] ?? '' ) : $file );
            if ( ! $path || ( $this->database ? $this->database->size( $path ) : filesize( $path ) ) !== $item['bytes'] ) {
                throw self::invalid_file();
            }
            $this->batch_files[ $path ] = true;
            $this->files[ $item['field'] ][] = [
                'path'     => $path,
                'name'     => $item['name'],
                'bytes'    => $item['bytes'],
                'verified' => $this->database ? $file['verified'] : null,
            ];
        }
        delete_transient( self::batch_key( $attempt_key ) );
    }

    private function batch_file_path( $name ) {
        if ( ! is_string( $name ) || ! preg_match( '/^stage-[0-9a-f-]{36}$/D', $name ) ) {
            return false;
        }
        if ( $this->database ) {
            return $name;
        }
        $directory = self::staging_directory( $this->directory );
        $path = $directory ? $directory . DIRECTORY_SEPARATOR . $name : '';
        return $path && is_file( $path ) && ! is_link( $path ) ? $path : false;
    }

    public function stage() {
        if ( $this->files ) {
            throw new RuntimeException( __( 'A file was submitted for an unavailable listing field.', 'directorist' ), 200 );
        }
        $bytes = 0;
        $count = 0;
        foreach ( $this->validated as $files ) {
            foreach ( $files as $file ) {
                if ( ! isset( $this->batch_files[ $file['path'] ] ) ) {
                    $bytes += $file['bytes'];
                    ++$count;
                }
            }
        }
        $staging = $bytes ? $this->prepare_staging_directory( $bytes, $count ) : '';
        foreach ( $this->validated as $key => $files ) {
            foreach ( $files as $file ) {
                $path = $file['path'];
                if ( isset( $this->batch_files[ $path ] ) ) {
                    unset( $this->batch_files[ $path ] );
                } else {
                    $name = 'stage-' . wp_generate_uuid4();
                    $path = $this->database ? $name : $staging . '/' . $name;
                    $saved = $this->database ? $this->database->write( $path, $file['path'], $file['bytes'] ) : move_uploaded_file( $file['path'], $path );
                    if ( ! $saved ) {
                        throw self::storage_error();
                    }
                }
                $this->staged[ $path ] = [ 'field' => $key, 'file' => $file ];
            }
        }
    }

    private function prepare_staging_directory( $incoming_bytes, $count ) {
        $limit = (int) apply_filters( 'directorist_guest_media_storage_limit', self::STAGING_BYTES );
        if ( $this->database ) {
            if ( ! $this->database->within_quota( $incoming_bytes, $count, $limit ) ) {
                throw self::quota_error();
            }
            return '';
        }
        $staging = self::staging_directory( $this->directory, true );
        if ( ! $staging ) {
            throw self::storage_error();
        }

        $bytes = $incoming_bytes;
        foreach ( new DirectoryIterator( $staging ) as $file ) {
            if ( $file->isFile() && ! $file->isLink() ) {
                $bytes += $file->getSize();
                if ( $bytes > $limit || ++$count > 5000 ) {
                    break;
                }
            }
        }
        if ( $bytes > $limit || $count > 5000 ) {
            throw self::quota_error();
        }
        // The disk reserve applies when the host can report available space.
        $free = function_exists( 'disk_free_space' ) ? @disk_free_space( $staging ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed filesystem probe is optional.
        if ( is_float( $free ) && $free < $incoming_bytes + 64 * MB_IN_BYTES ) {
            throw new RuntimeException( __( 'There is not enough disk space to accept more listing uploads.', 'directorist' ), 503 );
        }

        return $staging;
    }

    public function attach( $listing_id ) {
        $this->listing_id = $listing_id;
        $gallery = [];
        foreach ( $this->staged as $path => $entry ) {
            $file = $entry['file'];
            $id = wp_insert_attachment(
                [
                    'post_title' => sanitize_text_field( pathinfo( $file['name'], PATHINFO_FILENAME ) ),
                    'post_mime_type' => $file['type'],
                    'post_status' => 'inherit',
                ],
                false,
                $listing_id,
                true
            );
            if ( is_wp_error( $id ) || ! $id ) {
                throw self::storage_error();
            }
            $this->attachments[] = $id;
            $name = $id . '-' . wp_generate_uuid4() . '.' . $file['ext'];
            if ( $this->database && ! add_post_meta( $id, self::DATABASE, 1, true ) ) {
                throw self::storage_error();
            }
            $destination = $this->database ? $name : $this->directory . '/' . $name;
            $moved = $this->database ? $this->database->move( $path, $destination ) : rename( $path, $destination );
            if ( ! $moved ) {
                throw self::storage_error();
            }
            $this->staged[ $destination ] = $entry;
            unset( $this->staged[ $path ] );
            if ( ! add_post_meta( $id, self::META, $name, true ) ) {
                throw self::storage_error();
            }

            if ( $file['image'] ) {
                wp_update_attachment_metadata( $id, [ 'width' => $file['image'][0], 'height' => $file['image'][1], 'file' => $name, 'filesize' => $file['bytes'] ] );
            }
            if ( $file['gallery'] ) {
                $gallery[] = $id;
            } elseif ( ! add_post_meta( $id, self::FIELD, $entry['field'], true ) || ! update_post_meta( $listing_id, '_' . $entry['field'], self::url( $id ) ) ) {
                throw self::storage_error();
            }
        }
        if ( $gallery ) {
            $cover = array_shift( $gallery );
            if ( ! update_post_meta( $listing_id, '_listing_prv_img', $cover ) || ! update_post_meta( $listing_id, '_thumbnail_id', $cover )
                || ( $gallery && ! update_post_meta( $listing_id, '_listing_img', $gallery ) ) ) {
                throw self::storage_error();
            }
        }
    }

    public function commit( $attempt_key, array $response ) {
        if ( ! $this->listing_id || ! add_post_meta( $this->listing_id, self::READY, 1, true )
            || ! set_transient( $attempt_key, $response, HOUR_IN_SECONDS ) ) {
            throw self::storage_error();
        }
        $this->listing_id = 0;
        $this->attachments = [];
        $this->staged = [];
    }

    public function rollback() {
        foreach ( $this->attachments as $attachment ) {
            wp_delete_attachment( $attachment, true );
        }
        foreach ( array_keys( $this->staged + $this->batch_files ) as $path ) {
            $this->delete_staged( $path );
        }
        if ( $this->listing_id ) {
            wp_delete_post( $this->listing_id, true );
        }
        if ( is_resource( $this->lock ) ) {
            fclose( $this->lock );
        }
        if ( $this->database ) {
            $this->database->release();
            $this->database = null;
        }
        $this->listing_id = 0;
        $this->attachments = [];
        $this->staged = [];
        $this->batch_files = [];
    }

    private function delete_staged( $path ) {
        if ( $this->database ) {
            $this->database->delete( $path );
        } elseif ( is_file( $path ) ) {
            wp_delete_file( $path );
        }
    }

    private static function directory( $create = false ) {
        // This is the server's filesystem path, which must be preserved for the canonical path check.
        $server_root = ! empty( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $saved = get_option( 'directorist_guest_media_directory', '' );
        $path = defined( 'DIRECTORIST_PRIVATE_UPLOAD_DIR' ) ? DIRECTORIST_PRIVATE_UPLOAD_DIR : $saved;
        if ( ! $path && $create && $server_root ) {
            $path = dirname( $server_root ) . '/directorist-media-' . substr( hash_hmac( 'sha256', home_url(), wp_salt() ), 0, 24 );
        }
        // PHP may deny even metadata probes for paths outside open_basedir.
        if ( ! is_string( $path ) || ! $path || @is_link( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Access denial is reported by the storage check.
            return false;
        }

        $parent = @realpath( dirname( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Access denial is reported by the storage check.
        $actual = @realpath( $path ) ?: ( $parent ? $parent . DIRECTORY_SEPARATOR . basename( $path ) : '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ( ! $actual ) {
            return false;
        }
        $roots = [ $server_root, realpath( ABSPATH ), realpath( WP_CONTENT_DIR ), realpath( wp_get_upload_dir()['basedir'] ), realpath( dirname( __DIR__, 2 ) ) ];
        foreach ( array_filter( $roots ) as $root ) {
            $root = trailingslashit( wp_normalize_path( $root ) );
            $target = trailingslashit( wp_normalize_path( $actual ) );
            if ( 0 === strpos( $target, $root ) || 0 === strpos( $root, $target ) ) {
                return false;
            }
        }
        if ( ! @is_dir( $actual ) && ( ! $create || ( ! @mkdir( $actual, 0700 ) && ! @is_dir( $actual ) ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A restricted directory must fail without emitting filesystem warnings.
            return false;
        }
        if ( $create && ! is_writable( $actual ) ) {
            return false;
        }
        if ( ! $saved && $create && ! defined( 'DIRECTORIST_PRIVATE_UPLOAD_DIR' ) ) {
            add_option( 'directorist_guest_media_directory', $actual, '', false );
        }
        return $actual;
    }

    public static function site_health_tests( $tests ) {
        if ( directorist_is_guest_submission_enabled() ) {
            $tests['direct']['directorist_guest_media_storage'] = [
                'label' => __( 'Directorist guest upload storage', 'directorist' ),
                'test'  => [ __CLASS__, 'storage_health' ],
            ];
        }
        return $tests;
    }

    public static function storage_health() {
        $directory = self::directory( true );
        $staging   = $directory ? self::staging_directory( $directory, true ) : false;
        $filesystem = $staging && is_writable( $staging );
        $database   = new ATBDP_Guest_Listing_Media_Storage();
        $ready      = $filesystem || $database->available();
        if ( $filesystem ) {
            $description = __( 'Guest listing files are stored outside the web root.', 'directorist' );
        } elseif ( $ready ) {
            $description = __( 'Guest listing files are stored privately in the WordPress database because private filesystem storage is unavailable.', 'directorist' );
        } else {
            $description = __( 'Guest listings with files require a writable WordPress database or a writable directory outside the web root. Ask your host to check the database permissions or configure DIRECTORIST_PRIVATE_UPLOAD_DIR in wp-config.php.', 'directorist' );
        }

        return [
            'label'       => $ready ? __( 'Private storage for Directorist guest uploads is available', 'directorist' ) : __( 'Private storage for Directorist guest uploads needs configuration', 'directorist' ),
            'status'      => $ready ? 'good' : 'recommended',
            'badge'       => [ 'label' => __( 'Directorist', 'directorist' ), 'color' => 'blue' ],
            'description' => '<p>' . esc_html( $description ) . '</p>',
            'actions'     => '',
            'test'        => 'directorist_guest_media_storage',
        ];
    }

    private static function url( $id ) {
        return add_query_arg( 'directorist_guest_media', $id, home_url( '/' ) );
    }

    private static function staging_directory( $directory, $create = false ) {
        $path = $directory . DIRECTORY_SEPARATOR . 'staging';
        if ( ! @is_dir( $path ) && ( ! $create || ( ! @mkdir( $path, 0700 ) && ! @is_dir( $path ) ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A restricted directory must fail without emitting filesystem warnings.
            return false;
        }

        return realpath( $path ) === $path && ! is_link( $path ) ? $path : false;
    }

    public static function attachment_url( $url, $id ) {
        return get_post_meta( $id, self::META, true ) ? self::url( $id ) : $url;
    }

    public static function attached_file( $path, $id ) {
        $name = self::media_name( $id );
        if ( ! $name || get_post_meta( $id, self::DATABASE, true ) ) {
            return $path;
        }
        $directory = self::directory();
        return $directory ? $directory . '/' . $name : $path;
    }

    private static function media_name( $id ) {
        $name = get_post_meta( $id, self::META, true );
        return is_string( $name ) && preg_match( '/^' . (int) $id . '-[0-9a-f-]{36}\.[a-z0-9]+$/D', $name ) ? $name : '';
    }

    private static function saved_file_urls( $value ) {
        if ( ! is_string( $value ) || '' === $value ) {
            return [];
        }
        // The separator can also appear inside an IPv6 address.
        $entries = preg_split( '#::(?=https?://)#i', $value );
        return array_map(
            static function ( $entry ) {
                return explode( '|', $entry, 2 )[0];
            },
            $entries
        );
    }

    private static function file_reference_id( $url ) {
        $parts = wp_parse_url( $url );
        if ( empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true )
            || ! preg_match( '/^directorist_guest_media=([1-9][0-9]*)$/D', $parts['query'] ?? '', $match ) ) {
            return 0;
        }
        $id = (int) $match[1];
        return (string) $id === $match[1] ? $id : 0;
    }

    public static function file_field_urls( $value, $listing_id, $field ) {
        $urls = self::saved_file_urls( $value );
        foreach ( $urls as $index => $url ) {
            $id         = self::file_reference_id( $url );
            $attachment = $id ? get_post( $id ) : null;
            if ( $field && $attachment && 'attachment' === $attachment->post_type && (int) $attachment->post_parent === (int) $listing_id
                && get_post_meta( $id, self::META, true ) && $field === get_post_meta( $id, self::FIELD, true ) ) {
                $urls[ $index ] = self::url( $id );
            }
        }
        return $urls;
    }

    private static function is_associated( $attachment ) {
        $field = get_post_meta( $attachment->ID, self::FIELD, true );
        if ( ! $field ) {
            return in_array( $attachment->ID, wp_parse_id_list( atbdp_get_listing_attachment_ids( $attachment->post_parent ) ), true );
        }
        $value = get_post_meta( $attachment->post_parent, '_' . $field, true );
        foreach ( self::saved_file_urls( $value ) as $url ) {
            if ( (int) $attachment->ID === self::file_reference_id( $url ) ) {
                return true;
            }
        }
        return false;
    }

    public static function serve() {
        if ( ! isset( $_GET['directorist_guest_media'] ) ) {
            return;
        }
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
        if ( ! in_array( $method, [ 'get', 'head' ], true ) ) {
            status_header( 405 );
            header( 'Allow: GET, HEAD' );
            exit;
        }
        $id = is_scalar( $_GET['directorist_guest_media'] ) ? absint( $_GET['directorist_guest_media'] ) : 0;
        $attachment = $id ? get_post( $id ) : null;
        $listing = $attachment && 'attachment' === $attachment->post_type ? get_post( $attachment->post_parent ) : null;
        $allowed = $listing && ATBDP_POST_TYPE === $listing->post_type && get_post_meta( $listing->ID, self::READY, true )
            && ( ( 'publish' === $listing->post_status && ! post_password_required( $listing ) )
                || ( is_user_logged_in() && ( (int) $listing->post_author === get_current_user_id() || current_user_can( 'edit_post', $listing->ID ) ) ) );
        $name = $allowed ? self::media_name( $id ) : '';
        nocache_headers();
        if ( ! $name || ! self::is_associated( $attachment ) ) {
            status_header( 404 );
            exit;
        }

        $database = get_post_meta( $id, self::DATABASE, true ) ? new ATBDP_Guest_Listing_Media_Storage() : null;
        $path     = $database ? '' : self::attached_file( '', $id );
        $bytes    = $database ? $database->size( $name ) : ( $path && is_file( $path ) && ! is_link( $path ) ? filesize( $path ) : 0 );
        if ( ! $bytes ) {
            status_header( 404 );
            exit;
        }

        $mime = $attachment->post_mime_type;
        $inline = in_array( $mime, [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/bmp', 'image/x-icon', 'image/vnd.microsoft.icon' ], true );
        status_header( 200 );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Content-Type: ' . ( $inline ? $mime : 'application/octet-stream' ) );
        header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . sanitize_file_name( $attachment->post_title . '.' . pathinfo( $name, PATHINFO_EXTENSION ) ) . '"' );
        header( 'Content-Length: ' . $bytes );
        if ( 'head' !== $method ) {
            if ( $database ) {
                $database->stream( $name, $bytes );
            } else {
                readfile( $path );
            }
        }
        exit;
    }

    public static function delete_attachment( $id ) {
        if ( get_post_meta( $id, self::DATABASE, true ) ) {
            $name = self::media_name( $id );
            if ( $name ) {
                ( new ATBDP_Guest_Listing_Media_Storage() )->delete( $name );
            }
            return;
        }
        $file = self::attached_file( '', $id );
        if ( $file && is_file( $file ) && ! is_link( $file ) ) {
            wp_delete_file( $file );
        }
    }

    public static function delete_listing( $id, $post ) {
        if ( ATBDP_POST_TYPE !== $post->post_type ) {
            return;
        }
        $attachments = get_children( [ 'post_parent' => $id, 'post_type' => 'attachment', 'post_status' => 'inherit', 'meta_key' => self::META ] );
        foreach ( $attachments as $attachment ) {
            wp_delete_attachment( $attachment->ID, true );
        }
    }

    public static function cleanup() {
        $cutoff   = time() - DAY_IN_SECONDS;
        $database = new ATBDP_Guest_Listing_Media_Storage();
        if ( $database->available() && $database->acquire() ) {
            try {
                foreach ( $database->stale_keys( $cutoff ) as $name ) {
                    if ( self::remove_orphan( $name, true ) ) {
                        $database->delete( $name );
                    }
                }
            } finally {
                $database->release();
            }
        }

        $directory = self::directory();
        if ( ! $directory ) {
            return;
        }
        $lock = fopen( $directory . '/.lock', 'c' );
        if ( ! $lock ) {
            return;
        }
        try {
            if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
                return;
            }
            $staging = self::staging_directory( $directory );
            if ( $staging ) {
                foreach ( new DirectoryIterator( $staging ) as $file ) {
                    if ( $file->isFile() && ! $file->isLink() && $file->getMTime() < $cutoff && preg_match( '/^stage-[0-9a-f-]{36}$/D', $file->getFilename() ) ) {
                        wp_delete_file( $file->getPathname() );
                    }
                }
            }
            foreach ( new DirectoryIterator( $directory ) as $file ) {
                if ( ! $file->isFile() || $file->isLink() || $file->getMTime() >= $cutoff ) {
                    continue;
                }
                if ( self::remove_orphan( $file->getFilename(), false ) ) {
                    wp_delete_file( $file->getPathname() );
                }
            }
        } finally {
            fclose( $lock );
        }
    }

    private static function remove_orphan( $name, $database ) {
        if ( preg_match( '/^stage-[0-9a-f-]{36}$/D', $name ) ) {
            return true;
        }
        if ( ! preg_match( '/^([0-9]+)-[0-9a-f-]{36}\.[a-z0-9]+$/D', $name, $match ) ) {
            return false;
        }
        $id = (int) $match[1];
        $attachment = get_post( $id );
        if ( ! $attachment || 'attachment' !== $attachment->post_type || $name !== self::media_name( $id )
            || $database !== (bool) get_post_meta( $id, self::DATABASE, true ) ) {
            return true;
        }
        if ( ! get_post_meta( $attachment->post_parent, self::READY, true ) || ! self::is_associated( $attachment ) ) {
            wp_delete_attachment( $id, true );
        }
        return false;
    }

    private static function quota_error() {
        return new RuntimeException( __( 'Guest upload storage is full. Please try again later.', 'directorist' ), 503 );
    }

    private static function invalid_file() {
        return new RuntimeException( __( 'An uploaded file is invalid or exceeds its field’s limits.', 'directorist' ), 200 );
    }

    private static function storage_error() {
        return new RuntimeException( __( 'The listing files could not be saved. Please retry.', 'directorist' ), 503 );
    }
}
