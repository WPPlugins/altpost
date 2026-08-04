<?php
/**
 * ALTPOST_Runner — Batch processing engine with queue, lock, pause, stop.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_Runner {

    const QUEUE_KEY   = 'altpost_queue';
    const LOCK_KEY    = 'altpost_lock';
    const PAUSE_KEY   = 'altpost_paused';
    const RESULTS_KEY = 'altpost_last_results';
    const TOTALS_KEY  = 'altpost_run_totals';

    /**
     * Hard wall-clock deadline (seconds) for a single AJAX tick. Keeps us
     * comfortably under the default PHP max_execution_time on shared hosts.
     */
    const TICK_BUDGET_SECONDS = 20;

    /**
     * Cap how many rows we keep in the stored results option. Prevents
     * wp_options bloat on runs over several hundred images.
     */
    const RESULTS_MAX_ROWS = 200;

    /**
     * Acquire a processing lock to prevent concurrent batches.
     */
    private static function lock_acquire() {
        $key = self::LOCK_KEY;

        // Atomic when object cache supports add-if-not-exists.
        if ( wp_cache_add( $key, 1, 'altpost', 60 ) ) {
            return true;
        }

        if ( get_transient( $key ) ) {
            return false;
        }

        set_transient( $key, 1, 60 );
        return true;
    }

    private static function lock_release() {
        wp_cache_delete( self::LOCK_KEY, 'altpost' );
        delete_transient( self::LOCK_KEY );
    }

    /**
     * Build the queue of attachment IDs to process.
     *
     * @param bool   $overwrite  If true, include images that already have alt text.
     * @param string $sort       Order strategy:
     *                            - 'oldest'   (default) — oldest uploads first (ID ASC)
     *                            - 'newest'             — newest uploads first (ID DESC)
     *                            - 'modified'           — most recently modified first
     *                            - 'random'             — random order
     * @return array Array of attachment IDs.
     */
    public static function build_queue( $overwrite = false, $sort = 'oldest' ) {
        global $wpdb;

        // Prefix-aware ORDER BY clauses so MySQL never has to guess which
        // table a column came from in JOIN'd queries.
        $order_no_alias = self::sort_to_order_clause( $sort, '' );
        $order_p_alias  = self::sort_to_order_clause( $sort, 'p.' );

        if ( $overwrite ) {
            $sql = $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                 WHERE post_type = %s AND post_status != %s AND post_mime_type LIKE %s
                 {$order_no_alias}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ORDER BY from whitelist.
                'attachment',
                'trash',
                'image/%'
            );
        } else {
            $sql = $wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm
                        ON p.ID = pm.post_id AND pm.meta_key = %s
                 WHERE p.post_type = %s
                   AND p.post_status != %s
                   AND p.post_mime_type LIKE %s
                   AND ( pm.meta_value IS NULL OR TRIM( pm.meta_value ) = '' )
                 {$order_p_alias}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ORDER BY from whitelist.
                '_wp_attachment_image_alt',
                'attachment',
                'trash',
                'image/%'
            );
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $sql from $wpdb->prepare(); ORDER BY whitelisted; live queue IDs must not be cached.
        return array_map( 'absint', (array) $wpdb->get_col( $sql ) );
    }

    /**
     * Shared WHERE fragment for missing-alt / overwrite queue queries.
     *
     * @param bool $overwrite Include images that already have alt text.
     * @return array{sql:string,args:array} Prepared fragment pieces (no ORDER/LIMIT).
     */
    private static function queue_where( $overwrite = false ) {
        global $wpdb;

        if ( $overwrite ) {
            return [
                'from'  => "FROM {$wpdb->posts}",
                'where' => 'WHERE post_type = %s AND post_status != %s AND post_mime_type LIKE %s',
                'args'  => [ 'attachment', 'trash', 'image/%' ],
                'idcol' => 'ID',
            ];
        }

        return [
            'from'  => "FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm
                        ON p.ID = pm.post_id AND pm.meta_key = %s",
            'where' => "WHERE p.post_type = %s
                   AND p.post_status != %s
                   AND p.post_mime_type LIKE %s
                   AND ( pm.meta_value IS NULL OR TRIM( pm.meta_value ) = '' )",
            'args'  => [ '_wp_attachment_image_alt', 'attachment', 'trash', 'image/%' ],
            'idcol' => 'p.ID',
        ];
    }

    /**
     * Paginated preview of the current missing-alt (or overwrite) queue for the Dashboard picker.
     * Uses SQL LIMIT/OFFSET so large libraries do not load every ID into PHP.
     *
     * @param int    $page     1-based page.
     * @param int    $per_page Rows per page (1–50).
     * @param string $sort     Queue sort strategy.
     * @return array{items:array,total:int,page:int,per_page:int,pages:int,credits_remaining:int,default_select_count:int,default_ids:array}
     */
    public static function get_queue_preview( $page = 1, $per_page = 20, $sort = 'oldest' ) {
        global $wpdb;

        $opts      = get_option( ALTPOST_OPTIONS_KEY, [] );
        $overwrite = ! empty( $opts['overwrite'] );

        $sort = (string) $sort;
        if ( ! in_array( $sort, [ 'oldest', 'newest', 'modified', 'random' ], true ) ) {
            $sort = isset( $opts['queue_sort'] ) ? (string) $opts['queue_sort'] : 'oldest';
        }

        $q     = self::queue_where( $overwrite );
        $order = self::sort_to_order_clause( $sort, $overwrite ? '' : 'p.' );

        /*
         * Queue fragments (FROM/WHERE/ORDER/idcol) are whitelist-built in queue_where()
         * / sort_to_order_clause(); only bind values go through prepare(). Spread args so
         * prepare() receives the correct replacement count.
         */
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- whitelist SQL fragments + prepared binds; live counts must not be cached.
        $count_sql = $wpdb->prepare(
            "SELECT COUNT(*) {$q['from']} {$q['where']}",
            ...$q['args']
        );
        $total = (int) $wpdb->get_var( $count_sql );

        $page     = max( 1, (int) $page );
        $per_page = max( 1, min( 50, (int) $per_page ) );
        $pages    = max( 1, (int) ceil( $total / $per_page ) );
        if ( $page > $pages ) {
            $page = $pages;
        }

        $offset   = ( $page - 1 ) * $per_page;
        $page_args = array_merge( $q['args'], [ $per_page, $offset ] );
        $page_sql  = $wpdb->prepare(
            "SELECT {$q['idcol']} {$q['from']} {$q['where']} {$order} LIMIT %d OFFSET %d",
            ...$page_args
        );
        $slice = array_map( 'absint', (array) $wpdb->get_col( $page_sql ) );

        $items = [];
        foreach ( $slice as $id ) {
            $id = (int) $id;
            $items[] = [
                'id'       => $id,
                'thumb'    => (string) ( wp_get_attachment_image_url( $id, 'thumbnail' ) ?: '' ),
                'filename' => wp_basename( get_attached_file( $id ) ?: '' ),
                'title'    => get_the_title( $id ),
                'alt'      => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
            ];
        }

        $remaining = ALTPOST_License::remaining_quota();
        // -1 means unlimited (dev / uncapped plans).
        $credits_remaining = ( PHP_INT_MAX === $remaining ) ? -1 : max( 0, (int) $remaining );

        if ( $credits_remaining < 0 ) {
            $default_select = min( 25, $total );
        } else {
            $default_select = min( $credits_remaining, $total );
        }

        // First N IDs for default checkbox state (even when they span pages).
        $default_ids = [];
        if ( $default_select > 0 ) {
            $def_args = array_merge( $q['args'], [ $default_select ] );
            $def_sql  = $wpdb->prepare(
                "SELECT {$q['idcol']} {$q['from']} {$q['where']} {$order} LIMIT %d",
                ...$def_args
            );
            $default_ids = array_map( 'absint', (array) $wpdb->get_col( $def_sql ) );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return [
            'items'                => $items,
            'total'                => $total,
            'page'                 => $page,
            'per_page'             => $per_page,
            'pages'                => $pages,
            'credits_remaining'    => $credits_remaining,
            'default_select_count' => $default_select,
            'default_ids'          => $default_ids,
            'sort'                 => $sort,
            'overwrite'            => (bool) $overwrite,
        ];
    }

    /**
     * Sanitize a client-supplied ID list into a processable queue.
     * Caps length to remaining monthly credits (server-side).
     *
     * @param array $ids Raw IDs from the client.
     * @return array Absolute int attachment IDs, unique, image-only.
     */
    public static function sanitize_selected_ids( array $ids ) {
        $clean = [];
        foreach ( $ids as $id ) {
            $id = absint( $id );
            if ( $id <= 0 || ! wp_attachment_is_image( $id ) ) {
                continue;
            }
            $clean[ $id ] = $id;
        }
        $clean = array_values( $clean );

        $remaining = ALTPOST_License::remaining_quota();
        if ( PHP_INT_MAX !== $remaining ) {
            $clean = array_slice( $clean, 0, max( 0, (int) $remaining ) );
        }

        return $clean;
    }

    /**
     * Map a sort strategy slug to a safe SQL ORDER BY clause.
     * Output is always a literal string (no user input) so it can be
     * concatenated into prepared SQL safely.
     *
     * @param string $sort   Sort strategy slug.
     * @param string $prefix Table alias + dot, e.g. "p." (or "" for unaliased queries).
     */
    private static function sort_to_order_clause( $sort, $prefix = '' ) {
        switch ( $sort ) {
            case 'newest':
                return 'ORDER BY ' . $prefix . 'ID DESC';
            case 'modified':
                return 'ORDER BY ' . $prefix . 'post_modified DESC';
            case 'random':
                return 'ORDER BY RAND()';
            case 'oldest':
            default:
                return 'ORDER BY ' . $prefix . 'ID ASC';
        }
    }

    /**
     * Process one batch of images.
     *
     * Design notes (why this function looks the way it does):
     *
     *  - Each tick is bounded by TICK_BUDGET_SECONDS of wall-clock time so
     *    we never hit PHP's max_execution_time. The JS keeps calling us
     *    until the queue is drained.
     *  - We also bound by $size for belt-and-braces on fast connections.
     *  - Results are APPENDED to the stored results option (capped at
     *    RESULTS_MAX_ROWS) rather than overwritten, so the dashboard feed
     *    shows the full run history while it's processing.
     *  - A single totals row tracks total/processed/succeeded/failed for
     *    the live counter in the UI.
     *
     * @param int         $size  Soft upper bound on items processed this tick.
     * @param string      $sort  'oldest' | 'newest' | 'modified' | 'random'.
     *                           If empty, falls back to the option, then 'oldest'.
     * @param bool        $fresh If true, force-rebuild the queue regardless of any
     *                           existing transient (used on the first tick of a new
     *                           Run Now click so the new sort actually takes effect).
     * @param array|null  $ids   Optional explicit attachment IDs for a fresh run.
     *                           When provided, these become the queue (after sanitise + credit cap).
     * @return array
     */
    public static function run_batch( $size = 5, $sort = '', $fresh = false, $ids = null ) {
        if ( ! self::lock_acquire() ) {
            return [ 'locked' => true ];
        }

        $opts      = get_option( ALTPOST_OPTIONS_KEY, [] );
        $overwrite = ! empty( $opts['overwrite'] );

        // Resolve sort: explicit arg > saved option > default.
        $sort = (string) $sort;
        if ( ! in_array( $sort, [ 'oldest', 'newest', 'modified', 'random' ], true ) ) {
            $sort = isset( $opts['queue_sort'] ) ? (string) $opts['queue_sort'] : 'oldest';
        }

        // Persist whichever sort we ended up using so the dashboard dropdown
        // remembers the user's choice between sessions.
        if ( ( $opts['queue_sort'] ?? '' ) !== $sort ) {
            $opts['queue_sort'] = $sort;
            update_option( ALTPOST_OPTIONS_KEY, $opts, false );
        }

        // Build queue + totals on first call (or whenever fresh=true).
        $queue  = get_transient( self::QUEUE_KEY );
        $totals = get_option( self::TOTALS_KEY, null );

        if ( $fresh || ! is_array( $queue ) ) {
            // Wipe any stale state so the new sort really takes effect.
            delete_transient( self::PAUSE_KEY );

            if ( is_array( $ids ) ) {
                $queue = self::sanitize_selected_ids( $ids );
            } else {
                $queue = self::build_queue( $overwrite, $sort );
            }

            $totals = [
                'total'      => count( $queue ),
                'processed'  => 0,
                'succeeded'  => 0,
                'failed'     => 0,
                'started_at' => time(),
            ];
            set_transient( self::QUEUE_KEY, $queue, 6 * HOUR_IN_SECONDS );
            update_option( self::TOTALS_KEY, $totals, false );

            // Starting a new run also resets the visible results feed.
            update_option( self::RESULTS_KEY, [], false );
        }

        if ( ! is_array( $totals ) ) {
            $totals = [
                'total'      => count( $queue ),
                'processed'  => 0,
                'succeeded'  => 0,
                'failed'     => 0,
                'started_at' => time(),
            ];
        }

        // Respect pause flag.
        if ( get_transient( self::PAUSE_KEY ) ) {
            self::lock_release();
            return [
                'paused'    => true,
                'remaining' => count( $queue ),
                'totals'    => $totals,
            ];
        }

        // Enforce per-plan batch limit (Free = 10 per run, paid = unlimited).
        $plan_batch_limit = ALTPOST_License::batch_limit();

        $tick_results = [];
        $count        = 0;
        $size         = max( 1, min( (int) $size, $plan_batch_limit ) );
        $deadline     = microtime( true ) + (float) self::TICK_BUDGET_SECONDS;

        while ( $count < $size && ! empty( $queue ) && microtime( true ) < $deadline ) {
            // Monthly quota check.
            if ( ! ALTPOST_License::has_quota() ) {
                $totals['quota_reached'] = true;
                break;
            }

            $id = array_shift( $queue );
            $r  = self::process_single( $id, $overwrite );

            $filename = wp_basename( get_attached_file( $id ) ?: '' );

            if ( is_wp_error( $r ) ) {
                $err_code = $r->get_error_code();
                if ( 'quota_exceeded' === $err_code ) {
                    $totals['quota_reached'] = true;
                }
                $row = [
                    'id'       => $id,
                    'status'   => 'failed',
                    'msg'      => $r->get_error_message(),
                    'code'     => $err_code,
                    'thumb'    => wp_get_attachment_image( $id, 'thumbnail' ),
                    'filename' => $filename,
                ];
                $totals['failed']++;
                if ( 'quota_exceeded' === $err_code ) {
                    break;
                }
            } else {
                $row = [
                    'id'       => $id,
                    'status'   => 'updated',
                    'alt'      => $r,
                    'thumb'    => wp_get_attachment_image( $id, 'thumbnail' ),
                    'filename' => $filename,
                ];
                $totals['succeeded']++;
            }

            $tick_results[]      = $row;
            $totals['processed'] = (int) $totals['processed'] + 1;
            $count++;

            // Persist every step so a timeout mid-batch still leaves state
            // consistent and the UI counter stays accurate on reconnect.
            set_transient( self::QUEUE_KEY, $queue, 6 * HOUR_IN_SECONDS );
            update_option( self::TOTALS_KEY, $totals, false );
        }

        // Append this tick's rows to the stored results (newest first) and
        // cap the total stored rows to keep wp_options small.
        $stored = get_option( self::RESULTS_KEY, [] );
        if ( ! is_array( $stored ) ) {
            $stored = [];
        }
        // Prepend newest so the dashboard feed reads top-to-bottom latest-first.
        $stored = array_merge( array_reverse( $tick_results ), $stored );
        if ( count( $stored ) > self::RESULTS_MAX_ROWS ) {
            $stored = array_slice( $stored, 0, self::RESULTS_MAX_ROWS );
        }
        update_option( self::RESULTS_KEY, $stored, false );

        self::lock_release();

        // Library-wide progress — percent of attachments that now have alt text.
        $stats    = ALTPOST_Stats::get_stats();
        $progress = $stats['total'] > 0 ? (int) round( ( $stats['with_alt'] / $stats['total'] ) * 100 ) : 0;

        // Queue-local progress — percent of THIS run that's been processed.
        $run_progress = $totals['total'] > 0
            ? (int) round( ( $totals['processed'] / $totals['total'] ) * 100 )
            : 100;

        // If the queue is empty, fire completion hook (clears builder caches).
        $done = empty( $queue );
        if ( $done ) {
            do_action( 'altpost_batch_complete' );
        }

        return [
            'tick_results'  => $tick_results,
            'remaining'     => count( $queue ),
            'progress'      => min( 100, $progress ),
            'run_progress'  => min( 100, $run_progress ),
            'totals'        => $totals,
            'stats'         => $stats,
            'done'          => $done,
            'quota_reached' => ! empty( $totals['quota_reached'] ),
            'sort_used'     => $sort,
            'quota'         => [
                'used'      => ALTPOST_License::monthly_usage(),
                'limit'     => ALTPOST_License::monthly_quota(),
                'remaining' => ALTPOST_License::remaining_quota(),
                'plan'      => ALTPOST_License::get_plan(),
            ],
        ];
    }

    /**
     * Process a single attachment: fetch, generate, update.
     *
     * @param int  $id              Attachment ID.
     * @param bool $force_overwrite Overwrite existing alt text.
     * @return string|WP_Error  Generated alt text on success.
     */
    public static function process_single( $id, $force_overwrite = false ) {
        $id = (int) $id;

        if ( ! ALTPOST_License::can_generate() ) {
            return new WP_Error(
                'registration_required',
                __( 'Register your email to use the free tier. Open the setup wizard to continue.', 'altpost' )
            );
        }

        if ( ! wp_attachment_is_image( $id ) ) {
            return new WP_Error( 'not_image', __( 'Not an image attachment.', 'altpost' ) );
        }

        $opts            = get_option( ALTPOST_OPTIONS_KEY, [] );
        $ignore_file_alt = ! empty( $opts['ignore_filename_alt'] );
        $existing_alt    = get_post_meta( $id, '_wp_attachment_image_alt', true );

        if ( ! $force_overwrite && is_string( $existing_alt ) && '' !== $existing_alt ) {
            if ( ! ( $ignore_file_alt && self::is_filename_like( $id, $existing_alt ) ) ) {
                return new WP_Error( 'has_alt', __( 'Image already has alt text.', 'altpost' ) );
            }
        }

        $url = wp_get_attachment_image_url( $id, 'large' );
        if ( ! $url ) {
            $url = wp_get_attachment_image_url( $id, 'full' );
        }
        if ( ! $url ) {
            return new WP_Error( 'no_url', __( 'Unable to resolve image URL.', 'altpost' ) );
        }

        // Resolve all usage contexts (parent post, featured images,
        // product galleries, Elementor refs, optional deep scan).
        $context = ! empty( $opts['use_context'] ) && class_exists( 'ALTPOST_Context' )
            ? ALTPOST_Context::resolve( $id )
            : null;

        // Decide which generation mode to use.
        $generate_full = ! empty( $opts['generate_title_desc'] )
                      && ALTPOST_License::can( 'title_description' );

        if ( $generate_full ) {
            $result = ALTPOST_Processor::vision_full( $url, $context );

            if ( is_wp_error( $result ) ) {
                if ( self::is_proxy_fatal_error( $result ) ) {
                    return $result;
                }
                $text = ALTPOST_Processor::vision_alt( $url, $context );
                if ( is_wp_error( $text ) ) {
                    if ( self::is_proxy_fatal_error( $text ) ) {
                        return $text;
                    }
                    $fallback = ALTPOST_Builders::fallback_from_context( $id, $context );
                    if ( '' === $fallback ) {
                        return $text;
                    }
                    $text = $fallback;
                }
                $result = [ 'alt' => $text, 'title' => '', 'description' => '' ];
            }

            $text = $result['alt'];

            // Save title + description to the attachment post itself.
            $update_post = [ 'ID' => $id ];

            if ( ! empty( $result['title'] ) ) {
                $update_post['post_title'] = $result['title'];
                update_post_meta( $id, '_altpost_prev_title', (string) get_the_title( $id ) );
            }

            if ( ! empty( $result['description'] ) ) {
                $existing_post = get_post( $id );
                $update_post['post_content'] = $result['description'];
                update_post_meta( $id, '_altpost_prev_description', $existing_post ? (string) $existing_post->post_content : '' );
            }

            if ( count( $update_post ) > 1 ) {
                // Suppress hook recursion in case anything else listens on save_post.
                wp_update_post( $update_post );
            }
        } else {
            $text = ALTPOST_Processor::vision_alt( $url, $context );

            if ( is_wp_error( $text ) ) {
                if ( self::is_proxy_fatal_error( $text ) ) {
                    return $text;
                }
                $fallback = ALTPOST_Builders::fallback_from_context( $id, $context );
                if ( '' === $fallback ) {
                    return $text;
                }
                $text = $fallback;
            }
        }

        // Save previous alt for rollback.
        update_post_meta( $id, '_altpost_prev_alt', (string) $existing_alt );
        update_post_meta( $id, '_wp_attachment_image_alt', $text );
        update_post_meta( $id, '_altpost_generated_at', time() );

        // Invalidate caches so the new alt text is not overwritten by stale
        // object-cache reads (Redis/Memcached) or the media modal's JS state.
        clean_attachment_cache( $id );
        wp_cache_delete( $id, 'post_meta' );

        return $text;
    }

    /**
     * Proxy errors that should not fall back to context-based alt text.
     */
    private static function is_proxy_fatal_error( $error ) {
        if ( ! is_wp_error( $error ) ) {
            return false;
        }
        return in_array(
            $error->get_error_code(),
            [ 'quota_exceeded', 'invalid_license', 'license_suspended' ],
            true
        );
    }

    /**
     * Rollback to the previously saved alt text.
     */
    public static function rollback( $id ) {
        $id = (int) $id;

        if ( ! ALTPOST_License::can_rollback() ) {
            return new WP_Error(
                'rollback_limit',
                __( 'Monthly rollback limit reached. Upgrade to Max for unlimited rollbacks.', 'altpost' )
            );
        }

        $prev = get_post_meta( $id, '_altpost_prev_alt', true );

        if ( ! is_string( $prev ) ) {
            return new WP_Error( 'no_prev', __( 'No previous alt text stored.', 'altpost' ) );
        }

        update_post_meta( $id, '_wp_attachment_image_alt', $prev );

        // Roll back title and description if we stored them.
        $prev_title = get_post_meta( $id, '_altpost_prev_title', true );
        $prev_desc  = get_post_meta( $id, '_altpost_prev_description', true );
        $update     = [ 'ID' => $id ];

        if ( is_string( $prev_title ) && '' !== $prev_title ) {
            $update['post_title'] = $prev_title;
        }
        if ( is_string( $prev_desc ) ) {
            $update['post_content'] = $prev_desc;
        }
        if ( count( $update ) > 1 ) {
            wp_update_post( $update );
        }

        clean_attachment_cache( $id );
        wp_cache_delete( $id, 'post_meta' );
        ALTPOST_License::increment_rollback_usage( 1 );
        return $prev;
    }

    /**
     * Detect alt text that looks like a raw filename
     * (e.g., IMG_1234.jpg, DSC-0001, image-3-scaled).
     */
    public static function is_filename_like( $id, $alt ) {
        $alt = strtolower( trim( (string) $alt ) );

        if ( '' === $alt ) {
            return true;
        }

        // Looks like filename with extension.
        if ( preg_match( '/\.(jpe?g|png|gif|webp|bmp|svg|heic)$/i', $alt ) ) {
            return true;
        }

        // Matches attachment post slug.
        $post = get_post( $id );
        if ( $post && $post->post_name && $alt === $post->post_name ) {
            return true;
        }

        // Common camera/device naming patterns.
        if ( preg_match( '/^(img|dsc|dscn|pxl|mvimg|screenshot|scr|photo)[-_]?\d+/i', $alt ) ) {
            return true;
        }

        return false;
    }
}
