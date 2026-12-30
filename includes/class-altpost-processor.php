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
    private static function build_args( $context, $want_full, $language_override = null ) {
        $opts = self::opts();

        if ( null !== $language_override && '' !== (string) $language_override ) {
            // Managed API expects a language name (e.g. "French"), not only a locale code.
            $lang = function_exists( 'altpost_api_language_name' )
                ? altpost_api_language_name( (string) $language_override )
                : (string) $language_override;
        } else {
            // Saved Settings language (site-default on first install); customer may override via dropdown.
            $code = function_exists( 'altpost_effective_language_code' )
                ? altpost_effective_language_code( $opts )
                : (string) ( $opts['language'] ?? 'en' );
            $lang = function_exists( 'altpost_api_language_name' )
                ? altpost_api_language_name( $code )
                : $code;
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
            'tier'          => self::effective_tier(),
            'language'      => $lang,
            'max_length'    => ! empty( $opts['max_length'] ) ? (int) $opts['max_length'] : 125,
            'timeout'       => max( 10, (int) ( $opts['timeout'] ?? 45 ) ),
            'context'       => $context_fragment,
            'keywords'      => $keywords,
            'want_full'     => (bool) $want_full,
            'want_filename' => ! empty( $opts['rename_files'] ),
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
        $r = self::vision_payload( $image_url, $context, false );
        if ( is_wp_error( $r ) ) {
            return $r;
        }
        return $r['alt'];
    }

    /**
     * Generate alt + title + description via AltPost Managed proxy.
     *
     * @return array|WP_Error
     */
    public static function vision_full( $image_url, $context = null ) {
        return self::vision_payload( $image_url, $context, true );
    }

    /**
     * Full managed response with cleaned alt/title/description (+ optional filename).
     *
     * @param string            $image_url Image URL.
     * @param string|array|null $context   Context.
     * @param bool              $want_full Full title/desc.
     * @param string|null       $language_override Lang code or API name (null = settings).
     * @return array{alt:string,title:string,description:string,filename:string}|WP_Error
     */
    public static function vision_payload( $image_url, $context = null, $want_full = false, $language_override = null, $force_fresh = false ) {
        $args = self::build_args( $context, $want_full, $language_override );
        if ( is_wp_error( $args ) ) {
            return $args;
        }

        if ( $force_fresh ) {
            $args['force'] = true;
        }

        $r = ALTPOST_Managed::generate( $image_url, $args );
        if ( is_wp_error( $r ) ) {
            return $r;
        }

        $alt = self::clean_alt( $r['alt'] ?? '', $args['max_length'] );
        if ( '' === $alt ) {
            return new WP_Error( 'empty_alt', __( 'AltPost did not return alt text.', 'altpost' ) );
        }

        return [
            'alt'         => $alt,
            'title'       => $want_full ? self::clean_title( $r['title'] ?? '', $alt ) : '',
            'description' => $want_full ? self::clean_description( $r['description'] ?? '', $alt ) : '',
            'filename'    => isset( $r['filename'] ) ? (string) $r['filename'] : '',
        ];
    }

    /**
     * Title, caption, and description to store on the attachment.
     *
     * Uses API values when present; otherwise derives a short title and a
     * 1–2 sentence caption/description from the alt text.
     *
     * @param string $alt         Cleaned alt text.
     * @param string $title       Optional API title.
     * @param string $description Optional API description.
     * @return array{title:string,caption:string,description:string}
     */
    public static function attachment_seo_fields( $alt, $title = '', $description = '' ) {
        $title       = self::clean_title( $title, $alt );
        $description = self::clean_description( $description, $alt );
        return [
            'title'       => $title,
            'caption'     => $description,
            'description' => $description,
        ];
    }

    /**
     * Whether a string looks like a filename stem, retina suffix, or ID dump.
     *
     * @param string $value Candidate title/caption.
     * @return bool
     */
    public static function is_filename_like_text( $value ) {
        return self::looks_like_filename_or_id( $value );
    }

    /**
     * Short human title phrase — reject filenames / numeric IDs; fall back from alt.
     *
     * @param string $title Raw title from API.
     * @param string $alt   Cleaned alt text.
     * @return string
     */
    private static function clean_title( $title, $alt ) {
        $title = trim( wp_strip_all_tags( (string) $title ) );
        $title = preg_replace( '/\s+/u', ' ', $title );

        if ( '' === $title || self::looks_like_filename_or_id( $title ) ) {
            return self::title_from_alt( $alt );
        }

        return mb_substr( $title, 0, 60 );
    }

    /**
     * 1–2 sentence description — reject filename/ID; fall back to alt as a sentence.
     *
     * @param string $description Raw description from API.
     * @param string $alt         Cleaned alt text.
     * @return string
     */
    private static function clean_description( $description, $alt ) {
        $description = trim( wp_strip_all_tags( (string) $description ) );
        $description = preg_replace( '/\s+/u', ' ', $description );

        if ( '' === $description || self::looks_like_filename_or_id( $description ) ) {
            $alt = trim( (string) $alt );
            if ( '' === $alt ) {
                return '';
            }
            return mb_substr( rtrim( $alt, '.!?' ) . '.', 0, 250 );
        }

        return mb_substr( $description, 0, 250 );
    }

    /**
     * @param string $value Candidate title/description.
     * @return bool
     */
    private static function looks_like_filename_or_id( $value ) {
        $v = trim( (string) $value );
        if ( '' === $v ) {
            return true;
        }
        if ( preg_match( '/@\d+x\b/i', $v ) ) {
            return true;
        }
        if ( mb_strlen( $v ) <= 8 && preg_match( '/\d/', $v ) && ! preg_match( '/\s/', $v ) ) {
            return true;
        }
        if ( preg_match( '/^\d{4,}$/', $v ) ) {
            return true;
        }
        if ( preg_match( '/^(IMG|DSC|DSCN|PIC|P|SCAN)[_-]?\d+$/i', $v ) ) {
            return true;
        }
        if ( preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v ) ) {
            return true;
        }
        if ( preg_match( '/\.(jpe?g|png|gif|webp|avif|svg|bmp|tiff?|heic|heif)$/i', $v ) ) {
            return true;
        }
        if ( ! preg_match( '/\p{L}/u', $v ) ) {
            return true;
        }
        // Filename stem / stock slug: no spaces, has digits, only slug separators
        // (hyphen and/or underscore), e.g. debarked-5839538_1920 or photo_12345.
        if ( false === strpos( $v, ' ' )
            && preg_match( '/\d/', $v )
            && preg_match( '/^[a-z0-9]+(?:[-_][a-z0-9]+)+$/i', $v )
        ) {
            return true;
        }
        return false;
    }

    /**
     * First ~8 words / 60 chars of alt as a short title.
     *
     * @param string $alt Cleaned alt.
     * @return string
     */
    private static function title_from_alt( $alt ) {
        $alt = trim( preg_replace( '/\s+/u', ' ', (string) $alt ) );
        if ( '' === $alt ) {
            return '';
        }
        $words = preg_split( '/\s+/u', $alt, -1, PREG_SPLIT_NO_EMPTY );
        if ( ! is_array( $words ) || empty( $words ) ) {
            return '';
        }
        $title = implode( ' ', array_slice( $words, 0, 8 ) );
        $title = rtrim( $title, '.,;:—–- ' );
        return mb_substr( $title, 0, 60 );
    }
}
