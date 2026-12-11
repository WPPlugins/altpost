<?php
/**
 * ALTPOST_Redirects — Lightweight 301 redirect map for image URLs.
 *
 * When a user deletes or replaces a missing image and chooses the
 * "redirect old URL" option, we store the old → new URL pair here and
 * issue a 301 from the front-end on init (very early, before the heavy
 * WP query has run, so the cost is just an array lookup).
 *
 * Why bother: if Google Images or external sites linked to the old
 * image URL, deleting it produces a 404. A 301 to a relevant new image
 * preserves that referral traffic and keeps Google's image index fresh.
 *
 * Storage: a single autoloaded option, keyed by a stable hash of the
 * old URL's path. We don't store domains — paths only — so site moves
 * don't break the redirects.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_Redirects {

    const OPTION_KEY   = 'altpost_image_redirects';
    const FALLBACK_KEY = 'altpost_image_fallback';
    const MAX_RULES    = 5000; // hard cap to keep the option small

    public static function init() {
        add_action( 'init', [ __CLASS__, 'maybe_redirect' ], 1 );
    }

    /**
     * Add a redirect rule.
     *
     * @param string $old_url  Full or path-only URL of the now-missing image.
     * @param string $new_url  Where to send visitors (full URL).
     */
    public static function add( $old_url, $new_url ) {
        $old_path = self::path_of( $old_url );
        $new_url  = esc_url_raw( $new_url );

        if ( '' === $old_path || '' === $new_url ) {
            return false;
        }

        $rules = self::all();

        // Cap size — drop oldest entry if we'd exceed the limit.
        if ( count( $rules ) >= self::MAX_RULES && ! isset( $rules[ $old_path ] ) ) {
            array_shift( $rules );
        }

        $rules[ $old_path ] = [
            'to'      => $new_url,
            'created' => time(),
        ];

        update_option( self::OPTION_KEY, $rules, true ); // autoload = true (small + read on every request)
        return true;
    }

    public static function remove( $old_url ) {
        $old_path = self::path_of( $old_url );
        $rules    = self::all();

        if ( isset( $rules[ $old_path ] ) ) {
            unset( $rules[ $old_path ] );
            update_option( self::OPTION_KEY, $rules, true );
            return true;
        }
        return false;
    }

    public static function all() {
        $rules = get_option( self::OPTION_KEY, [] );
        return is_array( $rules ) ? $rules : [];
    }

    public static function count() {
        return count( self::all() );
    }

    /**
     * Get the site-wide fallback image attachment ID — used when a missing
     * image has no specific replacement (e.g. a discontinued product image).
     */
    public static function get_fallback_id() {
        return (int) get_option( self::FALLBACK_KEY, 0 );
    }

    public static function set_fallback_id( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id > 0 && ! wp_attachment_is_image( $attachment_id ) ) {
            return new WP_Error( 'bad_attachment', __( 'Fallback must be an image.', 'altpost' ) );
        }
        update_option( self::FALLBACK_KEY, $attachment_id, true );
        return true;
    }

    /**
     * Resolve the fallback URL (or '' if none configured).
     */
    public static function get_fallback_url() {
        $id = self::get_fallback_id();
        if ( $id <= 0 ) {
            return '';
        }
        return (string) wp_get_attachment_url( $id );
    }

    /**
     * Issue a 301 if the current request matches a redirect rule.
     *
     * Only runs on requests that look like they're for an uploads URL,
     * so the cost on regular page loads is one cheap string check.
     */
    public static function maybe_redirect() {
        if ( empty( $_SERVER['REQUEST_URI'] ) ) {
            return;
        }

        // Do not use sanitize_text_field here — it strips percent-encoded octets
        // (e.g. %20 / UTF-8 filenames), which breaks matches against stored paths.
        $req = wp_unslash( (string) $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalized via path_of().
        // Cheap pre-filter — only proceed if this looks like an uploads URL.
        if ( false === strpos( $req, '/uploads/' ) && false === strpos( $req, '/wp-content/' ) ) {
            return;
        }

        $rules = self::all();
        if ( empty( $rules ) ) {
            return;
        }

        $path = self::path_of( $req );
        $rule = null;
        if ( isset( $rules[ $path ] ) ) {
            $rule = $rules[ $path ];
        } else {
            // Back-compat: rules stored before path normalization kept percent-encoding.
            $raw_path = self::path_of_raw( $req );
            if ( $raw_path && $raw_path !== $path && isset( $rules[ $raw_path ] ) ) {
                $rule = $rules[ $raw_path ];
            }
        }

        if ( $rule ) {
            $to = esc_url_raw( $rule['to'] );
            // Replacement targets are media URLs; allow same-host and known upload hosts.
            $tgt_host = wp_parse_url( $to, PHP_URL_HOST );
            if ( $tgt_host ) {
                add_filter(
                    'allowed_redirect_hosts',
                    static function ( $hosts ) use ( $tgt_host ) {
                        $hosts[] = $tgt_host;
                        return array_unique( $hosts );
                    }
                );
            }
            wp_safe_redirect( $to, 301 );
            exit;
        }
    }

    /**
     * Normalise a URL to its path component (decoded, query stripped).
     */
    private static function path_of( $url ) {
        $path = self::path_of_raw( $url );
        if ( '' === $path ) {
            return '';
        }
        // Decode so "/foo%20bar.jpg" and "/foo bar.jpg" share one key.
        $decoded = rawurldecode( $path );
        // Strip control characters that could appear after decode.
        $decoded = preg_replace( '/[\x00-\x1F\x7F]/', '', $decoded );
        return is_string( $decoded ) ? $decoded : $path;
    }

    /**
     * Path component without decoding (for matching legacy stored rules).
     */
    private static function path_of_raw( $url ) {
        $url = (string) $url;
        if ( '' === $url ) {
            return '';
        }
        $parsed = wp_parse_url( $url );
        $path   = $parsed['path'] ?? $url;
        // Strip query strings — image redirects shouldn't depend on ?ver= params.
        return strtok( (string) $path, '?' );
    }
}
