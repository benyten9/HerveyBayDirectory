<?php
/** Event definitions and allowlisted export fields. @package Directorist\Modules\Webhook */
namespace Directorist\Modules\Webhook\Events;

defined( 'ABSPATH' ) || exit();

final class Event_Registry {
    private array $events = [];

    private array $resolvers = [];

    private array $groups = [];

    /** Register a captured object and lazily enumerate its selectable child fields. */
    public function register_group( string $name, string $key, string $label, callable $catalogue, ?array $sample = null ): void {
        $this->get( $name );
        $this->validate_fields( [ $key => 'object' ] );
        if ( isset( $this->events[$name]['fields'][$key] ) ) {
            throw new \InvalidArgumentException( 'Duplicate webhook field group.' );
        }
        $this->events[$name]['fields'][$key] = 'object';
        $this->events[$name]['sample'][$key] = $sample;
        $this->groups[$name][$key] = [ 'label' => $label, 'catalogue' => $catalogue ];
    }

    public static function describe( array $fields ): array {
        $descriptions = [];
        foreach ( $fields as $field => $type ) {
            $descriptions[$field] = [
                'type' => $type,
                'label' => preg_replace( ['/\bId\b/', '/\bIds\b/', '/\bUrl\b/'], ['ID', 'IDs', 'URL'], ucwords( str_replace( '_', ' ', $field ) ) ),
            ];
        }
        return $descriptions;
    }

    /** Management-only discovery; no directory enumeration occurs during event capture. */
    public function mapping_fields( string $name ): array {
        $definition = $this->get( $name );
        $fields = [];
        foreach ( $definition['fields'] as $key => $type ) {
            if ( ! isset( $this->groups[$name][$key] ) ) {
                $fields['data.' . $key] = self::describe( [ $key => $type ] )[$key] + ['group' => __( 'Event Data', 'directorist' )];
            }
        }
        foreach ( $this->groups[$name] ?? [] as $key => $group ) {
            $fields['data.' . $key] = [ 'type' => 'object', 'label' => __( 'All fields', 'directorist' ), 'group' => $group['label'] ];
            $catalogue = call_user_func( $group['catalogue'] );
            if ( ! is_array( $catalogue ) ) {
                throw new \UnexpectedValueException( 'Webhook group catalogue must return an array.' );
            }
            foreach ( $catalogue as $path => $field ) {
                if ( ! is_string( $path ) || ! is_array( $field ) || ! is_string( $field['type'] ?? null ) || ! is_string( $field['label'] ?? null ) ) {
                    throw new \UnexpectedValueException( 'Invalid webhook group field.' );
                }
                $fields['data.' . $key . '.' . $path] = $field + [ 'group' => $group['label'] ];
            }
        }
        return $fields;
    }

    public function can_map( string $path ): bool {
        if ( in_array( $path, ['event_id', 'event', 'occurred_at', 'site_url', 'is_test'], true ) ) {
            return true;
        }
        foreach ( array_keys( $this->events ) as $name ) {
            if ( isset( $this->mapping_fields( $name )[$path] ) ) {
                return true;
            }
        }
        return false;
    }

    public function register(
        string $name,
        string $label,
        array $fields,
        array $sample = []
    ): void {
        if ( ! preg_match( '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $name ) ||
            isset( $this->events[$name] )
        ) {
            throw new \InvalidArgumentException(
                'Invalid or duplicate webhook event: ' . $name,
            );
        }
        $this->validate_fields( $fields );
        $this->events[$name] = [
            'name'   => $name,
            'label'  => $label,
            'fields' => $fields,
            'sample' => $sample,
        ];
    }

    /** Add fields to an existing event without replacing its core export contract. */
    public function register_fields(
        string $name,
        array $fields,
        callable $resolver,
        array $sample = []
    ): void {
        $existing = $this->get( $name );
        $this->validate_fields( $fields );
        if ( array_intersect_key( $existing['fields'], $fields ) ) {
            throw new \InvalidArgumentException(
                'Webhook fields must have unique names.',
            );
        }
        $this->events[$name]['fields'] += $fields;
        $this->events[$name]['sample'] += array_intersect_key( $sample, $fields );
        $this->resolvers[$name][]       = [
            'fields'   => $fields,
            'callback' => $resolver,
        ];
    }

    private function validate_fields( array $fields ): void {
        foreach ( $fields as $field => $type ) {
            if ( ! is_string( $field ) ||
                ! preg_match( '/^[a-zA-Z][a-zA-Z0-9_]*$/', $field ) ||
                ! in_array(
                    $type,
                    [
                        'string',
                        'integer',
                        'number',
                        'boolean',
                        'array',
                        'object',
                    ],
                    true,
                )
            ) {
                throw new \InvalidArgumentException(
                    'Invalid webhook field schema.',
                );
            }
        }
    }

    public function has( string $name ): bool {
        return isset( $this->events[$name] );
    }

    public function all(): array {
        return array_values(
            array_map(
                function ( array $event ): array {
                    return $event + [ 'mapping_fields' => $this->mapping_fields( $event['name'] ) ];
                }, $this->events
            )
        );
    }

    public function get( string $name ): array {
        if ( ! $this->has( $name ) ) {
            throw new \InvalidArgumentException( 'Unknown webhook event.' );
        }
        return $this->events[$name];
    }

    public function export_data(
        string $name,
        array $data,
        bool $resolve = true
    ): array {
        $definition = $this->get( $name );
        if ( $resolve ) {
            foreach ( $this->resolvers[$name] ?? [] as $resolver ) {
                $extra = call_user_func( $resolver['callback'], $data, $name );
                if ( ! is_array( $extra ) ) {
                    throw new \UnexpectedValueException(
                        'Webhook field resolvers must return an array.',
                    );
                }
                $data = array_replace(
                    $data,
                    array_intersect_key( $extra, $resolver['fields'] ),
                );
            }
        }
        $exported = [];
        foreach ( $definition['fields'] as $field => $type ) {
            $value = $data[$field] ?? null;
            if ( null === $value ) {
                $exported[$field] = null;
                continue;
            }
            $valid = [
                'string'  => is_string( $value ),
                'integer' => is_int( $value ),
                'number'  => is_int( $value ) || is_float( $value ),
                'boolean' => is_bool( $value ),
                'array'   => is_array( $value ),
                'object'  => is_array( $value ) || is_object( $value ),
            ];
            if ( ! $valid[$type] ) {
                throw new \InvalidArgumentException(
                    'Invalid webhook field type: ' . $field,
                );
            }
            $exported[$field] = $value;
        }
        return $exported;
    }
}
