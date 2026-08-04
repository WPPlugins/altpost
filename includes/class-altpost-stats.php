<?php
/**
 * ALTPOST_Stats — Media library statistics using direct SQL for performance.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_Stats {

    /**
     * Get image attachment statistics.
     *
     * Uses direct SQL instead of WP_Query to handle large media libraries
     * without loading all IDs into memory.
     *
     * When "treat filename as empty" is enabled, images whose alt text looks
     * like a filename are counted as missing — matching the batch runner.
     *
     * @return array{total: int, with_alt: int, without_alt: int}
     */
    public static function get_stats() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live media counts; caching would go stale on every upload.
        $total = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(1) FROM {$wpdb->posts}
             WHERE post_type = %s AND post_status != %s AND post_mime_type LIKE %s",
            'attachment',
            'trash',
            'image/%'
        ) );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live media counts.
        $with_alt = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT( DISTINCT p.ID )
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE p.post_type   = %s
               AND p.post_status != %s
               AND p.post_mime_type LIKE %s
               AND pm.meta_key   = %s
               AND TRIM( pm.meta_value ) != ''",
            'attachment',
            'trash',
            'image/%',
            '_wp_attachment_image_alt'
        ) );

        $opts = get_option( ALTPOST_OPTIONS_KEY, [] );
        if ( ! empty( $opts['ignore_filename_alt'] ) && $with_alt > 0 ) {
            $filename_like = self::count_filename_like_alts();
            $with_alt      = max( 0, $with_alt - $filename_like );
        }

        $without_alt = max( 0, $total - $with_alt );

        return [
            'total'       => $total,
            'with_alt'    => $with_alt,
            'without_alt' => $without_alt,
        ];
    }

    /**
     * Count attachments whose alt text matches filename heuristics (SQL approximation).
     */
    private static function count_filename_like_alts() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live filename-like alt heuristic count.
        return (int) $wpdb->get_var(
            "SELECT COUNT( DISTINCT p.ID )
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wp_attachment_image_alt'
             WHERE p.post_type = 'attachment'
               AND p.post_status != 'trash'
               AND p.post_mime_type LIKE 'image/%'
               AND TRIM( pm.meta_value ) != ''
               AND (
                    LOWER( TRIM( pm.meta_value ) ) REGEXP '\\.(jpe?g|png|gif|webp|bmp|svg|heic)$'
                 OR LOWER( TRIM( pm.meta_value ) ) REGEXP '^(img|dsc|dscn|pxl|mvimg|screenshot|scr|photo)[-_]?[0-9]+'
                 OR LOWER( TRIM( pm.meta_value ) ) = LOWER( p.post_name )
               )"
        );
    }
}
