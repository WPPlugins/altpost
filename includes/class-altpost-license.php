<?php
/**
 * ALTPOST_License — Plan gating and credits synced from AltPost Managed proxy.
 *
 * Plan slugs: "free", "standard", "max", "agency".
 * DEV_MODE behaves as "max" with unlimited quota.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_License {

    const GRACE_DAYS = 3;

    const ROLLBACK_LIMITS = [
        'free'     => 10,
        'standard' => 100,
        'max'      => 0,
        'agency'   => 0,
    ];

    const QUOTAS = [
        'free'     => 15,
        'standard' => 500,
        'max'      => 5000,
        'agency'   => 25000,
    ];

    /** Free-tier credits in the calendar month of first registration. */
    const FREE_TIER_FIRST_MONTH = 60;

    /** Free-tier credits for every month after the first. */
    const FREE_TIER_ONGOING = 15;

    const FEATURES = [
        'context_aware'         => [ 'standard', 'max', 'agency' ],
        'focus_keyword'         => [ 'standard', 'max', 'agency' ],
        'woo_enrichment'        => [ 'standard', 'max', 'agency' ],
        'deep_scan'             => [ 'max', 'agency' ],
        'multi_language'        => [ 'standard', 'max', 'agency' ],
        'auto_on_upload'        => [ 'standard', 'max', 'agency' ],
        'background_processing' => [ 'standard', 'max', 'agency' ],
        'brand_suffix'          => [ 'standard', 'max', 'agency' ],
        'usage_list'            => [ 'standard', 'max', 'agency' ],
        'unlimited_batch'       => [ 'standard', 'max', 'agency' ],
        'unlimited_rollback'    => [ 'max', 'agency' ],
        'model_gpt4o'           => [ 'max', 'agency' ],
        'premium_model'         => [ 'max', 'agency' ],
        'recurring_scan'        => [ 'max', 'agency' ],
        'white_label'           => [ 'max', 'agency' ],
        'title_description'     => [ 'standard', 'max', 'agency' ],
        'image_manager'         => [ 'max', 'agency' ],
        'broken_scanner'        => [ 'max', 'agency' ],
    ];

    const BATCH_LIMITS = [
        'free'     => 10,
        'standard' => 0,
        'max'      => 0,
        'agency'   => 0,
    ];

    /**
     * Features that used to be plan-gated in older org builds.
     * Kept for reference only — WordPress.org Guideline 5 requires
     * no local feature locks in the directory package.
     *
     * @deprecated 7.0.7 Org builds enable all shipped PHP features via can().
     */
    const ORG_FREE_FEATURES = [
        'focus_keyword',
        'brand_suffix',
        'multi_language',
        'title_description',
        'model_gpt4o',
        'premium_model',
        'unlimited_rollback',
        'unlimited_batch',
        'auto_on_upload',
        'brand_suffix',
    ];

    public static function init() {
        add_action( 'altpost_daily_license_check', [ __CLASS__, 'periodic_verify' ] );
    }

    public static function get_plan() {
        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return 'max';
        }

        $data = self::get_license_data();

        if ( 'active' !== $data['status'] && 'grace' !== $data['status'] ) {
            return 'free';
        }

        // Active/grace without a key is still the free tier (avoid treating plan "free" as Standard).
        if ( '' === trim( (string) ( $data['key'] ?? '' ) ) ) {
            return 'free';
        }

        $plan = strtolower( trim( $data['plan'] ) );

        if ( 'free' === $plan || '' === $plan ) {
            return 'free';
        }

        if ( in_array( $plan, [ 'standard', 'max', 'agency' ], true ) ) {
            return $plan;
        }

        return 'standard';
    }

    /**
     * Whether a named feature is available.
     *
     * WordPress.org builds (ALTPOST_ORG_DIST): always true for local PHP features.
     * Remote API credit quotas remain enforced by AltPost Managed (Guideline 6).
     * Paid a63.ai builds: gated by license plan.
     */
    public static function can( $feature ) {
        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return true;
        }

        // Guideline 5: no license/plan locks on code shipped to WordPress.org.
        if ( class_exists( 'ALTPOST_Edition' ) && ALTPOST_Edition::is_org() ) {
            return true;
        }

        $plan = self::get_plan();

        if ( ! isset( self::FEATURES[ $feature ] ) ) {
            return true;
        }

        return in_array( $plan, self::FEATURES[ $feature ], true );
    }

    public static function required_plan( $feature ) {
        if ( ! isset( self::FEATURES[ $feature ] ) ) {
            return 'free';
        }

        $allowed = self::FEATURES[ $feature ];

        if ( in_array( 'free', $allowed, true ) ) {
            return 'free';
        }
        if ( in_array( 'standard', $allowed, true ) ) {
            return 'standard';
        }

        return 'max';
    }

    public static function plan_label( $plan = null ) {
        $plan   = $plan ?? self::get_plan();
        $labels = [
            'free'     => __( 'Free', 'altpost' ),
            'standard' => __( 'Standard', 'altpost' ),
            'max'      => __( 'Max', 'altpost' ),
            'agency'   => __( 'Agency', 'altpost' ),
        ];

        return isset( $labels[ $plan ] ) ? $labels[ $plan ] : ucfirst( $plan );
    }

    /**
     * Free-tier monthly credit limit: 60 in the registration calendar month, then 15.
     *
     * @return int
     */
    public static function free_tier_credit_limit() {
        $first   = self::FREE_TIER_FIRST_MONTH;
        $ongoing = self::FREE_TIER_ONGOING;
        $reg     = self::get_free_registration();
        $at      = isset( $reg['registered_at'] ) ? (string) $reg['registered_at'] : '';

        if ( '' === $at ) {
            return $first;
        }

        $ts = strtotime( $at );
        if ( ! $ts ) {
            return $first;
        }

        if ( gmdate( 'Y-m', $ts ) === gmdate( 'Y-m' ) ) {
            return $first;
        }

        return $ongoing;
    }

    public static function plan_credit_limit( $plan ) {
        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return 0;
        }
        $plan = strtolower( (string) $plan );
        if ( 'free' === $plan || '' === $plan ) {
            return self::free_tier_credit_limit();
        }
        return isset( self::QUOTAS[ $plan ] ) ? (int) self::QUOTAS[ $plan ] : self::FREE_TIER_ONGOING;
    }

    public static function monthly_quota() {
        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return 0;
        }

        $plan = self::get_plan();
        $info = class_exists( 'ALTPOST_Managed' ) ? ALTPOST_Managed::get_quota_info() : [];
        $api  = isset( $info['credits_limit'] ) ? (int) $info['credits_limit'] : 0;

        // Free / org tier: always show at least the published 60/15 schedule.
        if ( ! self::has_paid_license() || 'free' === $plan ) {
            $local = self::free_tier_credit_limit();
            if ( $api <= 0 || $api < $local ) {
                return $local;
            }
            return $api;
        }

        if ( $api > 0 ) {
            return $api;
        }

        return self::plan_credit_limit( $plan );
    }

    public static function monthly_usage() {
        if ( class_exists( 'ALTPOST_Managed' ) ) {
            $info = ALTPOST_Managed::get_quota_info();
            if ( isset( $info['credits_used'] ) ) {
                return (int) $info['credits_used'];
            }
        }

        return 0;
    }

    public static function sync_credits_cache( array $info ) {
        update_option( 'altpost_credits_cache', $info, false );
    }

    public static function quota_resets_at() {
        $info = class_exists( 'ALTPOST_Managed' ) ? ALTPOST_Managed::get_quota_info() : [];
        return isset( $info['resets_at'] ) ? (string) $info['resets_at'] : '';
    }

    public static function days_until_reset() {
        $at = self::quota_resets_at();
        if ( '' === $at ) {
            return null;
        }
        $ts = strtotime( $at );
        if ( ! $ts ) {
            return null;
        }
        return max( 0, (int) ceil( ( $ts - time() ) / DAY_IN_SECONDS ) );
    }

    public static function remaining_quota() {
        $quota = self::monthly_quota();

        if ( 0 === $quota ) {
            return PHP_INT_MAX;
        }

        // Always derive from limit − used so first-month remaps stay consistent with the UI.
        return max( 0, $quota - self::monthly_usage() );
    }

    public static function has_quota() {
        return self::remaining_quota() > 0;
    }

    public static function monthly_rollback_usage() {
        return (int) get_option( 'altpost_rollback_usage_' . gmdate( 'Y_m' ), 0 );
    }

    public static function rollback_quota() {
        if ( self::can( 'unlimited_rollback' ) ) {
            return 0;
        }

        $plan = self::get_plan();
        return isset( self::ROLLBACK_LIMITS[ $plan ] ) ? (int) self::ROLLBACK_LIMITS[ $plan ] : self::ROLLBACK_LIMITS['free'];
    }

    public static function can_rollback() {
        $quota = self::rollback_quota();
        if ( 0 === $quota ) {
            return true;
        }
        return self::monthly_rollback_usage() < $quota;
    }

    public static function increment_rollback_usage( $n = 1 ) {
        if ( self::can( 'unlimited_rollback' ) ) {
            return;
        }

        $key     = 'altpost_rollback_usage_' . gmdate( 'Y_m' );
        $current = (int) get_option( $key, 0 );
        update_option( $key, $current + (int) $n, false );
    }

    public static function remaining_rollbacks() {
        $quota = self::rollback_quota();
        if ( 0 === $quota ) {
            return PHP_INT_MAX;
        }
        return max( 0, $quota - self::monthly_rollback_usage() );
    }

    public static function batch_limit() {
        // WordPress.org: no local batch-size lock (Guideline 5). API credits still apply.
        if ( class_exists( 'ALTPOST_Edition' ) && ALTPOST_Edition::is_org() ) {
            return PHP_INT_MAX;
        }

        $plan  = self::get_plan();
        $limit = isset( self::BATCH_LIMITS[ $plan ] ) ? self::BATCH_LIMITS[ $plan ] : 10;

        return $limit > 0 ? $limit : PHP_INT_MAX;
    }

    /**
     * Whether the site completed free-tier email registration.
     */
    public static function is_free_registered() {
        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return true;
        }

        if ( self::has_paid_license() ) {
            return true;
        }

        return (bool) get_option( 'altpost_free_registered', false );
    }

    /**
     * Whether setup is complete (paid license or free registration).
     */
    public static function is_setup_complete() {
        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return true;
        }

        return self::has_paid_license() || self::is_free_registered();
    }

    /**
     * Whether batch / generation is allowed (requires registration on free tier).
     */
    public static function can_generate() {
        return self::is_setup_complete() && self::is_active();
    }

    public static function get_free_registration() {
        $defaults = [
            'email'         => '',
            'name'          => '',
            'registered_at' => '',
        ];

        return wp_parse_args( get_option( 'altpost_free_registration', [] ), $defaults );
    }

    public static function mark_free_registered( array $data = [] ) {
        // Autoload so the flag is always available in admin/AJAX without a cache miss.
        update_option( 'altpost_free_registered', 1, true );
        update_option(
            'altpost_free_registration',
            [
                'email'         => sanitize_email( $data['email'] ?? '' ),
                'name'          => sanitize_text_field( $data['name'] ?? '' ),
                'registered_at' => isset( $data['registered_at'] ) ? (string) $data['registered_at'] : gmdate( 'c' ),
            ],
            false
        );
    }

    /**
     * Whether the site has an activated paid license key.
     */
    public static function has_paid_license() {
        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return false;
        }

        $data = self::get_license_data();

        return '' !== ( $data['key'] ?? '' )
            && in_array( $data['status'], [ 'active', 'grace' ], true );
    }

    /**
     * Whether the plugin can run (free tier or paid license).
     */
    public static function is_active() {
        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return true;
        }

        $data = self::get_license_data();

        if ( 'active' === $data['status'] ) {
            return true;
        }

        if ( 'grace' === $data['status'] && ! empty( $data['grace_until'] ) ) {
            return time() < (int) $data['grace_until'];
        }

        // Free tier — no license key required.
        return true;
    }

    public static function get_license_data() {
        $defaults = [
            'key'         => '',
            'status'      => 'inactive',
            'email'       => '',
            'plan'        => 'free',
            'expires'     => '',
            'last_check'  => 0,
            'grace_until' => 0,
        ];

        $data = get_option( ALTPOST_LICENSE_KEY, [] );

        return wp_parse_args( $data, $defaults );
    }

    public static function activate( $key ) {
        $key = sanitize_text_field( trim( $key ) );

        if ( '' === $key ) {
            return [ 'success' => false, 'message' => __( 'Please enter a license key.', 'altpost' ) ];
        }

        $result = ALTPOST_Managed::verify_license( $key );

        if ( is_wp_error( $result ) ) {
            return [ 'success' => false, 'message' => $result->get_error_message() ];
        }

        $quota = ALTPOST_Managed::get_quota_info();
        $plan  = isset( $quota['plan'] ) ? sanitize_text_field( strtolower( $quota['plan'] ) ) : 'standard';

        $data = [
            'key'         => $key,
            'status'      => 'active',
            'email'       => '',
            'plan'        => in_array( $plan, [ 'free', 'standard', 'max', 'agency' ], true ) ? $plan : 'standard',
            'expires'     => '',
            'last_check'  => time(),
            'grace_until' => 0,
        ];
        update_option( ALTPOST_LICENSE_KEY, $data, false );

        return [
            'success' => true,
            'message' => sprintf(
                /* translators: %s: plan name */
                __( 'License activated — %s plan.', 'altpost' ),
                self::plan_label( $data['plan'] )
            ),
            'plan'  => $data['plan'],
            'quota' => $quota,
        ];
    }

    public static function deactivate() {
        $data = self::get_license_data();

        if ( '' === $data['key'] ) {
            return [ 'success' => false, 'message' => __( 'No active license to deactivate.', 'altpost' ) ];
        }

        delete_option( ALTPOST_LICENSE_KEY );
        delete_transient( ALTPOST_Managed::QUOTA_TRANSIENT );

        return [ 'success' => true, 'message' => __( 'License deactivated. You are now on the Free plan.', 'altpost' ) ];
    }

    public static function periodic_verify() {
        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return;
        }

        $data = self::get_license_data();

        if ( '' === $data['key'] || 'inactive' === $data['status'] ) {
            return;
        }

        $result = ALTPOST_Managed::verify_license( $data['key'] );

        if ( is_wp_error( $result ) ) {
            if ( 'grace' !== $data['status'] ) {
                $data['status']      = 'grace';
                $data['grace_until'] = time() + ( self::GRACE_DAYS * DAY_IN_SECONDS );
            }
        } else {
            $data['status']      = 'active';
            $data['grace_until'] = 0;

            $quota = ALTPOST_Managed::get_quota_info();
            if ( ! empty( $quota['plan'] ) ) {
                $data['plan'] = sanitize_text_field( strtolower( $quota['plan'] ) );
            }
        }

        $data['last_check'] = time();
        update_option( ALTPOST_LICENSE_KEY, $data, false );
    }
}

ALTPOST_License::init();
