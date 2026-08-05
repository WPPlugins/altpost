<?php
/**
 * ALTPOST_Admin — Admin pages, settings, and AJAX handlers.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_Admin {

    public function __construct() {
        add_action( 'admin_menu', [ $this, 'menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'admin_notices', [ $this, 'maybe_show_setup_notice' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'maybe_enqueue_setup_notice_script' ] );
        add_action( 'admin_notices', [ $this, 'maybe_show_quota_notice' ] );
        if ( ALTPOST_Edition::has_module( 'paddle' ) ) {
            add_action( 'admin_notices', [ 'ALTPOST_Paddle', 'maybe_admin_notice' ] );
        }

        // Hide other plugins' admin notices on AltPost screens.
        add_action( 'in_admin_header', [ $this, 'suppress_foreign_admin_notices' ], 1 );

        // AJAX handlers.
        add_action( 'wp_ajax_altpost_run_batch',       [ $this, 'ajax_run_batch' ] );
        add_action( 'wp_ajax_altpost_queue_preview',   [ $this, 'ajax_queue_preview' ] );
        add_action( 'wp_ajax_altpost_pause',           [ $this, 'ajax_pause' ] );
        add_action( 'wp_ajax_altpost_stop',            [ $this, 'ajax_stop' ] );
        add_action( 'wp_ajax_altpost_stats',           [ $this, 'ajax_stats' ] );
        add_action( 'wp_ajax_altpost_rerun_single',    [ $this, 'ajax_rerun_single' ] );
        add_action( 'wp_ajax_altpost_rollback_single', [ $this, 'ajax_rollback_single' ] );
        add_action( 'wp_ajax_altpost_save_alt',        [ $this, 'ajax_save_alt' ] );
        add_action( 'wp_ajax_altpost_register_free',   [ $this, 'ajax_register_free' ] );
        if ( ! ALTPOST_Edition::is_org() ) {
            add_action( 'wp_ajax_altpost_activate_license', [ $this, 'ajax_activate_license' ] );
            add_action( 'wp_ajax_altpost_deactivate_license', [ $this, 'ajax_deactivate_license' ] );
        }
        add_action( 'wp_ajax_altpost_modal_regenerate',  [ $this, 'ajax_modal_regenerate' ] );
        add_action( 'wp_ajax_altpost_attachment_summary', [ $this, 'ajax_attachment_summary' ] );

        add_action( 'wp_ajax_altpost_dismiss_setup_notice',   [ $this, 'ajax_dismiss_setup_notice' ] );

        if ( ALTPOST_Edition::has_module( 'imagemanager' ) ) {
            // Image Manager AJAX
            add_action( 'wp_ajax_altpost_im_search',     [ $this, 'ajax_im_search' ] );
            add_action( 'wp_ajax_altpost_im_get_images', [ $this, 'ajax_im_get_images' ] );
            add_action( 'wp_ajax_altpost_im_replace',    [ $this, 'ajax_im_replace' ] );
            add_action( 'wp_ajax_altpost_im_regen_alt',  [ $this, 'ajax_im_regen_alt' ] );
        }

        if ( ALTPOST_Edition::has_module( 'broken' ) ) {
            // Broken Image Scanner AJAX
            add_action( 'wp_ajax_altpost_broken_start', [ $this, 'ajax_broken_start' ] );
            add_action( 'wp_ajax_altpost_broken_tick',  [ $this, 'ajax_broken_tick' ] );
            add_action( 'wp_ajax_altpost_broken_stop',  [ $this, 'ajax_broken_stop' ] );
            add_action( 'wp_ajax_altpost_broken_fix',   [ $this, 'ajax_broken_fix'  ] );
            add_action( 'wp_ajax_altpost_broken_usage', [ $this, 'ajax_broken_usage' ] );
            add_action( 'wp_ajax_altpost_broken_bulk',  [ $this, 'ajax_broken_bulk'  ] );
        }

        // "Settings" link on the plugins list row.
        add_filter( 'plugin_action_links_' . plugin_basename( ALTPOST_FILE ), [ $this, 'plugin_action_links' ] );

        // Enqueue small script on media library screens for the Regenerate button.
        add_action( 'admin_enqueue_scripts', [ $this, 'media_assets' ] );

        // Sidebar menu icon styles (must load on all admin screens, not only AltPost pages).
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_menu_icon_styles' ] );
    }

    /**
     * Add Settings / Upgrade links on the Plugins list page.
     *
     * @param array $links Existing action links.
     * @return array
     */
    public function plugin_action_links( $links ) {
        $extra = [
            '<a href="' . esc_url( admin_url( 'admin.php?page=altpost-settings' ) ) . '">' . esc_html__( 'Settings', 'altpost' ) . '</a>',
        ];

        // Soft upsell on WordPress.org free edition (and unpaid Pro installs).
        $show_upgrade = ALTPOST_Edition::is_org() || ! ALTPOST_License::has_paid_license();
        if ( $show_upgrade ) {
            if ( ALTPOST_Edition::is_org() ) {
                $upgrade_url = ALTPOST_Edition::pro_url( 'plugins_list' );
                $extra[]     = '<a href="' . esc_url( $upgrade_url ) . '" target="_blank" rel="noopener"><strong>' . esc_html__( 'Upgrade to Pro', 'altpost' ) . '</strong></a>';
            } else {
                $extra[] = '<a href="' . esc_url( ALTPOST_Edition::pricing_admin_url() ) . '"><strong>' . esc_html__( 'Upgrade to Pro', 'altpost' ) . '</strong></a>';
            }
        }

        return array_merge( $extra, $links );
    }

    /**
     * Whether the current admin screen is an AltPost page.
     *
     * @return bool
     */
    private function is_altpost_admin_screen() {
        if ( empty( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
            return false;
        }

        $page = sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        return 0 === strpos( $page, 'altpost' );
    }

    /**
     * Remove other plugins' admin notices on AltPost screens; keep ours.
     */
    public function suppress_foreign_admin_notices() {
        if ( ! $this->is_altpost_admin_screen() ) {
            return;
        }

        remove_all_actions( 'admin_notices' );
        remove_all_actions( 'all_admin_notices' );
        remove_all_actions( 'user_admin_notices' );
        remove_all_actions( 'network_admin_notices' );

        add_action( 'admin_notices', [ $this, 'maybe_show_setup_notice' ] );
        add_action( 'admin_notices', [ $this, 'maybe_show_quota_notice' ] );
        if ( ALTPOST_Edition::has_module( 'paddle' ) && class_exists( 'ALTPOST_Paddle' ) ) {
            add_action( 'admin_notices', [ 'ALTPOST_Paddle', 'maybe_admin_notice' ] );
        }
    }

    /**
     * Enqueue a tiny helper script on media library screens.
     * Scope is tightly limited so it never runs on front-end pages.
     */
    public function media_assets( $hook ) {
        // Only load on upload.php, post.php, post-new.php (where media modals live).
        if ( ! in_array( $hook, [ 'upload.php', 'post.php', 'post-new.php' ], true ) ) {
            return;
        }

        if ( ! current_user_can( 'upload_files' ) ) {
            return;
        }

        wp_enqueue_script(
            'altpost-media',
            ALTPOST_URL . 'assets/js/media.js',
            [ 'jquery', 'media-views' ],
            ALTPOST_VERSION,
            true
        );

        wp_localize_script( 'altpost-media', 'ALTPOST_MEDIA', [
            'ajax'  => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'altpost' ),
            'i18n'  => [
                'regenerate' => __( 'Regenerate with AI', 'altpost' ),
                'working'    => __( 'Generating…', 'altpost' ),
                'failed'     => __( 'Failed', 'altpost' ),
                'done'       => __( 'Updated', 'altpost' ),
            ],
        ] );
    }

    /* ============================================================
     * Menu
     * ============================================================ */

    public function menu() {
        $cap = 'manage_options';

        add_menu_page(
            __( 'AltPost', 'altpost' ),
            __( 'AltPost', 'altpost' ),
            $cap,
            'altpost-dashboard',
            [ $this, 'render_dashboard' ],
            'none',
            63
        );

        add_submenu_page( 'altpost-dashboard', __( 'Dashboard',     'altpost' ), __( 'Dashboard',     'altpost' ), $cap, 'altpost-dashboard', [ $this, 'render_dashboard' ] );

        if ( ALTPOST_Edition::has_module( 'imagemanager' ) ) {
            add_submenu_page( 'altpost-dashboard', __( 'Image Manager', 'altpost' ), __( 'Image Manager', 'altpost' ), $cap, 'altpost-images', [ $this, 'render_image_manager' ] );
        }

        if ( ALTPOST_Edition::has_module( 'broken' ) ) {
            add_submenu_page( 'altpost-dashboard', __( 'Broken Images', 'altpost' ), __( 'Broken Images', 'altpost' ), $cap, 'altpost-broken', [ $this, 'render_broken' ] );
        }

        add_submenu_page( 'altpost-dashboard', __( 'Settings', 'altpost' ), __( 'Settings', 'altpost' ), $cap, 'altpost-settings', [ $this, 'render_settings' ] );

        if ( ALTPOST_Edition::is_org() ) {
            add_submenu_page( 'altpost-dashboard', __( 'Upgrade', 'altpost' ), __( 'Upgrade', 'altpost' ), $cap, 'altpost-upgrade', [ $this, 'render_upgrade' ] );
        } else {
            add_submenu_page( 'altpost-dashboard', __( 'Pricing', 'altpost' ), __( 'Pricing', 'altpost' ), $cap, 'altpost-pricing', [ $this, 'render_pricing' ] );
            add_submenu_page( 'altpost-dashboard', __( 'License', 'altpost' ), __( 'License', 'altpost' ), $cap, 'altpost-license', [ $this, 'render_license' ] );
        }
        // Hidden page (no menu link) — accessible via URL only, used by the
        // first-run notice and the "Setup Wizard" button on the Settings page.
        add_submenu_page( null, __( 'Setup Wizard', 'altpost' ), __( 'Setup Wizard', 'altpost' ), $cap, 'altpost-setup', [ $this, 'render_setup_wizard' ] );
    }

    /**
     * Brand asset URLs (SVG logo + icon from assets/images/).
     */
    private function brand_logo_url( $variant = 'logo' ) {
        $file = ( 'icon' === $variant ) ? 'icon.svg' : 'logo.svg';
        return ALTPOST_URL . 'assets/images/' . $file;
    }

    /**
     * CSS background icon for the wp-admin sidebar (SVG data URIs often fail in WP menus).
     */
    public function enqueue_admin_menu_icon_styles() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $icon_url = $this->brand_logo_url( 'icon' );
        $css      = '#adminmenu .toplevel_page_altpost-dashboard .wp-menu-image{'
            . 'background:transparent url(' . esc_url_raw( $icon_url ) . ') no-repeat center 9px !important;'
            . 'background-size:20px 20px !important;}'
            . '#adminmenu .toplevel_page_altpost-dashboard .wp-menu-image::before,'
            . '#adminmenu .toplevel_page_altpost-dashboard .wp-menu-image img{display:none !important;}'
            . '#adminmenu .toplevel_page_altpost-dashboard:hover .wp-menu-image,'
            . '#adminmenu .toplevel_page_altpost-dashboard.wp-has-current-submenu .wp-menu-image,'
            . '#adminmenu .toplevel_page_altpost-dashboard.current .wp-menu-image{opacity:1;}'
            . '.folded #adminmenu .toplevel_page_altpost-dashboard .wp-menu-image{background-position:center center !important;}';

        wp_register_style( 'altpost-admin-menu-icon', false, [], ALTPOST_VERSION );
        wp_enqueue_style( 'altpost-admin-menu-icon' );
        wp_add_inline_style( 'altpost-admin-menu-icon', $css );
    }

    /**
     * Full AltPost brand bar — icon + HTML wordmark (reliable in wp-admin; logo.svg fonts often fail).
     *
     * @param string $badges_html Optional HTML for plan badges (dashboard).
     */
    private function render_brand_header( $badges_html = '' ) {
        ?>
        <div class="altpost-header">
            <div class="altpost-header-brand altpost-brand-lockup">
                <img
                    src="<?php echo esc_url( $this->brand_logo_url( 'icon' ) ); ?>"
                    alt=""
                    class="altpost-brand-mark"
                    width="48"
                    height="48"
                />
                <div class="altpost-brand-copy">
                    <span class="altpost-brand-name">AltPost</span>
                    <span class="altpost-brand-tagline"><?php esc_html_e( 'Image SEO for WordPress', 'altpost' ); ?></span>
                </div>
            </div>
            <?php if ( $badges_html ) : ?>
                <div class="altpost-badges"><?php echo $badges_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped fragments in caller ?></div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Page opener: full logo, then nav tabs handle the screen name.
     *
     * @param string $title Accessible screen title (visually hidden; shown in nav tab).
     */
    private function render_page_header( $title ) {
        $this->render_brand_header();
        echo '<h1 class="screen-reader-text">' . esc_html( $title ) . '</h1>';
    }

    /* ============================================================
     * Assets
     * ============================================================ */

    public function assets( $hook ) {
        if ( false === strpos( $hook, 'altpost' ) ) {
            return;
        }

        $opts = get_option( ALTPOST_OPTIONS_KEY, [] );

        wp_enqueue_style( 'altpost-admin', ALTPOST_URL . 'assets/css/admin.css', [], ALTPOST_VERSION );
        wp_enqueue_script( 'altpost-admin', ALTPOST_URL . 'assets/js/admin.js', [ 'jquery' ], ALTPOST_VERSION, true );

        $paddle_data = ALTPOST_Edition::has_module( 'paddle' ) && class_exists( 'ALTPOST_Paddle' )
            ? ALTPOST_Paddle::localize_data()
            : [];

        // Image Manager + Broken Scanner + Settings (fallback image picker) need the media uploader.
        $needs_media = ( ALTPOST_Edition::has_module( 'imagemanager' ) && false !== strpos( $hook, 'altpost-images' ) )
            || ( ALTPOST_Edition::has_module( 'broken' ) && false !== strpos( $hook, 'altpost-broken' ) )
            || false !== strpos( $hook, 'altpost-settings' );

        if ( $needs_media ) {
            wp_enqueue_media();
        }

        if ( ALTPOST_Edition::has_module( 'imagemanager' )
          && ( false !== strpos( $hook, 'altpost-images' )
            || ( ALTPOST_Edition::has_module( 'broken' ) && false !== strpos( $hook, 'altpost-broken' ) )
            || false !== strpos( $hook, 'altpost-settings' ) ) ) {
            wp_enqueue_script( 'altpost-image-manager', ALTPOST_URL . 'assets/js/image-manager.js', [ 'jquery', 'media-views' ], ALTPOST_VERSION, true );
        }

        if ( false !== strpos( $hook, 'altpost-setup' ) ) {
            wp_enqueue_script(
                'altpost-setup',
                ALTPOST_URL . 'assets/js/setup.js',
                [ 'jquery' ],
                ALTPOST_VERSION,
                true
            );
        }

        $pricing_url = ALTPOST_Edition::pricing_admin_url();
        $upgrade_url = ALTPOST_Edition::is_org() ? ALTPOST_Edition::upgrade_url() : $pricing_url;

        $localize = [
            'ajax'       => admin_url( 'admin-ajax.php' ),
            'nonce'      => wp_create_nonce( 'altpost' ),
            'dev_mode'   => defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE,
            'licensed'   => ALTPOST_License::has_paid_license(),
            'registered' => ALTPOST_License::is_free_registered(),
            'can_generate' => ALTPOST_License::can_generate(),
            'plan'       => ALTPOST_License::get_plan(),
            'plan_label' => ALTPOST_License::plan_label(),
            'is_org'     => ALTPOST_Edition::is_org(),
            'quota'      => [
                'used'      => ALTPOST_License::monthly_usage(),
                'limit'     => ALTPOST_License::monthly_quota(),
                'remaining' => ALTPOST_License::remaining_quota(),
            ],
            'setup_url'  => admin_url( 'admin.php?page=altpost-setup' ),
            'dashboard_url' => admin_url( 'admin.php?page=altpost-dashboard' ),
            'i18n'       => [
                'running'   => __( 'Running…',          'altpost' ),
                'done'      => __( 'Done',              'altpost' ),
                'paused'    => __( 'Paused',            'altpost' ),
                'stopped'   => __( 'Stopped',           'altpost' ),
                'failed'    => __( 'Failed',            'altpost' ),
                'checking'  => __( 'Checking…',         'altpost' ),
                'valid'     => __( 'Valid',             'altpost' ),
                'invalid'   => __( 'Invalid',           'altpost' ),
                'saved'     => __( 'Saved',             'altpost' ),
                'confirmRb'     => __( 'Roll back to the previous alt text?', 'altpost' ),
                'quota_reached'       => __( 'Monthly quota reached. Upgrade your plan to continue.', 'altpost' ),
                'registration_required' => __( 'Register your email to use the free tier.', 'altpost' ),
                'open_setup'          => __( 'Open setup wizard', 'altpost' ),
                'select_images'       => __( 'Select at least one image to run.', 'altpost' ),
                'queue_empty'         => __( 'No images need alt text right now.', 'altpost' ),
                'queue_loading'       => __( 'Loading queue…', 'altpost' ),
                /* translators: 1: remaining credits (or infinity symbol), 2: number of selected images */
                'credits_selected'    => __( '%1$s credits left — %2$s selected', 'altpost' ),
                'invalid_license'     => __( 'Your license key isn\'t recognised. Re-enter it on the License page.', 'altpost' ),
                'license_suspended'   => __( 'Your license has been suspended. Please contact support@a63.ai.', 'altpost' ),
                'rate_limited'        => __( 'Too many requests. Pausing briefly…', 'altpost' ),
                'provider_error'      => __( 'AI provider is temporarily unavailable. Retrying…', 'altpost' ),
                'service_unavailable' => __( 'AltPost is temporarily down. Retrying…', 'altpost' ),
                'network_error'       => __( 'Can\'t reach AltPost. Check your internet connection.', 'altpost' ),
                'open_license'        => __( 'Open License page', 'altpost' ),
                'upgrade'             => __( 'Upgrade', 'altpost' ),
                'email_required'      => __( 'Please enter your email address.', 'altpost' ),
                'consent_required'    => __( 'Please agree to receive product updates before continuing.', 'altpost' ),
                'registering'         => __( 'Registering…', 'altpost' ),
                'registration_failed' => __( 'Registration failed. Please try again.', 'altpost' ),
                'license_required'    => __( 'Please enter a license key.', 'altpost' ),
                'activating'          => __( 'Activating…', 'altpost' ),
                'activation_failed'   => __( 'Activation failed.', 'altpost' ),
                'no_fallback'         => __( 'No fallback image set', 'altpost' ),
                'choose_fallback'     => __( 'Choose fallback image', 'altpost' ),
                'use_fallback'        => __( 'Use this image', 'altpost' ),
            ],
            'pricing_url' => $pricing_url,
            'license_url' => ALTPOST_Edition::license_admin_url(),
            'upgrade_url' => $upgrade_url,
            'paddle'      => array_merge(
                [
                    'configured' => ALTPOST_Edition::has_module( 'paddle' ) && class_exists( 'ALTPOST_Paddle' ) && ALTPOST_Paddle::is_configured(),
                ],
                $paddle_data
            ),
            'rollbacks'   => [
                'remaining' => ALTPOST_License::remaining_rollbacks(),
                'unlimited' => ALTPOST_License::can( 'unlimited_rollback' ),
            ],
        ];

        wp_localize_script( 'altpost-admin', 'ALTPOST', $localize );

        if ( wp_script_is( 'altpost-setup', 'enqueued' ) ) {
            wp_localize_script( 'altpost-setup', 'ALTPOST', $localize );
        }

    }

    /* ============================================================
     * Settings
     * ============================================================ */

    public function register_settings() {
        register_setting( ALTPOST_OPTIONS_KEY, ALTPOST_OPTIONS_KEY, [
            'sanitize_callback' => [ $this, 'sanitize_options' ],
        ] );

        add_settings_section( 'altpost_managed', __( 'AltPost Managed', 'altpost' ), [ $this, 'section_managed_intro' ], 'altpost' );
        add_settings_field( 'managed_status', __( 'Account', 'altpost' ), [ $this, 'field_managed_status' ], 'altpost', 'altpost_managed' );
        add_settings_field( 'model', __( 'Quality Tier', 'altpost' ), [ $this, 'field_model' ], 'altpost', 'altpost_managed' );
        add_settings_field( 'timeout', __( 'Request Timeout', 'altpost' ), [ $this, 'field_timeout' ], 'altpost', 'altpost_managed' );

        if ( ALTPOST_Edition::has_module( 'context' ) ) {
            add_settings_section( 'altpost_context', __( 'SEO Context', 'altpost' ), [ $this, 'section_context_intro' ], 'altpost' );
            add_settings_field( 'use_context', __( 'Use Page / Post / Product Context', 'altpost' ), [ $this, 'field_use_context' ], 'altpost', 'altpost_context' );
            add_settings_field( 'deep_scan', __( 'Deep Content Scan', 'altpost' ), [ $this, 'field_deep_scan' ], 'altpost', 'altpost_context' );
        }

        add_settings_section( 'altpost_output', __( 'Output Formatting', 'altpost' ), '__return_false', 'altpost' );
        add_settings_field( 'language', __( 'Language', 'altpost' ), [ $this, 'field_language' ], 'altpost', 'altpost_output' );
        add_settings_field( 'max_length', __( 'Max Alt Length', 'altpost' ), [ $this, 'field_max_length' ], 'altpost', 'altpost_output' );
        add_settings_field( 'brand_suffix', __( 'Brand Suffix', 'altpost' ), [ $this, 'field_brand_suffix' ], 'altpost', 'altpost_output' );

        if ( ! ALTPOST_Edition::is_org() ) {
            add_settings_field( 'generate_title_desc', __( 'Generate Title & Description', 'altpost' ), [ $this, 'field_generate_title_desc' ], 'altpost', 'altpost_output' );
        }

        add_settings_section( 'altpost_behave', __( 'Behavior', 'altpost' ), '__return_false', 'altpost' );
        add_settings_field( 'overwrite', __( 'Overwrite Existing', 'altpost' ), [ $this, 'field_overwrite' ], 'altpost', 'altpost_behave' );
        add_settings_field( 'ignore_filename_alt', __( 'Treat Filename As Empty', 'altpost' ), [ $this, 'field_ignore_filename' ], 'altpost', 'altpost_behave' );

        if ( ALTPOST_Edition::has_module( 'background' ) ) {
            add_settings_field( 'auto_on_upload', __( 'Auto-Generate On Upload', 'altpost' ), [ $this, 'field_auto_upload' ], 'altpost', 'altpost_behave' );
            add_settings_field( 'daily_scan', __( 'Daily Auto-Scan', 'altpost' ), [ $this, 'field_daily_scan' ], 'altpost', 'altpost_behave' );
        }

        if ( ALTPOST_Edition::has_module( 'broken' ) ) {
            add_settings_section( 'altpost_broken', __( 'Broken Image Defaults', 'altpost' ), [ $this, 'section_broken_intro' ], 'altpost' );
            add_settings_field( 'fallback_image', __( 'Fallback Image', 'altpost' ), [ $this, 'field_fallback_image' ], 'altpost', 'altpost_broken' );
            add_settings_field( 'broken_auto_scan', __( 'Weekly Auto-Scan', 'altpost' ), [ $this, 'field_broken_auto_scan' ], 'altpost', 'altpost_broken' );
            add_settings_field( 'broken_email', __( 'Notification Email', 'altpost' ), [ $this, 'field_broken_email' ], 'altpost', 'altpost_broken' );
        }

        add_settings_section( 'altpost_privacy', __( 'Privacy & Data', 'altpost' ), [ $this, 'section_privacy_intro' ], 'altpost' );
    }

    public function sanitize_options( $input ) {
        $current = get_option( ALTPOST_OPTIONS_KEY, [] );
        $out     = is_array( $current ) ? $current : [];

        // Managed mode: no provider/API-key storage. Drop any legacy BYOK keys
        // that may linger from a pre-7.0 install so they don't sit encrypted in options.
        unset( $out['provider'], $out['api_key'], $out['api_keys'] );

        // Accept both tier slugs (new) and legacy concrete model names so an
        // upgrade from a pre-5.5 install doesn't reset the user's preference.
        $allowed_models = [ 'standard', 'premium', 'gpt-4o-mini', 'gpt-4o' ];
        $raw_model      = isset( $input['model'] ) ? (string) $input['model'] : 'standard';
        if ( ! in_array( $raw_model, $allowed_models, true ) ) {
            $raw_model = 'standard';
        }
        // Normalise legacy values to the new tier slugs on save.
        $legacy_to_tier = [ 'gpt-4o-mini' => 'standard', 'gpt-4o' => 'premium' ];
        $out['model']   = $legacy_to_tier[ $raw_model ] ?? $raw_model;
        $out['language']     = isset( $input['language'] ) ? sanitize_text_field( $input['language'] ) : 'en';
        $out['brand_suffix'] = isset( $input['brand_suffix'] ) ? sanitize_text_field( $input['brand_suffix'] ) : '';
        $out['max_length']   = isset( $input['max_length'] ) ? max( 60, min( 250, (int) $input['max_length'] ) ) : 125;
        $out['timeout']      = isset( $input['timeout'] ) ? max( 10, min( 120, (int) $input['timeout'] ) ) : 45;
        $out['overwrite']            = ! empty( $input['overwrite'] ) ? 1 : 0;
        $out['ignore_filename_alt']  = ! empty( $input['ignore_filename_alt'] ) ? 1 : 0;
        $out['auto_on_upload']       = ! empty( $input['auto_on_upload'] ) ? 1 : 0;
        $out['dark_mode']            = 0; // Dark mode removed; keep option cleared for upgrades.
        $out['use_context']          = ! empty( $input['use_context'] ) ? 1 : 0;
        $out['deep_scan']            = ! empty( $input['deep_scan'] ) ? 1 : 0;
        $out['daily_scan']           = ! empty( $input['daily_scan'] ) ? 1 : 0;
        $out['generate_title_desc']  = ! empty( $input['generate_title_desc'] ) ? 1 : 0;
        $out['broken_auto_scan']     = ! empty( $input['broken_auto_scan'] ) ? 1 : 0;
        $out['broken_email']         = isset( $input['broken_email'] ) ? sanitize_email( $input['broken_email'] ) : '';

        // Fallback image is stored as its own option via ALTPOST_Redirects so it's
        // accessible without loading the full options array on every front-end request.
        if ( isset( $input['fallback_image'] ) && class_exists( 'ALTPOST_Redirects' ) ) {
            ALTPOST_Redirects::set_fallback_id( (int) $input['fallback_image'] );
        }

        // Sync cron schedules whenever settings are saved.
        if ( class_exists( 'ALTPOST_Background' ) ) {
            ALTPOST_Background::sync_daily_schedule();
        }
        if ( class_exists( 'ALTPOST_Broken' ) ) {
            ALTPOST_Broken::sync_schedule();
        }

        return $out;
    }

    /* ----- Settings field renderers ----- */

    /**
     * Intro for the AltPost Managed section. No API keys — A63 runs the AI.
     */
    public function section_managed_intro() {
        echo '<p class="description" style="max-width:720px;">';
        esc_html_e( 'AltPost handles all the AI for you — no API keys, no separate billing. Start free with 10 images per month, or add a license key anytime to unlock more.', 'altpost' );
        echo '</p>';
    }

    /**
     * Account status: plan badge + credits used this month, synced from the
     * AltPost Managed proxy. Read-only — managed by your subscription.
     */
    public function field_managed_status() {
        $plan       = ALTPOST_License::get_plan();
        $plan_label = ALTPOST_License::plan_label( $plan );
        $licensed   = ALTPOST_License::has_paid_license();
        $used       = ALTPOST_License::monthly_usage();
        $limit      = ALTPOST_License::monthly_quota();
        $days       = ALTPOST_License::days_until_reset();

        $badge_class = 'free' === $plan ? 'altpost-badge-warn' : 'altpost-badge-ok';
        echo '<p><span class="altpost-badge ' . esc_attr( $badge_class ) . '">'
            . esc_html( strtoupper( $plan_label ) ) . ' ' . esc_html__( 'PLAN', 'altpost' ) . '</span></p>';

        if ( $limit > 0 ) {
            echo '<p>' . sprintf(
                /* translators: 1: used, 2: limit */
                esc_html__( 'Used %1$s of %2$s credits this month.', 'altpost' ),
                '<strong>' . esc_html( number_format_i18n( $used ) ) . '</strong>',
                '<strong>' . esc_html( number_format_i18n( $limit ) ) . '</strong>'
            );
            if ( null !== $days ) {
                echo ' ' . sprintf(
                    /* translators: %d: days */
                    esc_html( _n( 'Resets in %d day.', 'Resets in %d days.', $days, 'altpost' ) ),
                    (int) $days
                );
            }
            echo '</p>';
        } else {
            echo '<p>' . esc_html__( 'Unlimited credits (developer mode).', 'altpost' ) . '</p>';
        }

        if ( ! $licensed && ! ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) ) {
            if ( ALTPOST_License::is_free_registered() ) {
                $reg = ALTPOST_License::get_free_registration();
                if ( ! empty( $reg['email'] ) ) {
                    echo '<p class="description">' . sprintf(
                        /* translators: %s: registered email */
                        esc_html__( 'Registered as %s.', 'altpost' ),
                        '<strong>' . esc_html( $reg['email'] ) . '</strong>'
                    ) . '</p>';
                }
            } else {
                echo '<p class="description" style="color:#d63638;">'
                    . esc_html__( 'Free tier requires email registration before you can generate alt text.', 'altpost' )
                    . ' <a href="' . esc_url( admin_url( 'admin.php?page=altpost-setup' ) ) . '">'
                    . esc_html__( 'Complete setup', 'altpost' ) . ' &rarr;</a></p>';
            }
            echo '<p class="description">'
                . esc_html__( 'You are on the free tier — no license key needed. Upgrade anytime for more credits and features.', 'altpost' )
                . ' <a href="' . esc_url( ALTPOST_Edition::pricing_admin_url() ) . '">'
                . esc_html__( 'View plans', 'altpost' ) . ' &rarr;</a></p>';
        } else {
            echo '<p class="description">'
                . esc_html__( 'No API key required — AltPost Managed runs the AI for you.', 'altpost' )
                . ' <a href="' . esc_url( ALTPOST_Edition::license_admin_url() ) . '">'
                . esc_html__( 'Manage license', 'altpost' ) . ' &rarr;</a></p>';
        }
    }

    public function field_model() {
        // Resolve via the processor so we always reflect what the runner
        // will actually use (handles legacy values + plan gating).
        $val      = ALTPOST_Processor::current_tier();
        $can_prem = ALTPOST_License::can( 'model_gpt4o' );

        $tiers = [
            'standard' => [
                'label'   => __( 'Standard — fast & efficient (recommended)', 'altpost' ),
                'desc'    => __( 'Best balance of speed and cost. Suitable for product photos, blog images, and most use cases.', 'altpost' ),
                'gated'   => false,
            ],
            'premium' => [
                'label'   => __( 'Premium — higher accuracy', 'altpost' )
                            . ( $can_prem ? '' : ' 🔒' ),
                'desc'    => __( 'More detailed and nuanced descriptions. Recommended for editorial photography and complex scenes.', 'altpost' ),
                'gated'   => ! $can_prem,
            ],
        ];

        echo '<select name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[model]" id="altpost-model-select">';
        foreach ( $tiers as $key => $tier ) {
            echo '<option value="' . esc_attr( $key ) . '" data-desc="' . esc_attr( $tier['desc'] ) . '"';
            selected( $val, $key );
            disabled( $tier['gated'], true );
            echo '>' . esc_html( $tier['label'] ) . '</option>';
        }
        echo '</select>';

        // Show only the active tier's description.
        echo '<p class="description" id="altpost-model-desc">' . esc_html( $tiers[ isset( $tiers[ $val ] ) ? $val : 'standard' ]['desc'] ) . '</p>';

        if ( ! $can_prem ) {
            echo '<p class="description" style="color:#d63638;">'
                . esc_html__( 'Premium quality requires AltPost Pro.', 'altpost' )
                . ' ';
            if ( ALTPOST_Edition::is_org() ) {
                ALTPOST_Edition::render_upgrade_link( __( 'Upgrade', 'altpost' ) . ' →', 'description' );
            } else {
                echo '<a href="' . esc_url( ALTPOST_Edition::pricing_admin_url() ) . '">'
                    . esc_html__( 'Upgrade', 'altpost' ) . ' &rarr;</a>';
            }
            echo '</p>';
        }
    }

    public function field_timeout() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = isset( $o['timeout'] ) ? (int) $o['timeout'] : 45;
        echo '<input type="number" min="10" max="120" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[timeout]" value="' . esc_attr( $val ) . '" class="small-text" /> ' . esc_html__( 'seconds (10–120)', 'altpost' );
    }

    public function field_language() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = isset( $o['language'] ) ? $o['language'] : 'en';
        echo '<input type="text" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[language]" value="' . esc_attr( $val ) . '" class="regular-text" placeholder="en, es, fr, de…" />';
        echo '<p class="description">' . esc_html__( 'Language code or name. Example: en, es, fr, de.', 'altpost' ) . '</p>';
    }

    public function field_max_length() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = isset( $o['max_length'] ) ? (int) $o['max_length'] : 125;
        echo '<input type="number" min="60" max="250" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[max_length]" value="' . esc_attr( $val ) . '" class="small-text" /> ' . esc_html__( 'characters (60–250)', 'altpost' );
    }

    public function field_brand_suffix() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = isset( $o['brand_suffix'] ) ? $o['brand_suffix'] : '';
        echo '<input type="text" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[brand_suffix]" value="' . esc_attr( $val ) . '" class="regular-text" placeholder="e.g. A63 Digital" />';
        echo '<p class="description">' . esc_html__( 'Optional text appended after an em-dash.', 'altpost' ) . '</p>';
    }

    public function field_generate_title_desc() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = ! empty( $o['generate_title_desc'] );
        $can = ALTPOST_License::can( 'title_description' );

        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[generate_title_desc]" value="1" ';
        checked( $val, true );
        disabled( ! $can, true );
        echo ' /> ';
        esc_html_e( 'Also generate Image Title and Description (in addition to alt text)', 'altpost' );
        echo '</label>';

        if ( ! $can ) {
            echo '<p class="description" style="color:#d63638;">'
                . esc_html__( 'Requires Standard or Max plan.', 'altpost' )
                . ' <a href="' . esc_url( ALTPOST_Edition::pricing_admin_url() ) . '">'
                . esc_html__( 'Upgrade', 'altpost' ) . ' &rarr;</a></p>';
        } else {
            echo '<p class="description">' . esc_html__( 'Fills the WordPress attachment Title (max 60 chars) and Description (1-2 sentences) at the same time as alt text. Uses one API call so cost is the same.', 'altpost' ) . '</p>';
        }
    }

    public function field_overwrite() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = ! empty( $o['overwrite'] );
        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[overwrite]" value="1" ';
        checked( $val, true );
        echo ' /> ' . esc_html__( 'Replace existing alt text when present', 'altpost' ) . '</label>';
    }

    public function field_ignore_filename() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = ! empty( $o['ignore_filename_alt'] );
        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[ignore_filename_alt]" value="1" ';
        checked( $val, true );
        echo ' /> ' . esc_html__( 'Treat alt text that looks like a filename (e.g. IMG_1234.jpg) as missing', 'altpost' ) . '</label>';
    }

    public function field_auto_upload() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = ! empty( $o['auto_on_upload'] );
        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[auto_on_upload]" value="1" ';
        checked( $val, true );
        echo ' /> ' . esc_html__( 'Automatically generate alt text when a new image is uploaded', 'altpost' ) . '</label>';
    }

    public function field_daily_scan() {
        $o       = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val     = ! empty( $o['daily_scan'] );
        $can     = ALTPOST_License::can( 'recurring_scan' );

        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[daily_scan]" value="1" ';
        checked( $val, true );
        disabled( ! $can, true );
        echo ' /> ' . esc_html__( 'Automatically scan for missing alt text daily at 3 AM', 'altpost' ) . '</label>';

        if ( ! $can ) {
            echo '<p class="description" style="color:#d63638;">'
                . esc_html__( 'Requires AltPost Pro.', 'altpost' ) . ' ';
            if ( ALTPOST_Edition::is_org() ) {
                ALTPOST_Edition::render_upgrade_link( __( 'Upgrade', 'altpost' ) . ' →', 'description' );
            } elseif ( class_exists( 'ALTPOST_Paddle' ) ) {
                ALTPOST_Paddle::render_checkout_button( __( 'Upgrade', 'altpost' ) . ' →', 'max', '' );
            }
            echo '</p>';
        } else {
            echo '<p class="description">' . esc_html__( 'Uses background processing to add alt text to any new images missing it. Respects your monthly quota.', 'altpost' ) . '</p>';
        }
    }

    public function section_broken_intro() {
        echo '<p class="description" style="max-width:720px;">';
        esc_html_e( 'Defaults used by the Broken Image Scanner. The fallback image is used as the redirect target when you delete a missing image that is no longer available (e.g. a discontinued product).', 'altpost' );
        echo '</p>';
    }

    public function section_privacy_intro() {
        echo '<p class="description" style="max-width:720px;">';
        esc_html_e( 'When generating alt text, AltPost sends the image URL, page context, and your license key (if you have one) to the AltPost Managed service at api.a63.ai, which calls the AI provider on your behalf and returns the result. Free-tier users also register an email address with the same service during setup; we use this only to send product updates you have opted in to. Your images are not stored after processing.', 'altpost' );
        echo ' <a href="https://a63.ai/privacy-policy/" target="_blank" rel="noopener">'
            . esc_html__( 'A63 Digital privacy policy', 'altpost' ) . '</a>';
        echo '</p>';
    }

    public function field_fallback_image() {
        $can = ALTPOST_License::can( 'broken_scanner' );
        $id  = class_exists( 'ALTPOST_Redirects' ) ? ALTPOST_Redirects::get_fallback_id() : 0;
        $url = $id > 0 ? wp_get_attachment_image_url( $id, 'thumbnail' ) : '';

        if ( ! $can ) {
            echo '<p class="description" style="color:#d63638;">'
                . esc_html__( 'Requires Max plan.', 'altpost' )
                . ' <a href="' . esc_url( ALTPOST_Edition::pricing_admin_url() ) . '">'
                . esc_html__( 'Upgrade', 'altpost' ) . ' &rarr;</a></p>';
            return;
        }

        echo '<div id="altpost-fallback-wrap">';
        echo '<input type="hidden" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[fallback_image]" id="altpost-fallback-id" value="' . esc_attr( $id ) . '" />';
        echo '<div id="altpost-fallback-preview" style="margin-bottom:8px;">';
        if ( $url ) {
            echo '<img src="' . esc_url( $url ) . '" style="max-width:120px;height:auto;border:1px solid #e1e4e8;border-radius:4px;" />';
        } else {
            echo '<em>' . esc_html__( 'No fallback image set', 'altpost' ) . '</em>';
        }
        echo '</div>';
        echo '<button type="button" class="button" id="altpost-pick-fallback">' . esc_html__( 'Choose image…', 'altpost' ) . '</button> ';
        if ( $id > 0 ) {
            echo '<button type="button" class="button" id="altpost-clear-fallback">' . esc_html__( 'Clear', 'altpost' ) . '</button>';
        }
        echo '<p class="description">' . esc_html__( 'Used as the 301 redirect target for deleted broken images that have no specific replacement (e.g. discontinued products).', 'altpost' ) . '</p>';
        echo '</div>';
    }

    public function field_broken_auto_scan() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = ! empty( $o['broken_auto_scan'] );
        $can = ALTPOST_License::can( 'broken_scanner' );

        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[broken_auto_scan]" value="1" ';
        checked( $val, true );
        disabled( ! $can, true );
        echo ' /> ';
        esc_html_e( 'Run a full broken-image scan automatically every week and email me if any issues are found', 'altpost' );
        echo '</label>';

        if ( ! $can ) {
            echo '<p class="description" style="color:#d63638;">'
                . esc_html__( 'Requires Max plan.', 'altpost' )
                . ' <a href="' . esc_url( ALTPOST_Edition::pricing_admin_url() ) . '">'
                . esc_html__( 'Upgrade', 'altpost' ) . ' &rarr;</a></p>';
        } else {
            $info = class_exists( 'ALTPOST_Broken' ) ? ALTPOST_Broken::get_last_scan_info() : null;
            if ( $info ) {
                $when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $info['time'] );
                echo '<p class="description">' . sprintf(
                    /* translators: 1: date, 2: count */
                    esc_html__( 'Last scan: %1$s — %2$d issues found.', 'altpost' ),
                    esc_html( $when ),
                    (int) $info['issue_count']
                ) . '</p>';
            }
        }
    }

    public function field_broken_email() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = isset( $o['broken_email'] ) ? $o['broken_email'] : '';
        $can = ALTPOST_License::can( 'broken_scanner' );

        echo '<input type="email" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[broken_email]" value="' . esc_attr( $val ) . '" class="regular-text" placeholder="' . esc_attr( get_option( 'admin_email' ) ) . '" ';
        disabled( ! $can, true );
        echo ' />';
        echo '<p class="description">' . esc_html__( 'Optional. Defaults to the WordPress admin email.', 'altpost' ) . '</p>';
    }

    public function section_context_intro() {
        echo '<p class="description" style="max-width:720px;">';
        esc_html_e( 'The AI can use the page, post, or product an image is used on to write smarter alt text. The plugin looks in the image parent post, featured image usage, WooCommerce product galleries, and Elementor content to gather titles, focus keywords (Yoast, Rank Math, AIOSEO, SEOPress), product categories, and tags.', 'altpost' );
        echo '</p>';
    }

    public function field_use_context() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = ! empty( $o['use_context'] );
        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[use_context]" value="1" ';
        checked( $val, true );
        echo ' /> ';
        esc_html_e( 'Include page/post/product context and SEO focus keywords in the prompt', 'altpost' );
        echo '</label>';
        echo '<p class="description">' . esc_html__( 'Recommended. Produces alt text that mentions the product name, category, and SEO keyword when relevant.', 'altpost' ) . '</p>';
    }

    public function field_deep_scan() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = ! empty( $o['deep_scan'] );
        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[deep_scan]" value="1" ';
        checked( $val, true );
        echo ' /> ';
        esc_html_e( 'Also scan post content for image references (slower on large sites)', 'altpost' );
        echo '</label>';
        echo '<p class="description">' . esc_html__( 'When enabled, the plugin searches post_content with a LIKE query to find every post that embeds each image. Leave off unless you have fewer than ~5,000 posts.', 'altpost' ) . '</p>';
    }

    /* ============================================================
     * Page renderers
     * ============================================================ */

    public function render_dashboard() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $stats    = ALTPOST_Stats::get_stats();
        $dev_mode = defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE;
        ?>
        <div class="wrap altpost-wrap">
            <?php
            ob_start();
            $plan       = ALTPOST_License::get_plan();
            $plan_label = ALTPOST_License::plan_label();
            $plan_class = 'free' === $plan ? 'altpost-badge-warn' : 'altpost-badge-ok';
            if ( $dev_mode ) {
                echo '<span class="altpost-badge altpost-badge-warn">DEV MODE</span>';
            }
            echo '<span class="altpost-badge ' . esc_attr( $plan_class ) . '">' . esc_html( strtoupper( $plan_label ) ) . ' PLAN</span>';
            echo '<span class="altpost-badge altpost-badge-info">v' . esc_html( ALTPOST_VERSION ) . '</span>';
            if ( 'free' === $plan ) {
                if ( ALTPOST_Edition::is_org() ) {
                    ALTPOST_Edition::render_upgrade_link( __( 'UPGRADE', 'altpost' ) . ' →', 'altpost-badge altpost-badge-warn' );
                } elseif ( class_exists( 'ALTPOST_Paddle' ) ) {
                    ALTPOST_Paddle::render_checkout_button(
                        __( 'UPGRADE', 'altpost' ) . ' →',
                        'standard',
                        'altpost-badge altpost-badge-warn'
                    );
                }
            }
            $this->render_brand_header( ob_get_clean() );
            ?>

            <?php $this->render_nav( 'dashboard' ); ?>

            <?php if ( ! ALTPOST_License::can_generate() && ! ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) ) : ?>
            <div class="altpost-panel altpost-register-prompt" style="border-left:4px solid #dba617;margin-bottom:16px;">
                <h2><?php esc_html_e( 'Complete setup to start generating', 'altpost' ); ?></h2>
                <p class="description">
                    <?php esc_html_e( 'Register your email for the free tier (10 images/month) or activate a license key to unlock batch processing.', 'altpost' ); ?>
                </p>
                <p>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=altpost-setup' ) ); ?>" class="button button-primary">
                        <?php esc_html_e( 'Open setup wizard', 'altpost' ); ?>
                    </a>
                </p>
            </div>
            <?php endif; ?>

            <div class="altpost-grid">
                <div class="altpost-card tone-blue">
                    <span class="dashicons dashicons-images-alt2"></span>
                    <div class="meta">
                        <div class="lab"><?php esc_html_e( 'Total Images', 'altpost' ); ?></div>
                        <div class="val" id="altpost-total"><?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?></div>
                    </div>
                </div>
                <div class="altpost-card tone-green">
                    <span class="dashicons dashicons-yes-alt"></span>
                    <div class="meta">
                        <div class="lab"><?php esc_html_e( 'With Alt Text', 'altpost' ); ?></div>
                        <div class="val" id="altpost-with"><?php echo esc_html( number_format_i18n( $stats['with_alt'] ) ); ?></div>
                    </div>
                </div>
                <div class="altpost-card tone-yellow">
                    <span class="dashicons dashicons-warning"></span>
                    <div class="meta">
                        <div class="lab"><?php esc_html_e( 'Missing Alt Text', 'altpost' ); ?></div>
                        <div class="val" id="altpost-without"><?php echo esc_html( number_format_i18n( $stats['without_alt'] ) ); ?></div>
                    </div>
                </div>
                <?php
                $quota_limit = ALTPOST_License::monthly_quota();
                $quota_used  = ALTPOST_License::monthly_usage();
                $quota_pct   = $quota_limit > 0 ? min( 100, round( ( $quota_used / $quota_limit ) * 100 ) ) : 0;
                ?>
                <div class="altpost-card tone-purple">
                    <span class="dashicons dashicons-chart-bar"></span>
                    <div class="meta">
                        <div class="lab"><?php esc_html_e( 'Monthly Quota', 'altpost' ); ?></div>
                        <div class="val" id="altpost-quota">
                            <?php
                            if ( $quota_limit > 0 ) {
                                echo esc_html( number_format_i18n( $quota_used ) . ' / ' . number_format_i18n( $quota_limit ) );
                            } else {
                                echo esc_html( number_format_i18n( $quota_used ) . ' (unlimited)' );
                            }
                            ?>
                        </div>
                        <?php if ( $quota_limit > 0 ) : ?>
                            <div class="altpost-quota-bar" style="margin-top:6px;background:#e8e8e8;border-radius:3px;height:6px;overflow:hidden;">
                                <div style="width:<?php echo esc_attr( $quota_pct ); ?>%;height:100%;background:<?php echo $quota_pct >= 90 ? '#d63638' : ( $quota_pct >= 70 ? '#dba617' : '#00a32a' ); ?>;transition:width .3s;"></div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="altpost-panel">
                <h2><?php esc_html_e( 'Batch Runner', 'altpost' ); ?></h2>
                <p class="description">
                    <?php esc_html_e( 'Review images missing alt text, choose which ones to process, then run. Credits are only used for selected images.', 'altpost' ); ?>
                </p>
                <div class="altpost-controls">
                    <label>
                        <?php esc_html_e( 'Images per tick', 'altpost' ); ?>
                        <input type="number" id="altpost-batch-size" value="3" min="1" max="25" />
                    </label>
                    <?php
                    $opts_for_sort = get_option( ALTPOST_OPTIONS_KEY, [] );
                    $current_sort  = $opts_for_sort['queue_sort'] ?? 'newest';
                    ?>
                    <label>
                        <?php esc_html_e( 'Process order', 'altpost' ); ?>
                        <select id="altpost-queue-sort">
                            <option value="newest"   <?php selected( $current_sort, 'newest' ); ?>><?php esc_html_e( 'Newest uploads first', 'altpost' ); ?></option>
                            <option value="oldest"   <?php selected( $current_sort, 'oldest' ); ?>><?php esc_html_e( 'Oldest uploads first', 'altpost' ); ?></option>
                            <option value="modified" <?php selected( $current_sort, 'modified' ); ?>><?php esc_html_e( 'Recently modified', 'altpost' ); ?></option>
                            <option value="random"   <?php selected( $current_sort, 'random' ); ?>><?php esc_html_e( 'Random', 'altpost' ); ?></option>
                        </select>
                    </label>
                    <button type="button" class="button" id="altpost-queue-refresh"><?php esc_html_e( 'Refresh queue', 'altpost' ); ?></button>
                    <button type="button" class="button button-primary" id="altpost-start"<?php echo ALTPOST_License::can_generate() ? '' : ' disabled'; ?>><?php esc_html_e( 'Run selected', 'altpost' ); ?></button>
                    <?php if ( ALTPOST_Edition::has_module( 'background' ) ) : ?>
                        <?php if ( ALTPOST_License::can( 'background_processing' ) ) : ?>
                        <button class="button" id="altpost-start-bg" title="<?php esc_attr_e( 'Processes images in the background — you can close this tab', 'altpost' ); ?>">
                            <?php esc_html_e( 'Run in Background', 'altpost' ); ?>
                        </button>
                        <?php else : ?>
                        <button class="button" disabled title="<?php esc_attr_e( 'Requires Standard or Max plan', 'altpost' ); ?>">
                            <?php esc_html_e( 'Run in Background', 'altpost' ); ?> 🔒
                        </button>
                        <?php endif; ?>
                    <?php endif; ?>
                    <button class="button" id="altpost-pause"><?php esc_html_e( 'Pause', 'altpost' ); ?></button>
                    <button class="button" id="altpost-stop"><?php esc_html_e( 'Stop', 'altpost' ); ?></button>
                    <span class="altpost-inline-status" id="altpost-run-status"></span>
                </div>

                <div class="altpost-queue-hint" id="altpost-queue-hint" aria-live="polite"></div>

                <div class="altpost-queue-toolbar">
                    <button type="button" class="button button-small" id="altpost-queue-select-page"><?php esc_html_e( 'Select all on page', 'altpost' ); ?></button>
                    <button type="button" class="button button-small" id="altpost-queue-clear-page"><?php esc_html_e( 'Clear page', 'altpost' ); ?></button>
                    <button type="button" class="button button-small" id="altpost-queue-clear-all"><?php esc_html_e( 'Clear all', 'altpost' ); ?></button>
                    <span class="altpost-queue-pager" id="altpost-queue-pager"></span>
                </div>

                <div class="altpost-queue-scroll">
                    <table class="widefat striped altpost-queue-table">
                        <thead>
                            <tr>
                                <th style="width:36px;"><span class="screen-reader-text"><?php esc_html_e( 'Select', 'altpost' ); ?></span></th>
                                <th style="width:64px;"><?php esc_html_e( 'Preview', 'altpost' ); ?></th>
                                <th style="width:70px;">ID</th>
                                <th><?php esc_html_e( 'File', 'altpost' ); ?></th>
                                <th><?php esc_html_e( 'Current alt', 'altpost' ); ?></th>
                            </tr>
                        </thead>
                        <tbody id="altpost-queue-body">
                            <tr class="altpost-empty-row"><td colspan="5"><?php esc_html_e( 'Loading queue…', 'altpost' ); ?></td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="altpost-run-meter" id="altpost-run-meter" aria-live="polite">
                    <span class="altpost-run-counter" id="altpost-run-counter">0 / 0</span>
                    <span class="altpost-run-breakdown" id="altpost-run-breakdown"></span>
                </div>

                <ul class="altpost-run-log" id="altpost-run-log" aria-live="polite"></ul>

                <div class="altpost-progress" title="<?php esc_attr_e( 'Current run progress', 'altpost' ); ?>">
                    <div class="bar" id="altpost-bar" style="width:0%"></div>
                </div>
                <div class="altpost-bg-panel" id="altpost-bg-panel" style="display:none;margin-top:12px;padding:12px 16px;background:#f0f6fc;border:1px solid #c3c4c7;border-radius:6px;">
                    <strong><?php esc_html_e( 'Background Processing', 'altpost' ); ?></strong>
                    <span id="altpost-bg-status-text" style="margin-left:8px;"></span>
                    <div style="margin-top:6px;">
                        <span id="altpost-bg-counter"></span>
                        <span id="altpost-bg-breakdown" style="color:#646970;margin-left:8px;"></span>
                    </div>
                    <div class="altpost-progress" style="margin-top:6px;"><div class="bar" id="altpost-bg-bar" style="width:0%"></div></div>
                    <p class="description" style="margin-top:6px;">
                        <?php esc_html_e( 'This runs in the background — you can close this tab safely. Come back to check progress.', 'altpost' ); ?>
                    </p>
                    <button class="button" id="altpost-stop-bg" style="margin-top:6px;"><?php esc_html_e( 'Cancel Background Run', 'altpost' ); ?></button>
                </div>
                <p class="description" style="margin-top:8px;">
                    <?php esc_html_e( '"Run selected" processes only the images you check. "Run in Background" (Pro) processes the full missing-alt queue automatically.', 'altpost' ); ?>
                </p>
            </div>

            <div class="altpost-panel">
                <h2><?php esc_html_e( 'Live Results Feed', 'altpost' ); ?></h2>
                <p class="description"><?php esc_html_e( 'Newest results appear at the top. Click any alt text cell to edit — changes save automatically.', 'altpost' ); ?></p>

                <div class="altpost-results-toolbar">
                    <div class="altpost-results-search">
                        <input type="search" id="altpost-results-search" placeholder="<?php esc_attr_e( 'Search alt text or ID…', 'altpost' ); ?>" autocomplete="off" />
                        <button type="button" class="altpost-results-clear" id="altpost-results-clear" aria-label="<?php esc_attr_e( 'Clear search', 'altpost' ); ?>" title="<?php esc_attr_e( 'Clear search', 'altpost' ); ?>">&times;</button>
                    </div>
                    <div class="altpost-results-filters" id="altpost-results-filters">
                        <button type="button" class="altpost-results-filter is-active" data-status="all"><?php esc_html_e( 'All', 'altpost' ); ?> <span class="altpost-results-filter-count" data-count-for="all">0</span></button>
                        <button type="button" class="altpost-results-filter" data-status="updated"><?php esc_html_e( 'Updated', 'altpost' ); ?> <span class="altpost-results-filter-count" data-count-for="updated">0</span></button>
                        <button type="button" class="altpost-results-filter" data-status="edited"><?php esc_html_e( 'Edited', 'altpost' ); ?> <span class="altpost-results-filter-count" data-count-for="edited">0</span></button>
                        <button type="button" class="altpost-results-filter" data-status="rolled back"><?php esc_html_e( 'Rolled back', 'altpost' ); ?> <span class="altpost-results-filter-count" data-count-for="rolled back">0</span></button>
                        <button type="button" class="altpost-results-filter" data-status="failed"><?php esc_html_e( 'Failed', 'altpost' ); ?> <span class="altpost-results-filter-count" data-count-for="failed">0</span></button>
                    </div>
                    <div class="altpost-results-empty-msg" id="altpost-results-empty-msg" style="display:none;">
                        <?php esc_html_e( 'No results match your search.', 'altpost' ); ?>
                    </div>
                </div>

                <div class="altpost-results-scroll" id="altpost-results-scroll">
                    <table class="widefat striped altpost-results-table">
                        <thead>
                            <tr>
                                <th style="width:80px;"><?php esc_html_e( 'Preview', 'altpost' ); ?></th>
                                <th style="width:70px;">ID</th>
                                <th><?php esc_html_e( 'Alt Text', 'altpost' ); ?></th>
                                <th style="width:100px;"><?php esc_html_e( 'Status', 'altpost' ); ?></th>
                                <th style="width:190px;"><?php esc_html_e( 'Actions', 'altpost' ); ?></th>
                            </tr>
                        </thead>
                        <tbody id="altpost-results">
                            <tr class="altpost-empty-row"><td colspan="5"><?php esc_html_e( 'No results yet. Click Start to begin.', 'altpost' ); ?></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php $this->render_footer(); ?>
        </div>

        <!-- Attachment Summary Modal -->
        <div class="altpost-modal" id="altpost-summary-modal" aria-hidden="true" role="dialog" aria-labelledby="altpost-summary-title">
            <div class="altpost-modal-backdrop" data-close="1"></div>
            <div class="altpost-modal-dialog" role="document">
                <button type="button" class="altpost-modal-close" data-close="1" aria-label="<?php esc_attr_e( 'Close', 'altpost' ); ?>">&times;</button>
                <h2 id="altpost-summary-title"><?php esc_html_e( 'Attachment Summary', 'altpost' ); ?></h2>
                <div class="altpost-modal-body" id="altpost-summary-body">
                    <p class="description"><?php esc_html_e( 'Loading…', 'altpost' ); ?></p>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * First-run nudge — shown on every plugin admin page until the user
     * configures any API key (any provider counts).  Dismissable per-user.
     */
    public function maybe_show_setup_notice() {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || false === strpos( (string) $screen->id, 'altpost' ) ) {
            return;
        }
        if ( 'admin_page_altpost-setup' === $screen->id ) {
            return; // Already on the wizard.
        }

        // Skip once setup is complete — paid license or free registration.
        if ( ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE )
            || ALTPOST_License::is_setup_complete() ) {
            return;
        }
        ?>
        <div class="notice notice-info is-dismissible" id="altpost-setup-notice">
            <p style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                <strong>AltPost:</strong>
                <?php esc_html_e( 'Welcome! Register your email to start free with 10 images per month — or activate a license key.', 'altpost' ); ?>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=altpost-setup' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Complete setup', 'altpost' ); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * Enqueue dismiss handler for the setup notice (no inline <script> tags).
     */
    public function maybe_enqueue_setup_notice_script() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( get_option( 'altpost_setup_notice_dismissed' ) ) {
            return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( $screen && 'admin_page_altpost-setup' === $screen->id ) {
            return;
        }
        if ( ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE )
            || ALTPOST_License::is_setup_complete() ) {
            return;
        }

        wp_enqueue_script( 'jquery' );
        wp_add_inline_script(
            'jquery-core',
            'jQuery(function($){$("#altpost-setup-notice").on("click",".notice-dismiss",function(){$.post(ajaxurl,{action:"altpost_dismiss_setup_notice",nonce:' . wp_json_encode( wp_create_nonce( 'altpost' ) ) . '});});});',
            'after'
        );
    }

    /**
     * Warn when monthly quota is at or above 90%.
     */
    public function maybe_show_quota_notice() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || false === strpos( (string) $screen->id, 'altpost' ) ) {
            return;
        }

        $limit = ALTPOST_License::monthly_quota();
        if ( $limit <= 0 ) {
            return;
        }

        $used = ALTPOST_License::monthly_usage();
        $pct  = round( ( $used / $limit ) * 100 );
        if ( $pct < 90 ) {
            return;
        }

        $pricing_url = ALTPOST_Edition::pricing_admin_url();
        $class       = $pct >= 100 ? 'notice-error' : 'notice-warning';
        ?>
        <div class="notice <?php echo esc_attr( $class ); ?>">
            <p>
                <?php
                if ( $pct >= 100 ) {
                    printf(
                        /* translators: 1: used count, 2: limit count */
                        esc_html__( 'AltPost: Monthly quota reached (%1$s / %2$s images). Processing is paused until next month or you upgrade.', 'altpost' ),
                        esc_html( number_format_i18n( $used ) ),
                        esc_html( number_format_i18n( $limit ) )
                    );
                } else {
                    printf(
                        /* translators: 1: used count, 2: limit count, 3: percentage */
                        esc_html__( 'AltPost: You have used %1$s of %2$s images this month (%3$s%%). Consider upgrading before you hit the limit.', 'altpost' ),
                        esc_html( number_format_i18n( $used ) ),
                        esc_html( number_format_i18n( $limit ) ),
                        esc_html( (string) $pct )
                    );
                }
                ?>
                <a href="<?php echo esc_url( $pricing_url ); ?>" class="button button-small" style="margin-left:8px;">
                    <?php esc_html_e( 'View plans', 'altpost' ); ?>
                </a>
            </p>
        </div>
        <?php
    }

    /**
     * Render the multi-step setup wizard.
     */
    public function render_setup_wizard() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        if ( ALTPOST_License::is_setup_complete() ) {
            wp_safe_redirect( admin_url( 'admin.php?page=altpost-dashboard' ) );
            exit;
        }

        $data        = ALTPOST_License::get_license_data();
        $current_key = (string) ( $data['key'] ?? '' );
        $pricing_url = ALTPOST_Edition::pricing_admin_url();
        $admin_email = get_option( 'admin_email' );
        $is_org      = ALTPOST_Edition::is_org();
        ?>
        <div class="wrap altpost-wrap altpost-setup-wrap">
            <?php $this->render_page_header( __( 'Setup Wizard', 'altpost' ) ); ?>

            <div class="altpost-setup-progress">
                <div class="altpost-setup-step is-active" data-step="1"><span class="num">1</span> <?php esc_html_e( 'Welcome', 'altpost' ); ?></div>
                <div class="altpost-setup-step" data-step="2"><span class="num">2</span> <?php esc_html_e( 'Free registration', 'altpost' ); ?></div>
                <?php if ( ! $is_org ) : ?>
                <div class="altpost-setup-step" data-step="3"><span class="num">3</span> <?php esc_html_e( 'License (optional)', 'altpost' ); ?></div>
                <?php endif; ?>
            </div>

            <!-- STEP 1 -->
            <div class="altpost-panel altpost-setup-pane is-active" data-pane="1">
                <h2><?php esc_html_e( 'Welcome to AltPost', 'altpost' ); ?></h2>
                <p class="description" style="max-width:680px;">
                    <?php esc_html_e( 'AltPost writes accessible, SEO-ready alt text, titles, and descriptions for your images — automatically. There are no API keys to create and no AI accounts to manage. We handle all of that for you.', 'altpost' ); ?>
                </p>
                <ul style="max-width:680px;list-style:disc;margin-left:20px;">
                    <li><?php esc_html_e( 'No OpenAI / Gemini / Claude account required', 'altpost' ); ?></li>
                    <li><?php esc_html_e( 'Start free with 10 images — upgrade any time', 'altpost' ); ?></li>
                    <li><?php esc_html_e( 'Batch-process your whole media library in a few clicks', 'altpost' ); ?></li>
                </ul>
                <p style="margin-top:20px;">
                    <button type="button" class="button button-primary altpost-setup-next" data-next="2"><?php esc_html_e( 'Continue with Free (10 images/month)', 'altpost' ); ?> &rarr;</button>
                    <?php if ( ! $is_org ) : ?>
                    <button type="button" class="button altpost-setup-next" data-next="3"><?php esc_html_e( 'I have a license key', 'altpost' ); ?> &rarr;</button>
                    <?php endif; ?>
                </p>
            </div>

            <!-- STEP 2 — Free registration -->
            <div class="altpost-panel altpost-setup-pane" data-pane="2" style="display:none;">
                <h2><?php esc_html_e( 'Register for the free tier', 'altpost' ); ?></h2>
                <p class="description" style="max-width:680px;">
                    <?php esc_html_e( 'Enter your email to unlock 10 free AI-generated images per month. No credit card required.', 'altpost' ); ?>
                </p>

                <div class="altpost-setup-register-form" style="max-width:480px;">
                    <p>
                        <label for="altpost-reg-email"><strong><?php esc_html_e( 'Email address', 'altpost' ); ?></strong> <span class="required">*</span></label><br />
                        <input type="email" id="altpost-reg-email" class="regular-text" value="<?php echo esc_attr( $admin_email ); ?>" required style="width:100%;max-width:400px;" />
                    </p>
                    <p>
                        <label for="altpost-reg-name"><strong><?php esc_html_e( 'Name', 'altpost' ); ?></strong> <span class="description"><?php esc_html_e( '(optional)', 'altpost' ); ?></span></label><br />
                        <input type="text" id="altpost-reg-name" class="regular-text" value="" style="width:100%;max-width:400px;" />
                    </p>
                    <p>
                        <label>
                            <input type="checkbox" id="altpost-reg-consent" value="1" />
                            <?php if ( $is_org ) : ?>
                                <?php esc_html_e( 'Optional: send me occasional product updates and tips from A63 Digital. You can unsubscribe at any time.', 'altpost' ); ?>
                            <?php else : ?>
                                <?php esc_html_e( 'I agree to receive occasional product updates and tips from A63 Digital about AltPost. You can unsubscribe at any time.', 'altpost' ); ?>
                            <?php endif; ?>
                        </label>
                    </p>
                    <p>
                        <button type="button" class="button button-primary" id="altpost-register-free"><?php esc_html_e( 'Continue with Free', 'altpost' ); ?></button>
                        <span class="altpost-inline-status" id="altpost-register-status"></span>
                    </p>
                </div>

                <p style="margin-top:20px;">
                    <button type="button" class="button altpost-setup-prev" data-prev="1">&larr; <?php esc_html_e( 'Back', 'altpost' ); ?></button>
                    <?php if ( ! $is_org ) : ?>
                    <button type="button" class="button altpost-setup-next" data-next="3"><?php esc_html_e( 'I have a license key instead', 'altpost' ); ?> &rarr;</button>
                    <?php endif; ?>
                </p>
            </div>

            <?php if ( ! $is_org ) : ?>
            <!-- STEP 3 — License -->
            <div class="altpost-panel altpost-setup-pane" data-pane="3" style="display:none;">
                <h2><?php esc_html_e( 'License key (optional)', 'altpost' ); ?></h2>
                <p class="description" style="max-width:680px;">
                    <?php esc_html_e( 'Already purchased? Paste your license key below to unlock your plan.', 'altpost' ); ?>
                </p>

                <p>
                    <input type="text" id="altpost-license-key" class="regular-text" value="<?php echo esc_attr( $current_key ); ?>" placeholder="A63-XXXXXX-XXXXXX-XXXXXX" style="min-width:340px;" />
                    <button type="button" class="button" id="altpost-activate"><?php esc_html_e( 'Activate', 'altpost' ); ?></button>
                    <span class="altpost-inline-status" id="altpost-license-status"></span>
                </p>

                <p class="description" style="max-width:680px;margin-top:10px;">
                    <?php
                    printf(
                        /* translators: %s: pricing link */
                        esc_html__( 'Need more than 10 images per month? %s', 'altpost' ),
                        '<a href="' . esc_url( $pricing_url ) . '">' . esc_html__( 'View plans', 'altpost' ) . '</a>'
                    );
                    ?>
                </p>

                <p style="margin-top:20px;">
                    <button type="button" class="button altpost-setup-prev" data-prev="2">&larr; <?php esc_html_e( 'Back to free registration', 'altpost' ); ?></button>
                </p>
            </div>
            <?php endif; ?>

            <?php $this->render_footer(); ?>
        </div>
        <?php
    }

    public function render_settings() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        ?>
        <div class="wrap altpost-wrap">
            <?php $this->render_page_header( __( 'Settings', 'altpost' ) ); ?>
            <?php $this->render_nav( 'settings' ); ?>
            <form method="post" action="options.php" class="altpost-settings-form">
                <?php
                settings_fields( ALTPOST_OPTIONS_KEY );
                do_settings_sections( 'altpost' );
                submit_button( __( 'Save Settings', 'altpost' ) );
                ?>
            </form>
            <?php $this->render_footer(); ?>
        </div>
        <?php
    }

    public function render_upgrade() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $used       = ALTPOST_License::monthly_usage();
        $limit      = ALTPOST_License::monthly_quota();
        $registered = ALTPOST_License::is_free_registered();
        $reg        = ALTPOST_License::get_free_registration();
        ?>
        <div class="wrap altpost-wrap">
            <?php $this->render_page_header( __( 'Upgrade to AltPost Pro', 'altpost' ) ); ?>
            <?php $this->render_nav( 'upgrade' ); ?>

            <div class="altpost-panel" style="max-width:960px;">
                <h2><?php esc_html_e( 'Your free account', 'altpost' ); ?></h2>
                <?php if ( $registered && ! empty( $reg['email'] ) ) : ?>
                    <p><?php
                    printf(
                        /* translators: %s: registered email address */
                        esc_html__( 'Registered as %s.', 'altpost' ),
                        '<strong>' . esc_html( $reg['email'] ) . '</strong>'
                    );
                    ?></p>
                <?php endif; ?>
                <p><?php
                    if ( $limit > 0 ) {
                        printf(
                            /* translators: 1: credits used, 2: credit limit */
                            esc_html__( 'Used %1$s of %2$s free credits this month.', 'altpost' ),
                            '<strong>' . esc_html( number_format_i18n( $used ) ) . '</strong>',
                            '<strong>' . esc_html( number_format_i18n( $limit ) ) . '</strong>'
                        );
                    }
                ?></p>
            </div>

            <div class="altpost-panel" style="max-width:960px;">
                <h2><?php esc_html_e( 'Plans & pricing', 'altpost' ); ?></h2>
                <p class="description" style="margin-bottom:16px;">
                    <?php esc_html_e( 'AltPost Pro is a separate plugin from a63.ai. Pick a plan below — checkout and license keys are handled on a63.ai.', 'altpost' ); ?>
                </p>

                <div class="altpost-pricing-grid">
                    <div class="altpost-plan is-current">
                        <div class="altpost-plan-name"><?php esc_html_e( 'Free', 'altpost' ); ?></div>
                        <div class="altpost-plan-price"><span class="altpost-price-val">&euro;0</span><span> / <?php esc_html_e( 'mo', 'altpost' ); ?></span></div>
                        <div class="altpost-plan-period"><?php esc_html_e( 'This WordPress.org plugin', 'altpost' ); ?></div>
                        <ul class="altpost-plan-features">
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( '10 images / month', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Batch runner, edit & rollback', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'JPEG, PNG, GIF, WebP, BMP, SVG, HEIC', 'altpost' ); ?></li>
                            <li><span class="no">&#10007;</span> <?php esc_html_e( 'Context-aware SEO alt text', 'altpost' ); ?></li>
                            <li><span class="no">&#10007;</span> <?php esc_html_e( 'Background processing', 'altpost' ); ?></li>
                        </ul>
                        <span class="altpost-plan-cta altpost-cta-current"><?php esc_html_e( 'Current plan', 'altpost' ); ?></span>
                    </div>

                    <div class="altpost-plan altpost-plan-featured">
                        <div class="altpost-plan-name"><?php esc_html_e( 'Standard', 'altpost' ); ?></div>
                        <div class="altpost-plan-price"><span class="altpost-price-val">&euro;9</span><span> / <?php esc_html_e( 'mo', 'altpost' ); ?></span></div>
                        <div class="altpost-plan-period"><?php esc_html_e( 'or €89 / year (save 18%)', 'altpost' ); ?></div>
                        <ul class="altpost-plan-features">
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( '1,500 images / month', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Context-aware alt text + SEO keywords', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Title & description generation', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Background processing', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Auto-generate on upload', 'altpost' ); ?></li>
                        </ul>
                        <?php ALTPOST_Edition::render_upgrade_link( __( 'Get Standard', 'altpost' ) . ' →', 'altpost-plan-cta altpost-cta-standard', 'upgrade_standard' ); ?>
                    </div>

                    <div class="altpost-plan">
                        <div class="altpost-plan-name"><?php esc_html_e( 'Max', 'altpost' ); ?></div>
                        <div class="altpost-plan-price"><span class="altpost-price-val">&euro;29</span><span> / <?php esc_html_e( 'mo', 'altpost' ); ?></span></div>
                        <div class="altpost-plan-period"><?php esc_html_e( 'or €279 / year (save 20%)', 'altpost' ); ?></div>
                        <ul class="altpost-plan-features">
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( '10,000 images / month', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Everything in Standard', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Image Manager & Broken Image Scanner', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Daily auto-scan', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Multi-site (up to 5)', 'altpost' ); ?></li>
                        </ul>
                        <?php ALTPOST_Edition::render_upgrade_link( __( 'Get Max', 'altpost' ) . ' →', 'altpost-plan-cta altpost-cta-max', 'upgrade_max' ); ?>
                    </div>
                </div>

                <p class="description" style="margin-top:8px;">
                    <?php esc_html_e( 'Prices in EUR. After purchase, install AltPost Pro and activate your license key.', 'altpost' ); ?>
                </p>
            </div>

            <?php $this->render_footer(); ?>
        </div>
        <?php
    }

    public function render_pricing() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $current_plan = ALTPOST_License::get_plan();
        ?>
        <div class="wrap altpost-wrap">
            <?php $this->render_page_header( __( 'Pricing & Plans', 'altpost' ) ); ?>
            <?php $this->render_nav( 'pricing' ); ?>

            <p class="description" style="margin-bottom:16px;max-width:600px;">
                <?php esc_html_e( 'Start free. Upgrade when you need more images, smarter context, or hands-off automation.', 'altpost' ); ?>
            </p>

            <!-- Currency selector (hidden — EUR-only pricing) -->
            <div style="margin-bottom:12px;display:none;">
                <div class="altpost-currency-toggle" id="altpost-currency-toggle">
                    <button class="altpost-cur-btn altpost-cur-active" data-cur="eur">&#127466;&#127482; EUR</button>
                    <button class="altpost-cur-btn" data-cur="usd">&#127482;&#127480; USD</button>
                    <button class="altpost-cur-btn" data-cur="gbp">&#127468;&#127463; GBP</button>
                </div>
            </div>

            <!-- Billing interval -->
            <div style="margin-bottom:20px;">
                <div class="altpost-billing-toggle" id="altpost-billing-toggle">
                    <button type="button" class="altpost-billing-btn altpost-billing-active" data-interval="monthly"><?php esc_html_e( 'Monthly', 'altpost' ); ?></button>
                    <button type="button" class="altpost-billing-btn" data-interval="yearly"><?php esc_html_e( 'Yearly', 'altpost' ); ?> <span style="opacity:.85;">(<?php esc_html_e( 'save up to 20%', 'altpost' ); ?>)</span></button>
                </div>
            </div>

            <div class="altpost-pricing-grid">
                <!-- FREE -->
                <div class="altpost-plan <?php echo 'free' === $current_plan ? 'is-current' : ''; ?>">
                    <div class="altpost-plan-name"><?php esc_html_e( 'Free', 'altpost' ); ?></div>
                    <div class="altpost-plan-price" data-prices='{"eur":"\u20ac0","usd":"$0","gbp":"\u00a30"}'><span class="altpost-price-val">&euro;0</span><span> / mo</span></div>
                    <div class="altpost-plan-period"><?php esc_html_e( 'Free forever', 'altpost' ); ?></div>
                    <ul class="altpost-plan-features">
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( '10 images / month', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'JPEG, PNG, GIF, WebP, BMP, SVG, HEIC', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'No API key required', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'High-quality AI vision model', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Batch runner', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Inline editing & rollback', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'All page builders', 'altpost' ); ?></li>
                        <li><span class="no">&#10007;</span> <?php esc_html_e( 'Context-aware alt text', 'altpost' ); ?></li>
                        <li><span class="no">&#10007;</span> <?php esc_html_e( 'Background processing', 'altpost' ); ?></li>
                        <li><span class="no">&#10007;</span> <?php esc_html_e( 'Auto-generate on upload', 'altpost' ); ?></li>
                    </ul>
                    <?php if ( 'free' === $current_plan ) : ?>
                        <span class="altpost-plan-cta altpost-cta-current"><?php esc_html_e( 'Current Plan', 'altpost' ); ?></span>
                    <?php else : ?>
                        <span class="altpost-plan-cta altpost-cta-free"><?php esc_html_e( 'Free', 'altpost' ); ?></span>
                    <?php endif; ?>
                </div>

                <!-- STANDARD -->
                <div class="altpost-plan altpost-plan-featured <?php echo 'standard' === $current_plan ? 'is-current' : ''; ?>">
                    <div class="altpost-plan-name"><?php esc_html_e( 'Standard', 'altpost' ); ?></div>
                    <div class="altpost-plan-price" data-prices='{"eur":"\u20ac9","usd":"\u20ac9","gbp":"\u20ac9"}' data-prices-yearly='{"eur":"\u20ac89","usd":"\u20ac89","gbp":"\u20ac89"}'><span class="altpost-price-val">&euro;9</span><span class="altpost-price-suffix"> / mo</span></div>
                    <div class="altpost-plan-period" data-periods='{"eur":"Billed monthly","usd":"Billed monthly","gbp":"Billed monthly"}' data-periods-yearly='{"eur":"\u20ac89/year — save 18%","usd":"\u20ac89/year — save 18%","gbp":"\u20ac89/year — save 18%"}'><?php esc_html_e( 'Billed monthly', 'altpost' ); ?></div>
                    <ul class="altpost-plan-features">
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( '1,500 images / month', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'JPEG, PNG, GIF, WebP, BMP, SVG, HEIC', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'High-quality AI vision model', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Unlimited batch size', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Context-aware alt text', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Title & description generation', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'WooCommerce enrichment', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Background processing', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Auto-generate on upload', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Multi-language & brand suffix', 'altpost' ); ?></li>
                        <li><span class="no">&#10007;</span> <?php esc_html_e( 'Daily auto-scan', 'altpost' ); ?></li>
                        <li><span class="no">&#10007;</span> <?php esc_html_e( 'Premium vision model', 'altpost' ); ?></li>
                    </ul>
                    <?php if ( 'standard' === $current_plan ) : ?>
                        <span class="altpost-plan-cta altpost-cta-current"><?php esc_html_e( 'Current Plan', 'altpost' ); ?></span>
                    <?php else : ?>
                        <?php
                        ALTPOST_Paddle::render_checkout_button(
                            __( 'Get Standard', 'altpost' ),
                            'standard',
                            'altpost-plan-cta altpost-cta-standard'
                        );
                        ?>
                    <?php endif; ?>
                </div>

                <!-- MAX -->
                <div class="altpost-plan <?php echo 'max' === $current_plan ? 'is-current' : ''; ?>">
                    <div class="altpost-plan-name"><?php esc_html_e( 'Max', 'altpost' ); ?></div>
                    <div class="altpost-plan-price" data-prices='{"eur":"\u20ac29","usd":"\u20ac29","gbp":"\u20ac29"}' data-prices-yearly='{"eur":"\u20ac279","usd":"\u20ac279","gbp":"\u20ac279"}'><span class="altpost-price-val">&euro;29</span><span class="altpost-price-suffix"> / mo</span></div>
                    <div class="altpost-plan-period" data-periods='{"eur":"Billed monthly","usd":"Billed monthly","gbp":"Billed monthly"}' data-periods-yearly='{"eur":"\u20ac279/year — save 20%","usd":"\u20ac279/year — save 20%","gbp":"\u20ac279/year — save 20%"}'><?php esc_html_e( 'Billed monthly', 'altpost' ); ?></div>
                    <ul class="altpost-plan-features">
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( '10,000 images / month', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'JPEG, PNG, GIF, WebP, BMP, SVG, HEIC', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'High-quality AI vision model', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Everything in Standard', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Deep content scan', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Daily auto-scan', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Unlimited rollback', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Multi-site (up to 5)', 'altpost' ); ?></li>
                        <li><span class="soon">&#8987;</span> <?php esc_html_e( 'White-label (coming soon)', 'altpost' ); ?></li>
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Priority email support', 'altpost' ); ?></li>
                    </ul>
                    <?php if ( 'max' === $current_plan ) : ?>
                        <span class="altpost-plan-cta altpost-cta-current"><?php esc_html_e( 'Current Plan', 'altpost' ); ?></span>
                    <?php else : ?>
                        <?php
                        ALTPOST_Paddle::render_checkout_button(
                            __( 'Get Max', 'altpost' ),
                            'max',
                            'altpost-plan-cta altpost-cta-max'
                        );
                        ?>
                    <?php endif; ?>
                </div>

                <!-- AGENCY (coming soon) -->
                <div class="altpost-plan altpost-plan-coming-soon">
                    <span class="altpost-plan-badge-soon"><?php esc_html_e( 'COMING SOON', 'altpost' ); ?></span>
                    <div class="altpost-plan-name"><?php esc_html_e( 'Agency', 'altpost' ); ?></div>
                    <div class="altpost-plan-price" data-prices='{"eur":"\u20ac249","usd":"$249","gbp":"\u00a3209"}' data-prices-yearly='{"eur":"\u20ac2490","usd":"$2490","gbp":"\u00a32090"}'><span class="altpost-price-val">&euro;249</span><span class="altpost-price-suffix"> / mo</span></div>
                    <div class="altpost-plan-period"><?php esc_html_e( 'Up to 100 sites — launching soon', 'altpost' ); ?></div>
                    <ul class="altpost-plan-features">
                        <li><span class="soon">&#8987;</span> <?php esc_html_e( 'Up to 100 sites under one license', 'altpost' ); ?></li>
                        <li><span class="soon">&#8987;</span> <?php esc_html_e( '25,000 images / month (pooled)', 'altpost' ); ?></li>
                        <li><span class="soon">&#8987;</span> <?php esc_html_e( 'Central agency dashboard', 'altpost' ); ?></li>
                        <li><span class="soon">&#8987;</span> <?php esc_html_e( 'White-label (coming soon)', 'altpost' ); ?></li>
                        <li><span class="soon">&#8987;</span> <?php esc_html_e( 'Priority email + Slack support', 'altpost' ); ?></li>
                    </ul>
                    <span class="altpost-plan-cta altpost-cta-free"><?php esc_html_e( 'Coming soon', 'altpost' ); ?></span>
                </div>
            </div>

            <h2 style="margin-bottom:16px;"><?php esc_html_e( 'Full Feature Comparison', 'altpost' ); ?></h2>
            <table class="altpost-compare">
                <thead>
                    <tr><th><?php esc_html_e( 'Feature', 'altpost' ); ?></th><th>Free</th><th>Standard</th><th>Max</th></tr>
                </thead>
                <tbody>
                    <tr><td><?php esc_html_e( 'Monthly image quota', 'altpost' ); ?></td><td>10</td><td>1,500</td><td>10,000</td></tr>
                    <tr><td><?php esc_html_e( 'Supported file types', 'altpost' ); ?></td><td>JPEG, PNG, GIF, WebP, BMP, SVG, HEIC</td><td>JPEG, PNG, GIF, WebP, BMP, SVG, HEIC</td><td>JPEG, PNG, GIF, WebP, BMP, SVG, HEIC</td></tr>
                    <tr><td><?php esc_html_e( 'Batch size limit', 'altpost' ); ?></td><td><?php esc_html_e( '10 per run', 'altpost' ); ?></td><td><?php esc_html_e( 'Unlimited', 'altpost' ); ?></td><td><?php esc_html_e( 'Unlimited', 'altpost' ); ?></td></tr>
                    <tr><td><?php esc_html_e( 'AI vision model', 'altpost' ); ?></td><td><?php esc_html_e( 'High quality', 'altpost' ); ?></td><td><?php esc_html_e( 'High quality', 'altpost' ); ?></td><td><?php esc_html_e( 'High quality', 'altpost' ); ?></td></tr>
                    <tr><td><?php esc_html_e( 'Context-aware alt text', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'SEO focus keywords', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'Title & description generation', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'WooCommerce enrichment', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'Background processing', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'Auto-generate on upload', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'Multi-language', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'Brand suffix', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'Usage list (media modal)', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'Deep content scan', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'Daily auto-scan', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'Unlimited rollback', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="no">&#10007;</span></td><td><span class="yes">&#10003;</span></td></tr>
                    <tr><td><?php esc_html_e( 'Multi-site support', 'altpost' ); ?></td><td><?php esc_html_e( '1 site', 'altpost' ); ?></td><td><?php esc_html_e( '1 site', 'altpost' ); ?></td><td><?php esc_html_e( 'Up to 5', 'altpost' ); ?></td></tr>
                    <tr><td><?php esc_html_e( 'White-label', 'altpost' ); ?></td><td><span class="no">&#10007;</span></td><td><span class="no">&#10007;</span></td><td><?php esc_html_e( 'Coming soon', 'altpost' ); ?></td></tr>
                    <tr><td><?php esc_html_e( 'Support', 'altpost' ); ?></td><td><?php esc_html_e( 'Community', 'altpost' ); ?></td><td><?php esc_html_e( 'Email', 'altpost' ); ?></td><td><?php esc_html_e( 'Priority email', 'altpost' ); ?></td></tr>
                </tbody>
            </table>

            <?php $this->render_footer(); ?>
        </div>
        <?php
    }

    /* ============================================================
     * Image Manager (page lookup + swap)
     * ============================================================ */

    public function render_image_manager() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $can = ALTPOST_License::can( 'image_manager' );
        ?>
        <div class="wrap altpost-wrap">
            <?php $this->render_page_header( __( 'Image Manager', 'altpost' ) ); ?>
            <?php $this->render_nav( 'images' ); ?>

            <?php if ( ! $can ) : ?>
                <div class="altpost-panel" style="border-left:4px solid #8c5fc5;">
                    <h2><?php esc_html_e( 'Image Manager — Max plan feature', 'altpost' ); ?></h2>
                    <p><?php esc_html_e( 'Search any page, post, or product, then view and swap every image used on it without opening the editor. Saves agencies hours per project.', 'altpost' ); ?></p>
                    <p><a href="<?php echo esc_url( ALTPOST_Edition::pricing_admin_url() ); ?>" class="button button-primary"><?php esc_html_e( 'Upgrade to Max', 'altpost' ); ?></a></p>
                </div>
            <?php else : ?>
                <div class="altpost-panel">
                    <h2><?php esc_html_e( 'Find a page', 'altpost' ); ?></h2>
                    <p class="description"><?php esc_html_e( 'Search by title — pages, posts, products, and any public custom post type.', 'altpost' ); ?></p>
                    <input type="text" id="altpost-im-search" class="regular-text" placeholder="<?php esc_attr_e( 'Type to search…', 'altpost' ); ?>" autocomplete="off" style="width:100%;max-width:540px;" />
                    <div id="altpost-im-results" class="altpost-im-results"></div>
                </div>

                <div class="altpost-panel" id="altpost-im-grid-panel" style="display:none;">
                    <h2 id="altpost-im-grid-title"></h2>
                    <p class="description" id="altpost-im-grid-meta"></p>

                    <div class="altpost-im-filters" id="altpost-im-filters"></div>

                    <div class="altpost-im-layout">
                        <div class="altpost-im-preview-col">
                            <div class="altpost-im-preview-head">
                                <strong><?php esc_html_e( 'Page preview', 'altpost' ); ?></strong>
                                <button type="button" class="button button-small" id="altpost-im-preview-refresh" title="<?php esc_attr_e( 'Reload preview after replacing an image', 'altpost' ); ?>">
                                    <span class="dashicons dashicons-update" style="font-size:16px;line-height:1.4;"></span>
                                </button>
                                <a href="#" target="_blank" class="button button-small" id="altpost-im-preview-open"><?php esc_html_e( 'Open in new tab', 'altpost' ); ?></a>
                            </div>
                            <div class="altpost-im-preview-frame">
                                <iframe id="altpost-im-preview" loading="lazy" referrerpolicy="same-origin"></iframe>
                            </div>
                        </div>
                        <div class="altpost-im-grid-col">
                            <div class="altpost-im-grid" id="altpost-im-grid"></div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php $this->render_footer(); ?>
        </div>
        <?php
    }

    /* ============================================================
     * Broken Image Scanner
     * ============================================================ */

    public function render_broken() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $can = ALTPOST_License::can( 'broken_scanner' );
        ?>
        <div class="wrap altpost-wrap">
            <?php $this->render_page_header( __( 'Broken Image Scanner', 'altpost' ) ); ?>
            <?php $this->render_nav( 'broken' ); ?>

            <?php if ( ! $can ) : ?>
                <div class="altpost-panel" style="border-left:4px solid #8c5fc5;">
                    <h2><?php esc_html_e( 'Broken Image Scanner — Max plan feature', 'altpost' ); ?></h2>
                    <p><?php esc_html_e( 'Find every broken image on your site: missing files, deleted attachments, and orphan references. Especially useful for agencies inheriting old sites.', 'altpost' ); ?></p>
                    <p><a href="<?php echo esc_url( ALTPOST_Edition::pricing_admin_url() ); ?>" class="button button-primary"><?php esc_html_e( 'Upgrade to Max', 'altpost' ); ?></a></p>
                </div>
            <?php else : ?>
                <div class="altpost-panel">
                    <h2><?php esc_html_e( 'Site-wide image health check', 'altpost' ); ?></h2>
                    <p class="description">
                        <?php esc_html_e( 'Scans every attachment for missing files on disk, and every page/post/product for references to deleted attachments. Safe to run on large sites — processes in the background.', 'altpost' ); ?>
                    </p>
                    <p>
                        <button class="button button-primary" id="altpost-broken-start"><?php esc_html_e( 'Start Scan', 'altpost' ); ?></button>
                        <button class="button" id="altpost-broken-stop" style="display:none;"><?php esc_html_e( 'Stop', 'altpost' ); ?></button>
                        <span id="altpost-broken-status" class="altpost-inline-status"></span>
                    </p>
                    <div class="altpost-progress" style="margin-top:8px;"><div class="bar" id="altpost-broken-bar" style="width:0%"></div></div>
                </div>

                <div class="altpost-panel" id="altpost-broken-results-panel" style="display:none;">
                    <h2><?php esc_html_e( 'Issues found', 'altpost' ); ?> <span id="altpost-broken-count" style="color:#d63638;"></span></h2>

                    <div class="altpost-broken-toolbar" id="altpost-broken-toolbar" style="display:none;">
                        <label class="altpost-broken-bulk-select">
                            <input type="checkbox" id="altpost-broken-select-all" />
                            <?php esc_html_e( 'Select all missing files', 'altpost' ); ?>
                        </label>
                        <select id="altpost-broken-bulk-action">
                            <option value=""><?php esc_html_e( 'Bulk action…', 'altpost' ); ?></option>
                            <option value="bulk_delete"><?php esc_html_e( 'Delete selected (no redirect)', 'altpost' ); ?></option>
                            <option value="bulk_delete_redirect"><?php esc_html_e( 'Delete + redirect to fallback image', 'altpost' ); ?></option>
                        </select>
                        <button type="button" class="button button-primary" id="altpost-broken-bulk-apply"><?php esc_html_e( 'Apply', 'altpost' ); ?></button>
                        <span class="altpost-broken-bulk-count" id="altpost-broken-bulk-count"></span>
                    </div>

                    <div id="altpost-broken-results"></div>
                </div>
            <?php endif; ?>

            <?php $this->render_footer(); ?>
        </div>
        <?php
    }

    public function render_license() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $data     = ALTPOST_License::get_license_data();
        $licensed = ALTPOST_License::has_paid_license();
        $dev_mode = defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE;
        $paddle_success = isset( $_GET['paddle'] ) && 'success' === sanitize_key( wp_unslash( $_GET['paddle'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only Paddle return-URL flag; no state change.
        ?>
        <div class="wrap altpost-wrap">
            <?php $this->render_page_header( __( 'License', 'altpost' ) ); ?>
            <?php $this->render_nav( 'license' ); ?>

            <p class="description" style="max-width:720px;margin-bottom:16px;">
                <?php esc_html_e( 'Optional — upgrade anytime. The free tier includes 10 images per month with no license key required.', 'altpost' ); ?>
            </p>

            <?php if ( $paddle_success ) : ?>
                <div class="notice notice-success inline"><p>
                    <?php esc_html_e( 'Thank you for your purchase! Enter the license key from your confirmation email below to activate your plan.', 'altpost' ); ?>
                </p></div>
            <?php endif; ?>

            <?php if ( $dev_mode ) : ?>
                <div class="altpost-panel altpost-dev-notice">
                    <h2><span class="dashicons dashicons-admin-tools"></span> <?php esc_html_e( 'Developer Mode Active', 'altpost' ); ?></h2>
                    <p><?php esc_html_e( 'ALTPOST_DEV_MODE is enabled. All Pro features are unlocked for testing without a license key.', 'altpost' ); ?></p>
                    <p class="description"><?php esc_html_e( 'To disable: set define( \'ALTPOST_DEV_MODE\', false ) in wp-config.php before going to production.', 'altpost' ); ?></p>
                </div>
            <?php endif; ?>

            <div class="altpost-panel">
                <h2><?php esc_html_e( 'License Status', 'altpost' ); ?></h2>

                <table class="altpost-license-table">
                    <tr>
                        <th><?php esc_html_e( 'Status', 'altpost' ); ?></th>
                        <td>
                            <?php if ( $dev_mode ) : ?>
                                <span class="altpost-badge altpost-badge-warn">DEV MODE</span>
                            <?php elseif ( ! $licensed ) : ?>
                                <span class="altpost-badge altpost-badge-ok"><?php esc_html_e( 'Free tier', 'altpost' ); ?></span>
                            <?php elseif ( 'active' === $data['status'] ) : ?>
                                <span class="altpost-badge altpost-badge-ok"><?php esc_html_e( 'Active', 'altpost' ); ?></span>
                            <?php elseif ( 'grace' === $data['status'] ) : ?>
                                <span class="altpost-badge altpost-badge-warn"><?php esc_html_e( 'Grace Period', 'altpost' ); ?></span>
                            <?php else : ?>
                                <span class="altpost-badge altpost-badge-error"><?php esc_html_e( 'Inactive', 'altpost' ); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php if ( $data['email'] ) : ?>
                        <tr><th><?php esc_html_e( 'Email',   'altpost' ); ?></th><td><?php echo esc_html( $data['email'] ); ?></td></tr>
                    <?php endif; ?>
                    <tr><th><?php esc_html_e( 'Plan',    'altpost' ); ?></th><td><?php echo esc_html( ALTPOST_License::plan_label() ); ?></td></tr>
                    <?php if ( $data['expires'] ) : ?>
                        <tr><th><?php esc_html_e( 'Expires', 'altpost' ); ?></th><td><?php echo esc_html( $data['expires'] ); ?></td></tr>
                    <?php endif; ?>
                    <?php
                    $cr_limit = ALTPOST_License::monthly_quota();
                    $cr_used  = ALTPOST_License::monthly_usage();
                    $cr_days  = ALTPOST_License::days_until_reset();
                    ?>
                    <tr>
                        <th><?php esc_html_e( 'Credits', 'altpost' ); ?></th>
                        <td>
                            <?php
                            if ( $cr_limit > 0 ) {
                                printf(
                                    /* translators: 1: used, 2: limit */
                                    esc_html__( 'Used %1$s of %2$s this month.', 'altpost' ),
                                    '<strong>' . esc_html( number_format_i18n( $cr_used ) ) . '</strong>',
                                    '<strong>' . esc_html( number_format_i18n( $cr_limit ) ) . '</strong>'
                                );
                                if ( null !== $cr_days ) {
                                    echo ' ' . sprintf(
                                        /* translators: %d: days */
                                        esc_html( _n( 'Resets in %d day.', 'Resets in %d days.', $cr_days, 'altpost' ) ),
                                        (int) $cr_days
                                    );
                                }
                            } else {
                                esc_html_e( 'Unlimited (developer mode).', 'altpost' );
                            }
                            ?>
                            <?php if ( $cr_limit > 0 && $cr_used >= $cr_limit ) : ?>
                                <span style="margin-left:8px;"><?php
                                ALTPOST_Paddle::render_checkout_button(
                                    __( 'Upgrade', 'altpost' ),
                                    'standard',
                                    'button button-small button-primary'
                                );
                                ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>

                <h3><?php esc_html_e( 'Upgrade with a License Key', 'altpost' ); ?></h3>
                <p class="description"><?php esc_html_e( 'Paste the key from your purchase confirmation email to unlock a paid plan.', 'altpost' ); ?></p>
                <p>
                    <input type="text" id="altpost-license-key" value="<?php echo esc_attr( $data['key'] ); ?>" class="regular-text" placeholder="A63-XXXXXX-XXXXXX-XXXXXX" />
                    <button type="button" class="button button-primary" id="altpost-activate"><?php esc_html_e( 'Activate', 'altpost' ); ?></button>
                    <?php if ( $data['key'] ) : ?>
                        <button type="button" class="button" id="altpost-deactivate"><?php esc_html_e( 'Deactivate', 'altpost' ); ?></button>
                    <?php endif; ?>
                    <span class="altpost-inline-status" id="altpost-license-status"></span>
                </p>
            </div>

            <div class="altpost-panel altpost-upgrade">
                <h2><?php esc_html_e( 'Purchase a License', 'altpost' ); ?></h2>
                <p><?php esc_html_e( 'Unlock more images, smarter context, and hands-off automation. Secure checkout powered by Paddle.', 'altpost' ); ?></p>
                <p>
                    <?php
                    ALTPOST_Paddle::render_checkout_button(
                        __( 'Get Standard', 'altpost' ),
                        'standard',
                        'button button-primary altpost-paddle-checkout'
                    );
                    echo ' ';
                    ALTPOST_Paddle::render_checkout_button(
                        __( 'Get Max', 'altpost' ),
                        'max',
                        'button altpost-paddle-checkout'
                    );
                    ?>
                </p>
                <?php if ( ! ALTPOST_Paddle::is_configured() ) : ?>
                    <p class="description"><?php esc_html_e( 'Checkout is temporarily unavailable. Please try again later or contact support@a63.ai.', 'altpost' ); ?></p>
                <?php else : ?>
                    <p class="description"><?php esc_html_e( 'Checkout opens on a63.ai in a new tab. After purchase, paste the license key from your confirmation email above.', 'altpost' ); ?></p>
                <?php endif; ?>
            </div>

            <div class="altpost-panel">
                <h2><?php esc_html_e( 'Legal', 'altpost' ); ?></h2>
                <p>
                    <a href="https://a63.ai/terms-of-service/" target="_blank" rel="noopener"><?php esc_html_e( 'Terms of Service', 'altpost' ); ?></a>
                    &middot;
                    <a href="https://a63.ai/privacy-policy/" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy Policy', 'altpost' ); ?></a>
                    &middot;
                    <a href="https://a63.ai/refund-policy/" target="_blank" rel="noopener"><?php esc_html_e( 'Refund Policy', 'altpost' ); ?></a>
                </p>
            </div>

            <?php $this->render_footer(); ?>
        </div>
        <?php
    }

    /* Navigation tabs */
    private function render_nav( $active ) {
        $tabs = [
            'dashboard' => [ 'label' => __( 'Dashboard', 'altpost' ), 'url' => admin_url( 'admin.php?page=altpost-dashboard' ) ],
            'settings'  => [ 'label' => __( 'Settings', 'altpost' ), 'url' => admin_url( 'admin.php?page=altpost-settings' ) ],
        ];

        if ( ALTPOST_Edition::has_module( 'imagemanager' ) ) {
            $tabs['images'] = [ 'label' => __( 'Image Manager', 'altpost' ), 'url' => admin_url( 'admin.php?page=altpost-images' ) ];
        }

        if ( ALTPOST_Edition::has_module( 'broken' ) ) {
            $tabs['broken'] = [ 'label' => __( 'Broken Images', 'altpost' ), 'url' => admin_url( 'admin.php?page=altpost-broken' ) ];
        }

        if ( ALTPOST_Edition::is_org() ) {
            $tabs['upgrade'] = [ 'label' => __( 'Upgrade', 'altpost' ), 'url' => admin_url( 'admin.php?page=altpost-upgrade' ) ];
        } else {
            $tabs['pricing'] = [ 'label' => __( 'Pricing', 'altpost' ), 'url' => ALTPOST_Edition::pricing_admin_url() ];
            $tabs['license'] = [ 'label' => __( 'License', 'altpost' ), 'url' => admin_url( 'admin.php?page=altpost-license' ) ];
        }

        echo '<h2 class="nav-tab-wrapper altpost-nav">';
        foreach ( $tabs as $id => $tab ) {
            $class = 'nav-tab' . ( $id === $active ? ' nav-tab-active' : '' );
            echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $tab['url'] ) . '">' . esc_html( $tab['label'] ) . '</a>';
        }
        echo '</h2>';
    }

    /* ============================================================
     * AJAX
     * ============================================================ */

    /**
     * Verify the current user can edit an attachment.
     */
    private function can_edit_attachment( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
            return false;
        }
        return current_user_can( 'edit_post', $attachment_id );
    }

    private function verify_attachment( $attachment_id ) {
        if ( ! $this->can_edit_attachment( $attachment_id ) ) {
            wp_send_json_error( [ 'message' => __( 'You cannot edit this attachment.', 'altpost' ) ] );
        }
    }

    private function render_footer() {
        ?>
            <div class="altpost-footer">
                <div class="altpost-footer-tagline"><strong>AltPost</strong> &mdash; <?php esc_html_e( 'AI image SEO for WordPress', 'altpost' ); ?></div>
                <div class="altpost-footer-links">
                    <a href="https://a63.ai/altpost/" target="_blank" rel="noopener"><?php esc_html_e( 'Product website', 'altpost' ); ?></a> &middot;
                    <a href="mailto:hello@a63.ai?subject=AltPost%20support"><?php esc_html_e( 'Help & support', 'altpost' ); ?></a> &middot;
                    <a href="https://a63.ai/terms-of-service/" target="_blank" rel="noopener"><?php esc_html_e( 'Terms', 'altpost' ); ?></a> &middot;
                    <a href="https://a63.ai/privacy-policy/" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy', 'altpost' ); ?></a> &middot;
                    <a href="https://a63.ai/refund-policy/" target="_blank" rel="noopener"><?php esc_html_e( 'Refund', 'altpost' ); ?></a>
                </div>
                <div class="altpost-footer-meta"><?php
                    echo wp_kses(
                        sprintf(
                            /* translators: %s: company link */
                            __( 'Built by %s', 'altpost' ),
                            '<a href="' . esc_url( 'https://a63digital.com/' ) . '" target="_blank" rel="noopener">' . esc_html__( 'A63 Digital Limited', 'altpost' ) . '</a>'
                        ),
                        [
                            'a' => [
                                'href'   => true,
                                'target' => true,
                                'rel'    => true,
                            ],
                        ]
                    );
                ?> &middot; Dublin, Ireland</div>
            </div>
        <?php
    }

    private function verify() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ] );
        }
    }

    private function verify_can_generate() {
        $this->verify();
        if ( ! ALTPOST_License::can_generate() ) {
            wp_send_json_error( [
                'message' => __( 'Register your email to use the free tier. Open the setup wizard to continue.', 'altpost' ),
                'code'    => 'registration_required',
            ] );
        }
    }

    public function ajax_queue_preview() {
        $this->verify();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify().
        $page     = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
        $per_page = isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 20;
        $sort     = isset( $_POST['sort'] ) ? sanitize_key( wp_unslash( $_POST['sort'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        wp_send_json_success( ALTPOST_Runner::get_queue_preview( $page, $per_page, $sort ) );
    }

    public function ajax_run_batch() {
        $this->verify_can_generate();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_can_generate() → verify().
        $size  = isset( $_POST['size'] ) ? absint( $_POST['size'] ) : 25;
        $size  = max( 1, min( 200, $size ) );

        $sort  = isset( $_POST['sort'] ) ? sanitize_key( wp_unslash( $_POST['sort'] ) ) : '';
        $fresh = ! empty( $_POST['fresh'] );

        $ids = null;
        if ( $fresh && isset( $_POST['ids'] ) ) {
            $raw = wp_unslash( $_POST['ids'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in sanitize_selected_ids.
            if ( is_string( $raw ) ) {
                $decoded = json_decode( $raw, true );
                $raw     = is_array( $decoded ) ? $decoded : preg_split( '/\s*,\s*/', $raw );
            }
            if ( is_array( $raw ) ) {
                $ids = $raw;
            } else {
                $ids = [];
            }
            if ( empty( $ids ) ) {
                wp_send_json_error( [
                    'message' => __( 'Select at least one image to run.', 'altpost' ),
                    'code'    => 'no_selection',
                ] );
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        // Pass sort + fresh (+ optional ids) straight through to the runner.
        wp_send_json_success( ALTPOST_Runner::run_batch( $size, $sort, $fresh, $ids ) );
    }

    public function ajax_pause() {
        $this->verify();
        set_transient( ALTPOST_Runner::PAUSE_KEY, 1, 600 );
        wp_send_json_success( [ 'paused' => true ] );
    }

    public function ajax_stop() {
        $this->verify();
        delete_transient( ALTPOST_Runner::PAUSE_KEY );
        delete_transient( ALTPOST_Runner::QUEUE_KEY );
        delete_transient( ALTPOST_Runner::LOCK_KEY );
        delete_option( ALTPOST_Runner::TOTALS_KEY );
        wp_send_json_success( [ 'stopped' => true ] );
    }

    public function ajax_stats() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'forbidden' );
        }
        wp_send_json_success( [
            'stats'   => ALTPOST_Stats::get_stats(),
            'results' => get_option( ALTPOST_Runner::RESULTS_KEY, [] ),
            'totals'  => get_option( ALTPOST_Runner::TOTALS_KEY, null ),
        ] );
    }

    public function ajax_rerun_single() {
        $this->verify_can_generate();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_can_generate() → verify().
        $id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $this->verify_attachment( $id );

        if ( ! ALTPOST_License::has_quota() ) {
            wp_send_json_error( [ 'message' => __( 'Monthly quota reached.', 'altpost' ) ] );
        }

        $r  = ALTPOST_Runner::process_single( $id, true );

        if ( is_wp_error( $r ) ) {
            wp_send_json_error( [ 'message' => $r->get_error_message() ] );
        }

        // Keep the stored batch-results option in sync so subsequent
        // stats refreshes don't re-render the table with stale data.
        self::sync_stored_result( $id, 'updated', $r );

        wp_send_json_success( [
            'id'    => $id,
            'alt'   => $r,
            'thumb' => wp_get_attachment_image( $id, 'thumbnail' ),
        ] );
    }

    public function ajax_rollback_single() {
        $this->verify();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify().
        $id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $this->verify_attachment( $id );

        if ( ! ALTPOST_License::can_rollback() ) {
            wp_send_json_error( [
                'message' => __( 'Monthly rollback limit reached. Upgrade to Max for unlimited rollbacks.', 'altpost' ),
            ] );
        }

        $r  = ALTPOST_Runner::rollback( $id );

        if ( is_wp_error( $r ) ) {
            wp_send_json_error( [ 'message' => $r->get_error_message() ] );
        }

        self::sync_stored_result( $id, 'rolled back', $r );

        wp_send_json_success( [ 'id' => $id, 'alt' => $r ] );
    }

    /**
     * Update the stored last-batch results row for an attachment so the
     * dashboard's stats refresh can't re-render stale alt text over the top
     * of a freshly updated row.
     */
    private static function sync_stored_result( $id, $status, $alt ) {
        $id      = (int) $id;
        $results = get_option( ALTPOST_Runner::RESULTS_KEY, [] );

        if ( ! is_array( $results ) ) {
            $results = [];
        }

        $found = false;
        foreach ( $results as $i => $row ) {
            if ( isset( $row['id'] ) && (int) $row['id'] === $id ) {
                $results[ $i ]['status'] = $status;
                $results[ $i ]['alt']    = (string) $alt;
                $results[ $i ]['thumb']  = wp_get_attachment_image( $id, 'thumbnail' );
                unset( $results[ $i ]['msg'] );
                $found = true;
                break;
            }
        }

        if ( ! $found ) {
            // Not in the last batch — prepend so the user still sees it.
            array_unshift( $results, [
                'id'     => $id,
                'status' => $status,
                'alt'    => (string) $alt,
                'thumb'  => wp_get_attachment_image( $id, 'thumbnail' ),
            ] );
        }

        update_option( ALTPOST_Runner::RESULTS_KEY, $results, false );
    }

    public function ajax_save_alt() {
        $this->verify();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify().
        $id  = isset( $_POST['id'] )  ? absint( $_POST['id'] ) : 0;
        $this->verify_attachment( $id );
        $alt = isset( $_POST['alt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['alt'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $prev = get_post_meta( $id, '_wp_attachment_image_alt', true );
        update_post_meta( $id, '_altpost_prev_alt', $prev );
        update_post_meta( $id, '_wp_attachment_image_alt', $alt );
        clean_attachment_cache( $id );
        wp_cache_delete( $id, 'post_meta' );

        self::sync_stored_result( $id, 'edited', $alt );

        wp_send_json_success( [ 'id' => $id, 'alt' => $alt ] );
    }

    public function ajax_activate_license() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'forbidden' );
        }
        $key    = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
        $result = ALTPOST_License::activate( $key );

        if ( $result['success'] ) {
            wp_send_json_success( $result );
        }
        wp_send_json_error( $result );
    }

    /**
     * AJAX: regenerate alt text from inside the WP media modal.
     * Reuses the runner with force_overwrite so the user sees an immediate change.
     */
    public function ajax_modal_regenerate() {
        check_ajax_referer( 'altpost', 'nonce' );

        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( [ 'message' => __( 'Forbidden', 'altpost' ) ] );
        }

        if ( ! ALTPOST_License::can_generate() ) {
            wp_send_json_error( [
                'message' => __( 'Register your email to use the free tier.', 'altpost' ),
                'code'    => 'registration_required',
            ] );
        }

        $id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
        if ( ! $this->can_edit_attachment( $id ) ) {
            wp_send_json_error( [ 'message' => __( 'You cannot edit this attachment.', 'altpost' ) ] );
        }

        if ( ! ALTPOST_License::has_quota() ) {
            wp_send_json_error( [ 'message' => __( 'Monthly quota reached.', 'altpost' ) ] );
        }

        $r = ALTPOST_Runner::process_single( $id, true );

        if ( is_wp_error( $r ) ) {
            wp_send_json_error( [ 'message' => $r->get_error_message() ] );
        }

        wp_send_json_success( [
            'id'  => $id,
            'alt' => $r,
        ] );
    }

    /**
     * AJAX: full summary for an attachment — alt/title/description, plus the
     * previous values stored for rollback. Used by the dashboard summary modal.
     */
    public function ajax_attachment_summary() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'edit_posts' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ] );
        }

        $id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
        if ( ! $this->can_edit_attachment( $id ) ) {
            wp_send_json_error( [ 'message' => 'bad_id' ] );
        }

        $post = get_post( $id );

        $current = [
            'alt'         => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
            'title'       => $post ? (string) $post->post_title : '',
            'description' => $post ? (string) $post->post_content : '',
        ];

        $previous = [
            'alt'         => (string) get_post_meta( $id, '_altpost_prev_alt', true ),
            'title'       => (string) get_post_meta( $id, '_altpost_prev_title', true ),
            'description' => (string) get_post_meta( $id, '_altpost_prev_description', true ),
        ];

        $generated_at = (int) get_post_meta( $id, '_altpost_generated_at', true );

        wp_send_json_success( [
            'id'           => $id,
            'filename'     => wp_basename( get_attached_file( $id ) ?: '' ),
            'preview'      => wp_get_attachment_image_url( $id, 'medium' ) ?: wp_get_attachment_image_url( $id, 'full' ),
            'edit_url'     => admin_url( 'post.php?post=' . $id . '&action=edit' ),
            'current'      => $current,
            'previous'     => $previous,
            'generated_at' => $generated_at ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $generated_at ) : '',
        ] );
    }

    public function ajax_deactivate_license() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'forbidden' );
        }
        $result = ALTPOST_License::deactivate();
        wp_send_json_success( $result );
    }

    /* ============================================================
     * Image Manager AJAX
     * ============================================================ */

    private function verify_image_manager() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ] );
        }
        if ( ! ALTPOST_License::can( 'image_manager' ) ) {
            wp_send_json_error( [ 'message' => __( 'Image Manager requires the Max plan.', 'altpost' ) ] );
        }
    }

    public function ajax_im_search() {
        $this->verify_image_manager();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_image_manager().
        $term = isset( $_POST['term'] ) ? sanitize_text_field( wp_unslash( $_POST['term'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        wp_send_json_success( [
            'results' => ALTPOST_ImageManager::search_posts( $term ),
        ] );
    }

    public function ajax_im_get_images() {
        $this->verify_image_manager();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_image_manager().
        $post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ( $post_id <= 0 ) {
            wp_send_json_error( [ 'message' => 'bad_id' ] );
        }

        wp_send_json_success( [
            'post_id' => $post_id,
            'title'   => get_the_title( $post_id ),
            'type'    => get_post_type( $post_id ),
            'edit'    => get_edit_post_link( $post_id, 'raw' ),
            'view'    => get_permalink( $post_id ),
            'images'  => ALTPOST_ImageManager::get_images_for_post( $post_id ),
        ] );
    }

    public function ajax_im_replace() {
        $this->verify_image_manager();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_image_manager().
        $post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
        $old_id  = isset( $_POST['old_id'] )  ? absint( $_POST['old_id'] )  : 0;
        $new_id  = isset( $_POST['new_id'] )  ? absint( $_POST['new_id'] )  : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $r = ALTPOST_ImageManager::replace_image( $post_id, $old_id, $new_id );

        if ( is_wp_error( $r ) ) {
            wp_send_json_error( [ 'message' => $r->get_error_message() ] );
        }

        wp_send_json_success( $r );
    }

    public function ajax_im_regen_alt() {
        $this->verify_image_manager();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_image_manager().
        $id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $this->verify_attachment( $id );

        if ( ! ALTPOST_License::can_generate() ) {
            wp_send_json_error( [
                'message' => __( 'Register your email to use the free tier.', 'altpost' ),
                'code'    => 'registration_required',
            ] );
        }

        if ( ! ALTPOST_License::has_quota() ) {
            wp_send_json_error( [ 'message' => __( 'Monthly quota reached.', 'altpost' ) ] );
        }

        $r  = ALTPOST_Runner::process_single( $id, true );

        if ( is_wp_error( $r ) ) {
            wp_send_json_error( [ 'message' => $r->get_error_message() ] );
        }

        wp_send_json_success( [
            'id'    => $id,
            'alt'   => $r,
            'title' => get_the_title( $id ),
        ] );
    }

    /* ============================================================
     * Broken Image Scanner AJAX
     * ============================================================ */

    private function verify_broken() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ] );
        }
        if ( ! ALTPOST_License::can( 'broken_scanner' ) ) {
            wp_send_json_error( [ 'message' => __( 'Broken Image Scanner requires the Max plan.', 'altpost' ) ] );
        }
    }

    public function ajax_broken_start() {
        $this->verify_broken();
        $state = ALTPOST_Broken::start();
        wp_send_json_success( $state );
    }

    public function ajax_broken_tick() {
        $this->verify_broken();
        wp_send_json_success( ALTPOST_Broken::tick() );
    }

    public function ajax_broken_stop() {
        $this->verify_broken();
        ALTPOST_Broken::stop();
        wp_send_json_success( [ 'stopped' => true ] );
    }

    /**
     * Unified handler for every "fix this issue" action from the broken-images table.
     */
    public function ajax_broken_fix() {
        $this->verify_broken();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_broken().
        $action      = isset( $_POST['fix']         ) ? sanitize_key( wp_unslash( $_POST['fix'] ) ) : '';
        $post_id     = isset( $_POST['post_id']     ) ? absint( $_POST['post_id'] )     : 0;
        $att_id      = isset( $_POST['attachment'] ) ? absint( $_POST['attachment'] ) : 0;
        $new_id      = isset( $_POST['new_id']      ) ? absint( $_POST['new_id'] )      : 0;
        // For delete_attachment: 0 = no redirect, -1 = use site fallback, > 0 = specific image.
        $redirect_to = isset( $_POST['redirect_to'] ) ? (int) $_POST['redirect_to'] : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $r = null;
        switch ( $action ) {
            case 'replace_orphan':
                $r = ALTPOST_Broken::fix_replace_orphan( $post_id, $att_id, $new_id );
                break;
            case 'remove_orphan':
                $r = ALTPOST_Broken::fix_remove_orphan( $post_id, $att_id );
                break;
            case 'set_thumb':
                $r = ALTPOST_Broken::fix_set_thumb( $post_id, $new_id );
                break;
            case 'remove_thumb':
                $r = ALTPOST_Broken::fix_remove_thumb( $post_id );
                break;
            case 'delete_attachment':
                $r = ALTPOST_Broken::fix_delete_attachment( $att_id, $redirect_to );
                break;
            case 'reupload':
                $r = ALTPOST_Broken::fix_reupload( $att_id, $new_id );
                break;
            default:
                wp_send_json_error( [ 'message' => __( 'Unknown fix action.', 'altpost' ) ] );
        }

        if ( is_wp_error( $r ) ) {
            wp_send_json_error( [ 'message' => $r->get_error_message() ] );
        }

        wp_send_json_success( [ 'fixed' => true ] );
    }

    /**
     * Where is this attachment used? Lazily computed when the user
     * expands a row — heavy SQL we don't want to run during the main scan.
     */
    public function ajax_broken_usage() {
        $this->verify_broken();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_broken().
        $att_id = isset( $_POST['attachment'] ) ? absint( $_POST['attachment'] ) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if ( $att_id <= 0 ) {
            wp_send_json_error( [ 'message' => 'bad_id' ] );
        }
        wp_send_json_success( [
            'attachment' => $att_id,
            'usage'      => ALTPOST_Broken::find_attachment_usage( $att_id ),
        ] );
    }

    public function ajax_dismiss_setup_notice() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'forbidden' );
        }
        update_user_meta( get_current_user_id(), 'altpost_setup_dismissed', 1 );
        wp_send_json_success();
    }

    public function ajax_register_free() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ] );
        }

        $email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
        $name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
        $consent = ! empty( $_POST['consent'] );

        $result = ALTPOST_Managed::register_free( $email, $name, $consent );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }

        // Belt-and-braces: ensure the local flag is set even if Managed already did.
        ALTPOST_License::mark_free_registered( [
            'email' => $email,
            'name'  => $name,
        ] );

        update_user_meta( get_current_user_id(), 'altpost_setup_dismissed', 1 );
        wp_send_json_success( [
            'registered'   => true,
            'can_generate' => ALTPOST_License::can_generate(),
        ] );
    }

    public function ajax_broken_bulk() {
        $this->verify_broken();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_broken().
        $action = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
        $ids    = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : [];
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $r = ALTPOST_Broken::bulk_fix( $action, $ids );
        if ( is_wp_error( $r ) ) {
            wp_send_json_error( [ 'message' => $r->get_error_message() ] );
        }
        wp_send_json_success( $r );
    }
}

// is_admin() covers both dashboard screens and admin-ajax.php requests,
// so the admin class and its AJAX handlers never load on the front-end.
if ( is_admin() ) {
    new ALTPOST_Admin();
}
