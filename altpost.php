<?php
/**
 * Plugin Name: AltPost – Free AI Alt Text, No API Keys
 * Plugin URI:  https://a63.ai/altpost
 * Description: Fix missing image alt text in bulk — AI vision, no API keys, free tier included. (WordPress.org free edition)
 * Version:     7.7.10
 * Author:      A63 Digital Limited
 * Author URI:  https://a63digital.com/
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: altpost
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Tested up to: 7.2
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/includes/edition.php';
require_once __DIR__ . '/includes/class-altpost-edition.php';

define( 'ALTPOST_VERSION', '7.7.10' );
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
    if ( version_compare( $wp_version, '6.2', '<' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-error"><p>';
            esc_html_e( 'AltPost requires WordPress 6.2 or higher.', 'altpost' );
            echo '</p></div>';
        } );
        $ok = false;
    }

    return $ok;
}

/**
 * Curated major languages for the Settings dropdown.
 * Keys are stable option values; values are English names the Managed API expects.
 *
 * @return array<string, string> code => English language name
 */
function altpost_major_languages() {
    return [
        'en'    => 'English',
        'de'    => 'German',
        'fr'    => 'French',
        'es'    => 'Spanish',
        'it'    => 'Italian',
        'pt'    => 'Portuguese',
        'pt-br' => 'Portuguese (Brazil)',
        'nl'    => 'Dutch',
        'pl'    => 'Polish',
        'sv'    => 'Swedish',
        'da'    => 'Danish',
        'nb'    => 'Norwegian',
        'fi'    => 'Finnish',
        'cs'    => 'Czech',
        'sk'    => 'Slovak',
        'hu'    => 'Hungarian',
        'ro'    => 'Romanian',
        'el'    => 'Greek',
        'tr'    => 'Turkish',
        'ru'    => 'Russian',
        'uk'    => 'Ukrainian',
        'ar'    => 'Arabic',
        'he'    => 'Hebrew',
        'hi'    => 'Hindi',
        'ja'    => 'Japanese',
        'ko'    => 'Korean',
        'zh-cn' => 'Chinese (Simplified)',
        'zh-tw' => 'Chinese (Traditional)',
        'th'    => 'Thai',
        'vi'    => 'Vietnamese',
        'id'    => 'Indonesian',
        'ms'    => 'Malay',
        'ca'    => 'Catalan',
        'bg'    => 'Bulgarian',
        'hr'    => 'Croatian',
        'sr'    => 'Serbian',
        'lt'    => 'Lithuanian',
        'lv'    => 'Latvian',
        'et'    => 'Estonian',
        'sl'    => 'Slovenian',
    ];
}

/**
 * Map WordPress site locale (get_locale()) to a major-language code.
 *
 * @param string|null $locale Optional locale; defaults to get_locale().
 * @return string Language code from altpost_major_languages().
 */
function altpost_site_default_language_code( $locale = null ) {
    $locale = null !== $locale ? (string) $locale : ( function_exists( 'get_locale' ) ? get_locale() : 'en_US' );
    $norm   = strtolower( str_replace( '_', '-', $locale ) );
    $langs  = altpost_major_languages();

    if ( isset( $langs[ $norm ] ) ) {
        return $norm;
    }

    // Common WordPress locale → code aliases.
    $aliases = [
        'en-us' => 'en', 'en-gb' => 'en', 'en-au' => 'en', 'en-ca' => 'en',
        'de-de' => 'de', 'de-at' => 'de', 'de-ch' => 'de',
        'fr-fr' => 'fr', 'fr-be' => 'fr', 'fr-ca' => 'fr',
        'es-es' => 'es', 'es-mx' => 'es', 'es-ar' => 'es', 'es-cl' => 'es', 'es-co' => 'es',
        'pt-pt' => 'pt', 'pt-br' => 'pt-br',
        'zh-cn' => 'zh-cn', 'zh-hans' => 'zh-cn', 'zh-sg' => 'zh-cn',
        'zh-tw' => 'zh-tw', 'zh-hant' => 'zh-tw', 'zh-hk' => 'zh-tw',
        'nb-no' => 'nb', 'nn-no' => 'nb', 'no' => 'nb',
        'nl-nl' => 'nl', 'nl-be' => 'nl',
        'it-it' => 'it', 'pl-pl' => 'pl', 'sv-se' => 'sv', 'da-dk' => 'da',
        'fi-fi' => 'fi', 'cs-cz' => 'cs', 'sk-sk' => 'sk', 'hu-hu' => 'hu',
        'ro-ro' => 'ro', 'el-gr' => 'el', 'tr-tr' => 'tr', 'ru-ru' => 'ru',
        'uk-ua' => 'uk', 'ar' => 'ar', 'he-il' => 'he', 'hi-in' => 'hi',
        'ja' => 'ja', 'ko-kr' => 'ko', 'th' => 'th', 'vi' => 'vi',
        'id-id' => 'id', 'ms-my' => 'ms',
    ];
    if ( isset( $aliases[ $norm ] ) ) {
        return $aliases[ $norm ];
    }

    $short = substr( $norm, 0, 2 );
    if ( isset( $langs[ $short ] ) ) {
        return $short;
    }

    return 'en';
}

/**
 * Normalize a saved language value (code, locale, or English name) to a major-language code.
 *
 * @param string $raw Saved option or user input.
 * @return string Language code, or '' if unrecognized.
 */
function altpost_normalize_language_code( $raw ) {
    $raw = trim( (string) $raw );
    if ( '' === $raw ) {
        return '';
    }

    $langs = altpost_major_languages();
    $key   = strtolower( str_replace( '_', '-', $raw ) );
    if ( isset( $langs[ $key ] ) ) {
        return $key;
    }

    // Match English API name (e.g. "French", "Chinese (Simplified)").
    foreach ( $langs as $code => $name ) {
        if ( 0 === strcasecmp( $name, $raw ) ) {
            return $code;
        }
    }

    // Locale-style leftovers (de_DE, fr-FR) — only accept if mapped to a known code
    // without using the generic English fallback for unknown strings.
    if ( preg_match( '/^[a-z]{2}([_-][a-z0-9]+)*$/i', $raw ) ) {
        $mapped = altpost_site_default_language_code( $raw );
        // site_default_language_code returns 'en' for unknowns; only trust it when
        // the input clearly looks like English or maps to a non-English code.
        if ( 'en' !== $mapped ) {
            return $mapped;
        }
        if ( 0 === strpos( $key, 'en' ) ) {
            return 'en';
        }
        $short = substr( $key, 0, 2 );
        if ( isset( $langs[ $short ] ) ) {
            return $short;
        }
    }

    return '';
}

/**
 * Effective AltPost generation language code (saved override or site default).
 *
 * @param array|null $opts Optional options array.
 * @return string
 */
function altpost_effective_language_code( $opts = null ) {
    if ( null === $opts ) {
        $opts = get_option( ALTPOST_OPTIONS_KEY, [] );
    }
    if ( ! is_array( $opts ) ) {
        $opts = [];
    }

    $saved = isset( $opts['language'] ) ? altpost_normalize_language_code( $opts['language'] ) : '';
    if ( '' !== $saved ) {
        return $saved;
    }

    return altpost_site_default_language_code();
}

/**
 * English language name for the Managed API.
 *
 * @param string $code_or_name Code or legacy name.
 * @return string
 */
function altpost_api_language_name( $code_or_name ) {
    $code  = altpost_normalize_language_code( $code_or_name );
    $langs = altpost_major_languages();
    if ( '' !== $code && isset( $langs[ $code ] ) ) {
        return $langs[ $code ];
    }
    if ( class_exists( 'ALTPOST_Multilingual' ) ) {
        return ALTPOST_Multilingual::api_language_name( $code_or_name );
    }
    $trimmed = trim( (string) $code_or_name );
    return '' !== $trimmed ? $trimmed : 'English';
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

    // 7.5.6+: fill title/caption/description alongside alt text.
    if ( '' === $stored || version_compare( (string) $stored, '7.5.6', '<' ) ) {
        $opts = get_option( ALTPOST_OPTIONS_KEY, [] );
        if ( ! is_array( $opts ) ) {
            $opts = [];
        }
        $opts['generate_title_desc'] = 1;
        update_option( ALTPOST_OPTIONS_KEY, $opts, false );
    }

    // 7.2.0+: batch history table + prune cron.
    require_once ALTPOST_PATH . 'includes/class-altpost-history.php';
    ALTPOST_History::install();

    // Clear stale Managed quota cache so Settings shows current free-tier limits (60/15).
    delete_transient( 'altpost_managed_quota' );
    delete_option( 'altpost_credits_cache' );

    // 7.6.5+: review-nudge tracking (activation time + successful generation count).
    altpost_ensure_review_tracking();

    update_option( 'altpost_db_version', ALTPOST_VERSION, false );
}

/**
 * Ensure activation timestamp exists and migrate legacy success counters
 * into a boolean "has generated" flag for the review nudge.
 *
 * Uses a one-shot EXISTS probe (not a counter) so sticky zeros / races cannot
 * seal an incorrect count. DB errors leave the probe unset so it can retry.
 */
function altpost_ensure_review_tracking() {
    if ( ! get_option( 'altpost_activated_at' ) ) {
        update_option( 'altpost_activated_at', time(), false );
    }

    // Legacy counter from 7.6.5–7.6.9 → boolean.
    $legacy = (int) get_option( 'altpost_success_count', 0 );
    if ( $legacy > 0 ) {
        update_option( 'altpost_has_generated', 1, false );
    }

    if ( get_option( 'altpost_has_generated' ) || get_option( 'altpost_has_generated_checked' ) ) {
        return;
    }

    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-shot EXISTS probe for review nudge.
    $found = $wpdb->get_var(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_altpost_generated_at' LIMIT 1"
    );

    // Transient DB failure: do not mark checked so a later request can retry.
    if ( null === $found && ! empty( $wpdb->last_error ) ) {
        return;
    }

    if ( $found ) {
        update_option( 'altpost_has_generated', 1, false );
    } else {
        update_option( 'altpost_has_generated_checked', 1, false );
    }
}

/**
 * Whether this site has completed at least one successful alt generation.
 */
function altpost_has_successful_generation() {
    if ( get_option( 'altpost_has_generated' ) ) {
        return true;
    }
    altpost_ensure_review_tracking();
    return (bool) get_option( 'altpost_has_generated' );
}

/**
 * Mark that a successful alt generation occurred (review nudge gate).
 */
function altpost_record_successful_generation() {
    update_option( 'altpost_has_generated', 1, false );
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
        'language'           => altpost_site_default_language_code(),
        'overwrite'          => 0,
        'ignore_filename_alt'=> 1,
        'max_length'         => 125,
        'timeout'            => 45,
        'brand_suffix'       => '',
        'auto_on_upload'     => 0,
        'deep_scan'          => 0,
        'use_context'        => 1,
        'daily_scan'         => 0,
        'generate_title_desc'=> 1,
        'queue_sort'         => 'newest',
        'sync_content_alt'   => 0,
        'sync_content_confirmed' => 0,
        'rename_files'       => 0,
    ];
    $opts = get_option( ALTPOST_OPTIONS_KEY, [] );
    update_option( ALTPOST_OPTIONS_KEY, wp_parse_args( $opts, $defaults ), false );

    if ( ! wp_next_scheduled( 'altpost_daily_license_check' ) ) {
        wp_schedule_event( time(), 'daily', 'altpost_daily_license_check' );
    }

    require_once ALTPOST_PATH . 'includes/class-altpost-history.php';
    ALTPOST_History::install();

    // Backfill success count from existing `_altpost_generated_at` meta when unset.
    // Do not seed 0 here — that would block the upgrade/backfill path on reactivate.
    altpost_ensure_review_tracking();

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
    wp_clear_scheduled_hook( 'altpost_prune_history' );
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
        require_once ALTPOST_PATH . 'includes/class-altpost-health.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-site-health.php';
        ALTPOST_Site_Health::init();
        require_once ALTPOST_PATH . 'includes/class-altpost-history.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-content-sync.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-report.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-multilingual.php';
        ALTPOST_Multilingual::init();
        require_once ALTPOST_PATH . 'includes/class-altpost-license.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-managed.php';

        add_action( ALTPOST_History::CRON_HOOK, [ 'ALTPOST_History', 'prune' ] );
        ALTPOST_History::schedule_prune();

        if ( ALTPOST_Edition::has_module( 'paddle' ) ) {
            require_once ALTPOST_PATH . 'includes/class-altpost-paddle.php';
        }

        if ( ALTPOST_Edition::has_module( 'context' ) ) {
            require_once ALTPOST_PATH . 'includes/class-altpost-context.php';
        }

        require_once ALTPOST_PATH . 'includes/class-altpost-processor.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-runner.php';
        require_once ALTPOST_PATH . 'includes/class-altpost-renamer.php';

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

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            require_once ALTPOST_PATH . 'includes/class-altpost-cli.php';
            ALTPOST_CLI::register();
        }
    }
} );
