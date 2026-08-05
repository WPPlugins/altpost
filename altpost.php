<?php
/**
 * Plugin Name: AltPost – Free AI Alt Text, No API Keys
 * Plugin URI:  https://a63.ai/altpost
 * Description: Free AI alt text generator for WordPress. Bulk-generate accessible, SEO-ready image alt text — no OpenAI API key needed. (WordPress.org free edition)
 * Version:     7.0.9
 * Author:      A63 Digital Limited
 * Author URI:  https://a63digital.com/
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: altpost
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Tested up to: 7.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/includes/edition.php';
require_once __DIR__ . '/includes/class-altpost-edition.php';

define( 'ALTPOST_VERSION', '7.0.9' );
define( 'ALTPOST_FILE', __FILE__ );
define( 'ALTPOST_PATH', plugin_dir_path( __FILE__ ) );
define( 'ALTPOST_URL', plugin_dir_url( __FILE__ ) );
define( 'ALTPOST_OPTIONS_KEY', 'altpost_options' );
define( 'ALTPOST_LICENSE_KEY', 'altpost_license' );

/**
 * AltPost Managed API base URL (no trailing slash).
 *
 *     define( 'ALTPOST_API_URL', 'https://api.a63.ai/api/altpost/v1' );
 *
 * Local sandbox (mock responses when proxy is offline):
 *
 *     define( 'ALTPOST_DEV_MODE', true );
 *     define( 'ALTPOST_MOCK_MANAGED', true );
 *
 * Paddle Billing — see includes/class-altpost-paddle.php and paddle-config.sample.php.
 */
if ( ! defined( 'ALTPOST_API_URL' ) ) {
    define( 'ALTPOST_API_URL', 'https://api.a63.ai/api/altpost/v1' );
}

if ( ! defined( 'ALTPOST_DEV_MODE' ) ) {
    define( 'ALTPOST_DEV_MODE', false );
}

/**
 * Environment compatibility check.
 */
function altpost_env_ok() {
    $ok = true;

    if ( version_compare( PHP_VERSION, '8.0', '<' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-error"><p>';
            esc_html_e( 'AltPost requires PHP 8.0 or higher.', 'altpost' );
            echo '</p></div>';
        } );
        $ok = false;
    }

    global $wp_version;
    if ( version_compare( $wp_version, '6.0', '<' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-error"><p>';
            esc_html_e( 'AltPost requires WordPress 6.0 or higher.', 'altpost' );
            echo '</p></div>';
        } );
        $ok = false;
    }

    return $ok;
}

/**
 * Clear stale transients (mock caches, quota) after a plugin upgrade.
 */
function altpost_maybe_upgrade() {
    $stored = get_option( 'altpost_db_version', '' );
    if ( $stored === ALTPOST_VERSION ) {
        return;
    }

    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-shot upgrade cleanup of plugin transients by prefix.
    $wpdb->query(
        "DELETE FROM {$wpdb->options}
         WHERE option_name LIKE '_transient_altpost\_%'
            OR option_name LIKE '_transient_timeout_altpost\_%'"
    );
    delete_transient( 'altpost_managed_quota' );

    // 7.0.8+: default queue order is newest-first.
    if ( '' === $stored || version_compare( (string) $stored, '7.0.8', '<' ) ) {
        $opts = get_option( ALTPOST_OPTIONS_KEY, [] );
        if ( ! is_array( $opts ) ) {
            $opts = [];
        }
        $opts['queue_sort'] = 'newest';
        update_option( ALTPOST_OPTIONS_KEY, $opts, false );
    }

    update_option( 'altpost_db_version', ALTPOST_VERSION, false );
}

/**
 * Activation: seed default options.
 */
register_activation_hook( __FILE__, function () {
    if ( ! altpost_env_ok() ) {
        deactivate_plugins( plugin_basename( __FILE__ ) );
        return;
    }

    $defaults = [
        'model'              => 'standard',
        'language'           => 'en',
        'overwrite'          => 0,
        'ignore_filename_alt'=> 1,
        'max_length'         => 125,
        'timeout'            => 45,
        'brand_suffix'       => '',
        'auto_on_upload'     => 0,
        'deep_scan'          => 0,
        'use_context'        => 1,
        'daily_scan'         => 0,
        'generate_title_desc'=> 0,
        'queue_sort'         => 'newest',
    ];
    $opts = get_option( ALTPOST_OPTIONS_KEY, [] );
    update_option( ALTPOST_OPTIONS_KEY, wp_parse_args( $opts, $defaults ), false );

    if ( ! wp_next_scheduled( 'altpost_daily_license_check' ) ) {
        wp_schedule_event( time(), 'daily', 'altpost_daily_license_check' );
    }

    altpost_maybe_upgrade();
} );

/**
 * Deactivation: clear scheduled events.
 */
register_deactivation_hook( __FILE__, function () {
    wp_clear_scheduled_hook( 'altpost_daily_license_check' );
    wp_clear_scheduled_hook( 'altpost_broken_weekly_scan' );
    wp_clear_scheduled_hook( 'altpost_daily_scan' );
    wp_clear_scheduled_hook( 'altpost_bg_tick' );
} );

/**
 * Bootstrap plugin classes after all plugins are loaded.
 *
 * Translations: WordPress.org (and language packs) auto-load the `altpost`
 * text domain since WP 4.6 — no load_plugin_textdomain() call needed.
 */
add_action( 'plugins_loaded', function () {
    if ( ! altpost_env_ok() ) {
        return;
    }

    altpost_maybe_upgrade();

    require_once ALTPOST_PATH . 'includes/class-altpost-builders.php';
    ALTPOST_Builders::init();

    require_once ALTPOST_PATH . 'includes/class-altpost-redirects.php';
    ALTPOST_Redirects::init();

    $needs_admin_stack = is_admin()
        || wp_doing_ajax()
        || wp_doing_cron()
        || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
        || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
        || ( defined( 'WP_CLI' ) && WP_CLI );

    if ( $needs_admin_stack ) {
        require_once ALTPOST_PATH . 'includes/class-altpost-image.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-stats.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-license.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-managed.php';

        if ( ALTPOST_Edition::has_module( 'paddle' ) ) {
            require_once ALTPOST_PATH . 'includes/class-altpost-paddle.php';
        }

        if ( ALTPOST_Edition::has_module( 'context' ) ) {
            require_once ALTPOST_PATH . 'includes/class-altpost-context.php';
        }

        require_once ALTPOST_PATH . 'includes/class-altpost-processor.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-runner.php';

        if ( ALTPOST_Edition::has_module( 'background' ) ) {
            require_once ALTPOST_PATH . 'includes/class-altpost-background.php';
            ALTPOST_Background::init();
        }

        if ( ALTPOST_Edition::has_module( 'imagemanager' ) ) {
            require_once ALTPOST_PATH . 'includes/class-altpost-imagemanager.php';
        }

        if ( ALTPOST_Edition::has_module( 'broken' ) ) {
            require_once ALTPOST_PATH . 'includes/class-altpost-broken.php';
            ALTPOST_Broken::init_cron();
        }

        require_once ALTPOST_PATH . 'includes/class-altpost-admin.php';
    }
} );
