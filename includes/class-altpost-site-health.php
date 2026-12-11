<?php
/**
 * ALTPOST_Site_Health — WordPress Site Health integration.
 *
 * Surfaces missing-alt coverage in Tools → Site Health so site owners
 * discover AltPost where they already look for site status.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_Site_Health {

    public static function init() {
        add_filter( 'site_status_tests', [ __CLASS__, 'register_tests' ] );
    }

    /**
     * @param array $tests Site Health tests.
     * @return array
     */
    public static function register_tests( $tests ) {
        if ( ! is_array( $tests ) ) {
            $tests = [];
        }
        if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
            $tests['direct'] = [];
        }

        $tests['direct']['altpost_alt_coverage'] = [
            'label' => __( 'Image alt text coverage (AltPost)', 'altpost' ),
            'test'  => [ __CLASS__, 'test_alt_coverage' ],
        ];

        return $tests;
    }

    /**
     * Direct Site Health test for missing alt text.
     *
     * @return array
     */
    public static function test_alt_coverage() {
        $result = [
            'label'       => __( 'Image alt text looks healthy', 'altpost' ),
            'status'      => 'good',
            'badge'       => [
                'label' => __( 'Accessibility', 'altpost' ),
                'color' => 'blue',
            ],
            'description' => '<p>' . esc_html__( 'AltPost checked your media library for missing image alt text.', 'altpost' ) . '</p>',
            'actions'     => '',
            'test'        => 'altpost_alt_coverage',
        ];

        if ( ! class_exists( 'ALTPOST_Health' ) ) {
            return $result;
        }

        $score   = ALTPOST_Health::get_score( false );
        $missing = isset( $score['issues']['missing']['count'] ) ? (int) $score['issues']['missing']['count'] : 0;
        $scored  = isset( $score['scored'] ) ? (int) $score['scored'] : 0;
        $health  = isset( $score['score'] ) ? (int) $score['score'] : 100;
        $dash    = admin_url( 'admin.php?page=altpost-dashboard' );

        $actions = sprintf(
            '<p><a href="%s">%s</a></p>',
            esc_url( $dash ),
            esc_html__( 'Open AltPost Dashboard', 'altpost' )
        );

        if ( $scored <= 0 ) {
            $result['label']       = __( 'No images found to score yet', 'altpost' );
            $result['status']      = 'good';
            $result['description'] = '<p>' . esc_html__( 'Upload images, then AltPost can score alt text coverage automatically.', 'altpost' ) . '</p>';
            $result['actions']     = $actions;
            return $result;
        }

        // Missing alt text is the primary Site Health signal.
        if ( $missing > 0 ) {
            $result['status'] = $missing > 10 ? 'critical' : 'recommended';
            $result['label']  = sprintf(
                /* translators: 1: missing count, 2: health score 0-100 */
                __( '%1$d images missing alt text (Health Score %2$d/100)', 'altpost' ),
                $missing,
                $health
            );
            $result['description'] = '<p>' . esc_html__( 'Missing alt text hurts accessibility and image SEO. AltPost can generate descriptive alt text in bulk — no API keys required.', 'altpost' ) . '</p>';
            $result['actions']     = $actions . sprintf(
                '<p><a class="button button-primary" href="%s">%s</a></p>',
                esc_url( add_query_arg( 'altpost_health', 'missing', $dash ) ),
                esc_html__( 'Fix missing alt text with AltPost', 'altpost' )
            );
            $result['badge']['color'] = 'critical' === $result['status'] ? 'red' : 'orange';
            return $result;
        }

        // Coverage is complete, but quality issues may still lower the score.
        if ( $health < 80 ) {
            $result['status'] = $health < 50 ? 'critical' : 'recommended';
            $result['label']  = sprintf(
                /* translators: %d: health score 0-100 */
                __( 'Alt text coverage is complete, but Health Score is %d/100', 'altpost' ),
                $health
            );
            $result['description'] = '<p>' . esc_html__( 'Every image has alt text, but some look weak (filename-like, too short, or duplicated). AltPost can improve them.', 'altpost' ) . '</p>';
            $result['actions']     = $actions . sprintf(
                '<p><a class="button button-primary" href="%s">%s</a></p>',
                esc_url( $dash ),
                esc_html__( 'Improve alt text quality with AltPost', 'altpost' )
            );
            $result['badge']['color'] = 'critical' === $result['status'] ? 'red' : 'orange';
            return $result;
        }

        $result['label'] = sprintf(
            /* translators: %d: health score 0-100 */
            __( 'Alt text Health Score is %d/100', 'altpost' ),
            $health
        );
        $result['description'] = '<p>' . esc_html__( 'Great work — your media library has strong alt text coverage.', 'altpost' ) . '</p>';
        $result['actions']     = $actions;

        return $result;
    }
}
