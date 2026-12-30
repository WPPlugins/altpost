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
        add_action( 'admin_notices', [ $this, 'maybe_show_review_notice' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'maybe_enqueue_review_notice_script' ] );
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
        add_action( 'wp_ajax_altpost_health_refresh',  [ $this, 'ajax_health_refresh' ] );
        add_action( 'wp_ajax_altpost_enable_overwrite', [ $this, 'ajax_enable_overwrite' ] );
        add_action( 'wp_ajax_altpost_clear_overwrite',  [ $this, 'ajax_clear_overwrite' ] );
        add_action( 'wp_ajax_altpost_undo_batch',      [ $this, 'ajax_undo_batch' ] );
        add_action( 'wp_ajax_altpost_content_sync_preview', [ $this, 'ajax_content_sync_preview' ] );
        add_action( 'wp_ajax_altpost_content_sync_confirm', [ $this, 'ajax_content_sync_confirm' ] );
        add_action( 'wp_ajax_altpost_compliance_csv',   [ $this, 'ajax_compliance_csv' ] );
        add_action( 'admin_post_altpost_compliance_print', [ $this, 'handle_compliance_print' ] );
        if ( ! ALTPOST_Edition::is_org() ) {
            add_action( 'wp_ajax_altpost_activate_license', [ $this, 'ajax_activate_license' ] );
            add_action( 'wp_ajax_altpost_deactivate_license', [ $this, 'ajax_deactivate_license' ] );
        }
        add_action( 'wp_ajax_altpost_modal_regenerate',  [ $this, 'ajax_modal_regenerate' ] );
        add_action( 'wp_ajax_altpost_attachment_summary', [ $this, 'ajax_attachment_summary' ] );

        add_action( 'wp_ajax_altpost_dismiss_setup_notice',   [ $this, 'ajax_dismiss_setup_notice' ] );
        add_action( 'wp_ajax_altpost_dismiss_review_notice',  [ $this, 'ajax_dismiss_review_notice' ] );
        add_action( 'wp_ajax_altpost_toggle_decorative',      [ $this, 'ajax_toggle_decorative' ] );
        add_action( 'wp_ajax_altpost_refresh_credits',        [ $this, 'ajax_refresh_credits' ] );
        add_action( 'wp_ajax_altpost_batch_win',              [ $this, 'ajax_batch_win' ] );

        add_action( 'wp_dashboard_setup', [ $this, 'register_dashboard_widget' ] );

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

        // "Settings" / upgrade / check-for-updates links on the Plugins list row.
        add_filter( 'plugin_action_links_' . plugin_basename( ALTPOST_FILE ), [ $this, 'plugin_action_links' ] );
        add_action( 'admin_init', [ $this, 'maybe_force_update_check' ] );
        add_action( 'admin_notices', [ $this, 'maybe_show_update_check_notice' ] );

        // Enqueue small script on media library screens for the Regenerate button.
        add_action( 'admin_enqueue_scripts', [ $this, 'media_assets' ] );

        add_filter( 'manage_media_columns', [ $this, 'media_columns' ] );
        add_action( 'manage_media_custom_column', [ $this, 'media_column_content' ], 10, 2 );
        add_filter( 'media_row_actions', [ $this, 'media_row_actions' ], 10, 2 );
        add_filter( 'bulk_actions-upload', [ $this, 'media_bulk_actions' ] );
        add_filter( 'handle_bulk_actions-upload', [ $this, 'handle_media_bulk_actions' ], 10, 3 );
        add_action( 'admin_notices', [ $this, 'maybe_show_media_bulk_notice' ] );
        add_action( 'wp_ajax_altpost_library_generate', [ $this, 'ajax_library_generate' ] );

        // Sidebar menu icon styles (must load on all admin screens, not only AltPost pages).
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_menu_icon_styles' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_plugins_row_styles' ] );
    }

    /**
     * Add Settings / Upgrade / Check for updates links on the Plugins list page.
     *
     * Keep markup inline-only (no nested <strong>/<div>) so row actions stay on one line.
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
                $extra[]     = '<a class="altpost-plugins-upgrade" href="' . esc_url( $upgrade_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Upgrade to Pro', 'altpost' ) . '</a>';
            } else {
                $extra[] = '<a class="altpost-plugins-upgrade" href="' . esc_url( ALTPOST_Edition::pricing_admin_url() ) . '">' . esc_html__( 'Upgrade to Pro', 'altpost' ) . '</a>';
            }
        }

        if ( current_user_can( 'update_plugins' ) ) {
            $check_url = wp_nonce_url(
                add_query_arg( 'altpost_force_update_check', '1', self_admin_url( 'plugins.php' ) ),
                'altpost_force_update_check'
            );
            $extra[] = '<a href="' . esc_url( $check_url ) . '">' . esc_html__( 'Check for updates', 'altpost' ) . '</a>';
        }

        return array_merge( $extra, $links );
    }

    /**
     * Force a fresh wordpress.org update check for plugins, then return to Plugins.
     */
    public function maybe_force_update_check() {
        if ( empty( $_GET['altpost_force_update_check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below.
            return;
        }
        if ( ! current_user_can( 'update_plugins' ) ) {
            return;
        }
        check_admin_referer( 'altpost_force_update_check' );

        delete_site_transient( 'update_plugins' );
        if ( function_exists( 'wp_clean_plugins_cache' ) ) {
            wp_clean_plugins_cache( true );
        }
        wp_update_plugins();

        $redirect = add_query_arg(
            [
                'altpost_update_checked' => '1',
                'plugin_status'          => 'all',
            ],
            self_admin_url( 'plugins.php' )
        );
        // Drop our force flag from the URL.
        $redirect = remove_query_arg( [ 'altpost_force_update_check', '_wpnonce' ], $redirect );

        wp_safe_redirect( $redirect );
        exit;
    }

    /**
     * Brief confirmation after a manual update check from the Plugins row.
     */
    public function maybe_show_update_check_notice() {
        if ( empty( $_GET['altpost_update_checked'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
            return;
        }
        if ( ! current_user_can( 'update_plugins' ) ) {
            return;
        }

        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || 'plugins' !== $screen->id ) {
            return;
        }

        $basename = plugin_basename( ALTPOST_FILE );
        $updates  = get_site_transient( 'update_plugins' );
        $has_update = is_object( $updates ) && ! empty( $updates->response[ $basename ] );

        echo '<div class="notice notice-success is-dismissible"><p>';
        if ( $has_update ) {
            $new = isset( $updates->response[ $basename ]->new_version )
                ? (string) $updates->response[ $basename ]->new_version
                : '';
            printf(
                /* translators: %s: new version number */
                esc_html__( 'AltPost update check complete — version %s is available.', 'altpost' ),
                esc_html( $new ? $new : __( 'a newer release', 'altpost' ) )
            );
        } else {
            esc_html_e( 'AltPost update check complete — you are on the latest version available from WordPress.org.', 'altpost' );
        }
        echo '</p></div>';
    }

    /**
     * Keep AltPost plugin row actions on one line on plugins.php.
     */
    public function enqueue_plugins_row_styles( $hook_suffix ) {
        if ( 'plugins.php' !== $hook_suffix ) {
            return;
        }

        $css = 'tr[data-slug="altpost"] .row-actions{white-space:nowrap;}'
            . 'tr[data-slug="altpost"] .row-actions a{display:inline;}'
            . 'tr[data-slug="altpost"] .row-actions .altpost-plugins-upgrade{font-weight:600;}';

        wp_register_style( 'altpost-plugins-row', false, [], ALTPOST_VERSION );
        wp_enqueue_style( 'altpost-plugins-row' );
        wp_add_inline_style( 'altpost-plugins-row', $css );
    }

    /**
     * Whether the current admin screen is an AltPost page.
     *
     * @return bool
     */
    /**
     * Inline accessible help tip (dashicons + hover/focus tooltip).
     *
     * @param string $text Translated tooltip text.
     */
    private function render_help_tip( $text ) {
        printf(
            ' <button type="button" class="altpost-help-tip" data-tip="%1$s" aria-label="%1$s"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span></button>',
            esc_attr( $text )
        );
    }

    /**
     * Free-tier registration fields (Dashboard + setup wizard). Prefills admin email.
     *
     * @param string $button_label Primary CTA label.
     */
    private function render_register_free_fields( $button_label = '' ) {
        $admin_email = (string) get_option( 'admin_email' );
        $is_org      = ALTPOST_Edition::is_org();
        if ( '' === $button_label ) {
            $button_label = __( 'Start free', 'altpost' );
        }
        ?>
        <div class="altpost-register-form" style="max-width:480px;">
            <p>
                <label for="altpost-reg-email"><strong><?php esc_html_e( 'Email address', 'altpost' ); ?></strong> <span class="required">*</span></label><br />
                <input type="email" id="altpost-reg-email" class="regular-text" value="<?php echo esc_attr( $admin_email ); ?>" required autocomplete="email" style="width:100%;max-width:400px;" />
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
                <button type="button" class="button button-primary" id="altpost-register-free"><?php echo esc_html( $button_label ); ?></button>
                <span class="altpost-inline-status" id="altpost-register-status" aria-live="polite"></span>
            </p>
        </div>
        <?php
    }

    /**
     * Dashboard homepage: inline free registration or registered status.
     */
    private function render_dashboard_registration() {
        if ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE ) {
            return;
        }
        if ( ALTPOST_License::has_paid_license() ) {
            return;
        }

        if ( ALTPOST_License::is_free_registered() ) {
            $reg = ALTPOST_License::get_free_registration();
            ?>
            <div class="altpost-panel altpost-register-status" style="border-left:4px solid #00a32a;margin-bottom:16px;">
                <h2><?php esc_html_e( 'Free tier active', 'altpost' ); ?></h2>
                <p class="description" style="margin-bottom:0;">
                    <?php
                    if ( ! empty( $reg['email'] ) ) {
                        printf(
                            /* translators: %s: registered email */
                            esc_html__( 'Registered as %s. You can generate alt text with your monthly free credits.', 'altpost' ),
                            '<strong>' . esc_html( $reg['email'] ) . '</strong>'
                        );
                    } else {
                        esc_html_e( 'Your free tier is registered. You can generate alt text with your monthly free credits.', 'altpost' );
                    }
                    ?>
                </p>
            </div>
            <?php
            return;
        }
        ?>
        <div class="altpost-panel altpost-register-prompt" style="border-left:4px solid #dba617;margin-bottom:16px;">
            <h2><?php esc_html_e( 'Start free — register your email', 'altpost' ); ?></h2>
            <p class="description">
                <?php esc_html_e( 'Unlock 60 AI images in your first month (then 15/month). No credit card. Your WordPress admin email is prefilled — confirm and start.', 'altpost' ); ?>
            </p>
            <?php $this->render_register_free_fields( __( 'Start free', 'altpost' ) ); ?>
            <?php if ( ! ALTPOST_Edition::is_org() ) : ?>
            <p class="description" style="margin-top:12px;margin-bottom:0;">
                <?php esc_html_e( 'Have a license key?', 'altpost' ); ?>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=altpost-setup' ) ); ?>"><?php esc_html_e( 'Activate in setup', 'altpost' ); ?></a>
            </p>
            <?php endif; ?>
        </div>
        <?php
    }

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
        add_action( 'admin_notices', [ $this, 'maybe_show_review_notice' ] );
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

        wp_enqueue_style(
            'altpost-media-library',
            ALTPOST_URL . 'assets/css/media-library.css',
            [],
            ALTPOST_VERSION
        );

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
                'regenerate'     => __( 'Regenerate with AI', 'altpost' ),
                'regenerate_alt' => __( 'Regenerate alt', 'altpost' ),
                'generate'       => __( 'Generate alt', 'altpost' ),
                'working'        => __( 'Generating…', 'altpost' ),
                'failed'         => __( 'Failed', 'altpost' ),
                'done'           => __( 'Updated', 'altpost' ),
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
        add_submenu_page( 'altpost-dashboard', __( 'Batch history', 'altpost' ), __( 'Batch history', 'altpost' ), $cap, 'altpost-history', [ $this, 'render_batch_history' ] );
        add_submenu_page( 'altpost-dashboard', __( 'Compliance Report', 'altpost' ), __( 'Compliance Report', 'altpost' ), $cap, 'altpost-compliance', [ $this, 'render_compliance' ] );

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
        $this->render_brand_header(
            '<span class="altpost-badge altpost-badge-info">v' . esc_html( ALTPOST_VERSION ) . '</span>'
        );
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
        $opts_for_js = get_option( ALTPOST_OPTIONS_KEY, [] );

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
            'overwrite'  => ! empty( $opts_for_js['overwrite'] ),
            'overwrite_setting' => ! empty( $opts_for_js['overwrite'] ),
            'ignore_filename_alt' => ! empty( $opts_for_js['ignore_filename_alt'] ),
            'settings_url' => admin_url( 'admin.php?page=altpost-settings' ),
            'quota'      => [
                'used'      => ALTPOST_License::monthly_usage(),
                'limit'     => ALTPOST_License::monthly_quota(),
                'remaining' => ALTPOST_License::remaining_quota(),
            ],
            'setup_url'  => admin_url( 'admin.php?page=altpost-setup' ),
            'dashboard_url' => admin_url( 'admin.php?page=altpost-dashboard' ),
            'compliance_print_url' => admin_url( 'admin-post.php' ),
            'compliance_print_nonce' => wp_create_nonce( 'altpost_compliance_print' ),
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
                'exporting' => __( 'Preparing report…', 'altpost' ),
                'export_failed' => __( 'Could not export the report.', 'altpost' ),
                'csv_ready' => __( 'CSV download started.', 'altpost' ),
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
                'health_refreshing'   => __( 'Scanning library…', 'altpost' ),
                'health_refreshed'    => __( 'Health score updated', 'altpost' ),
                /* translators: %s: health issue label, e.g. "duplicate alt text" */
                'health_queue_loading' => __( 'Loading %s images…', 'altpost' ),
                /* translators: 1: number of images, 2: health issue label */
                'health_queue_ready'  => __( 'Showing %1$s images with %2$s — select and run to update.', 'altpost' ),
                /* translators: %s: health issue label */
                'health_queue_empty'  => __( 'No images found with %s.', 'altpost' ),
                'overwrite_title'     => __( 'Overwrite existing alt text?', 'altpost' ),
                /* translators: %s: health issue label, e.g. "Duplicate alt text" */
                'overwrite_body'      => __( 'These images already have alt text (%s). Continue to regenerate them for this batch only — your Settings overwrite preference is unchanged.', 'altpost' ),
                'overwrite_enable'    => __( 'Overwrite for this batch', 'altpost' ),
                'overwrite_cancel'    => __( 'Cancel', 'altpost' ),
                'overwrite_settings'  => __( 'Open Settings', 'altpost' ),
                'overwrite_enabling'  => __( 'Enabling…', 'altpost' ),
                'overwrite_failed'    => __( 'Could not enable overwrite for this batch. Try again or use Settings.', 'altpost' ),
                'undo_confirm'        => __( 'Undo this entire batch? Alt text will be restored for every image in the run.', 'altpost' ),
                'undo_working'        => __( 'Undoing batch…', 'altpost' ),
                'undo_done'           => __( 'Batch undone', 'altpost' ),
            ],
            'health_issue' => isset( $_GET['altpost_health'] ) ? sanitize_key( wp_unslash( $_GET['altpost_health'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only deep-link filter.
            'health_labels' => array_merge(
                class_exists( 'ALTPOST_Health' ) ? ALTPOST_Health::issue_labels() : [],
                [
                    'ml_incomplete' => __( 'incomplete multilingual runs', 'altpost' ),
                ]
            ),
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

        if ( class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active() ) {
            add_settings_section( 'altpost_multilingual', __( 'Multilingual', 'altpost' ), [ $this, 'section_multilingual_intro' ], 'altpost' );
            add_settings_field( 'multilingual_langs', __( 'Generate for languages', 'altpost' ), [ $this, 'field_multilingual_langs' ], 'altpost', 'altpost_multilingual' );
        }

        add_settings_field( 'generate_title_desc', __( 'Generate Title, Caption & Description', 'altpost' ), [ $this, 'field_generate_title_desc' ], 'altpost', 'altpost_output' );

        add_settings_section( 'altpost_behave', __( 'Behavior', 'altpost' ), '__return_false', 'altpost' );
        add_settings_field( 'overwrite', __( 'Overwrite Existing', 'altpost' ), [ $this, 'field_overwrite' ], 'altpost', 'altpost_behave' );
        add_settings_field( 'ignore_filename_alt', __( 'Treat Filename As Empty', 'altpost' ), [ $this, 'field_ignore_filename' ], 'altpost', 'altpost_behave' );
        add_settings_field( 'rename_files', __( 'Rename Generic Filenames', 'altpost' ), [ $this, 'field_rename_files' ], 'altpost', 'altpost_behave' );
        add_settings_field( 'sync_content_alt', __( 'Sync Alt Into Post Content', 'altpost' ), [ $this, 'field_sync_content_alt' ], 'altpost', 'altpost_behave' );
        add_settings_field( 'auto_on_upload', __( 'Auto-Generate On Upload', 'altpost' ), [ $this, 'field_auto_upload' ], 'altpost', 'altpost_behave' );

        if ( ALTPOST_Edition::has_module( 'background' ) ) {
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
        $lang_in = isset( $input['language'] ) ? sanitize_text_field( $input['language'] ) : '';
        $lang_code = function_exists( 'altpost_normalize_language_code' ) ? altpost_normalize_language_code( $lang_in ) : $lang_in;
        $out['language'] = '' !== $lang_code
            ? $lang_code
            : ( function_exists( 'altpost_site_default_language_code' ) ? altpost_site_default_language_code() : 'en' );
        $out['brand_suffix'] = isset( $input['brand_suffix'] ) ? sanitize_text_field( $input['brand_suffix'] ) : '';
        $out['max_length']   = isset( $input['max_length'] ) ? max( 60, min( 250, (int) $input['max_length'] ) ) : 125;
        $out['timeout']      = isset( $input['timeout'] ) ? max( 10, min( 120, (int) $input['timeout'] ) ) : 45;
        $out['overwrite']            = ! empty( $input['overwrite'] ) ? 1 : 0;
        $out['ignore_filename_alt']  = ! empty( $input['ignore_filename_alt'] ) ? 1 : 0;
        $out['rename_files']         = ! empty( $input['rename_files'] ) ? 1 : 0;
        $out['auto_on_upload']       = ! empty( $input['auto_on_upload'] ) ? 1 : 0;
        $out['dark_mode']            = 0; // Dark mode removed; keep option cleared for upgrades.
        $out['use_context']          = ! empty( $input['use_context'] ) ? 1 : 0;
        $out['deep_scan']            = ! empty( $input['deep_scan'] ) ? 1 : 0;
        $out['daily_scan']           = ! empty( $input['daily_scan'] ) ? 1 : 0;
        $out['generate_title_desc']  = ! empty( $input['generate_title_desc'] ) ? 1 : 0;
        $out['broken_auto_scan']     = ! empty( $input['broken_auto_scan'] ) ? 1 : 0;
        $out['broken_email']         = isset( $input['broken_email'] ) ? sanitize_email( $input['broken_email'] ) : '';

        if ( class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active() ) {
            $available = array_keys( ALTPOST_Multilingual::languages() );
            $raw_langs = isset( $input['multilingual_langs'] ) && is_array( $input['multilingual_langs'] )
                ? $input['multilingual_langs']
                : [];
            $clean = [];
            foreach ( $raw_langs as $code ) {
                $code = sanitize_text_field( (string) $code );
                if ( in_array( $code, $available, true ) ) {
                    $clean[] = $code;
                }
            }
            if ( empty( $clean ) ) {
                $clean = [ ALTPOST_Multilingual::default_language() ];
            }
            $out['multilingual_langs'] = array_values( array_unique( $clean ) );
        }

        $was_sync = ! empty( $current['sync_content_alt'] );
        $now_sync = ! empty( $input['sync_content_alt'] );
        $out['sync_content_alt'] = $now_sync ? 1 : 0;
        if ( ! $now_sync || ( $now_sync && ! $was_sync ) ) {
            // Off, or freshly enabled: require dry-run confirmation before syncing.
            $out['sync_content_confirmed'] = 0;
        } else {
            $out['sync_content_confirmed'] = ! empty( $current['sync_content_confirmed'] ) ? 1 : 0;
        }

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
        esc_html_e( 'AltPost handles all the AI for you — no API keys, no separate billing. Start free with 60 images in your first month (then 15/month), or add a license key anytime to unlock more.', 'altpost' );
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

        echo '<p><button type="button" class="button" id="altpost-refresh-credits">'
            . esc_html__( 'Refresh credits', 'altpost' ) . '</button> '
            . '<span id="altpost-refresh-credits-status" class="description" aria-live="polite"></span></p>';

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
                    . ' <a href="' . esc_url( admin_url( 'admin.php?page=altpost-dashboard' ) ) . '">'
                    . esc_html__( 'Register on the Dashboard', 'altpost' ) . ' &rarr;</a></p>';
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
        $o        = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val      = function_exists( 'altpost_effective_language_code' ) ? altpost_effective_language_code( $o ) : 'en';
        $langs    = function_exists( 'altpost_major_languages' ) ? altpost_major_languages() : [ 'en' => 'English' ];
        $site     = function_exists( 'altpost_site_default_language_code' ) ? altpost_site_default_language_code() : 'en';
        $site_lbl = isset( $langs[ $site ] ) ? $langs[ $site ] : $site;

        echo '<select name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[language]" id="altpost-language">';
        foreach ( $langs as $code => $label ) {
            printf(
                '<option value="%1$s" %2$s>%3$s</option>',
                esc_attr( $code ),
                selected( $val, $code, false ),
                esc_html( $label )
            );
        }
        echo '</select>';
        echo '<p class="description">' . sprintf(
            /* translators: %s: site default language name */
            esc_html__( 'Defaults to your WordPress site language (%s). Change anytime — AltPost generates alt text in the selected language.', 'altpost' ),
            esc_html( $site_lbl )
        ) . '</p>';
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

    public function section_multilingual_intro() {
        $driver = ALTPOST_Multilingual::driver();
        $slug   = $driver ? $driver->slug() : '';
        echo '<p class="description" style="max-width:720px;">';
        if ( 'wpml' === $slug ) {
            esc_html_e( 'WPML detected. Select which languages should receive AI alt text. Each language costs 1 credit per image.', 'altpost' );
        } elseif ( 'polylang' === $slug ) {
            esc_html_e( 'Polylang detected. Select which languages should receive AI alt text. Each language costs 1 credit per image.', 'altpost' );
        } else {
            esc_html_e( 'Select which languages should receive AI alt text. Each language costs 1 credit per image.', 'altpost' );
        }
        if ( $driver && $driver->uses_duplicated_media() ) {
            echo ' ' . esc_html__( 'Media is duplicated per language — alt text is written to each language’s attachment.', 'altpost' );
        } else {
            echo ' ' . esc_html__( 'A single attachment is shared — extra languages are stored in meta and served on the frontend for the current language.', 'altpost' );
        }
        echo '</p>';
    }

    public function field_multilingual_langs() {
        $o        = get_option( ALTPOST_OPTIONS_KEY, [] );
        $selected = isset( $o['multilingual_langs'] ) && is_array( $o['multilingual_langs'] )
            ? $o['multilingual_langs']
            : [ ALTPOST_Multilingual::default_language() ];
        $langs    = ALTPOST_Multilingual::languages();
        $default  = ALTPOST_Multilingual::default_language();

        echo '<fieldset>';
        foreach ( $langs as $code => $info ) {
            $label = (string) ( $info['name'] ?? $code );
            if ( $code === $default ) {
                $label .= ' (' . __( 'default', 'altpost' ) . ')';
            }
            echo '<label style="display:block;margin:4px 0;">';
            echo '<input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[multilingual_langs][]" value="' . esc_attr( $code ) . '" ';
            checked( in_array( $code, $selected, true ), true );
            echo ' /> ' . esc_html( $label . ' — ' . $code );
            echo '</label>';
        }
        echo '</fieldset>';
        echo '<p class="description" id="altpost-ml-credit-estimate"><strong>'
            . esc_html( ALTPOST_Multilingual::credit_estimate_label( 1 ) )
            . '</strong></p>';
        echo '<p class="description">' . esc_html__( 'Default language only is selected unless you check additional languages.', 'altpost' ) . '</p>';
    }

    public function field_generate_title_desc() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = ! empty( $o['generate_title_desc'] );

        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[generate_title_desc]" value="1" ';
        checked( $val, true );
        echo ' /> ';
        esc_html_e( 'Also generate Image Title, Caption, and Description with AI', 'altpost' );
        echo '</label>';
        echo '<p class="description">' . esc_html__( 'When enabled, AltPost asks the vision model for title and description (same credit as alt). When disabled, only alt text is requested and Title/Caption/Description stay unchanged unless already empty and derived locally.', 'altpost' ) . '</p>';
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

    public function field_rename_files() {
        $o   = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val = ! empty( $o['rename_files'] );
        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[rename_files]" value="1" ';
        checked( $val, true );
        echo ' /> ' . esc_html__( 'Rename generic filenames (e.g. image-1.jpg, IMG_1234.png) to descriptive, SEO-friendly names when generating alt text', 'altpost' ) . '</label>';
        $this->render_help_tip(
            /* translators: Tooltip for Rename Generic Filenames setting. */
            __( 'Recommended. Names like image-1.jpg hurt SEO and make media hard to find. When alt text is generated, AI also renames the file to a descriptive slug — same credit; updates the file and attachment metadata.', 'altpost' )
        );
        echo '<p class="description">' . esc_html__( 'Recommended. Uses the same AI credit as alt generation. Off by default. Updates the file on disk and WordPress attachment metadata.', 'altpost' ) . '</p>';
    }

    public function field_sync_content_alt() {
        $o         = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val       = ! empty( $o['sync_content_alt'] );
        $confirmed = ! empty( $o['sync_content_confirmed'] );

        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[sync_content_alt]" value="1" ';
        checked( $val, true );
        echo ' /> ' . esc_html__( 'Also update the alt attribute wherever this image appears in post content (off by default)', 'altpost' ) . '</label>';
        $this->render_help_tip(
            /* translators: Tooltip for Sync Alt Into Post Content setting. */
            __( 'Recommended. Media Library alt alone does not update images already embedded in posts. Sync keeps Gutenberg, classic, and Elementor markup matching the attachment alt. Preview and confirm before the first run.', 'altpost' )
        );
        echo '<p class="description">' . esc_html__( 'Recommended. Updates Gutenberg, classic markup, and Elementor image widgets to match the attachment alt. Skips revisions. Run Preview, then Confirm, before the first sync.', 'altpost' ) . '</p>';

        echo '<p style="margin-top:8px;">';
        echo '<button type="button" class="button" id="altpost-content-sync-preview">' . esc_html__( 'Preview content updates', 'altpost' ) . '</button> ';
        echo '<button type="button" class="button button-primary" id="altpost-content-sync-confirm" ' . disabled( ! $val || $confirmed, true, false ) . '>' . esc_html__( 'Confirm & enable sync', 'altpost' ) . '</button>';
        echo '</p>';
        echo '<p id="altpost-content-sync-preview-result" class="description" style="margin-top:6px;">';
        if ( $val && ! $confirmed ) {
            esc_html_e( 'Save settings with this option enabled, then run Preview and Confirm before syncing begins.', 'altpost' );
        } elseif ( $val && $confirmed ) {
            esc_html_e( 'Content sync is enabled and confirmed.', 'altpost' );
        }
        echo '</p>';
        ?>
        <script>
        (function ($) {
            var $result = $('#altpost-content-sync-preview-result');
            $('#altpost-content-sync-preview').on('click', function () {
                $result.text(<?php echo wp_json_encode( __( 'Scanning…', 'altpost' ) ); ?>);
                $.post(ALTPOST.ajax, { action: 'altpost_content_sync_preview', nonce: ALTPOST.nonce })
                    .done(function (resp) {
                        if (!resp || !resp.success) {
                            $result.text(<?php echo wp_json_encode( __( 'Preview failed.', 'altpost' ) ); ?>);
                            return;
                        }
                        var d = resp.data || {};
                        $result.text(
                            (d.message || '') +
                            (d.confirmed ? '' : ' ' + <?php echo wp_json_encode( __( 'Click Confirm & enable sync to allow updates.', 'altpost' ) ); ?>)
                        );
                        if (!d.confirmed) {
                            $('#altpost-content-sync-confirm').prop('disabled', false);
                        }
                    })
                    .fail(function () {
                        $result.text(<?php echo wp_json_encode( __( 'Preview failed.', 'altpost' ) ); ?>);
                    });
            });
            $('#altpost-content-sync-confirm').on('click', function () {
                $.post(ALTPOST.ajax, { action: 'altpost_content_sync_confirm', nonce: ALTPOST.nonce })
                    .done(function (resp) {
                        if (resp && resp.success) {
                            $result.text(<?php echo wp_json_encode( __( 'Content sync is enabled and confirmed.', 'altpost' ) ); ?>);
                            $('#altpost-content-sync-confirm').prop('disabled', true);
                        }
                    });
            });
        })(jQuery);
        </script>
        <?php
    }

    public function field_auto_upload() {
        $o         = get_option( ALTPOST_OPTIONS_KEY, [] );
        $val       = ! empty( $o['auto_on_upload'] );
        $can       = ALTPOST_License::can( 'auto_on_upload' );
        $remaining = class_exists( 'ALTPOST_License' ) ? ALTPOST_License::remaining_quota() : 0;

        echo '<label><input type="checkbox" name="' . esc_attr( ALTPOST_OPTIONS_KEY ) . '[auto_on_upload]" value="1" ';
        checked( $val, true );
        disabled( ! $can, true );
        echo ' /> ' . esc_html__( 'Automatically generate alt text when a new image is uploaded', 'altpost' ) . '</label>';

        if ( ! $can ) {
            echo '<p class="description" style="color:#d63638;">'
                . esc_html__( 'Requires AltPost Pro.', 'altpost' ) . ' ';
            if ( ALTPOST_Edition::is_org() ) {
                ALTPOST_Edition::render_upgrade_link( __( 'Upgrade', 'altpost' ) . ' →', 'description' );
            }
            echo '</p>';
            return;
        }

        $quota_note = ( PHP_INT_MAX === (int) $remaining )
            ? __( 'Uses your monthly AltPost credits. Existing alt text is never overwritten.', 'altpost' )
            : sprintf(
                /* translators: %s: remaining credit count */
                __( 'Uses 1 credit per image and stops when the monthly quota is reached (%s remaining). Existing alt text is never overwritten.', 'altpost' ),
                number_format_i18n( max( 0, (int) $remaining ) )
            );
        echo '<p class="description">' . esc_html( $quota_note ) . '</p>';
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

            <?php $this->render_dashboard_registration(); ?>

            <?php $this->render_health_panel(); ?>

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

            <div class="altpost-panel" id="altpost-batch-panel" tabindex="-1">
                <h2><?php esc_html_e( 'Batch Runner', 'altpost' ); ?></h2>
                <p class="description">
                    <?php esc_html_e( 'Review images missing alt text, choose which ones to process, then run. Credits are only used for selected images.', 'altpost' ); ?>
                </p>
                <div class="altpost-queue-filter-status" id="altpost-queue-filter-status" aria-live="polite" hidden></div>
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
                        <button type="button" class="altpost-results-filter" data-status="incomplete"><?php esc_html_e( 'Incomplete', 'altpost' ); ?> <span class="altpost-results-filter-count" data-count-for="incomplete">0</span></button>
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
                                <th style="width:70px;"><?php esc_html_e( 'Lang', 'altpost' ); ?></th>
                                <th><?php esc_html_e( 'Alt Text', 'altpost' ); ?></th>
                                <th style="width:100px;"><?php esc_html_e( 'Status', 'altpost' ); ?></th>
                                <th style="width:190px;"><?php esc_html_e( 'Actions', 'altpost' ); ?></th>
                            </tr>
                        </thead>
                        <tbody id="altpost-results">
                            <tr class="altpost-empty-row"><td colspan="6"><?php esc_html_e( 'No results yet. Click Start to begin.', 'altpost' ); ?></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php $this->render_footer(); ?>
        </div>

        <!-- Attachment Summary Modal -->
        <div class="altpost-modal" id="altpost-summary-modal" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="altpost-summary-title">
            <div class="altpost-modal-backdrop" data-close="1"></div>
            <div class="altpost-modal-dialog" role="document">
                <button type="button" class="altpost-modal-close" data-close="1" aria-label="<?php esc_attr_e( 'Close', 'altpost' ); ?>">&times;</button>
                <h2 id="altpost-summary-title"><?php esc_html_e( 'Attachment Summary', 'altpost' ); ?></h2>
                <div class="altpost-modal-body" id="altpost-summary-body">
                    <p class="description"><?php esc_html_e( 'Loading…', 'altpost' ); ?></p>
                </div>
            </div>
        </div>

        <!-- Post-batch win moment -->
        <div class="altpost-modal" id="altpost-win-modal" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="altpost-win-title">
            <div class="altpost-modal-backdrop" data-close="1"></div>
            <div class="altpost-modal-dialog altpost-modal-dialog--compact" role="document">
                <button type="button" class="altpost-modal-close" data-close="1" aria-label="<?php esc_attr_e( 'Close', 'altpost' ); ?>">&times;</button>
                <h2 id="altpost-win-title"><?php esc_html_e( 'Batch complete', 'altpost' ); ?></h2>
                <div class="altpost-modal-body">
                    <p id="altpost-win-message"></p>
                    <p class="description" id="altpost-win-sub"></p>
                    <p>
                        <a class="button button-primary" id="altpost-win-review" href="https://wordpress.org/support/plugin/altpost/reviews/?rate=5#new-post" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a quick review', 'altpost' ); ?></a>
                        <button type="button" class="button" data-close="1"><?php esc_html_e( 'Keep going', 'altpost' ); ?></button>
                    </p>
                </div>
            </div>
        </div>

        <!-- Health filter: enable overwrite before regenerating existing alt text -->
        <div class="altpost-modal" id="altpost-overwrite-modal" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="altpost-overwrite-title">
            <div class="altpost-modal-backdrop" data-close="1"></div>
            <div class="altpost-modal-dialog altpost-modal-dialog--compact" role="document">
                <button type="button" class="altpost-modal-close" data-close="1" aria-label="<?php esc_attr_e( 'Close', 'altpost' ); ?>">&times;</button>
                <h2 id="altpost-overwrite-title"><?php esc_html_e( 'Overwrite existing alt text?', 'altpost' ); ?></h2>
                <div class="altpost-modal-body">
                    <p id="altpost-overwrite-message"></p>
                    <p class="description">
                        <a id="altpost-overwrite-settings-link" href="<?php echo esc_url( admin_url( 'admin.php?page=altpost-settings' ) ); ?>">
                            <?php esc_html_e( 'Open Settings', 'altpost' ); ?>
                        </a>
                    </p>
                </div>
                <div class="altpost-modal-actions">
                    <button type="button" class="button" data-close="1" id="altpost-overwrite-cancel"><?php esc_html_e( 'Cancel', 'altpost' ); ?></button>
                    <button type="button" class="button button-primary" id="altpost-overwrite-enable"><?php esc_html_e( 'Overwrite for this batch', 'altpost' ); ?></button>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * First-run nudge — shown on AltPost admin pages (except Dashboard / setup)
     * until free registration or a paid license is in place. Dismissable per-user.
     * Hidden on Dashboard because the inline register form is already shown there.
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
        // Dashboard already has the inline free registration form — avoid duplicate CTA.
        if ( 'toplevel_page_altpost-dashboard' === $screen->id ) {
            return;
        }

        // Per-user dismiss (AJAX stores altpost_setup_dismissed user meta).
        if ( (int) get_user_meta( get_current_user_id(), 'altpost_setup_dismissed', true ) ) {
            return;
        }

        // Skip once setup is complete — paid license or free registration.
        if ( ( defined( 'ALTPOST_DEV_MODE' ) && ALTPOST_DEV_MODE )
            || ALTPOST_License::is_setup_complete() ) {
            return;
        }
        $dashboard_url = admin_url( 'admin.php?page=altpost-dashboard' );
        ?>
        <div class="notice notice-info is-dismissible" id="altpost-setup-notice">
            <p>
                <strong>AltPost:</strong>
                <?php esc_html_e( 'Welcome! Register your email on the Dashboard to start free with 60 images in your first month (then 15/month).', 'altpost' ); ?>
                <a href="<?php echo esc_url( $dashboard_url ); ?>"><?php esc_html_e( 'Open Dashboard', 'altpost' ); ?></a>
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
        // Must match the user meta key written by ajax_dismiss_setup_notice().
        if ( (int) get_user_meta( get_current_user_id(), 'altpost_setup_dismissed', true ) ) {
            return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( $screen && (
            'admin_page_altpost-setup' === $screen->id
            || 'toplevel_page_altpost-dashboard' === $screen->id
        ) ) {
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
     * Soft review ask — AltPost screens only, after 1 successful generation or 5 days.
     * Per-user dismiss / snooze (WordPress.org guideline #11).
     */
    public function maybe_show_review_notice() {
        if ( ! $this->should_show_review_notice() ) {
            return;
        }

        $review_url = 'https://wordpress.org/support/plugin/altpost/reviews/?rate=5#new-post';
        ?>
        <div class="notice notice-info is-dismissible" id="altpost-review-notice">
            <p>
                <strong><?php esc_html_e( 'Enjoying AltPost?', 'altpost' ); ?></strong>
                <?php esc_html_e( 'If it saved you time on alt text, a quick WordPress.org review helps other site owners find it.', 'altpost' ); ?>
                <a href="<?php echo esc_url( $review_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave a review', 'altpost' ); ?></a>
                &middot;
                <a href="#" class="altpost-review-later"><?php esc_html_e( 'Maybe later', 'altpost' ); ?></a>
                &middot;
                <a href="#" class="altpost-review-done"><?php esc_html_e( 'Already reviewed', 'altpost' ); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * Whether the current admin should see the review nudge.
     */
    private function should_show_review_notice() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return false;
        }

        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || false === strpos( (string) $screen->id, 'altpost' ) ) {
            return false;
        }

        $user_id = get_current_user_id();
        if ( (int) get_user_meta( $user_id, 'altpost_review_dismissed', true ) ) {
            return false;
        }

        $later = (int) get_user_meta( $user_id, 'altpost_review_later', true );
        if ( $later && $later > time() ) {
            return false;
        }

        $has_success = function_exists( 'altpost_has_successful_generation' )
            ? altpost_has_successful_generation()
            : false;
        $activated = (int) get_option( 'altpost_activated_at', 0 );
        if ( ! $activated && function_exists( 'altpost_ensure_review_tracking' ) ) {
            altpost_ensure_review_tracking();
            $activated = (int) get_option( 'altpost_activated_at', 0 );
        }
        $five_days = $activated && ( time() - $activated ) >= ( 5 * DAY_IN_SECONDS );

        return $has_success || $five_days;
    }

    /**
     * Dismiss / snooze handlers for the review notice.
     */
    public function maybe_enqueue_review_notice_script() {
        if ( ! $this->should_show_review_notice() ) {
            return;
        }

        wp_enqueue_script( 'jquery' );
        $nonce = wp_create_nonce( 'altpost' );
        $js    = 'jQuery(function($){'
            . 'var $n=$("#altpost-review-notice");'
            . 'if(!$n.length){return;}'
            . 'function send(reason){$.post(ajaxurl,{action:"altpost_dismiss_review_notice",nonce:' . wp_json_encode( $nonce ) . ',reason:reason});}'
            . '$n.on("click",".notice-dismiss",function(){send("dismiss");});'
            . '$n.on("click",".altpost-review-later",function(e){e.preventDefault();send("later");$n.fadeOut(150);});'
            . '$n.on("click",".altpost-review-done",function(e){e.preventDefault();send("done");$n.fadeOut(150);});'
            . '});';
        wp_add_inline_script( 'jquery-core', $js, 'after' );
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
                    <li><?php esc_html_e( 'Start free with 60 images in month one, then 15/month — upgrade any time', 'altpost' ); ?></li>
                    <li><?php esc_html_e( 'Batch-process your whole media library in a few clicks', 'altpost' ); ?></li>
                </ul>
                <p style="margin-top:20px;">
                    <button type="button" class="button button-primary altpost-setup-next" data-next="2"><?php esc_html_e( 'Continue with Free (60 first month)', 'altpost' ); ?> &rarr;</button>
                    <?php if ( ! $is_org ) : ?>
                    <button type="button" class="button altpost-setup-next" data-next="3"><?php esc_html_e( 'I have a license key', 'altpost' ); ?> &rarr;</button>
                    <?php endif; ?>
                </p>
            </div>

            <!-- STEP 2 — Free registration -->
            <div class="altpost-panel altpost-setup-pane" data-pane="2" style="display:none;">
                <h2><?php esc_html_e( 'Register for the free tier', 'altpost' ); ?></h2>
                <p class="description" style="max-width:680px;">
                    <?php esc_html_e( 'Enter your email to unlock 60 free AI-generated images in your first month (then 15/month). No credit card required.', 'altpost' ); ?>
                </p>

                <div class="altpost-setup-register-form">
                    <?php $this->render_register_free_fields( __( 'Continue with Free', 'altpost' ) ); ?>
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
                        esc_html__( 'Need more than the free monthly allowance? %s', 'altpost' ),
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

            <div class="altpost-panel" style="max-width:1100px;">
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
                <p class="description">
                    <?php esc_html_e( 'Free tier: 60 images in your first month, then 15 images per month.', 'altpost' ); ?>
                </p>
            </div>

            <div class="altpost-panel" style="max-width:1100px;">
                <h2><?php esc_html_e( 'Plans & pricing', 'altpost' ); ?></h2>
                <p class="description" style="margin-bottom:12px;">
                    <?php esc_html_e( 'AltPost Pro is a separate plugin from a63.ai. Pick a plan below — checkout and license keys are handled on a63.ai.', 'altpost' ); ?>
                </p>

                <div style="margin-bottom:20px;">
                    <div class="altpost-billing-toggle" id="altpost-upgrade-billing-toggle">
                        <button type="button" class="altpost-billing-btn altpost-billing-active" data-interval="monthly"><?php esc_html_e( 'Monthly', 'altpost' ); ?></button>
                        <button type="button" class="altpost-billing-btn" data-interval="yearly"><?php esc_html_e( 'Yearly', 'altpost' ); ?> <span style="opacity:.85;">(<?php esc_html_e( 'save up to 20%', 'altpost' ); ?>)</span></button>
                    </div>
                </div>

                <div class="altpost-pricing-grid altpost-upgrade-pricing" data-billing="monthly">
                    <div class="altpost-plan is-current">
                        <div class="altpost-plan-name"><?php esc_html_e( 'Free', 'altpost' ); ?></div>
                        <div class="altpost-plan-price"><span class="altpost-price-val">&euro;0</span><span> / <?php esc_html_e( 'mo', 'altpost' ); ?></span></div>
                        <div class="altpost-plan-period"><?php esc_html_e( 'This WordPress.org plugin', 'altpost' ); ?></div>
                        <ul class="altpost-plan-features">
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( '60 images first month, then 15/month', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Batch runner, edit & rollback', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'AI filename renaming', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Alt Text Health Score', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Compliance Report (PDF / CSV)', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'WPML & Polylang support', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Batch history & undo', 'altpost' ); ?></li>
                            <li><span class="no">&#10007;</span> <?php esc_html_e( 'Context-aware alt text', 'altpost' ); ?></li>
                            <li><span class="no">&#10007;</span> <?php esc_html_e( 'Title, caption & description', 'altpost' ); ?></li>
                            <li><span class="no">&#10007;</span> <?php esc_html_e( 'Background processing', 'altpost' ); ?></li>
                            <li><span class="no">&#10007;</span> <?php esc_html_e( 'Auto-generate on upload', 'altpost' ); ?></li>
                        </ul>
                        <span class="altpost-plan-cta altpost-cta-current"><?php esc_html_e( 'Current plan', 'altpost' ); ?></span>
                    </div>

                    <div class="altpost-plan altpost-plan-featured">
                        <div class="altpost-plan-name"><?php esc_html_e( 'Standard', 'altpost' ); ?></div>
                        <div class="altpost-plan-price">
                            <span class="altpost-price-monthly"><span class="altpost-price-val">&euro;9</span><span> / <?php esc_html_e( 'mo', 'altpost' ); ?></span></span>
                            <span class="altpost-price-yearly" hidden><span class="altpost-price-val">&euro;89</span><span> / <?php esc_html_e( 'year', 'altpost' ); ?></span></span>
                        </div>
                        <div class="altpost-plan-period">
                            <span class="altpost-price-monthly"><?php esc_html_e( 'or €89 / year (save 18%)', 'altpost' ); ?></span>
                            <span class="altpost-price-yearly" hidden><strong><?php esc_html_e( 'Save 18%', 'altpost' ); ?></strong> <?php esc_html_e( 'vs monthly', 'altpost' ); ?></span>
                        </div>
                        <ul class="altpost-plan-features">
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( '500 images / month', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Title, caption & description', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Context-aware alt text + SEO keywords', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Background processing', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Auto-generate on upload', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'WooCommerce enrichment', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Multi-language & brand suffix', 'altpost' ); ?></li>
                            <li><span class="no">&#10007;</span> <?php esc_html_e( 'Daily auto-scan', 'altpost' ); ?></li>
                            <li><span class="no">&#10007;</span> <?php esc_html_e( 'Image Manager & Broken Scanner', 'altpost' ); ?></li>
                        </ul>
                        <?php ALTPOST_Edition::render_upgrade_link( __( 'Get Standard', 'altpost' ) . ' →', 'altpost-plan-cta altpost-cta-standard', 'upgrade_standard' ); ?>
                    </div>

                    <div class="altpost-plan">
                        <div class="altpost-plan-name"><?php esc_html_e( 'Max', 'altpost' ); ?></div>
                        <div class="altpost-plan-price">
                            <span class="altpost-price-monthly"><span class="altpost-price-val">&euro;29</span><span> / <?php esc_html_e( 'mo', 'altpost' ); ?></span></span>
                            <span class="altpost-price-yearly" hidden><span class="altpost-price-val">&euro;279</span><span> / <?php esc_html_e( 'year', 'altpost' ); ?></span></span>
                        </div>
                        <div class="altpost-plan-period">
                            <span class="altpost-price-monthly"><?php esc_html_e( 'or €279 / year (save 20%)', 'altpost' ); ?></span>
                            <span class="altpost-price-yearly" hidden><strong><?php esc_html_e( 'Save 20%', 'altpost' ); ?></strong> <?php esc_html_e( 'vs monthly', 'altpost' ); ?></span>
                        </div>
                        <ul class="altpost-plan-features">
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( '5,000 images / month', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Everything in Standard', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Image Manager & Broken Image Scanner', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Daily auto-scan', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Deep content scan', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Unlimited rollback', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Multi-site (up to 5)', 'altpost' ); ?></li>
                            <li><span class="yes">&#10003;</span> <?php esc_html_e( 'Priority email support', 'altpost' ); ?></li>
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
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( '60 images first month, then 15/month', 'altpost' ); ?></li>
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
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( '500 images / month', 'altpost' ); ?></li>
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
                        <li><span class="yes">&#10003;</span> <?php esc_html_e( '5,000 images / month', 'altpost' ); ?></li>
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
                    <tr><td><?php esc_html_e( 'Monthly image quota', 'altpost' ); ?></td><td><?php esc_html_e( '60 first month, then 15', 'altpost' ); ?></td><td>500</td><td>5,000</td></tr>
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
                <?php esc_html_e( 'Optional — upgrade anytime. The free tier includes 60 images in your first month, then 15 per month, with no license key required.', 'altpost' ); ?>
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
            'dashboard'  => [ 'label' => __( 'Dashboard', 'altpost' ), 'url' => admin_url( 'admin.php?page=altpost-dashboard' ) ],
            'history'    => [ 'label' => __( 'Batch history', 'altpost' ), 'url' => admin_url( 'admin.php?page=altpost-history' ) ],
            'compliance' => [ 'label' => __( 'Compliance Report', 'altpost' ), 'url' => admin_url( 'admin.php?page=altpost-compliance' ) ],
            'settings'   => [ 'label' => __( 'Settings', 'altpost' ), 'url' => admin_url( 'admin.php?page=altpost-settings' ) ],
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
        $page         = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
        $per_page     = isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 20;
        $sort         = isset( $_POST['sort'] ) ? sanitize_key( wp_unslash( $_POST['sort'] ) ) : '';
        $health_issue = isset( $_POST['health_issue'] ) ? sanitize_key( wp_unslash( $_POST['health_issue'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ( $health_issue && class_exists( 'ALTPOST_Health' ) ) {
            if ( 'ml_incomplete' === $health_issue && class_exists( 'ALTPOST_Multilingual' ) ) {
                $ids = ALTPOST_Multilingual::get_incomplete_attachment_ids();
                wp_send_json_success( ALTPOST_Runner::get_queue_preview_for_ids( $ids, $page, $per_page ) );
            }
            $ids = ALTPOST_Health::get_issue_ids( $health_issue );
            wp_send_json_success( ALTPOST_Runner::get_queue_preview_for_ids( $ids, $page, $per_page ) );
        }

        wp_send_json_success( ALTPOST_Runner::get_queue_preview( $page, $per_page, $sort ) );
    }

    public function ajax_health_refresh() {
        $this->verify();
        $result = ALTPOST_Health::get_score( true );
        wp_send_json_success( $result );
    }

    /**
     * Enable overwrite for the current batch only (does not flip Settings permanently).
     */
    public function ajax_enable_overwrite() {
        $this->verify();
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to change settings.', 'altpost' ) ] );
        }

        ALTPOST_Runner::enable_batch_overwrite();

        wp_send_json_success( [
            'overwrite' => true,
            'oneshot'   => true,
            'message'   => __( 'Overwrite enabled for this batch only. Settings were not changed.', 'altpost' ),
        ] );
    }

    /**
     * Clear a pending batch-only overwrite oneshot (does not change Settings).
     */
    public function ajax_clear_overwrite() {
        $this->verify();
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to change settings.', 'altpost' ) ] );
        }

        ALTPOST_Runner::clear_batch_overwrite();

        wp_send_json_success( [
            'overwrite' => false,
            'oneshot'   => false,
        ] );
    }

    public function ajax_undo_batch() {
        $this->verify();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify().
        $batch_id = isset( $_POST['batch_id'] ) ? sanitize_text_field( wp_unslash( $_POST['batch_id'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $result = ALTPOST_History::undo_batch( $batch_id );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }
        wp_send_json_success( $result );
    }

    /**
     * Dry-run preview for content sync: "X occurrences in Y posts will be updated".
     */
    public function ajax_content_sync_preview() {
        $this->verify();
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ] );
        }
        if ( ! class_exists( 'ALTPOST_Content_Sync' ) ) {
            wp_send_json_error( [ 'message' => 'unavailable' ] );
        }

        $preview = ALTPOST_Content_Sync::preview_site( 50 );
        $opts    = get_option( ALTPOST_OPTIONS_KEY, [] );
        $msg     = sprintf(
            /* translators: 1: occurrence count, 2: post count, 3: attachments sampled */
            __( '%1$s occurrences in %2$s posts will be updated (sampled from %3$s images with alt text).', 'altpost' ),
            number_format_i18n( (int) $preview['occurrences'] ),
            number_format_i18n( (int) $preview['posts'] ),
            number_format_i18n( (int) $preview['attachments'] )
        );

        wp_send_json_success(
            [
                'occurrences' => (int) $preview['occurrences'],
                'posts'       => (int) $preview['posts'],
                'attachments' => (int) $preview['attachments'],
                'message'     => $msg,
                'confirmed'   => ! empty( $opts['sync_content_confirmed'] ),
            ]
        );
    }

    /**
     * Confirm content sync after dry-run preview (first enabled run gate).
     */
    public function ajax_content_sync_confirm() {
        $this->verify();
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ] );
        }

        $opts = get_option( ALTPOST_OPTIONS_KEY, [] );
        if ( ! is_array( $opts ) ) {
            $opts = [];
        }
        if ( empty( $opts['sync_content_alt'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Enable the setting and save first.', 'altpost' ) ] );
        }
        $opts['sync_content_confirmed'] = 1;
        update_option( ALTPOST_OPTIONS_KEY, $opts, false );
        wp_send_json_success( [ 'confirmed' => true ] );
    }

    /**
     * AJAX: build compliance CSV (UTF-8 BOM) for browser download.
     */
    public function ajax_compliance_csv() {
        $this->verify();
        if ( ! class_exists( 'ALTPOST_Report' ) ) {
            wp_send_json_error( [ 'message' => 'unavailable' ] );
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify().
        $from = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
        $to   = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $report = ALTPOST_Report::assemble( $from, $to, true );
        $csv    = ALTPOST_Report::build_csv( $report );
        ALTPOST_Report::log_generation( 'csv', get_current_user_id(), $from, $to );

        $filename = 'altpost-compliance-' . gmdate( 'Y-m-d' ) . '.csv';

        wp_send_json_success(
            [
                'filename' => $filename,
                'csv'      => $csv,
            ]
        );
    }

    /**
     * admin-post: print-optimized HTML for Print / Save as PDF.
     */
    public function handle_compliance_print() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Forbidden', 'altpost' ), 403 );
        }
        check_admin_referer( 'altpost_compliance_print' );

        if ( ! class_exists( 'ALTPOST_Report' ) ) {
            wp_die( esc_html__( 'Report module unavailable.', 'altpost' ) );
        }

        $from     = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
        $to       = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
        $appendix = ! isset( $_GET['appendix'] ) || '0' !== sanitize_text_field( wp_unslash( $_GET['appendix'] ) );

        $report = ALTPOST_Report::assemble( $from, $to, $appendix );
        ALTPOST_Report::log_generation( 'pdf', get_current_user_id(), $from, $to );

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- full HTML document built with escaping inside renderer.
        echo ALTPOST_Report::render_print_html( $report, $appendix );
        exit;
    }

    public function register_dashboard_widget() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        wp_add_dashboard_widget(
            'altpost_health_widget',
            __( 'AltPost Alt Text Health', 'altpost' ),
            [ $this, 'render_dashboard_widget' ]
        );
    }

    public function render_dashboard_widget() {
        $health = class_exists( 'ALTPOST_Health' ) ? ALTPOST_Health::get_score( false ) : null;
        $score  = is_array( $health ) ? (int) $health['score'] : null;
        $issues = is_array( $health ) ? ALTPOST_Health::total_issue_count( $health ) : 0;
        ?>
        <p>
            <?php if ( null === $score ) : ?>
                <?php esc_html_e( 'No scan yet.', 'altpost' ); ?>
            <?php else : ?>
                <strong><?php echo esc_html( (string) $score ); ?>/100</strong>
                &mdash;
                <?php
                printf(
                    /* translators: %s: number of issues */
                    esc_html__( '%s issue flags', 'altpost' ),
                    esc_html( number_format_i18n( $issues ) )
                );
                ?>
            <?php endif; ?>
        </p>
        <p>
            <a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=altpost-dashboard' ) ); ?>">
                <?php esc_html_e( 'Fix with AltPost', 'altpost' ); ?>
            </a>
        </p>
        <?php
    }

    /**
     * Alt Text Health Score panel (donut + issue links).
     */
    private function render_health_panel() {
        if ( ! class_exists( 'ALTPOST_Health' ) ) {
            return;
        }
        $health  = ALTPOST_Health::get_score( false );
        $score   = (int) ( $health['score'] ?? 0 );
        $labels  = ALTPOST_Health::issue_labels();
        $dash    = 2 * M_PI * 42;
        $offset  = $dash * ( 1 - ( $score / 100 ) );
        $tone    = $score >= 80 ? 'good' : ( $score >= 50 ? 'warn' : 'bad' );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only deep-link highlight.
        $active_issue = isset( $_GET['altpost_health'] ) ? sanitize_key( wp_unslash( $_GET['altpost_health'] ) ) : '';
        ?>
        <div class="altpost-panel altpost-health" id="altpost-health-panel" data-score="<?php echo esc_attr( (string) $score ); ?>">
            <div class="altpost-health-head">
                <h2><?php esc_html_e( 'Alt Text Health', 'altpost' ); ?></h2>
                <button type="button" class="button" id="altpost-health-refresh"><?php esc_html_e( 'Refresh scan', 'altpost' ); ?></button>
            </div>
            <div class="altpost-health-body">
                <div class="altpost-health-donut" aria-hidden="true">
                    <svg viewBox="0 0 100 100" width="120" height="120">
                        <circle cx="50" cy="50" r="42" fill="none" stroke="#e2e4e7" stroke-width="10"></circle>
                        <circle id="altpost-health-ring" class="altpost-health-ring tone-<?php echo esc_attr( $tone ); ?>"
                            cx="50" cy="50" r="42" fill="none" stroke-width="10"
                            stroke-dasharray="<?php echo esc_attr( (string) $dash ); ?>"
                            stroke-dashoffset="<?php echo esc_attr( (string) $offset ); ?>"
                            transform="rotate(-90 50 50)"></circle>
                        <text id="altpost-health-score-text" x="50" y="54" text-anchor="middle" class="altpost-health-score-num"><?php echo esc_html( (string) $score ); ?></text>
                    </svg>
                    <div class="altpost-health-score-label"><?php esc_html_e( 'Site score', 'altpost' ); ?></div>
                </div>
                <ul class="altpost-health-issues" id="altpost-health-issues">
                    <?php foreach ( $labels as $slug => $label ) :
                        if ( 'untranslated' === $slug && ( ! class_exists( 'ALTPOST_Multilingual' ) || ! ALTPOST_Multilingual::is_active() ) ) {
                            continue;
                        }
                        $count = (int) ( $health['issues'][ $slug ]['count'] ?? 0 );
                        $url   = admin_url( 'admin.php?page=altpost-dashboard&altpost_health=' . rawurlencode( $slug ) );
                        $sel   = ( $active_issue === $slug ) ? ' is-selected' : '';
                        ?>
                        <li>
                            <a class="altpost-health-issue-link<?php echo esc_attr( $sel ); ?>" href="<?php echo esc_url( $url ); ?>" data-issue="<?php echo esc_attr( $slug ); ?>"<?php echo $active_issue === $slug ? ' aria-current="true"' : ''; ?>>
                                <span class="count" data-issue-count="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
                                <span class="lab"><?php echo esc_html( $label ); ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <p class="altpost-health-filter-status" id="altpost-health-filter-status" aria-live="polite"></p>
            <?php
            $by_lang = isset( $health['by_language'] ) && is_array( $health['by_language'] ) ? $health['by_language'] : [];
            if ( count( $by_lang ) > 1 ) :
                $ml_names = class_exists( 'ALTPOST_Multilingual' ) ? ALTPOST_Multilingual::languages() : [];
                ?>
                <div class="altpost-health-lang" id="altpost-health-lang">
                    <h3><?php esc_html_e( 'Per-language scores', 'altpost' ); ?></h3>
                    <table class="widefat striped" style="max-width:480px;">
                        <thead>
                            <tr>
                                <th><?php esc_html_e( 'Language', 'altpost' ); ?></th>
                                <th><?php esc_html_e( 'Coverage', 'altpost' ); ?></th>
                                <th><?php esc_html_e( 'Score', 'altpost' ); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ( $by_lang as $code => $row ) :
                                $name = isset( $ml_names[ $code ]['name'] ) ? $ml_names[ $code ]['name'] : $code;
                                ?>
                                <tr>
                                    <td><?php echo esc_html( $name . ' (' . $code . ')' ); ?></td>
                                    <td><?php echo esc_html( (string) ( $row['coverage'] ?? 0 ) ); ?>%</td>
                                    <td><?php echo esc_html( (string) ( $row['score'] ?? 0 ) ); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php
            if ( class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active() ) :
                $incomplete = ALTPOST_Multilingual::get_incomplete_attachment_ids( 50 );
                if ( ! empty( $incomplete ) ) :
                    $resume_url = admin_url( 'admin.php?page=altpost-dashboard&altpost_health=ml_incomplete' );
                    $ml_sel     = ( 'ml_incomplete' === $active_issue ) ? ' is-selected' : '';
                    ?>
                    <p class="description">
                        <a class="altpost-health-issue-link<?php echo esc_attr( $ml_sel ); ?>" href="<?php echo esc_url( $resume_url ); ?>" data-issue="ml_incomplete"<?php echo 'ml_incomplete' === $active_issue ? ' aria-current="true"' : ''; ?>>
                            <?php
                            printf(
                                /* translators: %d: count */
                                esc_html__( 'Resume incomplete multilingual runs (%d images)', 'altpost' ),
                                count( $incomplete )
                            );
                            ?>
                        </a>
                    </p>
                <?php endif;
            endif;
            ?>
            <?php if ( ! empty( $health['scanned_at'] ) ) : ?>
                <p class="description" id="altpost-health-scanned">
                    <?php
                    printf(
                        /* translators: %s: datetime */
                        esc_html__( 'Last scan: %s (cached up to 12 hours)', 'altpost' ),
                        esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $health['scanned_at'] ) )
                    );
                    ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Compliance Report admin screen (PDF / CSV export + history).
     */
    public function render_compliance() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        ?>
        <div class="wrap altpost-wrap">
            <?php $this->render_brand_header( '<span class="altpost-badge altpost-badge-info">v' . esc_html( ALTPOST_VERSION ) . '</span>' ); ?>
            <?php $this->render_nav( 'compliance' ); ?>
            <?php $this->render_compliance_report_panel(); ?>
            <?php $this->render_footer(); ?>
        </div>
        <?php
    }

    /**
     * Compliance report export panel (controls, actions, history).
     */
    private function render_compliance_report_panel() {
        if ( ! class_exists( 'ALTPOST_Report' ) ) {
            return;
        }
        $history = ALTPOST_Report::get_history();
        ?>
        <div class="altpost-panel altpost-compliance" id="altpost-compliance-panel">
            <h2><?php esc_html_e( 'Compliance Report', 'altpost' ); ?></h2>
            <p class="description">
                <?php esc_html_e( 'Export a dated record of image alt text coverage, open issues, and remediation history. Useful for accessibility documentation — not a legal certification.', 'altpost' ); ?>
            </p>
            <div class="altpost-compliance-controls">
                <label>
                    <?php esc_html_e( 'From', 'altpost' ); ?>
                    <input type="date" id="altpost-report-from" value="" />
                </label>
                <label>
                    <?php esc_html_e( 'To', 'altpost' ); ?>
                    <input type="date" id="altpost-report-to" value="" />
                </label>
                <span class="description"><?php esc_html_e( 'Leave blank for all time.', 'altpost' ); ?></span>
                <label class="altpost-compliance-appendix">
                    <input type="checkbox" id="altpost-report-appendix" value="1" checked="checked" />
                    <?php esc_html_e( 'Include per-image appendix in PDF (capped at 500 rows)', 'altpost' ); ?>
                </label>
            </div>
            <p class="altpost-compliance-actions">
                <button type="button" class="button button-primary" id="altpost-report-pdf">
                    <?php esc_html_e( 'Print / Save as PDF', 'altpost' ); ?>
                </button>
                <button type="button" class="button" id="altpost-report-csv">
                    <?php esc_html_e( 'Download CSV', 'altpost' ); ?>
                </button>
                <span class="altpost-compliance-status description" id="altpost-report-status" aria-live="polite"></span>
            </p>
            <?php if ( ! empty( $history ) ) : ?>
                <div class="altpost-report-history">
                    <h3><?php esc_html_e( 'Report history', 'altpost' ); ?></h3>
                    <ul>
                        <?php
                        $shown = 0;
                        foreach ( $history as $entry ) {
                            if ( $shown >= 10 ) {
                                break;
                            }
                            ++$shown;
                            $user = ! empty( $entry['user_id'] ) ? get_userdata( (int) $entry['user_id'] ) : null;
                            $who  = $user ? $user->display_name : __( 'Unknown', 'altpost' );
                            $fmt  = strtoupper( (string) ( $entry['format'] ?? '' ) );
                            $when = ! empty( $entry['date'] )
                                ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $entry['date'] ) )
                                : '';
                            echo '<li>' . esc_html( sprintf( '%s — %s — %s', $when, $fmt, $who ) ) . '</li>';
                        }
                        ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Batch history admin screen.
     */
    public function render_batch_history() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $batches = class_exists( 'ALTPOST_History' ) ? ALTPOST_History::list_batches() : [];
        ?>
        <div class="wrap altpost-wrap">
            <?php $this->render_brand_header( '<span class="altpost-badge altpost-badge-info">v' . esc_html( ALTPOST_VERSION ) . '</span>' ); ?>
            <?php $this->render_nav( 'history' ); ?>

            <div class="altpost-panel">
                <h2><?php esc_html_e( 'Batch history', 'altpost' ); ?></h2>
                <p class="description"><?php esc_html_e( 'The last 20 batch runs. Undo restores the previous alt text for every image in that run.', 'altpost' ); ?></p>

                <table class="widefat striped altpost-history-table" id="altpost-history-table">
                    <thead>
                        <tr>
                            <th><?php esc_html_e( 'Date', 'altpost' ); ?></th>
                            <th><?php esc_html_e( 'Images', 'altpost' ); ?></th>
                            <th><?php esc_html_e( 'Credits used', 'altpost' ); ?></th>
                            <th><?php esc_html_e( 'Status', 'altpost' ); ?></th>
                            <th><?php esc_html_e( 'Actions', 'altpost' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ( empty( $batches ) ) : ?>
                            <tr><td colspan="5"><?php esc_html_e( 'No batch runs recorded yet.', 'altpost' ); ?></td></tr>
                        <?php else : ?>
                            <?php foreach ( $batches as $batch ) :
                                $bid    = (string) ( $batch['batch_id'] ?? '' );
                                $status = (string) ( $batch['status'] ?? '' );
                                $when   = ! empty( $batch['started_at'] )
                                    ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $batch['started_at'] )
                                    : '—';
                                ?>
                                <tr data-batch-id="<?php echo esc_attr( $bid ); ?>">
                                    <td><?php echo esc_html( $when ); ?></td>
                                    <td><?php echo esc_html( number_format_i18n( (int) ( $batch['processed'] ?? 0 ) ) ); ?></td>
                                    <td><?php echo esc_html( number_format_i18n( (int) ( $batch['credits'] ?? $batch['succeeded'] ?? 0 ) ) ); ?></td>
                                    <td><span class="altpost-batch-status"><?php echo esc_html( $status ); ?></span></td>
                                    <td>
                                        <?php if ( 'reverted' !== $status && 'migrated' !== $status ) : ?>
                                            <button type="button" class="button altpost-undo-batch" data-batch-id="<?php echo esc_attr( $bid ); ?>">
                                                <?php esc_html_e( 'Undo entire batch', 'altpost' ); ?>
                                            </button>
                                            <span class="altpost-undo-status" aria-live="polite"></span>
                                        <?php else : ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php $this->render_footer(); ?>
        </div>
        <?php
    }

    public function ajax_run_batch() {
        $this->verify_can_generate();

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify_can_generate() → verify().
        $size  = isset( $_POST['size'] ) ? absint( $_POST['size'] ) : 25;
        $size  = max( 1, min( 200, $size ) );

        $sort  = isset( $_POST['sort'] ) ? sanitize_key( wp_unslash( $_POST['sort'] ) ) : '';
        $fresh = ! empty( $_POST['fresh'] );

        // IDs may arrive with fresh=1 (new run) or on network retry after a
        // lost first response (fresh=0) so a missing queue can still be rebuilt
        // from the user's selection instead of the whole library.
        $ids = null;
        if ( isset( $_POST['ids'] ) ) {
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
            if ( $fresh && empty( $ids ) ) {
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
        ALTPOST_Runner::clear_batch_overwrite();
        delete_option( ALTPOST_Runner::TOTALS_KEY );
        wp_send_json_success( [ 'stopped' => true ] );
    }

    public function ajax_stats() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'forbidden' );
        }
        $results = get_option( ALTPOST_Runner::RESULTS_KEY, [] );
        if ( is_array( $results ) && class_exists( 'ALTPOST_Health' ) ) {
            foreach ( $results as &$row ) {
                if ( ! is_array( $row ) || empty( $row['id'] ) ) {
                    continue;
                }
                $deco = ALTPOST_Health::is_decorative( (int) $row['id'] );
                $row['decorative'] = $deco;
                if ( $deco ) {
                    $row['alt'] = '';
                }
            }
            unset( $row );
        }

        wp_send_json_success( [
            'stats'   => ALTPOST_Stats::get_stats(),
            'results' => is_array( $results ) ? $results : [],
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

        $r = ALTPOST_Runner::process_single( $id, true, '', true );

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
        $id   = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
        $lang = isset( $_POST['lang'] ) ? sanitize_text_field( wp_unslash( $_POST['lang'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $this->verify_attachment( $id );

        if ( ! ALTPOST_License::can_rollback() ) {
            wp_send_json_error( [
                'message' => __( 'Monthly rollback limit reached. Upgrade to Max for unlimited rollbacks.', 'altpost' ),
            ] );
        }

        $r = ALTPOST_Runner::rollback( $id, $lang );

        if ( is_wp_error( $r ) ) {
            wp_send_json_error( [ 'message' => $r->get_error_message() ] );
        }

        self::sync_stored_result( $id, 'rolled back', $r, $lang );

        wp_send_json_success( [ 'id' => $id, 'alt' => $r, 'lang' => $lang ] );
    }

    /**
     * Update the stored last-batch results row for an attachment so the
     * dashboard's stats refresh can't re-render stale alt text over the top
     * of a freshly updated row.
     *
     * @param string $lang Optional language code when multilingual rows are present.
     */
    private static function sync_stored_result( $id, $status, $alt, $lang = '' ) {
        $id      = (int) $id;
        $lang    = sanitize_text_field( (string) $lang );
        $results = get_option( ALTPOST_Runner::RESULTS_KEY, [] );

        if ( ! is_array( $results ) ) {
            $results = [];
        }

        $found = false;
        foreach ( $results as $i => $row ) {
            if ( ! isset( $row['id'] ) || (int) $row['id'] !== $id ) {
                continue;
            }
            $row_lang = isset( $row['lang'] ) ? (string) $row['lang'] : '';
            if ( '' !== $lang && $row_lang !== $lang ) {
                continue;
            }
            $results[ $i ]['status'] = $status;
            $results[ $i ]['alt']    = (string) $alt;
            $results[ $i ]['thumb']  = wp_get_attachment_image( $id, 'thumbnail' );
            if ( '' !== $lang ) {
                $results[ $i ]['lang'] = $lang;
            }
            unset( $results[ $i ]['msg'] );
            $found = true;
            break;
        }

        if ( ! $found ) {
            // Not in the last batch — prepend so the user still sees it.
            $row = [
                'id'     => $id,
                'status' => $status,
                'alt'    => (string) $alt,
                'thumb'  => wp_get_attachment_image( $id, 'thumbnail' ),
            ];
            if ( '' !== $lang ) {
                $row['lang'] = $lang;
            }
            array_unshift( $results, $row );
        }

        update_option( ALTPOST_Runner::RESULTS_KEY, $results, false );
    }

    public function ajax_save_alt() {
        $this->verify();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify().
        $id   = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
        $this->verify_attachment( $id );
        $alt  = isset( $_POST['alt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['alt'] ) ) : '';
        $lang = isset( $_POST['lang'] ) ? sanitize_text_field( wp_unslash( $_POST['lang'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $ml_active = class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active();
        if ( $ml_active && '' === $lang ) {
            $lang = ALTPOST_Multilingual::default_language();
        }

        $prev = $ml_active
            ? ALTPOST_Multilingual::get_alt( $id, $lang )
            : (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
        $batch_id = '';
        if ( class_exists( 'ALTPOST_History' ) ) {
            $batch_id = ALTPOST_History::new_batch_id();
            ALTPOST_History::upsert_batch_meta(
                $batch_id,
                [
                    'status'     => 'completed',
                    'processed'  => 1,
                    'succeeded'  => 1,
                    'credits'    => 0,
                    'started_at' => time(),
                    'ended_at'   => time(),
                    'label'      => __( 'Manual edit', 'altpost' ),
                ]
            );
            ALTPOST_History::record( $batch_id, $id, (string) $prev, $alt, '', $lang );
        } elseif ( $ml_active ) {
            update_post_meta( $id, ALTPOST_Multilingual::prev_meta_key( $lang ), $prev );
        } else {
            update_post_meta( $id, '_altpost_prev_alt', $prev );
        }

        if ( $ml_active ) {
            ALTPOST_Multilingual::set_alt( $id, $lang, $alt );
        } else {
            update_post_meta( $id, '_wp_attachment_image_alt', $alt );
        }
        clean_attachment_cache( $id );
        wp_cache_delete( $id, 'post_meta' );

        if ( class_exists( 'ALTPOST_Content_Sync' ) && ALTPOST_Content_Sync::is_enabled() ) {
            ALTPOST_Content_Sync::sync_attachment( $id, $alt, $batch_id );
        }

        self::sync_stored_result( $id, 'edited', $alt, $lang );

        wp_send_json_success( [ 'id' => $id, 'alt' => $alt, 'lang' => $lang ] );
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
     * Add an Alt text status column on Media → Library list view.
     *
     * @param array<string,string> $columns Existing columns.
     * @return array<string,string>
     */
    public function media_columns( $columns ) {
        $columns['altpost_alt'] = __( 'Alt text', 'altpost' );
        return $columns;
    }

    /**
     * Render the Media Library alt-text status cell.
     *
     * @param string $column_name Column slug.
     * @param int    $post_id     Attachment ID.
     */
    public function media_column_content( $column_name, $post_id ) {
        if ( 'altpost_alt' !== $column_name ) {
            return;
        }
        $post_id = (int) $post_id;
        if ( ! wp_attachment_is_image( $post_id ) ) {
            echo '&mdash;';
            return;
        }

        $status = $this->library_alt_status( $post_id );
        echo '<span class="altpost-lib-status altpost-lib-status--' . esc_attr( $status['slug'] ) . '">' . esc_html( $status['label'] ) . '</span>';

        if ( $this->can_edit_attachment( $post_id ) && 'decorative' !== $status['slug'] ) {
            $label = ( 'ok' === $status['slug'] )
                ? __( 'Regenerate', 'altpost' )
                : __( 'Generate alt', 'altpost' );
            echo ' <button type="button" class="button-link altpost-library-generate" data-id="' . esc_attr( (string) $post_id ) . '" data-overwrite="' . ( 'ok' === $status['slug'] ? '1' : '0' ) . '">' . esc_html( $label ) . '</button>';
            echo ' <span class="altpost-library-generate-status" aria-live="polite"></span>';
        }
    }

    /**
     * Row action on the Media Library list.
     *
     * @param array<string,string> $actions Existing actions.
     * @param WP_Post              $post    Attachment.
     * @return array<string,string>
     */
    public function media_row_actions( $actions, $post ) {
        if ( ! $post || ! wp_attachment_is_image( $post->ID ) || ! $this->can_edit_attachment( $post->ID ) ) {
            return $actions;
        }
        if ( class_exists( 'ALTPOST_Health' ) && ALTPOST_Health::is_decorative( $post->ID ) ) {
            return $actions;
        }
        $status = $this->library_alt_status( $post->ID );
        $label  = ( 'ok' === $status['slug'] ) ? __( 'Regenerate alt', 'altpost' ) : __( 'Generate alt', 'altpost' );
        $actions['altpost_generate'] = '<a href="#" class="altpost-library-generate" data-id="' . esc_attr( (string) $post->ID ) . '" data-overwrite="' . ( 'ok' === $status['slug'] ? '1' : '0' ) . '">' . esc_html( $label ) . '</a>';
        return $actions;
    }

    /**
     * Bulk action label.
     *
     * @param array<string,string> $actions Existing bulk actions.
     * @return array<string,string>
     */
    public function media_bulk_actions( $actions ) {
        $actions['altpost_generate'] = __( 'Generate alt text', 'altpost' );
        return $actions;
    }

    /**
     * Process Media Library bulk Generate alt text.
     *
     * @param string $redirect Redirect URL.
     * @param string $action   Bulk action slug.
     * @param int[]  $ids      Selected attachment IDs.
     * @return string
     */
    public function handle_media_bulk_actions( $redirect, $action, $ids ) {
        if ( 'altpost_generate' !== $action ) {
            return $redirect;
        }
        if ( ! current_user_can( 'upload_files' ) ) {
            return $redirect;
        }
        if ( ! ALTPOST_License::can_generate() ) {
            return add_query_arg( 'altpost_bulk', 'register', $redirect );
        }

        $ok      = 0;
        $skipped = 0;
        $failed  = 0;
        $quota   = 0;

        foreach ( (array) $ids as $id ) {
            $id = (int) $id;
            if ( ! $this->can_edit_attachment( $id ) ) {
                ++$skipped;
                continue;
            }
            if ( class_exists( 'ALTPOST_Health' ) && ALTPOST_Health::is_decorative( $id ) ) {
                ++$skipped;
                continue;
            }
            if ( ! ALTPOST_License::has_quota() ) {
                ++$quota;
                continue;
            }
            $status = $this->library_alt_status( $id );
            $opts   = get_option( ALTPOST_OPTIONS_KEY, [] );
            if ( 'ok' === $status['slug'] && empty( $opts['overwrite'] ) ) {
                ++$skipped;
                continue;
            }
            $force  = ( 'ok' === $status['slug'] );
            $result = ALTPOST_Runner::process_single( $id, $force, '', $force );
            if ( is_wp_error( $result ) ) {
                $code = $result->get_error_code();
                if ( in_array( $code, [ 'quota_exceeded' ], true ) ) {
                    ++$quota;
                } elseif ( in_array( $code, [ 'has_alt', 'decorative' ], true ) ) {
                    ++$skipped;
                } else {
                    ++$failed;
                }
                continue;
            }
            ++$ok;
        }

        return add_query_arg(
            [
                'altpost_bulk'    => 'done',
                'altpost_bulk_ok' => $ok,
                'altpost_bulk_skip' => $skipped,
                'altpost_bulk_fail' => $failed,
                'altpost_bulk_quota' => $quota,
            ],
            $redirect
        );
    }

    /**
     * Notice after a Media Library bulk generate.
     */
    public function maybe_show_media_bulk_notice() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || 'upload' !== $screen->id ) {
            return;
        }
        $flag = isset( $_GET['altpost_bulk'] ) ? sanitize_key( wp_unslash( $_GET['altpost_bulk'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( '' === $flag ) {
            return;
        }
        if ( 'register' === $flag ) {
            echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Register your email on the AltPost Dashboard to generate alt text.', 'altpost' ) . '</p></div>';
            return;
        }
        if ( 'done' !== $flag ) {
            return;
        }
        $ok    = isset( $_GET['altpost_bulk_ok'] ) ? (int) $_GET['altpost_bulk_ok'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $skip  = isset( $_GET['altpost_bulk_skip'] ) ? (int) $_GET['altpost_bulk_skip'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $fail  = isset( $_GET['altpost_bulk_fail'] ) ? (int) $_GET['altpost_bulk_fail'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $quota = isset( $_GET['altpost_bulk_quota'] ) ? (int) $_GET['altpost_bulk_quota'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $class = 'notice-info';
        if ( $fail || $quota ) {
            $class = 'notice-warning';
        } elseif ( $ok > 0 ) {
            $class = 'notice-success';
        }
        echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>';
        echo esc_html(
            sprintf(
                /* translators: 1: generated count, 2: skipped count, 3: failed count, 4: quota-stopped count */
                __( 'AltPost bulk generate: %1$d updated, %2$d skipped, %3$d failed, %4$d stopped for quota.', 'altpost' ),
                $ok,
                $skip,
                $fail,
                $quota
            )
        );
        echo '</p></div>';
    }

    /**
     * AJAX: generate or regenerate alt text from the Media Library list.
     */
    public function ajax_library_generate() {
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

        $overwrite = ! empty( $_POST['overwrite'] );
        $result    = ALTPOST_Runner::process_single( $id, $overwrite, '', $overwrite );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }

        $status = $this->library_alt_status( $id );
        wp_send_json_success(
            [
                'id'     => $id,
                'alt'    => $result,
                'status' => $status['slug'],
                'label'  => $status['label'],
            ]
        );
    }

    /**
     * Status slug/label for a Media Library image.
     *
     * @param int $attachment_id Attachment ID.
     * @return array{slug:string,label:string}
     */
    private function library_alt_status( $attachment_id ) {
        $attachment_id = (int) $attachment_id;
        if ( class_exists( 'ALTPOST_Health' ) && ALTPOST_Health::is_decorative( $attachment_id ) ) {
            return [
                'slug'  => 'decorative',
                'label' => __( 'Decorative', 'altpost' ),
            ];
        }
        $alt = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
        if ( '' === trim( $alt ) ) {
            return [
                'slug'  => 'missing',
                'label' => __( 'Missing', 'altpost' ),
            ];
        }
        $opts            = get_option( ALTPOST_OPTIONS_KEY, [] );
        $ignore_filename = ! empty( $opts['ignore_filename_alt'] );
        if ( $ignore_filename && class_exists( 'ALTPOST_Runner' ) && ALTPOST_Runner::is_filename_like( $attachment_id, $alt ) ) {
            return [
                'slug'  => 'filename',
                'label' => __( 'Filename', 'altpost' ),
            ];
        }
        return [
            'slug'  => 'ok',
            'label' => __( 'OK', 'altpost' ),
        ];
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

        $r = ALTPOST_Runner::process_single( $id, true, '', true );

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
            'caption'     => $post ? (string) $post->post_excerpt : '',
            'description' => $post ? (string) $post->post_content : '',
        ];

        $previous = [
            'alt'         => (string) get_post_meta( $id, '_altpost_prev_alt', true ),
            'title'       => (string) get_post_meta( $id, '_altpost_prev_title', true ),
            'caption'     => (string) get_post_meta( $id, '_altpost_prev_caption', true ),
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
            'decorative'   => class_exists( 'ALTPOST_Health' ) && ALTPOST_Health::is_decorative( $id ),
            'generated_at' => $generated_at ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $generated_at ) : '',
        ] );
    }

    /**
     * Toggle decorative (intentional empty alt) flag on an attachment.
     */
    public function ajax_toggle_decorative() {
        $this->verify();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in verify().
        $id         = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
        $decorative = ! empty( $_POST['decorative'] );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $this->verify_attachment( $id );

        if ( ! ALTPOST_Health::set_decorative( $id, $decorative ) ) {
            wp_send_json_error( [ 'message' => __( 'Could not update decorative flag.', 'altpost' ) ] );
        }

        wp_send_json_success( [
            'id'         => $id,
            'decorative' => ALTPOST_Health::is_decorative( $id ),
            'alt'        => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
        ] );
    }

    /**
     * Refresh Managed credit/quota cache (Settings button).
     */
    public function ajax_refresh_credits() {
        $this->verify();
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ] );
        }

        // Snapshot before clearing so free-tier (no bearer) cannot reset usage to 0.
        $prev = get_transient( 'altpost_managed_quota' );
        if ( ! is_array( $prev ) ) {
            $prev = get_option( 'altpost_credits_cache', null );
        }

        delete_transient( 'altpost_managed_quota' );

        // Dry-run against Managed when a license is present; free tier uses site URL metering.
        $key = '';
        if ( method_exists( 'ALTPOST_Managed', 'bearer_token' ) ) {
            $key = ALTPOST_Managed::bearer_token();
        }
        if ( '' !== $key ) {
            delete_option( 'altpost_credits_cache' );
            ALTPOST_Managed::verify_license( $key );
        } elseif ( is_array( $prev ) ) {
            // Re-arm cache from last known Hub usage (updated on each vision response).
            set_transient( 'altpost_managed_quota', $prev, DAY_IN_SECONDS );
            ALTPOST_License::sync_credits_cache( $prev );
        }

        $info  = ALTPOST_Managed::get_quota_info();
        $used  = ALTPOST_License::monthly_usage();
        $limit = ALTPOST_License::monthly_quota();

        wp_send_json_success( [
            'quota' => $info,
            'used'  => $used,
            'limit' => $limit,
            'plan'  => ALTPOST_License::get_plan(),
            'label' => sprintf(
                /* translators: 1: used, 2: limit */
                __( 'Used %1$s of %2$s credits this month.', 'altpost' ),
                number_format_i18n( $used ),
                number_format_i18n( max( 0, (int) $limit ) )
            ),
        ] );
    }

    /**
     * Post-batch win payload: refreshed Health Score + soft review CTA eligibility.
     */
    public function ajax_batch_win() {
        $this->verify();
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ] );
        }

        $before = isset( $_POST['before_score'] ) ? (int) $_POST['before_score'] : -1; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $score  = ALTPOST_Health::get_score( true );
        $after  = (int) ( $score['score'] ?? 0 );
        $delta  = ( $before >= 0 ) ? ( $after - $before ) : 0;

        $user_id   = get_current_user_id();
        $dismissed = (int) get_user_meta( $user_id, 'altpost_review_dismissed', true );
        $later     = (int) get_user_meta( $user_id, 'altpost_review_later', true );
        $show_review = ! $dismissed && ( ! $later || $later <= time() );

        wp_send_json_success( [
            'before'      => $before,
            'after'       => $after,
            'delta'       => $delta,
            'missing'     => (int) ( $score['issues']['missing']['count'] ?? 0 ),
            'health'      => $score,
            'show_review' => $show_review,
            'message'     => $delta > 0
                ? sprintf(
                    /* translators: 1: score before, 2: score after */
                    __( 'Health Score improved from %1$d to %2$d.', 'altpost' ),
                    $before,
                    $after
                )
                : sprintf(
                    /* translators: %d: current health score */
                    __( 'Batch finished. Health Score is %d/100.', 'altpost' ),
                    $after
                ),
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

    public function ajax_dismiss_review_notice() {
        check_ajax_referer( 'altpost', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'forbidden' );
        }

        $user_id = get_current_user_id();
        $reason  = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : 'dismiss';

        if ( 'later' === $reason ) {
            // Snooze for 30 days.
            update_user_meta( $user_id, 'altpost_review_later', time() + ( 30 * DAY_IN_SECONDS ) );
            delete_user_meta( $user_id, 'altpost_review_dismissed' );
        } else {
            // dismiss / done / unknown → permanent per-user dismiss.
            update_user_meta( $user_id, 'altpost_review_dismissed', 1 );
            delete_user_meta( $user_id, 'altpost_review_later' );
        }

        wp_send_json_success( [ 'reason' => $reason ] );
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
