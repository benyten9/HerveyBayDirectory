<?php

namespace DirectoristPricingPlan\App\Repositories\Admin;

defined( "ABSPATH" ) || exit;

use DirectoristPricingPlan\WpMVC\Exceptions\Exception;
use DirectoristPricingPlan\WpMVC\Repositories\Repository;
use DirectoristPricingPlan\WpMVC\Database\Query\Builder;

use DirectoristPricingPlan\App\DTO\Plan\Read;
use DirectoristPricingPlan\App\DTO\Plan\DTO;

use DirectoristPricingPlan\App\Enums\UserPackage\Status as UserPackageStatus;
use DirectoristPricingPlan\App\Models\Plan;
use DirectoristPricingPlan\App\Models\Post;
use DirectoristPricingPlan\App\Models\PostMeta;
use DirectoristPricingPlan\App\Models\UserPackage;

use DirectoristPricingPlan\App\Repositories\Admin\PlanFeatureRepository;
use DirectoristPricingPlan\App\Repositories\Admin\PlanAppConfigurationRepository;
use DirectoristPricingPlan\App\Repositories\UserPackageRepository;

class PlanRepository extends Repository {
    public PlanFeatureRepository $plan_feature_repository;

    public PlanAppConfigurationRepository $plan_app_configuration_repository;

    public function __construct( PlanFeatureRepository $plan_feature_repository, PlanAppConfigurationRepository $plan_app_configuration_repository ) {
        $this->plan_feature_repository           = $plan_feature_repository;
        $this->plan_app_configuration_repository = $plan_app_configuration_repository;
    }

    public function get_query_builder(): Builder {
        return Plan::query( "plan" );
    }

    public function get( Read $dto ) {
        $query = $this->get_query_builder()->left_join( "terms as directory_type_term", "directory_type_term.term_id", "=", "plan.directory_type_id" );

        if ( $dto->get_search() ) {
            $query->where( "plan.title", "like", "%" . $dto->get_search() . "%" )
                ->or_where( "directory_type_term.name", "like", "%" . $dto->get_search() . "%" );
        }

        $count_query = clone $query;

        $query->select( "plan.*", "directory_type_term.name as directory_type", "general_config_meta.meta_value as directory_type_config" );

        $query->left_join(
            "termmeta as general_config_meta", function( $join ) {
                $join->on_column( "directory_type_term.term_id", "=", "general_config_meta.term_id" )->on( "general_config_meta.meta_key", "=", "general_config" );
            }
        );

        $plans = $query->order_by( "plan.id", "desc" )->pagination( $dto->get_page(), $dto->get_per_page() );

        // Optimize plans processing with early return for empty results
        if ( empty( $plans ) ) {
            return [
                "total" => 0,
                "items" => [],
            ];
        }

        $plans = array_map(
            function( $plan ) {
                $plan->directory_type_config = maybe_unserialize( $plan->directory_type_config );
                $plan->has_directory_type    = ! empty( $plan->directory_type );
                return $plan;
            }, $plans
        );

        return [
            "total" => $count_query->count( "plan.id" ),
            "items" => $plans,
        ];
    }

    public function get_by_directory_type( $directory_type_id ) {
        return $this->get_query_builder()->where( "plan.directory_type_id", $directory_type_id )
        ->left_join( "terms as directory_type_term", "directory_type_term.term_id", "=", "plan.directory_type_id" )
        ->where( "plan.is_published", 1 )
        ->where( "plan.is_hidden_from_plans_list", 0 )
        ->order_by( "plan.sort_order", "asc" )
        ->get();
    }

    public function creates( array $dtos ) {
        \DirectoristPricingPlan\App\MCP\NativeSafety::lock();
        return $this->get_query_builder()->insert(
            array_map(
                function( DTO $dto ) {
                    return $this->process_values( $dto->to_array() );
                }, $dtos
            )
        );
    }

    public function update_plan( DTO $dto ) {
        \DirectoristPricingPlan\App\MCP\NativeSafety::lock();
        do_action( 'directorist_before_update_plan', $dto );

        $status = $this->get_query_builder()->where( 'id', $dto->get_id() )->update( $this->process_values( $dto->to_array() ) );

        if ( false === $status ) {
            throw new Exception( 'Failed to update the plan', 400 );
        }

        do_action( 'directorist_after_update_plan', $dto );

        return $status;
    }

    public function get_single( $id ) {
        $plan = $this->get_by_id( $id );

        if ( ! $plan ) {
            return null;
        }

        $plan->features           = $this->plan_feature_repository->get( $plan );
        $plan->app_configurations = $this->plan_app_configuration_repository->get_by_plan_id( (int) $plan->id );

        return $plan;
    }

    public function get_all_plans_by_directory_types( array $directory_type_ids ) {
        return $this->get_query_builder()->where_in( 'plan.directory_type_id', $directory_type_ids )->get();
    }

    public function get_published_plans_by_directory_types( array $directory_type_ids ): array {
        if ( empty( $directory_type_ids ) ) {
            return [];
        }

        return $this->get_query_builder()
            ->select( 'plan.id', 'plan.title', 'plan.directory_type_id' )
            ->where_in( 'plan.directory_type_id', array_map( 'absint', $directory_type_ids ) )
            ->where( 'plan.is_published', 1 )
            ->order_by( 'plan.title', 'asc' )
            ->get();
    }

    /** Shared native deletion policy for the admin API and MCP. Confirmation cannot override it. */
    public function assert_can_delete_plan( int $plan_id ): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            throw new Exception( __( 'Administrator access is required.', 'directorist-pricing-plans' ), 403 );
        }

        if ( $this->is_assigned_to_packages( $plan_id ) ) {
            throw new Exception(
                __( 'This plan cannot be deleted because it is assigned to one or more user packages.', 'directorist-pricing-plans' ),
                409
            );
        }
    }

    /** Use the native delete and its database constraints; never force removal of dependencies. */
    public function delete_plan( int $plan_id ) {
        \DirectoristPricingPlan\App\MCP\NativeSafety::lock();
        $this->assert_can_delete_plan( $plan_id );
        return $this->delete_by_id( $plan_id );
    }

    public function is_assigned_to_packages( int $plan_id ): bool {
        return (bool) UserPackage::query()
            ->where( 'plan_id', $plan_id )
            ->count( 'id' );
    }

    public function get_directory_types_with_no_plans( ?int $user_id = null ) {
        $directory_types_with_no_plans = Post::query( 'post' )
            ->select( 
                'directory_type.meta_value AS directory_type_id',
            )
            ->join(
                PostMeta::get_table_name() . ' as directory_type', function( $join ) {
                    $join->on_column( 'post.ID', '=', 'directory_type.post_id' )
                    ->on( 'directory_type.meta_key', '=', '_directory_type' );
                } 
            )
            ->where( 'post.post_type', 'at_biz_dir' )
            ->where( 'post.post_status', 'publish' )
            ->where_raw( "directory_type.meta_value REGEXP '^[0-9]+$'" )
            ->where_exists( [$this, 'add_existing_directory_type_constraint'] )
            ->where_not_exists(
                function( Builder $query ) {
                    $query->select( '1' )
                    ->from( UserPackage::get_table_name() )
                    ->where_raw( 'directorist_user_packages.user_id = post.post_author' )
                    ->where_raw( 'directorist_user_packages.directory_type_id = CAST( directory_type.meta_value AS UNSIGNED )' )
                    ->where_in( 'directorist_user_packages.status', [ UserPackageStatus::ACTIVE, UserPackageStatus::CANCELLED_AT_PERIOD_END ] );
                }
            )
            ->group_by( 'directory_type_id' )
            ->get();

        return array_column( $directory_types_with_no_plans, 'directory_type_id' );
    }

    public function get_listing_owner_without_plans() {
        return Post::query( 'post' )
            ->select( 
                'post.post_author',
                'GROUP_CONCAT( DISTINCT directory_type.meta_value) as directory_type_ids'
            )
            ->join(
                PostMeta::get_table_name() . ' as directory_type', function( $join ) {
                    $join->on_column( 'post.ID', '=', 'directory_type.post_id' )
                    ->on( 'directory_type.meta_key', '=', '_directory_type' );
                } 
            )
            ->where( 'post.post_type', 'at_biz_dir' )
            ->where( 'post.post_status', 'publish' )
            ->where_raw( "directory_type.meta_value REGEXP '^[0-9]+$'" )
            ->where_exists( [$this, 'add_existing_directory_type_constraint'] )
            ->where_not_exists(
                function( Builder $query ) {
                    $query->select( '1' )
                    ->from( UserPackage::get_table_name() )
                    ->where_raw( 'directorist_user_packages.user_id = post.post_author' )
                    ->where_raw( 'directorist_user_packages.directory_type_id = CAST( directory_type.meta_value AS UNSIGNED )' )
                    ->where_in( 'directorist_user_packages.status', [ UserPackageStatus::ACTIVE, UserPackageStatus::CANCELLED_AT_PERIOD_END ] );
                }
            )
            ->group_by( 'post.post_author' )
            ->first();
    }

    public function add_existing_directory_type_constraint( Builder $query ) {
        $query->select( '1' )
            ->from( 'term_taxonomy' )
            ->where_raw( 'term_taxonomy.term_id = CAST( directory_type.meta_value AS UNSIGNED )' )
            ->where( 'term_taxonomy.taxonomy', ATBDP_DIRECTORY_TYPE );
    }

    public function make_exceeding_listings_as_private( int $listing_owner_id, int $plan_id, int $plan_max_limit ) {
        global $wpdb;
        
        $posts_table    = $wpdb->prefix . Post::get_table_name();
        $postmeta_table = $wpdb->prefix . PostMeta::get_table_name();

        // If the plan max limit is less than 1, make all listings private
        if ( $plan_max_limit < 1 ) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are safe.
            $sql = $wpdb->prepare(
                "UPDATE {$posts_table} AS post
                INNER JOIN {$postmeta_table} AS plan_meta
                    ON post.ID = plan_meta.post_id
                    AND plan_meta.meta_key = '_plan_id'
                SET post.post_status = 'private'
                WHERE post.post_author = %d
                    AND plan_meta.meta_value = %d",
                $listing_owner_id,
                $plan_id
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            
            $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Already prepared above.
            return;
        }

        // Get the oldest listing which is within the range of plan max limit
        $post = Post::query( 'post' )
            ->select( 'post.ID' )
            ->join(
                PostMeta::get_table_name() . ' as plan_meta', function( $join ) {
                    $join->on_column( 'post.ID', '=', 'plan_meta.post_id' )
                        ->on( 'plan_meta.meta_key', '=', '_plan_id' );
                } 
            )
            ->where( 'post.post_author', $listing_owner_id )
            ->where( 'post.post_type', 'at_biz_dir' )
            ->where( 'post.post_status', 'publish' )
            ->where( 'plan_meta.meta_value', $plan_id )
            ->order_by( 'post.ID', 'desc' )
            ->offset( $plan_max_limit - 1 )
            ->first();

        if ( ! $post ) {
            return;
        }

        // Make the listings private which are older than the plan max limit
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are safe.
        $sql = $wpdb->prepare(
            "UPDATE {$posts_table} AS post
            INNER JOIN {$postmeta_table} AS plan_meta
                ON post.ID = plan_meta.post_id
                AND plan_meta.meta_key = '_plan_id'
            SET post.post_status = 'private'
            WHERE post.ID < %d
                AND post.post_author = %d
                AND plan_meta.meta_value = %d",
            $post->ID,
            $listing_owner_id,
            $plan_id
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        
        $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Already prepared above.
    }

    public function make_exceeding_featured_listings_as_regular( int $listing_owner_id, int $plan_id, int $plan_max_limit ) {
        global $wpdb;
        
        $posts_table    = $wpdb->prefix . Post::get_table_name();
        $postmeta_table = $wpdb->prefix . PostMeta::get_table_name();

        // If the plan max limit is less than 1, make all listings as regular
        if ( $plan_max_limit < 1 ) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are safe.
            $sql = $wpdb->prepare(
                "UPDATE {$posts_table} AS post
                INNER JOIN {$postmeta_table} AS plan_meta
                    ON post.ID = plan_meta.post_id
                    AND plan_meta.meta_key = '_plan_id'
                INNER JOIN {$postmeta_table} AS featured
                    ON post.ID = featured.post_id
                    AND featured.meta_key = '_featured'
                SET featured.meta_value = 0
                WHERE post.post_author = %d
                    AND plan_meta.meta_value = %d",
                $listing_owner_id,
                $plan_id
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            
            $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Already prepared above.
            return;
        }

        // Get the oldest listing which is within the range of allowed listings limit
        $post = Post::query( 'post' )
            ->select( 'post.ID' )
            ->join(
                PostMeta::get_table_name() . ' as plan_meta', function( $join ) {
                    $join->on_column( 'post.ID', '=', 'plan_meta.post_id' )
                        ->on( 'plan_meta.meta_key', '=', '_plan_id' );
                } 
            )
            ->join(
                PostMeta::get_table_name() . ' as featured', function( $join ) {
                    $join->on_column( 'post.ID', '=', 'featured.post_id' )
                        ->on( 'featured.meta_key', '=', '_featured' );
                } 
            )
            ->where( 'post.post_author', $listing_owner_id )
            ->where( 'post.post_type', 'at_biz_dir' )
            ->where( 'plan_meta.meta_value', $plan_id )
            ->where( 'featured.meta_value', 1 )
            ->order_by( 'post.ID', 'desc' )
            ->offset( $plan_max_limit - 1 )
            ->first();

        if ( ! $post ) {
            return;
        }

        // Make the listings regular which are older than the max limit
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are safe.
        $sql = $wpdb->prepare(
            "UPDATE {$posts_table} AS post
            INNER JOIN {$postmeta_table} AS plan_meta
                ON post.ID = plan_meta.post_id
                AND plan_meta.meta_key = '_plan_id'
            INNER JOIN {$postmeta_table} AS featured
                ON post.ID = featured.post_id
                AND featured.meta_key = '_featured'
            SET featured.meta_value = 0
            WHERE post.ID < %d
                AND post.post_author = %d
                AND plan_meta.meta_value = %d",
            $post->ID,
            $listing_owner_id,
            $plan_id
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        
        $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Already prepared above.
    }

    public function make_listings_pending( int $listing_owner_id, int $plan_id ) {
        global $wpdb;
        
        $posts_table    = $wpdb->prefix . Post::get_table_name();
        $postmeta_table = $wpdb->prefix . PostMeta::get_table_name();

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are safe.
        $sql = $wpdb->prepare(
            "UPDATE {$posts_table} AS post
            INNER JOIN {$postmeta_table} AS plan_meta
                ON post.ID = plan_meta.post_id
                AND plan_meta.meta_key = '_plan_id'
            SET post.post_status = 'pending'
            WHERE post.post_author = %d
                AND plan_meta.meta_value = %d",
            $listing_owner_id,
            $plan_id
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        
        $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Already prepared above.
    }

    public function get_belonging_listing_ids( int $listing_owner_id, int $plan_id, array $post_statuses = [], int $limit = -1, int $package_id = 0 ): array {
        $args = [
            'post_type'      => ATBDP_POST_TYPE,
            'post_status'    => $post_statuses ?: 'any',
            'author'         => $listing_owner_id,
            'fields'         => 'ids',
            'posts_per_page' => $limit,
            'orderby'        => [
                'date' => 'DESC',
                'ID'   => 'DESC',
            ],
            'meta_query'     => [
                [
                    'key'     => '_plan_id',
                    'value'   => $plan_id,
                    'compare' => '=',
                    'type'    => 'NUMERIC',
                ],
            ],
        ];

        if ( $package_id ) {
            $package_match = [
                'key'   => UserPackageRepository::LISTING_PACKAGE_META_KEY,
                'value' => $package_id,
                'type'  => 'NUMERIC',
            ];
            $matching_packages = directorist_user_package_repository()->get_query_builder()
                ->select( 'id' )
                ->where( 'user_id', $listing_owner_id )
                ->where( 'plan_id', $plan_id );
            $newer_package = ( clone $matching_packages )
                ->where( 'id', '>', $package_id )
                ->where_in( 'status', [ UserPackageStatus::ACTIVE, UserPackageStatus::CANCELLED_AT_PERIOD_END ] )
                ->first();

            if ( $newer_package ) {
                $args['meta_query'][] = $package_match;
            } else {
                // The newest matching package also handles listings with no valid pin.
                $matching_ids = array_map( 'intval', wp_list_pluck( $matching_packages->get(), 'id' ) );
                $args['meta_query'][] = [
                    'relation' => 'OR',
                    $package_match,
                    [ 'key' => UserPackageRepository::LISTING_PACKAGE_META_KEY, 'compare' => 'NOT EXISTS' ],
                    [
                        'key'     => UserPackageRepository::LISTING_PACKAGE_META_KEY,
                        'value'   => $matching_ids ?: [ $package_id ],
                        'compare' => 'NOT IN',
                        'type'    => 'NUMERIC',
                    ],
                ];
            }
        }

        return array_map( 'intval', get_posts( $args ) );
    }

    public function reassign_belonging_listings( int $listing_owner_id, int $old_plan_id, int $new_plan_id, int $source_package_id = 0, int $destination_package_id = 0 ): int {
        $listing_ids = $this->get_belonging_listing_ids( $listing_owner_id, $old_plan_id, [], -1, $source_package_id );

        foreach ( $listing_ids as $listing_id ) {
            update_post_meta( $listing_id, directorist_plan_key(), $new_plan_id );

            if ( $destination_package_id ) {
                update_post_meta( $listing_id, UserPackageRepository::LISTING_PACKAGE_META_KEY, $destination_package_id );
            } else {
                delete_post_meta( $listing_id, UserPackageRepository::LISTING_PACKAGE_META_KEY );
            }
        }

        return count( $listing_ids );
    }

    public function apply_fallback_listing_limits( int $listing_owner_id, int $plan_id, int $package_id, ?int $listing_limit, ?int $featured_limit ): void {
        if ( null === $listing_limit && null === $featured_limit ) {
            return;
        }

        $listing_ids = $this->get_belonging_listing_ids( $listing_owner_id, $plan_id, [ 'publish' ], -1, $package_id );
        // Preserve the existing preference for listings with newer IDs.
        rsort( $listing_ids, SORT_NUMERIC );

        if ( null !== $listing_limit ) {
            foreach ( array_slice( $listing_ids, max( 0, $listing_limit ) ) as $listing_id ) {
                directorist_set_listing_status( $listing_id, 'private' );
            }
        }

        if ( null === $featured_limit ) {
            return;
        }

        update_meta_cache( 'post', $listing_ids );

        foreach ( $listing_ids as $listing_id ) {
            if ( ! directorist_is_listing_featured( $listing_id ) ) {
                continue;
            }

            if ( $featured_limit > 0 && 'publish' === get_post_status( $listing_id ) ) {
                --$featured_limit;
                continue;
            }

            // A listing made private by the total limit cannot keep a featured slot.
            directorist_set_listing_featured( $listing_id, false );
        }
    }

    public function assign_directory_listings_to_plan( int $listing_owner_id, int $directory_type_id, int $plan_id ): int {
        $listing_ids = get_posts(
            [
                'post_type'      => ATBDP_POST_TYPE,
                'post_status'    => 'any',
                'author'         => $listing_owner_id,
                'fields'         => 'ids',
                'posts_per_page' => -1,
                'meta_query'     => [
                    'relation' => 'AND',
                    [
                        'key'   => '_directory_type',
                        'value' => $directory_type_id,
                    ],
                    [
                        'key'     => '_plan_id',
                        'compare' => 'NOT EXISTS',
                    ],
                ],
            ]
        );

        $assigned = 0;

        foreach ( $listing_ids as $listing_id ) {
            if ( add_post_meta( (int) $listing_id, directorist_plan_key(), $plan_id, true ) ) {
                $assigned++;
            }
        }

        return $assigned;
    }

    public function renew_belonging_listings_expiration( int $listing_owner_id, int $plan_id, string $expiry_date, int $limit = -1, array $post_statuses = [ 'publish', 'expired' ], int $package_id = 0 ): int {
        if ( empty( $expiry_date ) ) {
            return 0;
        }

        $listing_ids = $this->get_belonging_listing_ids( $listing_owner_id, $plan_id, $post_statuses, $limit, $package_id );

        $renewed = 0;

        foreach ( $listing_ids as $listing_id ) {
            if ( $plan_id !== (int) get_post_meta( $listing_id, directorist_plan_key(), true ) ) {
                continue;
            }

            directorist_pricing_plan_set_listing_expiry_date( $listing_id, $expiry_date );
            directorist_set_listing_status( $listing_id, 'publish' );
            $renewed++;
        }

        return $renewed;
    }

    public function expire_belonging_listings( int $listing_owner_id, int $plan_id, int $package_id = 0 ): int {
        $listing_ids = $this->get_belonging_listing_ids( $listing_owner_id, $plan_id, [], -1, $package_id );
        $expiry_date = current_time( 'mysql' );

        foreach ( $listing_ids as $listing_id ) {
            directorist_pricing_plan_set_listing_expiry_date( $listing_id, $expiry_date );
            wp_update_post(
                [
                    'ID'          => $listing_id,
                    'post_status' => 'expired',
                    'meta_input'  => [ '_featured' => 0 ],
                ]
            );
        }

        return count( $listing_ids );
    }

    public function publish_available_pending_listings( int $listing_owner_id, int $plan_id, int $plan_max_limit ) {
        if ( $plan_max_limit === -1 ) {
            global $wpdb;

            $posts_table    = $wpdb->prefix . Post::get_table_name();
            $postmeta_table = $wpdb->prefix . PostMeta::get_table_name();

            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are safe.
            $sql = $wpdb->prepare(
                "UPDATE {$posts_table} AS post
                INNER JOIN {$postmeta_table} AS plan_meta
                    ON post.ID = plan_meta.post_id
                    AND plan_meta.meta_key = '_plan_id'
                SET post.post_status = 'publish'
                WHERE post.post_author = %d
                    AND post.post_type = 'at_biz_dir'
                    AND post.post_status = 'pending'
                    AND plan_meta.meta_value = %d",
                $listing_owner_id,
                $plan_id
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

            return $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Already prepared above.
        }

        // Get current total pending listings count
        $pending_listings_count = Post::query( 'post' )
            ->select( 'post.ID' )
            ->join(
                PostMeta::get_table_name() . ' as plan_meta', function( $join ) {
                    $join->on_column( 'post.ID', '=', 'plan_meta.post_id' )
                        ->on( 'plan_meta.meta_key', '=', '_plan_id' );
                } 
            )
            ->where( 'post.post_author', $listing_owner_id )
            ->where( 'post.post_type', 'at_biz_dir' )
            ->where( 'post.post_status', 'pending' )
            ->where( 'plan_meta.meta_value', $plan_id )
            ->count();

        $max_limit = min( $plan_max_limit, $pending_listings_count );

        if ( $max_limit < 1 ) {
            return 0;
        }

        // Get the oldest listing which is within the range of max limit
        $post = Post::query( 'post' )
            ->select( 'post.ID' )
            ->join(
                PostMeta::get_table_name() . ' as plan_meta', function( $join ) {
                    $join->on_column( 'post.ID', '=', 'plan_meta.post_id' )
                        ->on( 'plan_meta.meta_key', '=', '_plan_id' );
                } 
            )
            ->where( 'post.post_author', $listing_owner_id )
            ->where( 'post.post_type', 'at_biz_dir' )
            ->where( 'post.post_status', 'pending' )
            ->where( 'plan_meta.meta_value', $plan_id )
            ->order_by( 'post.ID', 'desc' )
            ->offset( $max_limit - 1 )
            ->first();

        if ( ! $post ) {
            return 0;
        }

        // Update the post status
        global $wpdb;

        $posts_table    = $wpdb->prefix . Post::get_table_name();
        $postmeta_table = $wpdb->prefix . PostMeta::get_table_name();

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are safe.
        $sql = $wpdb->prepare(
            "UPDATE {$posts_table} AS post
            INNER JOIN {$postmeta_table} AS plan_meta
                ON post.ID = plan_meta.post_id
                AND plan_meta.meta_key = '_plan_id'
            SET post.post_status = 'publish'
            WHERE post.post_author = %d
                AND post.ID >= %d
                AND post.post_status = 'pending'
                AND plan_meta.meta_value = %d",
            $listing_owner_id,
            $post->ID,
            $plan_id
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        
        $result = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Already prepared above.

        return $result;
    }

    public function mark_listing_as_regular( int $listing_id ): void {
        $old_status = get_post_meta( $listing_id, '_featured', true );

        if ( empty( $old_status ) || '1' !== strval( $old_status ) ) {
            return;
        }
            
        $result = update_post_meta( $listing_id, '_featured', 0 );

        if ( true !== $result ) {
            throw new Exception( 'Failed to mark the listing as regular', 400 );
        }
    }

    public function mark_listing_as_featured( int $listing_id ): void {
        $old_status = get_post_meta( $listing_id, '_featured', true );

        if ( '1' === $old_status ) {
            return;
        }
            
        $result = update_post_meta( $listing_id, '_featured', 1 );

        if ( true !== $result ) {
            throw new Exception( 'Failed to mark the listing as featured', 400 );
        }
    }

    public function has_pending_listing( int $listing_owner_id ): bool {
        $pending_listing = Post::query( 'post' )
            ->select( 'post.ID' )
            ->where( 'post.post_author', $listing_owner_id )
            ->where( 'post.post_type', 'at_biz_dir' )
            ->where( 'post.post_status', 'pending' )
            ->first();

        return $pending_listing ? true : false;
    }

    public function to_dto( $plan ) {
        if ( ! $plan ) {
            return null;
        }

        return ( new DTO() )
            ->set_id( $plan->id )
            ->set_title( $plan->title )
            ->set_description( $plan->description )
            ->set_directory_type_id( $plan->directory_type_id )
            ->set_allowed_listings( $plan->allowed_listings )
            ->set_is_allowed_unlimited_listings( $plan->is_allowed_unlimited_listings )
            ->set_allowed_featured_listings( $plan->allowed_featured_listings )
            ->set_is_allowed_unlimited_featured_listings( $plan->is_allowed_unlimited_featured_listings )
            ->set_fee_type( $plan->fee_type )
            ->set_price( directorist_get_plan_effective_price( $plan ) )
            ->set_is_taxable( $plan->is_taxable )
            ->set_tax_type( $plan->tax_type )
            ->set_tax_rate( $plan->tax_rate )
            ->set_interval_type( $plan->interval_type )
            ->set_interval_count( $plan->interval_count )
            ->set_is_subscription_enabled( $plan->is_subscription_enabled )
            ->set_is_trial_enabled( $plan->is_trial_enabled )
            ->set_trial_interval_type( $plan->trial_interval_type )
            ->set_trial_interval_count( $plan->trial_interval_count )
            ->set_sort_order( $plan->sort_order )
            ->set_is_published( $plan->is_published )
            ->set_is_hidden_from_plans_list( $plan->is_hidden_from_plans_list )
            ->set_is_marked_as_recommended( $plan->is_marked_as_recommended )
            ->set_is_fallback( (bool) $plan->is_fallback )
            ->set_fallback_plan_id( (int) $plan->fallback_plan_id )
            ->set_listing_display_priority( (int) $plan->listing_display_priority )
            ->set_type( $plan->type ?? 'package' )
            ->set_is_featured( (bool) ( $plan->is_featured ?? false ) );
    }
}
