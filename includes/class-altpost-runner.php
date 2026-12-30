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
    /** One-shot Health overwrite for the current batch (not Settings). */
    const FORCE_OVERWRITE_KEY = 'altpost_batch_force_overwrite';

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
     *                            - 'newest'  (default) — newest uploads first (ID DESC)
     *                            - 'oldest'             — oldest uploads first (ID ASC)
     *                            - 'modified'           — most recently modified first
     *                            - 'random'             — random order
     * @return array Array of attachment IDs.
     */
    public static function build_queue( $overwrite = false, $sort = 'newest' ) {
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

        // Always exclude decorative images (intentional empty alt).
        $not_decorative = "AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} dm
                     WHERE dm.post_id = p.ID
                       AND dm.meta_key = '_altpost_decorative'
                       AND dm.meta_value = '1'
                )";

        if ( $overwrite ) {
            return [
                'from'  => "FROM {$wpdb->posts} p",
                'where' => 'WHERE p.post_type = %s AND p.post_status != %s AND p.post_mime_type LIKE %s '
                    . $not_decorative,
                'args'  => [ 'attachment', 'trash', 'image/%' ],
                'idcol' => 'p.ID',
            ];
        }

        return [
            'from'  => "FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm
                        ON p.ID = pm.post_id AND pm.meta_key = %s",
            'where' => "WHERE p.post_type = %s
                   AND p.post_status != %s
                   AND p.post_mime_type LIKE %s
                   AND ( pm.meta_value IS NULL OR TRIM( pm.meta_value ) = '' )
                   " . $not_decorative,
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
    public static function get_queue_preview( $page = 1, $per_page = 20, $sort = 'newest' ) {
        global $wpdb;

        $opts      = get_option( ALTPOST_OPTIONS_KEY, [] );
        $overwrite = self::should_overwrite();

        $sort = (string) $sort;
        if ( ! in_array( $sort, [ 'oldest', 'newest', 'modified', 'random' ], true ) ) {
            $sort = isset( $opts['queue_sort'] ) ? (string) $opts['queue_sort'] : 'newest';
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
     * Queue preview for an explicit ID list (e.g. health-score filters).
     *
     * @param int[] $ids      Attachment IDs.
     * @param int   $page     Page number.
     * @param int   $per_page Per page.
     * @return array
     */
    public static function get_queue_preview_for_ids( array $ids, $page = 1, $per_page = 20 ) {
        $ids      = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
        $total    = count( $ids );
        $page     = max( 1, (int) $page );
        $per_page = max( 1, min( 50, (int) $per_page ) );
        $pages    = max( 1, (int) ceil( max( 1, $total ) / $per_page ) );
        if ( $page > $pages ) {
            $page = $pages;
        }
        $slice = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );

        $items = [];
        foreach ( $slice as $id ) {
            $items[] = [
                'id'       => $id,
                'thumb'    => (string) ( wp_get_attachment_image_url( $id, 'thumbnail' ) ?: '' ),
                'filename' => wp_basename( get_attached_file( $id ) ?: '' ),
                'title'    => get_the_title( $id ),
                'alt'      => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
            ];
        }

        $remaining         = ALTPOST_License::remaining_quota();
        $credits_remaining = ( PHP_INT_MAX === $remaining ) ? -1 : max( 0, (int) $remaining );
        $default_select    = ( $credits_remaining < 0 ) ? min( 25, $total ) : min( $credits_remaining, $total );

        return [
            'items'                => $items,
            'total'                => $total,
            'page'                 => $page,
            'per_page'             => $per_page,
            'pages'                => $pages,
            'credits_remaining'    => $credits_remaining,
            'default_select_count' => $default_select,
            'default_ids'          => array_slice( $ids, 0, $default_select ),
            'sort'                 => 'newest',
            'overwrite'            => true,
            'health_filter'        => true,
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
            // Decorative images are intentional empty-alt; never queue them.
            if ( class_exists( 'ALTPOST_Health' ) && ALTPOST_Health::is_decorative( $id ) ) {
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
            case 'oldest':
                return 'ORDER BY ' . $prefix . 'ID ASC';
            case 'modified':
                return 'ORDER BY ' . $prefix . 'post_modified DESC';
            case 'random':
                return 'ORDER BY RAND()';
            case 'newest':
            default:
                return 'ORDER BY ' . $prefix . 'ID DESC';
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
     *                           If empty, falls back to the option, then 'newest'.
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

        $opts = get_option( ALTPOST_OPTIONS_KEY, [] );

        // Resolve sort: explicit arg > saved option > default.
        $sort = (string) $sort;
        if ( ! in_array( $sort, [ 'oldest', 'newest', 'modified', 'random' ], true ) ) {
            $sort = isset( $opts['queue_sort'] ) ? (string) $opts['queue_sort'] : 'newest';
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

            // Consume one-shot overwrite into THIS batch only so a cancelled
            // enable (or abandoned run) cannot leak into later queues.
            $settings_overwrite = ! empty( $opts['overwrite'] );
            $oneshot            = (bool) get_transient( self::FORCE_OVERWRITE_KEY );
            self::clear_batch_overwrite();
            $overwrite = $settings_overwrite || $oneshot;

            if ( is_array( $ids ) ) {
                $queue = self::sanitize_selected_ids( $ids );
            } else {
                $queue = self::build_queue( $overwrite, $sort );
            }

            $batch_id = class_exists( 'ALTPOST_History' ) ? ALTPOST_History::begin_batch() : '';

            $totals = [
                'total'             => count( $queue ),
                'processed'         => 0,
                'succeeded'         => 0,
                'failed'            => 0,
                'started_at'        => time(),
                'batch_id'          => $batch_id,
                'oneshot_overwrite' => $oneshot && ! $settings_overwrite,
            ];
            set_transient( self::QUEUE_KEY, $queue, 6 * HOUR_IN_SECONDS );
            update_option( self::TOTALS_KEY, $totals, false );

            // Starting a new run also resets the visible results feed.
            update_option( self::RESULTS_KEY, [], false );
        }

        $overwrite = self::should_overwrite();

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

            $id   = array_shift( $queue );
            $rows = self::process_for_tick( $id, $overwrite );

            $quota_hit = false;
            foreach ( $rows as $row ) {
                if ( ! empty( $row['quota_hit'] ) || ( isset( $row['code'] ) && 'quota_exceeded' === $row['code'] ) ) {
                    $totals['quota_reached'] = true;
                    $quota_hit = true;
                }
                if ( 'failed' === ( $row['status'] ?? '' ) || 'incomplete' === ( $row['status'] ?? '' ) ) {
                    $totals['failed']++;
                } else {
                    $totals['succeeded']++;
                }
                $tick_results[] = $row;
            }

            $totals['processed'] = (int) $totals['processed'] + 1;
            $count++;

            // Persist every step so a timeout mid-batch still leaves state
            // consistent and the UI counter stays accurate on reconnect.
            set_transient( self::QUEUE_KEY, $queue, 6 * HOUR_IN_SECONDS );
            update_option( self::TOTALS_KEY, $totals, false );

            if ( $quota_hit ) {
                break;
            }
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

        // Clear a stale quota_reached flag once credits are available again
        // (e.g. after remapping legacy free-tier limit 10 → 60).
        if ( ! empty( $totals['quota_reached'] ) && ALTPOST_License::has_quota() ) {
            $totals['quota_reached'] = false;
            update_option( self::TOTALS_KEY, $totals, false );
        }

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
            // End of batch: drop oneshot so it cannot affect a later run.
            self::clear_batch_overwrite();
            if ( is_array( $totals ) && ! empty( $totals['oneshot_overwrite'] ) ) {
                $totals['oneshot_overwrite'] = false;
                update_option( self::TOTALS_KEY, $totals, false );
            }
            if ( class_exists( 'ALTPOST_History' ) ) {
                $bid = isset( $totals['batch_id'] ) ? (string) $totals['batch_id'] : ALTPOST_History::current_batch_id();
                ALTPOST_History::finish_batch( $bid, $totals );
            }
            if ( class_exists( 'ALTPOST_Health' ) ) {
                ALTPOST_Health::clear_cache();
            }
            do_action( 'altpost_batch_complete' );
        } elseif ( ! empty( $totals['quota_reached'] ) ) {
            // Keep oneshot_overwrite on totals so a resumed same-batch continues
            // correctly; the pending transient was already consumed at start.
            self::clear_batch_overwrite();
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
     * Process one queue item into one or more result rows (multi-language expands rows).
     *
     * @param int  $id              Attachment ID.
     * @param bool $force_overwrite Overwrite flag.
     * @return array<int,array>
     */
    public static function process_for_tick( $id, $force_overwrite = false ) {
        $id       = (int) $id;
        $filename = wp_basename( get_attached_file( $id ) ?: '' );
        $thumb    = wp_get_attachment_image( $id, 'thumbnail' );

        $langs = class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active()
            ? ALTPOST_Multilingual::enabled_languages_for_generation()
            : [];

        if ( count( $langs ) > 1 ) {
            return self::process_multilingual( $id, $force_overwrite, $langs, $filename, $thumb );
        }

        $lang = ! empty( $langs[0] ) ? $langs[0] : '';
        $r    = self::process_single( $id, $force_overwrite, $lang );

        if ( is_wp_error( $r ) ) {
            return [
                [
                    'id'       => $id,
                    'status'   => 'failed',
                    'msg'      => $r->get_error_message(),
                    'code'     => $r->get_error_code(),
                    'thumb'    => $thumb,
                    'filename' => $filename,
                    'lang'     => $lang,
                    'quota_hit'=> ( 'quota_exceeded' === $r->get_error_code() ),
                ],
            ];
        }

        return [
            [
                'id'       => $id,
                'status'   => 'updated',
                'alt'      => $r,
                'thumb'    => $thumb,
                'filename' => $filename,
                'lang'     => $lang,
            ],
        ];
    }

    /**
     * Generate alt text for each selected language. Does not leave a silent partial set:
     * missing languages are stored on `_altpost_ml_pending` for the resume filter.
     *
     * @param int      $id              Attachment ID.
     * @param bool     $force_overwrite Overwrite.
     * @param string[] $langs           Language codes.
     * @param string   $filename        Basename.
     * @param string   $thumb           Thumbnail HTML.
     * @return array<int,array>
     */
    public static function process_multilingual( $id, $force_overwrite, array $langs, $filename = '', $thumb = '' ) {
        $id    = (int) $id;
        $rows  = [];
        $done  = [];
        $pending_before = class_exists( 'ALTPOST_Multilingual' )
            ? ALTPOST_Multilingual::get_pending_languages( $id )
            : [];

        // Resume: only missing languages when pending meta exists.
        if ( ! empty( $pending_before ) ) {
            $langs = array_values( array_intersect( $langs, $pending_before ) );
            if ( empty( $langs ) ) {
                ALTPOST_Multilingual::set_pending_languages( $id, [] );
                return [
                    [
                        'id'       => $id,
                        'status'   => 'updated',
                        'alt'      => __( 'Multilingual set already complete.', 'altpost' ),
                        'thumb'    => $thumb,
                        'filename' => $filename,
                        'lang'     => '',
                    ],
                ];
            }
        }

        $needed = count( $langs );
        $remaining = ALTPOST_License::remaining_quota();
        if ( PHP_INT_MAX !== $remaining && $remaining < $needed ) {
            // Do not start a partial set when we already know credits are insufficient.
            ALTPOST_Multilingual::set_pending_languages( $id, $langs );
            return [
                [
                    'id'        => $id,
                    'status'    => 'incomplete',
                    'msg'       => sprintf(
                        /* translators: 1: needed credits, 2: remaining credits */
                        __( 'Need %1$d credits for all languages; %2$d remaining. Resume when quota resets.', 'altpost' ),
                        $needed,
                        max( 0, $remaining )
                    ),
                    'code'      => 'quota_exceeded',
                    'thumb'     => $thumb,
                    'filename'  => $filename,
                    'lang'      => '',
                    'quota_hit' => true,
                    'missing'   => $langs,
                ],
            ];
        }

        foreach ( $langs as $lang ) {
            if ( ! ALTPOST_License::has_quota() ) {
                $missing = array_values( array_diff( $langs, $done ) );
                ALTPOST_Multilingual::set_pending_languages( $id, $missing );
                $rows[] = [
                    'id'        => $id,
                    'status'    => 'incomplete',
                    'msg'       => sprintf(
                        /* translators: %s: comma-separated language codes */
                        __( 'Credits exhausted. Missing languages: %s. Use the Resume incomplete filter.', 'altpost' ),
                        implode( ', ', $missing )
                    ),
                    'code'      => 'quota_exceeded',
                    'thumb'     => $thumb,
                    'filename'  => $filename,
                    'lang'      => $lang,
                    'quota_hit' => true,
                    'missing'   => $missing,
                ];
                break;
            }

            $r = self::process_single( $id, $force_overwrite, $lang );
            if ( is_wp_error( $r ) ) {
                if ( 'quota_exceeded' === $r->get_error_code() ) {
                    $missing = array_values( array_diff( $langs, $done ) );
                    ALTPOST_Multilingual::set_pending_languages( $id, $missing );
                    $rows[] = [
                        'id'        => $id,
                        'status'    => 'incomplete',
                        'msg'       => $r->get_error_message(),
                        'code'      => 'quota_exceeded',
                        'thumb'     => $thumb,
                        'filename'  => $filename,
                        'lang'      => $lang,
                        'quota_hit' => true,
                        'missing'   => $missing,
                    ];
                    break;
                }
                if ( 'has_alt' === $r->get_error_code() ) {
                    $done[] = $lang;
                    $rows[] = [
                        'id'       => $id,
                        'status'   => 'skipped',
                        'alt'      => ALTPOST_Multilingual::get_alt( $id, $lang ),
                        'thumb'    => $thumb,
                        'filename' => $filename,
                        'lang'     => $lang,
                    ];
                    continue;
                }
                $rows[] = [
                    'id'       => $id,
                    'status'   => 'failed',
                    'msg'      => $r->get_error_message(),
                    'code'     => $r->get_error_code(),
                    'thumb'    => $thumb,
                    'filename' => $filename,
                    'lang'     => $lang,
                ];
                continue;
            }

            $done[] = $lang;
            $rows[] = [
                'id'       => $id,
                'status'   => 'updated',
                'alt'      => $r,
                'thumb'    => $thumb,
                'filename' => $filename,
                'lang'     => $lang,
            ];
        }

        $missing = array_values( array_diff( $langs, $done ) );
        if ( empty( $missing ) ) {
            ALTPOST_Multilingual::set_pending_languages( $id, [] );
        } elseif ( empty( array_filter( $rows, static function ( $row ) {
            return ! empty( $row['quota_hit'] );
        } ) ) ) {
            ALTPOST_Multilingual::set_pending_languages( $id, $missing );
        }

        return $rows;
    }

    /**
     * Whether this tick/batch should overwrite existing alts.
     *
     * Order: Settings → active batch oneshot flag → pending enable transient
     * (consumed into the next fresh run_batch only).
     */
    public static function should_overwrite() {
        $opts = get_option( ALTPOST_OPTIONS_KEY, [] );
        if ( ! empty( $opts['overwrite'] ) ) {
            return true;
        }
        $totals = get_option( self::TOTALS_KEY, null );
        if ( is_array( $totals ) && ! empty( $totals['oneshot_overwrite'] ) ) {
            return true;
        }
        return (bool) get_transient( self::FORCE_OVERWRITE_KEY );
    }

    /**
     * Arm overwrite for the next fresh batch only (not Settings).
     * Consumed when run_batch(fresh) starts.
     */
    public static function enable_batch_overwrite( $ttl = null ) {
        $ttl = null === $ttl ? 15 * MINUTE_IN_SECONDS : (int) $ttl;
        set_transient( self::FORCE_OVERWRITE_KEY, 1, max( 60, $ttl ) );
    }

    /**
     * Clear the one-shot batch overwrite flag.
     */
    public static function clear_batch_overwrite() {
        delete_transient( self::FORCE_OVERWRITE_KEY );
    }

    /**
     * Process a single attachment: fetch, generate, update.
     *
     * @param int    $id              Attachment ID.
     * @param bool   $force_overwrite Overwrite existing alt text.
     * @param string $lang            Language code (empty = settings / default).
     * @param bool   $force_fresh     Bypass Managed vision response cache.
     * @return string|WP_Error  Generated alt text on success.
     */
    public static function process_single( $id, $force_overwrite = false, $lang = '', $force_fresh = false ) {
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

        if ( class_exists( 'ALTPOST_Health' ) && ALTPOST_Health::is_decorative( $id ) ) {
            return new WP_Error( 'decorative', __( 'Decorative images are skipped in every language.', 'altpost' ) );
        }

        $opts            = get_option( ALTPOST_OPTIONS_KEY, [] );
        $ignore_file_alt = ! empty( $opts['ignore_filename_alt'] );

        if ( '' === $lang && class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active() ) {
            $enabled = ALTPOST_Multilingual::enabled_languages_for_generation();
            $lang    = $enabled[0] ?? ALTPOST_Multilingual::default_language();
        }

        $existing_alt = class_exists( 'ALTPOST_Multilingual' ) && '' !== $lang
            ? ALTPOST_Multilingual::get_alt( $id, $lang )
            : (string) get_post_meta( $id, '_wp_attachment_image_alt', true );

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

        $context = ! empty( $opts['use_context'] ) && class_exists( 'ALTPOST_Context' )
            ? ALTPOST_Context::resolve( $id )
            : null;

        $generate_full = ! empty( $opts['generate_title_desc'] )
                      && ( '' === $lang || ( class_exists( 'ALTPOST_Multilingual' ) && $lang === ALTPOST_Multilingual::default_language() ) );

        $lang_override = '' !== $lang ? $lang : null;
        // When Settings asks for title/caption/description, request them from Managed;
        // otherwise Processor derives local fallbacks from alt when apply_attachment_seo runs.
        $result        = ALTPOST_Processor::vision_payload( $url, $context, $generate_full, $lang_override, $force_fresh );

        if ( is_wp_error( $result ) ) {
            if ( self::is_proxy_fatal_error( $result ) ) {
                return $result;
            }
            $fallback = ALTPOST_Builders::fallback_from_context( $id, $context );
            if ( '' === $fallback ) {
                return $result;
            }
            $result = [ 'alt' => $fallback, 'title' => '', 'description' => '', 'filename' => '' ];
        }

        $text = $result['alt'];

        self::apply_attachment_seo( $id, $text, $result, $generate_full, $opts );

        $batch_id = '';
        if ( class_exists( 'ALTPOST_History' ) ) {
            $batch_id = ALTPOST_History::current_batch_id();
            if ( '' === $batch_id ) {
                $batch_id = ALTPOST_History::new_batch_id();
                ALTPOST_History::upsert_batch_meta(
                    $batch_id,
                    [
                        'status'     => 'completed',
                        'processed'  => 1,
                        'succeeded'  => 1,
                        'credits'    => 1,
                        'started_at' => time(),
                        'ended_at'   => time(),
                        'label'      => __( 'Single image', 'altpost' ),
                    ]
                );
            }
            ALTPOST_History::record( $batch_id, $id, (string) $existing_alt, $text, '', $lang );
        } else {
            update_post_meta( $id, '_altpost_prev_alt', (string) $existing_alt );
        }

        if ( class_exists( 'ALTPOST_Multilingual' ) && '' !== $lang ) {
            ALTPOST_Multilingual::set_alt( $id, $lang, $text );
        } else {
            update_post_meta( $id, '_wp_attachment_image_alt', $text );
        }
        update_post_meta( $id, '_altpost_generated_at', time() );
        if ( function_exists( 'altpost_record_successful_generation' ) ) {
            altpost_record_successful_generation();
        }

        if ( ! empty( $opts['rename_files'] ) && ! empty( $result['filename'] ) && class_exists( 'ALTPOST_Renamer' )
            && ( '' === $lang || ( class_exists( 'ALTPOST_Multilingual' ) && $lang === ALTPOST_Multilingual::default_language() ) ) ) {
            $renamed = ALTPOST_Renamer::rename_attachment( $id, $result['filename'] );
            if ( ! is_wp_error( $renamed ) ) {
                update_post_meta( $id, '_altpost_renamed_file', $renamed );
            }
        }

        if ( class_exists( 'ALTPOST_Content_Sync' ) && ALTPOST_Content_Sync::is_enabled()
            && ( '' === $lang || ( class_exists( 'ALTPOST_Multilingual' ) && $lang === ALTPOST_Multilingual::default_language() ) ) ) {
            ALTPOST_Content_Sync::sync_attachment( $id, $text, $batch_id );
        }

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
    public static function rollback( $id, $lang = '' ) {
        $id   = (int) $id;
        $lang = sanitize_text_field( (string) $lang );

        if ( ! ALTPOST_License::can_rollback() ) {
            return new WP_Error(
                'rollback_limit',
                __( 'Monthly rollback limit reached. Upgrade to Max for unlimited rollbacks.', 'altpost' )
            );
        }

        if ( class_exists( 'ALTPOST_History' ) ) {
            $prev = ALTPOST_History::rollback_attachment( $id, $lang );
            if ( is_wp_error( $prev ) ) {
                return $prev;
            }
            self::rollback_attachment_fields( $id );
            ALTPOST_License::increment_rollback_usage( 1 );
            if ( class_exists( 'ALTPOST_Health' ) ) {
                ALTPOST_Health::clear_cache();
            }
            return $prev;
        }

        $prev = get_post_meta( $id, '_altpost_prev_alt', true );

        if ( ! is_string( $prev ) ) {
            return new WP_Error( 'no_prev', __( 'No previous alt text stored.', 'altpost' ) );
        }

        update_post_meta( $id, '_wp_attachment_image_alt', $prev );
        self::rollback_attachment_fields( $id );

        clean_attachment_cache( $id );
        wp_cache_delete( $id, 'post_meta' );
        ALTPOST_License::increment_rollback_usage( 1 );
        return $prev;
    }

    /**
     * Write attachment Title, Caption, and Description from AI (or from alt).
     *
     * Empty caption/description and filename-like titles are always filled.
     * When "Generate Title, Caption & Description" is on, existing values are replaced.
     *
     * @param int                  $id            Attachment ID.
     * @param string               $alt           Cleaned alt text.
     * @param array|WP_Error|mixed $result        Vision payload.
     * @param bool                 $generate_full Whether the API was asked for title/description.
     * @param array                $opts          Plugin options.
     */
    private static function apply_attachment_seo( $id, $alt, $result, $generate_full, $opts ) {
        $id   = (int) $id;
        $post = get_post( $id );
        if ( ! $post || 'attachment' !== $post->post_type ) {
            return;
        }

        $api_title = ( is_array( $result ) && ! empty( $result['title'] ) ) ? (string) $result['title'] : '';
        $api_desc  = ( is_array( $result ) && ! empty( $result['description'] ) ) ? (string) $result['description'] : '';
        $fields    = ALTPOST_Processor::attachment_seo_fields( $alt, $api_title, $api_desc );

        $force     = $generate_full || ! empty( $opts['generate_title_desc'] );
        $cur_title = (string) $post->post_title;
        $cur_cap   = (string) $post->post_excerpt;
        $cur_desc  = (string) $post->post_content;
        $update    = [ 'ID' => $id ];

        if ( '' !== $fields['title'] && ( $force || '' === trim( $cur_title ) || ALTPOST_Processor::is_filename_like_text( $cur_title ) ) ) {
            if ( $fields['title'] !== $cur_title ) {
                $update['post_title'] = $fields['title'];
                update_post_meta( $id, '_altpost_prev_title', $cur_title );
            }
        }

        if ( '' !== $fields['caption'] && ( $force || '' === trim( $cur_cap ) ) ) {
            if ( $fields['caption'] !== $cur_cap ) {
                $update['post_excerpt'] = $fields['caption'];
                update_post_meta( $id, '_altpost_prev_caption', $cur_cap );
            }
        }

        if ( '' !== $fields['description'] && ( $force || '' === trim( $cur_desc ) ) ) {
            if ( $fields['description'] !== $cur_desc ) {
                $update['post_content'] = $fields['description'];
                update_post_meta( $id, '_altpost_prev_description', $cur_desc );
            }
        }

        if ( count( $update ) > 1 ) {
            wp_update_post( $update );
        }
    }

    /**
     * Restore previously stored title, caption, and description for an attachment.
     *
     * @param int $id Attachment ID.
     */
    private static function rollback_attachment_fields( $id ) {
        $prev_title   = get_post_meta( $id, '_altpost_prev_title', true );
        $prev_desc    = get_post_meta( $id, '_altpost_prev_description', true );
        $prev_caption = get_post_meta( $id, '_altpost_prev_caption', true );
        $update       = [ 'ID' => (int) $id ];

        if ( is_string( $prev_title ) && '' !== $prev_title ) {
            $update['post_title'] = $prev_title;
        }
        if ( is_string( $prev_desc ) ) {
            $update['post_content'] = $prev_desc;
        }
        if ( is_string( $prev_caption ) ) {
            $update['post_excerpt'] = $prev_caption;
        }
        if ( count( $update ) > 1 ) {
            wp_update_post( $update );
        }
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
        if ( preg_match( '/\.(jpe?g|png|gif|webp|avif|bmp|svg|heic|heif)$/i', $alt ) ) {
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
