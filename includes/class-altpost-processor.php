<?php
/**
 * ALTPOST_Processor — Builds request args and delegates all vision calls to ALTPOST_Managed.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_Processor {

    protected static function opts() {
        return get_option( ALTPOST_OPTIONS_KEY, [] );
    }

    /**
     * User-facing quality tier sent to the proxy as "standard" or "premium".
     */
    public static function current_tier() {
        $opts = self::opts();
        $raw  = isset( $opts['model'] ) ? (string) $opts['model'] : 'standard';

        $legacy_map = [
            'gpt-4o-mini'                => 'standard',
            'gpt-4o'                     => 'premium',
            'gemini-1.5-flash'           => 'standard',
            'gemini-1.5-pro'             => 'premium',
            'claude-3-5-haiku-20241022'  => 'standard',
            'claude-3-5-sonnet-20241022' => 'premium',
        ];
        if ( isset( $legacy_map[ $raw ] ) ) {
            return $legacy_map[ $raw ];
        }

        return in_array( $raw, [ 'standard', 'premium' ], true ) ? $raw : 'standard';
    }

    /**
     * Apply Premium → Max plan gate before sending tier to proxy.
     */
    public static function effective_tier() {
        $tier = self::current_tier();
        if ( 'premium' === $tier && ! ALTPOST_License::can( 'model_gpt4o' ) ) {
            $tier = 'standard';
        }
        return $tier;
    }

    /**
     * Build args for ALTPOST_Managed::generate().
     *
     * @param string|array|null $context
     * @param bool              $want_full
     * @return array|WP_Error
     */
    private static function build_args( $context, $want_full ) {
        $opts = self::opts();

        $lang = $opts['language'] ?? 'en';
        if ( 'en' !== $lang && ! ALTPOST_License::can( 'multi_language' ) ) {
            $lang = 'en';
        }

        $context_fragment = '';
        $keywords         = [];

        if ( is_array( $context ) && class_exists( 'ALTPOST_Context' ) ) {
            $context_fragment = ALTPOST_Context::to_prompt_fragment( $context );
            if ( ALTPOST_License::can( 'focus_keyword' ) ) {
                $keywords = ALTPOST_Context::collect_keywords( $context );
            }
        } elseif ( is_string( $context ) && '' !== $context ) {
            $keywords = [ $context ];
        }

        return [
            'tier'       => self::effective_tier(),
            'language'   => $lang,
            'max_length' => ! empty( $opts['max_length'] ) ? (int) $opts['max_length'] : 125,
            'timeout'    => max( 10, (int) ( $opts['timeout'] ?? 45 ) ),
            'context'    => $context_fragment,
            'keywords'   => $keywords,
            'want_full'  => (bool) $want_full,
        ];
    }

    private static function clean_alt( $text, $max_length ) {
        $opts   = self::opts();
        $suffix = ! empty( $opts['brand_suffix'] ) && ALTPOST_License::can( 'brand_suffix' )
                  ? ( ' — ' . $opts['brand_suffix'] )
                  : '';

        $text = wp_strip_all_tags( (string) $text );
        $text = preg_replace( '/^(Image|Picture|Photo|Photograph)\s+of\s+/i', '', $text );
        $text = rtrim( $text, '.!?' );
        $text = mb_substr( trim( $text ), 0, $max_length );

        if ( $suffix && $text ) {
            $text .= $suffix;
        }
        return $text;
    }

    /**
     * Generate alt text only via AltPost Managed proxy.
     *
     * @return string|WP_Error
     */
    public static function vision_alt( $image_url, $context = null ) {
        $args = self::build_args( $context, false );
        if ( is_wp_error( $args ) ) {
            return $args;
        }

        $r = ALTPOST_Managed::generate_alt( $image_url, $args );
        if ( is_wp_error( $r ) ) {
            return $r;
        }
        return self::clean_alt( $r, $args['max_length'] );
    }

    /**
     * Generate alt + title + description via AltPost Managed proxy.
     *
     * @return array|WP_Error
     */
    public static function vision_full( $image_url, $context = null ) {
        $args = self::build_args( $context, true );
        if ( is_wp_error( $args ) ) {
            return $args;
        }

        $r = ALTPOST_Managed::generate_full( $image_url, $args );
        if ( is_wp_error( $r ) ) {
            return $r;
        }

        $alt   = self::clean_alt( $r['alt'] ?? '', $args['max_length'] );
        $title = mb_substr( trim( wp_strip_all_tags( $r['title'] ?? '' ) ), 0, 60 );
        $desc  = mb_substr( trim( wp_strip_all_tags( $r['description'] ?? '' ) ), 0, 250 );

        if ( '' === $alt ) {
            return new WP_Error( 'empty_alt', __( 'AltPost did not return alt text.', 'altpost' ) );
        }

        return [
            'alt'         => $alt,
            'title'       => $title,
            'description' => $desc,
        ];
    }
}
