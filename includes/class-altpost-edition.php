<?php
/**
 * ALTPOST_Edition — WordPress.org vs paid (a63.ai) distribution helpers.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_Edition {

    /** Modules omitted from the WordPress.org zip (separate AltPost Pro plugin). */
    const ORG_EXCLUDED_MODULES = [
        'context',
        'background',
        'imagemanager',
        'broken',
        'paddle',
    ];

    public static function is_org() {
        return defined( 'ALTPOST_ORG_DIST' ) && ALTPOST_ORG_DIST;
    }

    public static function has_module( $module ) {
        if ( ! self::is_org() ) {
            return true;
        }

        return ! in_array( $module, self::ORG_EXCLUDED_MODULES, true );
    }

    public static function pro_url( $campaign = 'wordpress-org' ) {
        $url = 'https://a63.ai/altpost/';

        return add_query_arg(
            [
                'utm_source'   => 'wordpress-org',
                'utm_medium'   => 'plugin',
                'utm_campaign' => sanitize_key( $campaign ),
            ],
            $url
        );
    }

    public static function upgrade_url() {
        return self::pro_url( 'upgrade' );
    }

    public static function pricing_admin_url() {
        if ( self::is_org() ) {
            return admin_url( 'admin.php?page=altpost-upgrade' );
        }

        return admin_url( 'admin.php?page=altpost-pricing' );
    }

    public static function license_admin_url() {
        if ( self::is_org() ) {
            return admin_url( 'admin.php?page=altpost-upgrade' );
        }

        return admin_url( 'admin.php?page=altpost-license' );
    }

    /**
     * @param string      $label Link text.
     * @param string      $class CSS classes.
     * @param string|null $campaign UTM campaign slug.
     */
    public static function render_upgrade_link( $label = '', $class = 'button', $campaign = 'upgrade' ) {
        if ( '' === $label ) {
            $label = __( 'Upgrade to AltPost Pro', 'altpost' );
        }

        printf(
            '<a class="%1$s" href="%2$s" target="_blank" rel="noopener">%3$s</a>',
            esc_attr( $class ),
            esc_url( self::pro_url( $campaign ) ),
            esc_html( $label )
        );
    }
}
