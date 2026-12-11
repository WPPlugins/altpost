<?php
/**
 * ALTPOST_Managed — All AI vision calls go through the A63 proxy (api.a63.ai).
 *
 * BYOK provider adapters live in includes/providers/_archived/ for reference only.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_Managed {

    const CACHE_TTL     = 7 * DAY_IN_SECONDS;
    const QUOTA_TRANSIENT = 'altpost_managed_quota';
    const TEST_KEY      = 'altpost_test_unlimited_999999'; // sandbox: unlimited credits

    /**
     * Base API URL (no trailing slash). Override via ALTPOST_API_URL in wp-config.php.
     */
    public static function api_base() {
        if ( defined( 'ALTPOST_API_URL' ) ) {
            return rtrim( ALTPOST_API_URL, '/' );
        }
        return 'https://api.a63.ai/api/altpost/v1';
    }

    /**
     * Bearer token for proxy requests: stored license key, or empty for free tier.
     */
    public static function bearer_token( $override_key = null ) {
        if ( null !== $override_key ) {
            return sanitize_text_field( trim( (string) $override_key ) );
        }

        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return self::TEST_KEY;
        }

        $data = ALTPOST_License::get_license_data();
        return sanitize_text_field( trim( (string) ( $data['key'] ?? '' ) ) );
    }

    /**
     * Validate a license key against the proxy (dry-run).
     *
     * @return true|WP_Error
     */
    public static function verify_license( $key ) {
        $key = sanitize_text_field( trim( (string) $key ) );
        if ( '' === $key ) {
            return new WP_Error( 'invalid_license', self::user_message( 'invalid_license' ) );
        }

        $mock = self::maybe_mock_verify( $key );
        if ( null !== $mock ) {
            return is_wp_error( $mock ) ? $mock : true;
        }

        $resp = self::request(
            [
                'dry_run' => true,
            ],
            $key
        );

        if ( is_wp_error( $resp ) ) {
            return $resp;
        }

        if ( ! empty( $resp['valid'] ) || isset( $resp['credits_limit'] ) ) {
            self::cache_quota_from_response( $resp );
            return true;
        }

        return new WP_Error(
            'invalid_license',
            isset( $resp['message'] ) ? (string) $resp['message'] : self::user_message( 'invalid_license' )
        );
    }

    /**
     * Generate alt text only.
     *
     * @return string|WP_Error
     */
    public static function generate_alt( $image_url, array $args ) {
        $args['want_full'] = false;
        $resp              = self::generate( $image_url, $args );
        if ( is_wp_error( $resp ) ) {
            return $resp;
        }
        return isset( $resp['alt'] ) ? (string) $resp['alt'] : '';
    }

    /**
     * Generate alt + title + description.
     *
     * @return array|WP_Error
     */
    public static function generate_full( $image_url, array $args ) {
        $args['want_full'] = true;
        return self::generate( $image_url, $args );
    }

    /**
     * Core vision request with optional client-side response cache.
     *
     * Pass `$args['force'] = true` (re-run / media regenerate) to bypass and
     * clear the cached response so users get a fresh AI result.
     *
     * @return array|WP_Error  Normalised success payload.
     */
    public static function generate( $image_url, array $args ) {
        $cache_key = self::cache_key( $image_url, $args );
        $force     = ! empty( $args['force'] );

        if ( $force ) {
            delete_transient( $cache_key );
        } else {
            $cached = get_transient( $cache_key );
            if ( is_array( $cached ) && ! empty( $cached['alt'] ) ) {
                if ( ! empty( $cached['request_id'] ) && 0 === strpos( (string) $cached['request_id'], 'mock_' ) ) {
                    delete_transient( $cache_key );
                } else {
                    return $cached;
                }
            }
        }

        $body = [
            'image'      => [ 'url' => (string) $image_url ],
            'tier'       => in_array( $args['tier'] ?? 'standard', [ 'standard', 'premium' ], true )
                ? $args['tier']
                : 'standard',
            'language'   => (string) ( $args['language'] ?? 'en' ),
            'max_length' => (int) ( $args['max_length'] ?? 125 ),
            'context'    => (string) ( $args['context'] ?? '' ),
            'keywords'   => array_values( array_filter( (array) ( $args['keywords'] ?? [] ) ) ),
            'want_full'     => ! empty( $args['want_full'] ),
            'want_filename' => ! empty( $args['want_filename'] ),
        ];

        $mock = self::maybe_mock_generate( $body );
        if ( null !== $mock ) {
            if ( is_wp_error( $mock ) ) {
                return $mock;
            }
            self::cache_quota_from_response( $mock );
            set_transient( $cache_key, $mock, self::CACHE_TTL );
            return $mock;
        }

        $resp = self::request( $body );
        if ( is_wp_error( $resp ) ) {
            return $resp;
        }

        if ( empty( $resp['alt'] ) ) {
            return new WP_Error( 'empty_alt', __( 'AltPost did not return alt text.', 'altpost' ) );
        }

        self::cache_quota_from_response( $resp );
        set_transient( $cache_key, $resp, self::CACHE_TTL );

        return $resp;
    }

    /**
     * Cached quota info from the last successful proxy response.
     *
     * @return array{credits_used:int,credits_remaining:int,credits_limit:int,resets_at:string,plan:string}
     */
    public static function get_quota_info() {
        $cached = get_transient( self::QUOTA_TRANSIENT );
        if ( ! is_array( $cached ) ) {
            // Persist across transient expiry / refresh so free-tier usage is not zeroed.
            $opt = get_option( 'altpost_credits_cache', null );
            if ( is_array( $opt ) ) {
                $cached = $opt;
            }
        }
        if ( is_array( $cached ) ) {
            return self::normalize_quota_info( wp_parse_args( $cached, self::default_quota_info() ) );
        }

        $plan  = ALTPOST_License::get_plan();
        $limit = ALTPOST_License::plan_credit_limit( $plan );

        return self::normalize_quota_info( [
            'credits_used'      => 0,
            'credits_remaining' => $limit,
            'credits_limit'     => $limit,
            'resets_at'         => '',
            'plan'              => $plan,
        ] );
    }

    /**
     * Remap legacy Managed API limits (10) to the published free-tier schedule on read.
     *
     * @param array $info Quota row.
     * @return array
     */
    public static function normalize_quota_info( array $info ) {
        if ( ! class_exists( 'ALTPOST_License' ) || ALTPOST_License::has_paid_license() ) {
            return $info;
        }

        $local = ALTPOST_License::free_tier_credit_limit();
        $limit = (int) ( $info['credits_limit'] ?? 0 );
        $used  = (int) ( $info['credits_used'] ?? 0 );

        if ( $limit <= 0 || $limit < $local ) {
            $info['credits_limit']     = $local;
            $info['credits_remaining'] = max( 0, $local - $used );
            $info['plan']              = 'free';
        }

        return $info;
    }

    /**
     * Human-facing message for a proxy error code.
     */
    public static function user_message( $code, array $data = [] ) {
        switch ( $code ) {
            case 'registration_required':
                return __( 'Register your email on the setup wizard to use the free tier.', 'altpost' );
            case 'consent_required':
                return __( 'Please agree to receive product updates before continuing.', 'altpost' );
            case 'registration_failed':
                return __( 'Registration failed. Check your email and try again.', 'altpost' );
            case 'invalid_license':
                return __( 'Your license key isn\'t recognised. Re-enter it on the License page.', 'altpost' );
            case 'quota_exceeded':
                $reset = ! empty( $data['resets_at'] )
                    ? date_i18n( get_option( 'date_format' ), strtotime( $data['resets_at'] ) )
                    : __( 'next month', 'altpost' );
                return sprintf(
                    /* translators: %s: reset date */
                    __( 'You\'ve used all your credits this month. Upgrade to keep going, or wait until %s.', 'altpost' ),
                    $reset
                );
            case 'license_suspended':
                return __( 'Your license has been suspended. Please contact support@a63.ai.', 'altpost' );
            case 'rate_limited':
                $secs = isset( $data['retry_after'] ) ? (int) $data['retry_after'] : 60;
                return sprintf(
                    /* translators: %d: seconds */
                    __( 'Too many requests. Pausing for %d seconds…', 'altpost' ),
                    $secs
                );
            case 'provider_error':
                return __( 'AI provider is temporarily unavailable. Retrying…', 'altpost' );
            case 'service_unavailable':
                return __( 'AltPost Managed is temporarily down. Retrying…', 'altpost' );
            case 'network_error':
                return __( 'Can\'t reach AltPost. Check your internet connection.', 'altpost' );
            default:
                return isset( $data['message'] ) ? (string) $data['message'] : __( 'AltPost request failed.', 'altpost' );
        }
    }

    /* ================================================================
     * HTTP + caching helpers
     * ================================================================ */

    private static function default_quota_info() {
        $limit = class_exists( 'ALTPOST_License' )
            ? ALTPOST_License::free_tier_credit_limit()
            : 60;

        return [
            'credits_used'      => 0,
            'credits_remaining' => $limit,
            'credits_limit'     => $limit,
            'resets_at'         => '',
            'plan'              => 'free',
        ];
    }

    private static function cache_key( $image_url, array $args ) {
        $hash = md5( wp_json_encode( [
            'url'       => $image_url,
            'tier'      => $args['tier'] ?? 'standard',
            'language'  => $args['language'] ?? 'en',
            'max_length'=> $args['max_length'] ?? 125,
            'context'   => $args['context'] ?? '',
            'keywords'  => $args['keywords'] ?? [],
            'want_full'     => ! empty( $args['want_full'] ),
            'want_filename' => ! empty( $args['want_filename'] ),
        ] ) );
        return 'altpost_vision_' . $hash;
    }

    public static function cache_quota_from_response( array $resp ) {
        if ( ! isset( $resp['credits_limit'] ) ) {
            return;
        }

        $limit = (int) $resp['credits_limit'];
        $used  = (int) ( $resp['credits_used'] ?? 0 );
        $plan  = isset( $resp['plan'] ) ? sanitize_text_field( $resp['plan'] ) : ALTPOST_License::get_plan();

        $info = [
            'credits_used'      => $used,
            'credits_remaining' => max( 0, $limit - $used ),
            'credits_limit'     => $limit,
            'resets_at'         => isset( $resp['resets_at'] ) ? (string) $resp['resets_at'] : '',
            'plan'              => $plan,
        ];

        $info = self::normalize_quota_info( $info );

        set_transient( self::QUOTA_TRANSIENT, $info, DAY_IN_SECONDS );
        ALTPOST_License::sync_credits_cache( $info );
    }

    /**
     * POST to /vision with standard headers.
     *
     * @return array|WP_Error Decoded JSON body on success.
     */
    private static function request( array $body, $bearer_override = null ) {
        $url   = self::api_base() . '/vision';
        $token = self::bearer_token( $bearer_override );

        $headers = [
            'Content-Type'       => 'application/json',
            'X-AltPost-Version'  => ALTPOST_VERSION,
            'X-Site-URL'         => untrailingslashit( home_url() ),
        ];
        if ( '' !== $token ) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $args = [
            'timeout' => max( 15, (int) ( get_option( ALTPOST_OPTIONS_KEY, [] )['timeout'] ?? 45 ) ),
            'headers' => $headers,
            'body'    => wp_json_encode( $body ),
        ];

        $resp = self::remote_post_with_retry( $url, $args );
        if ( is_wp_error( $resp ) ) {
            return new WP_Error( 'network_error', self::user_message( 'network_error' ), [ 'retryable' => true ] );
        }

        $code = (int) wp_remote_retrieve_response_code( $resp );
        $raw  = (string) wp_remote_retrieve_body( $resp );
        $json = json_decode( $raw, true );
        if ( ! is_array( $json ) ) {
            $json = [];
        }

        if ( $code >= 200 && $code < 300 ) {
            return $json;
        }

        // HTML / non-JSON 5xx from the Hub (e.g. missing migration) — surface as service_unavailable.
        if ( empty( $json ) && $code >= 500 ) {
            return new WP_Error(
                'service_unavailable',
                self::user_message( 'service_unavailable' ),
                [ 'http_code' => $code, 'retryable' => true ]
            );
        }

        return self::error_from_response( $code, $json );
    }

    private static function error_from_response( $http_code, array $json ) {
        $error   = isset( $json['error'] ) ? (string) $json['error'] : 'unknown';
        $message = self::user_message( $error, $json );
        $data    = [
            'http_code'   => $http_code,
            'retryable'   => ! empty( $json['retryable'] ),
            'retry_after' => isset( $json['retry_after'] ) ? (int) $json['retry_after'] : 0,
            'resets_at'   => isset( $json['resets_at'] ) ? (string) $json['resets_at'] : '',
            'upgrade_url' => isset( $json['upgrade_url'] ) ? (string) $json['upgrade_url'] : '',
        ];

        if ( 'quota_exceeded' === $error || 402 === $http_code ) {
            self::cache_quota_from_response( [
                'credits_used'      => (int) ( $json['credits_used'] ?? 0 ),
                'credits_remaining' => 0,
                'credits_limit'     => (int) ( $json['credits_limit'] ?? ALTPOST_License::monthly_quota() ),
                'resets_at'         => $data['resets_at'],
                'plan'              => ALTPOST_License::has_paid_license() ? ALTPOST_License::get_plan() : 'free',
            ] );
        }

        return new WP_Error( $error, $message, $data );
    }

    /**
     * Register this site for the free tier (email capture).
     *
     * @return true|WP_Error
     */
    public static function register_free( $email, $name = '', $consent = false ) {
        $email = sanitize_email( trim( (string) $email ) );
        if ( '' === $email || ! is_email( $email ) ) {
            return new WP_Error( 'invalid_email', __( 'Please enter a valid email address.', 'altpost' ) );
        }

        $org_build = class_exists( 'ALTPOST_Edition' ) && ALTPOST_Edition::is_org();

        if ( ! $consent && ! $org_build ) {
            return new WP_Error( 'consent_required', self::user_message( 'consent_required' ) );
        }

        if ( self::mock_enabled() ) {
            ALTPOST_License::mark_free_registered( [
                'email'         => $email,
                'name'          => sanitize_text_field( $name ),
                'registered_at' => gmdate( 'c' ),
            ] );
            return true;
        }

        $url  = self::api_base() . '/register-free';
        $body = [
            'email'              => $email,
            'name'               => sanitize_text_field( $name ),
            'site_url'           => untrailingslashit( home_url() ),
            'plugin_version'     => ALTPOST_VERSION,
            'consent_marketing'  => (bool) $consent,
        ];

        $resp = wp_remote_post(
            $url,
            [
                'timeout' => 20,
                'headers' => [
                    'Content-Type'      => 'application/json',
                    'X-AltPost-Version' => ALTPOST_VERSION,
                    'X-Site-URL'        => untrailingslashit( home_url() ),
                ],
                'body'    => wp_json_encode( $body ),
            ]
        );

        if ( is_wp_error( $resp ) ) {
            return new WP_Error( 'network_error', self::user_message( 'network_error' ) );
        }

        $code = (int) wp_remote_retrieve_response_code( $resp );
        $raw  = (string) wp_remote_retrieve_body( $resp );
        $json = json_decode( $raw, true );
        if ( ! is_array( $json ) ) {
            $json = [];
        }

        if ( $code >= 200 && $code < 300 && ! empty( $json['success'] ) ) {
            ALTPOST_License::mark_free_registered( [
                'email'         => $email,
                'name'          => sanitize_text_field( $name ),
                'registered_at' => isset( $json['registered_at'] ) ? (string) $json['registered_at'] : gmdate( 'c' ),
            ] );
            return true;
        }

        if ( isset( $json['error'] ) && 'consent_required' === $json['error'] ) {
            return new WP_Error( 'consent_required', self::user_message( 'consent_required' ) );
        }

        $message = isset( $json['message'] ) ? (string) $json['message'] : '';
        if ( '' === $message ) {
            if ( $code >= 500 ) {
                $message = self::user_message( 'service_unavailable' );
            } else {
                $message = self::user_message( 'registration_failed' );
            }
        }

        return new WP_Error( 'registration_failed', $message );
    }

    /**
     * POST with a single immediate network retry. Never sleeps — AJAX ticks
     * have a ~20s budget; rate-limit / 5xx responses are returned so the
     * client can back off via `retry_after` instead of blocking PHP.
     *
     * @param string $url  Endpoint.
     * @param array  $args wp_remote_post args.
     * @param int    $max  Max attempts for transport failures (default 2).
     * @return array|WP_Error
     */
    private static function remote_post_with_retry( $url, array $args, $max = 2 ) {
        $max     = max( 1, (int) $max );
        $attempt = 0;
        $resp    = null;

        while ( $attempt < $max ) {
            $attempt++;
            $resp = wp_remote_post( $url, $args );
            if ( ! is_wp_error( $resp ) ) {
                return $resp;
            }
            // Transport failure only: one immediate retry, no sleep.
            if ( $attempt >= $max ) {
                return $resp;
            }
        }

        return is_wp_error( $resp ) ? $resp : wp_remote_post( $url, $args );
    }

    /* ================================================================
     * Local mocks (proxy not live yet)
     * ================================================================ */

    private static function mock_enabled() {
        return ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE )
            || ( defined( 'ALTPOST_MOCK_MANAGED' ) && ALTPOST_MOCK_MANAGED );
    }

    private static function maybe_mock_verify( $key ) {
        if ( ! self::mock_enabled() && self::TEST_KEY !== $key ) {
            return null;
        }

        if ( self::TEST_KEY === $key || ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) ) {
            self::cache_quota_from_response( [
                'valid'             => true,
                'plan'              => 'max',
                'credits_used'      => 0,
                'credits_remaining' => 999999,
                'credits_limit'     => 999999,
                'resets_at'         => gmdate( 'Y-m-01\T00:00:00\Z', strtotime( 'first day of next month' ) ),
            ] );
            return true;
        }

        if ( '' === $key ) {
            return new WP_Error( 'invalid_license', self::user_message( 'invalid_license' ) );
        }

        // Any other key in mock mode: treat as standard.
        self::cache_quota_from_response( [
            'valid'             => true,
            'plan'              => 'standard',
            'credits_used'      => 0,
            'credits_remaining' => ALTPOST_License::QUOTAS['standard'],
            'credits_limit'     => ALTPOST_License::QUOTAS['standard'],
            'resets_at'         => gmdate( 'Y-m-01\T00:00:00\Z', strtotime( 'first day of next month' ) ),
        ] );
        return true;
    }

    private static function maybe_mock_generate( array $body ) {
        // Mocks only when explicitly enabled. In production (including the
        // license-less free tier) requests go to the live proxy, which meters
        // the free tier by site URL.
        if ( ! self::mock_enabled() ) {
            return null;
        }

        $token = self::bearer_token();
        if ( self::TEST_KEY === $token || ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) ) {
            return self::mock_generate_response( $body, 'max', 999999 );
        }

        if ( '' === $token ) {
            return self::mock_generate_response( $body, 'free', class_exists( 'ALTPOST_License' ) ? ALTPOST_License::free_tier_credit_limit() : 60 );
        }

        return self::mock_generate_response( $body, 'standard', ALTPOST_License::QUOTAS['standard'] );
    }

    private static function mock_generate_response( array $body, $plan, $limit ) {
        static $used = null;
        if ( null === $used ) {
            $used = (int) get_transient( 'altpost_mock_usage_' . gmdate( 'Y_m' ) );
        }

        if ( $used >= $limit ) {
            return new WP_Error(
                'quota_exceeded',
                self::user_message( 'quota_exceeded', [
                    'resets_at' => gmdate( 'Y-m-01\T00:00:00\Z', strtotime( 'first day of next month' ) ),
                ] ),
                [
                    'retryable' => false,
                    'resets_at' => gmdate( 'Y-m-01\T00:00:00\Z', strtotime( 'first day of next month' ) ),
                ]
            );
        }

        $used++;
        set_transient( 'altpost_mock_usage_' . gmdate( 'Y_m' ), $used, MONTH_IN_SECONDS );

        $url = (string) ( $body['image']['url'] ?? '' );
        $basename = strtolower( (string) basename( parse_url( $url, PHP_URL_PATH ) ?: $url ) );
        $catalog = [
            'img_4821'  => [
                'alt' => 'Barista pouring latte art into a white ceramic cup on a wooden cafe counter',
                'title' => 'Latte art at the cafe counter',
                'description' => 'Fresh espresso drink with patterned foam, served in a bright specialty coffee shop.',
                'filename' => 'barista-latte-art-cafe-counter',
            ],
            'dsc03412'  => [
                'alt' => 'Golden freshly baked bread loaves and rolls arranged on a rustic wooden bakery table',
                'title' => 'Fresh bakery bread display',
                'description' => 'Assorted artisan loaves and rolls still warm from the oven on a wooden board.',
                'filename' => 'fresh-baked-bread-bakery-display',
            ],
            'image-7'   => [
                'alt' => 'Open laptop on a tidy desk with code on screen beside a notebook and coffee mug',
                'title' => 'Laptop workspace for remote work',
                'description' => 'Modern desk setup with a laptop displaying code, notebook, and coffee for focused work.',
                'filename' => 'laptop-desk-remote-workspace',
            ],
            'img_0199'  => [
                'alt' => 'Bright red running shoe with black accents photographed from above on a light background',
                'title' => 'Red performance running shoe',
                'description' => 'Lightweight athletic sneaker in bold red, designed for everyday training and road runs.',
                'filename' => 'red-running-shoe-product-photo',
            ],
        ];
        $pick = [
            'alt' => 'Product photo with clear subject, natural lighting, and clean background',
            'title' => 'Product photo',
            'description' => 'Clear product image suitable for catalog and accessibility alt text.',
            'filename' => 'product-photo-descriptive-name',
        ];
        foreach ( $catalog as $needle => $row ) {
            if ( false !== strpos( $basename, $needle ) ) {
                $pick = $row;
                break;
            }
        }
        if ( ! empty( $body['context'] ) ) {
            $pick['alt'] = rtrim( $pick['alt'], '.' ) . ' — ' . mb_substr( (string) $body['context'], 0, 60 );
        }

        $out = [
            'alt'               => $pick['alt'],
            'credits_used'      => $used,
            'credits_remaining' => max( 0, $limit - $used ),
            'credits_limit'     => $limit,
            'plan'              => $plan,
            'provider_used'     => 'gemini',
            'model_used'        => 'gemini-1.5-flash',
            'request_id'        => 'demo_' . wp_generate_password( 8, false ),
            'resets_at'         => gmdate( 'Y-m-01\T00:00:00\Z', strtotime( 'first day of next month' ) ),
        ];

        if ( ! empty( $body['want_full'] ) ) {
            $out['title']       = $pick['title'];
            $out['description'] = $pick['description'];
        }

        if ( ! empty( $body['want_filename'] ) ) {
            $out['filename'] = $pick['filename'];
        }

        return $out;
    }
}
