<?php
/**
 * ALTPOST_Report — Compliance report data, CSV, and print-optimized HTML.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ALTPOST_Report {

	const HISTORY_OPTION = 'altpost_report_history';
	const HISTORY_MAX    = 50;
	const APPENDIX_CAP   = 500;

	/**
	 * Default branding (free / WordPress.org). Filterable for Pro white-label.
	 *
	 * @return array{logo_url:string,prepared_by:string,footer:string}
	 */
	public static function branding() {
		$prepared = sprintf(
			/* translators: %s: plugin version */
			__( 'Prepared with AltPost by A63 Digital (v%s)', 'altpost' ),
			defined( 'ALTPOST_VERSION' ) ? ALTPOST_VERSION : ''
		);

		$defaults = [
			'logo_url'     => '',
			'prepared_by'  => $prepared,
			'footer'       => __( 'This report documents image alternative text status. It is not a legal certification of compliance.', 'altpost' ),
		];

		/**
		 * Filter compliance report branding (Pro white-label hook).
		 *
		 * @param array $branding Keys: logo_url, prepared_by, footer.
		 */
		$branding = apply_filters( 'altpost_report_branding', $defaults );

		return wp_parse_args( is_array( $branding ) ? $branding : [], $defaults );
	}

	/**
	 * Assemble full report payload.
	 *
	 * @param string $date_from Y-m-d or empty (all time).
	 * @param string $date_to   Y-m-d or empty (all time).
	 * @param bool   $include_appendix Include per-image appendix rows.
	 * @return array
	 */
	public static function assemble( $date_from = '', $date_to = '', $include_appendix = true ) {
		$range = self::normalize_date_range( $date_from, $date_to );
		$health = class_exists( 'ALTPOST_Health' ) ? ALTPOST_Health::get_score( false ) : [];
		if ( empty( $health ) && class_exists( 'ALTPOST_Health' ) ) {
			$health = ALTPOST_Health::get_score( true );
		}

		$decorative = self::count_decorative();
		$total_all  = self::count_all_images();
		$scored     = (int) ( $health['scored'] ?? 0 );
		$with_alt   = (int) ( $health['with_alt'] ?? 0 );
		$coverage   = isset( $health['coverage'] ) ? (float) $health['coverage'] : self::coverage_percent( $with_alt, $scored );
		$score      = (int) ( $health['score'] ?? 0 );

		$issues = [];
		$labels = class_exists( 'ALTPOST_Health' ) ? ALTPOST_Health::issue_labels() : [];
		foreach ( [ 'missing', 'filename', 'duplicate', 'too_long', 'same_as_title' ] as $slug ) {
			$issues[ $slug ] = [
				'label' => $labels[ $slug ] ?? $slug,
				'count' => (int) ( $health['issues'][ $slug ]['count'] ?? 0 ),
			];
		}

		$history = self::remediation_summary( $range['from_mysql'], $range['to_mysql'], $with_alt, $scored, $coverage );

		$appendix = [];
		$appendix_truncated = false;
		$appendix_total = 0;
		if ( $include_appendix ) {
			$built           = self::build_appendix( self::APPENDIX_CAP );
			$appendix        = $built['rows'];
			$appendix_total  = $built['total'];
			$appendix_truncated = $built['total'] > self::APPENDIX_CAP;
		}

		$branding = self::branding();
		$now      = current_time( 'mysql' );

		return [
			'header' => [
				'site_name'    => (string) get_bloginfo( 'name' ),
				'site_url'     => (string) home_url( '/' ),
				'generated_at' => $now,
				'generated_at_display' => wp_date(
					get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
					current_time( 'timestamp' )
				),
				'timezone'     => wp_timezone_string(),
				'plugin_version' => defined( 'ALTPOST_VERSION' ) ? ALTPOST_VERSION : '',
				'prepared_by'  => $branding['prepared_by'],
				'logo_url'     => $branding['logo_url'],
				'footer'       => $branding['footer'],
			],
			'standards' => [
				'title' => __( 'Standards context', 'altpost' ),
				'text'  => __( 'This report documents image alternative text status on this WordPress site. Meaningful text alternatives for non-text content are addressed by WCAG 2.1 Success Criterion 1.1.1 (Non-text Content). The European Accessibility Act (Directive (EU) 2019/882) has applied since 28 June 2025. This document is an operational record of alt text coverage and remediation activity — it is not a certification that the site is legally compliant.', 'altpost' ),
			],
			'date_range' => [
				'from'       => $range['from'],
				'to'         => $range['to'],
				'label'      => $range['label'],
				'from_mysql' => $range['from_mysql'],
				'to_mysql'   => $range['to_mysql'],
			],
			'status' => [
				'total_images'      => $total_all,
				'scored_images'     => $scored,
				'with_alt'          => $with_alt,
				'coverage_percent'  => $coverage,
				'health_score'      => $score,
				'decorative_count'  => $decorative,
				'issues'            => $issues,
			],
			'remediation' => $history,
			'appendix'    => [
				'rows'     => $appendix,
				'total'    => $appendix_total,
				'truncated' => $appendix_truncated,
				'cap'      => self::APPENDIX_CAP,
			],
		];
	}

	/**
	 * Coverage percentage helper (unit-testable).
	 *
	 * @param int $with_alt Images with alt.
	 * @param int $scored   Scored images.
	 * @return float
	 */
	public static function coverage_percent( $with_alt, $scored ) {
		$with_alt = max( 0, (int) $with_alt );
		$scored   = max( 0, (int) $scored );
		if ( $scored <= 0 ) {
			return 100.0;
		}
		return round( ( $with_alt / $scored ) * 100, 1 );
	}

	/**
	 * Normalize date inputs to inclusive UTC MySQL bounds.
	 *
	 * @param string $from Y-m-d or empty.
	 * @param string $to   Y-m-d or empty.
	 * @return array{from:string,to:string,from_mysql:string,to_mysql:string,label:string}
	 */
	public static function normalize_date_range( $from = '', $to = '' ) {
		$from = is_string( $from ) ? trim( $from ) : '';
		$to   = is_string( $to ) ? trim( $to ) : '';

		if ( '' !== $from && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
			$from = '';
		}
		if ( '' !== $to && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			$to = '';
		}

		if ( '' === $from && '' === $to ) {
			return [
				'from'       => '',
				'to'         => '',
				'from_mysql' => '1970-01-01 00:00:00',
				'to_mysql'   => '9999-12-31 23:59:59',
				'label'      => __( 'All time', 'altpost' ),
			];
		}

		if ( '' === $from ) {
			$from = '1970-01-01';
		}
		if ( '' === $to ) {
			$to = gmdate( 'Y-m-d' );
		}
		if ( $from > $to ) {
			$tmp  = $from;
			$from = $to;
			$to   = $tmp;
		}

		return [
			'from'       => $from,
			'to'         => $to,
			'from_mysql' => $from . ' 00:00:00',
			'to_mysql'   => $to . ' 23:59:59',
			'label'      => sprintf(
				/* translators: 1: start date, 2: end date */
				__( '%1$s to %2$s', 'altpost' ),
				$from,
				$to
			),
		];
	}

	/**
	 * Escape a CSV field (RFC-style quotes).
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function csv_escape( $value ) {
		$value = (string) $value;
		$value = str_replace( '"', '""', $value );
		if ( preg_match( '/[",\r\n]/', $value ) || '' === $value ) {
			return '"' . $value . '"';
		}
		// Leading = + - @ can be formula injection in Excel.
		if ( preg_match( '/^[=+\-@]/', $value ) ) {
			return '"' . $value . '"';
		}
		return $value;
	}

	/**
	 * Build CSV string with UTF-8 BOM.
	 *
	 * @param array $report assemble() payload.
	 * @return string
	 */
	public static function build_csv( array $report ) {
		$lines = [];
		$bom   = "\xEF\xBB\xBF";

		$h = $report['header'] ?? [];
		$lines[] = self::csv_row( [ __( 'Compliance Report', 'altpost' ) ] );
		$lines[] = self::csv_row( [ __( 'Site name', 'altpost' ), $h['site_name'] ?? '' ] );
		$lines[] = self::csv_row( [ __( 'Site URL', 'altpost' ), $h['site_url'] ?? '' ] );
		$lines[] = self::csv_row( [ __( 'Generated', 'altpost' ), $h['generated_at_display'] ?? '' ] );
		$lines[] = self::csv_row( [ __( 'Timezone', 'altpost' ), $h['timezone'] ?? '' ] );
		$lines[] = self::csv_row( [ __( 'Prepared by', 'altpost' ), $h['prepared_by'] ?? '' ] );
		$lines[] = self::csv_row( [ __( 'Date range', 'altpost' ), $report['date_range']['label'] ?? '' ] );
		$lines[] = '';
		$lines[] = self::csv_row( [ __( 'Standards context', 'altpost' ) ] );
		$lines[] = self::csv_row( [ $report['standards']['text'] ?? '' ] );
		$lines[] = '';

		$s = $report['status'] ?? [];
		$lines[] = self::csv_row( [ __( 'Current status', 'altpost' ) ] );
		$lines[] = self::csv_row( [ __( 'Total images', 'altpost' ), (string) ( $s['total_images'] ?? 0 ) ] );
		$lines[] = self::csv_row( [ __( 'Scored images (excl. decorative)', 'altpost' ), (string) ( $s['scored_images'] ?? 0 ) ] );
		$lines[] = self::csv_row( [ __( 'Images with alt text', 'altpost' ), (string) ( $s['with_alt'] ?? 0 ) ] );
		$lines[] = self::csv_row( [ __( 'Coverage %', 'altpost' ), (string) ( $s['coverage_percent'] ?? 0 ) ] );
		$lines[] = self::csv_row( [ __( 'Health Score', 'altpost' ), (string) ( $s['health_score'] ?? 0 ) ] );
		$lines[] = self::csv_row( [ __( 'Decorative images (intentional empty alt)', 'altpost' ), (string) ( $s['decorative_count'] ?? 0 ) ] );
		$lines[] = self::csv_row( [ __( 'Issue category', 'altpost' ), __( 'Count', 'altpost' ) ] );
		foreach ( (array) ( $s['issues'] ?? [] ) as $issue ) {
			$lines[] = self::csv_row( [ (string) ( $issue['label'] ?? '' ), (string) ( $issue['count'] ?? 0 ) ] );
		}
		$lines[] = '';

		$r = $report['remediation'] ?? [];
		$lines[] = self::csv_row( [ __( 'Remediation history', 'altpost' ) ] );
		$lines[] = self::csv_row( [ __( 'Images fixed (attachment alt changes)', 'altpost' ), (string) ( $r['images_fixed'] ?? 0 ) ] );
		$lines[] = self::csv_row( [ __( 'Content sync changes', 'altpost' ), (string) ( $r['content_changes'] ?? 0 ) ] );
		$lines[] = self::csv_row( [ __( 'Batch runs', 'altpost' ), (string) ( $r['batch_count'] ?? 0 ) ] );
		if ( isset( $r['coverage_before'] ) && null !== $r['coverage_before'] ) {
			$lines[] = self::csv_row( [ __( 'Approx. coverage before (derived)', 'altpost' ), (string) $r['coverage_before'] ] );
			$lines[] = self::csv_row( [ __( 'Coverage after (current)', 'altpost' ), (string) ( $r['coverage_after'] ?? '' ) ] );
		}
		$lines[] = self::csv_row( [ __( 'Batch ID', 'altpost' ), __( 'Date', 'altpost' ), __( 'Changes', 'altpost' ) ] );
		foreach ( (array) ( $r['batches'] ?? [] ) as $batch ) {
			$lines[] = self::csv_row(
				[
					(string) ( $batch['batch_id'] ?? '' ),
					(string) ( $batch['date'] ?? '' ),
					(string) ( $batch['changes'] ?? 0 ),
				]
			);
		}
		$lines[] = '';

		$lines[] = self::csv_row( [ __( 'Appendix — per-image status', 'altpost' ) ] );
		$lines[] = self::csv_row(
			[
				__( 'Attachment ID', 'altpost' ),
				__( 'Filename', 'altpost' ),
				__( 'Current alt', 'altpost' ),
				__( 'Status', 'altpost' ),
				__( 'Last updated', 'altpost' ),
			]
		);
		foreach ( (array) ( $report['appendix']['rows'] ?? [] ) as $row ) {
			$lines[] = self::csv_row(
				[
					(string) ( $row['id'] ?? '' ),
					(string) ( $row['filename'] ?? '' ),
					(string) ( $row['alt'] ?? '' ),
					(string) ( $row['status'] ?? '' ),
					(string) ( $row['updated'] ?? '' ),
				]
			);
		}
		if ( ! empty( $report['appendix']['truncated'] ) ) {
			$lines[] = self::csv_row(
				[
					sprintf(
						/* translators: 1: shown rows, 2: total rows */
						__( 'Appendix truncated: showing %1$s of %2$s images.', 'altpost' ),
						(string) count( $report['appendix']['rows'] ?? [] ),
						(string) ( $report['appendix']['total'] ?? 0 )
					),
				]
			);
		}

		$lines[] = '';
		$lines[] = self::csv_row( [ $h['footer'] ?? '' ] );

		return $bom . implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * @param array $fields Field values.
	 * @return string
	 */
	public static function csv_row( array $fields ) {
		return implode( ',', array_map( [ __CLASS__, 'csv_escape' ], $fields ) );
	}

	/**
	 * Print-optimized HTML document (no WP admin chrome).
	 *
	 * @param array $report          assemble() payload.
	 * @param bool  $include_appendix Whether to print appendix section.
	 * @return string
	 */
	public static function render_print_html( array $report, $include_appendix = true ) {
		$h = $report['header'] ?? [];
		$s = $report['status'] ?? [];
		$r = $report['remediation'] ?? [];
		$logo = ! empty( $h['logo_url'] ) ? esc_url( $h['logo_url'] ) : '';

		ob_start();
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<title><?php
		echo esc_html(
			sprintf(
				/* translators: %s: site name */
				__( 'AltPost Compliance Report — %s', 'altpost' ),
				$h['site_name'] ?? ''
			)
		);
	?></title>
	<style>
		body { font-family: Georgia, "Times New Roman", serif; color: #1a1a1a; margin: 0; padding: 24px; line-height: 1.45; font-size: 14px; }
		h1 { font-size: 22px; margin: 0 0 8px; }
		h2 { font-size: 16px; margin: 28px 0 10px; border-bottom: 1px solid #ccc; padding-bottom: 4px; page-break-after: avoid; }
		.meta { color: #444; font-size: 13px; margin-bottom: 16px; }
		.brand { display: flex; align-items: center; gap: 12px; margin-bottom: 20px; }
		.brand img { height: 40px; width: auto; }
		.standards { background: #f6f7f7; padding: 12px 14px; border-left: 3px solid #2271b1; margin: 12px 0 20px; }
		table { width: 100%; border-collapse: collapse; margin: 8px 0 16px; font-size: 12px; }
		th, td { border: 1px solid #ddd; padding: 6px 8px; text-align: left; vertical-align: top; }
		th { background: #f0f0f1; }
		.footer { margin-top: 32px; font-size: 11px; color: #666; border-top: 1px solid #ddd; padding-top: 10px; }
		.note { font-size: 12px; color: #666; }
		section { page-break-inside: avoid; }
		@media print {
			body { padding: 0; }
			.no-print { display: none !important; }
			a { color: inherit; text-decoration: none; }
		}
	</style>
</head>
<body>
	<div class="no-print" style="margin-bottom:16px;">
		<button type="button" onclick="window.print()"><?php esc_html_e( 'Print / Save as PDF', 'altpost' ); ?></button>
	</div>

	<header class="brand">
		<?php if ( $logo ) : ?>
			<img src="<?php echo $logo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>" alt="" />
		<?php endif; ?>
		<div>
			<h1><?php esc_html_e( 'Image Alt Text Compliance Report', 'altpost' ); ?></h1>
			<div class="meta">
				<strong><?php echo esc_html( $h['site_name'] ?? '' ); ?></strong><br />
				<?php echo esc_html( $h['site_url'] ?? '' ); ?><br />
				<?php
				printf(
					/* translators: 1: datetime, 2: timezone */
					esc_html__( 'Generated: %1$s (%2$s)', 'altpost' ),
					esc_html( $h['generated_at_display'] ?? '' ),
					esc_html( $h['timezone'] ?? '' )
				);
				?><br />
				<?php echo esc_html( $h['prepared_by'] ?? '' ); ?>
			</div>
		</div>
	</header>

	<section>
		<h2><?php echo esc_html( $report['standards']['title'] ?? __( 'Standards context', 'altpost' ) ); ?></h2>
		<div class="standards"><?php echo esc_html( $report['standards']['text'] ?? '' ); ?></div>
		<p class="note"><?php
			printf(
				/* translators: %s: date range label */
				esc_html__( 'Remediation history range: %s', 'altpost' ),
				esc_html( $report['date_range']['label'] ?? '' )
			);
		?></p>
	</section>

	<section>
		<h2><?php esc_html_e( 'Current status', 'altpost' ); ?></h2>
		<table>
			<tbody>
				<tr><th><?php esc_html_e( 'Total images', 'altpost' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) ( $s['total_images'] ?? 0 ) ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Scored images (excl. decorative)', 'altpost' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) ( $s['scored_images'] ?? 0 ) ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Images with alt text', 'altpost' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) ( $s['with_alt'] ?? 0 ) ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Coverage', 'altpost' ); ?></th><td><?php echo esc_html( (string) ( $s['coverage_percent'] ?? 0 ) ); ?>%</td></tr>
				<tr><th><?php esc_html_e( 'Health Score', 'altpost' ); ?></th><td><?php echo esc_html( (string) ( $s['health_score'] ?? 0 ) ); ?>/100</td></tr>
				<tr><th><?php esc_html_e( 'Decorative images', 'altpost' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) ( $s['decorative_count'] ?? 0 ) ) ); ?> — <?php esc_html_e( 'intentionally empty alt per WCAG', 'altpost' ); ?></td></tr>
			</tbody>
		</table>
		<table>
			<thead>
				<tr>
					<th><?php esc_html_e( 'Open issue category', 'altpost' ); ?></th>
					<th><?php esc_html_e( 'Count', 'altpost' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( (array) ( $s['issues'] ?? [] ) as $issue ) : ?>
					<tr>
						<td><?php echo esc_html( (string) ( $issue['label'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) ( $issue['count'] ?? 0 ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</section>

	<section>
		<h2><?php esc_html_e( 'Remediation history', 'altpost' ); ?></h2>
		<table>
			<tbody>
				<tr><th><?php esc_html_e( 'Images fixed (unique attachments with alt changes)', 'altpost' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) ( $r['images_fixed'] ?? 0 ) ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Content sync changes', 'altpost' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) ( $r['content_changes'] ?? 0 ) ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Batch runs', 'altpost' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) ( $r['batch_count'] ?? 0 ) ) ); ?></td></tr>
				<?php if ( isset( $r['coverage_before'] ) && null !== $r['coverage_before'] ) : ?>
					<tr><th><?php esc_html_e( 'Approx. coverage before (derived)', 'altpost' ); ?></th><td><?php echo esc_html( (string) $r['coverage_before'] ); ?>%</td></tr>
					<tr><th><?php esc_html_e( 'Coverage after (current)', 'altpost' ); ?></th><td><?php echo esc_html( (string) ( $r['coverage_after'] ?? '' ) ); ?>%</td></tr>
				<?php endif; ?>
			</tbody>
		</table>
		<?php if ( ! empty( $r['batches'] ) ) : ?>
			<table>
				<thead>
					<tr>
						<th><?php esc_html_e( 'Batch ID', 'altpost' ); ?></th>
						<th><?php esc_html_e( 'Date', 'altpost' ); ?></th>
						<th><?php esc_html_e( 'Changes', 'altpost' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $r['batches'] as $batch ) : ?>
						<tr>
							<td><?php echo esc_html( (string) ( $batch['batch_id'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $batch['date'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (int) ( $batch['changes'] ?? 0 ) ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p class="note"><?php esc_html_e( 'No remediation history in the selected date range.', 'altpost' ); ?></p>
		<?php endif; ?>
	</section>

	<?php if ( $include_appendix ) : ?>
	<section>
		<h2><?php esc_html_e( 'Appendix — per-image status', 'altpost' ); ?></h2>
		<?php if ( ! empty( $report['appendix']['truncated'] ) ) : ?>
			<p class="note"><?php
				printf(
					/* translators: 1: shown, 2: total, 3: cap */
					esc_html__( 'Showing first %1$s of %2$s images (PDF appendix capped at %3$s). Export CSV for the full list.', 'altpost' ),
					esc_html( number_format_i18n( count( $report['appendix']['rows'] ?? [] ) ) ),
					esc_html( number_format_i18n( (int) ( $report['appendix']['total'] ?? 0 ) ) ),
					esc_html( number_format_i18n( self::APPENDIX_CAP ) )
				);
			?></p>
		<?php endif; ?>
		<table>
			<thead>
				<tr>
					<th><?php esc_html_e( 'ID', 'altpost' ); ?></th>
					<th><?php esc_html_e( 'Filename', 'altpost' ); ?></th>
					<th><?php esc_html_e( 'Current alt', 'altpost' ); ?></th>
					<th><?php esc_html_e( 'Status', 'altpost' ); ?></th>
					<th><?php esc_html_e( 'Last updated', 'altpost' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( (array) ( $report['appendix']['rows'] ?? [] ) as $row ) : ?>
					<tr>
						<td><?php echo esc_html( (string) ( $row['id'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $row['filename'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $row['alt'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $row['status'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $row['updated'] ?? '' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</section>
	<?php endif; ?>

	<footer class="footer"><?php echo esc_html( $h['footer'] ?? '' ); ?></footer>
	<script>window.addEventListener('load', function () { /* ready for Print / Save as PDF */ });</script>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Log a generated report (last HISTORY_MAX).
	 *
	 * @param string $format csv|pdf.
	 * @param int    $user_id User ID.
	 * @param string $from Date from.
	 * @param string $to Date to.
	 */
	public static function log_generation( $format, $user_id = 0, $from = '', $to = '' ) {
		$history = get_option( self::HISTORY_OPTION, [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}

		array_unshift(
			$history,
			[
				'date'    => current_time( 'mysql' ),
				'format'  => sanitize_key( (string) $format ),
				'user_id' => (int) $user_id,
				'from'    => sanitize_text_field( (string) $from ),
				'to'      => sanitize_text_field( (string) $to ),
			]
		);

		if ( count( $history ) > self::HISTORY_MAX ) {
			$history = array_slice( $history, 0, self::HISTORY_MAX );
		}

		update_option( self::HISTORY_OPTION, $history, false );
	}

	/**
	 * @return array<int,array>
	 */
	public static function get_history() {
		$history = get_option( self::HISTORY_OPTION, [] );
		return is_array( $history ) ? $history : [];
	}

	/**
	 * Remediation stats from history table within MySQL datetime bounds.
	 *
	 * @param string $from_mysql UTC start.
	 * @param string $to_mysql   UTC end.
	 * @param int    $with_alt   Current with-alt count.
	 * @param int    $scored     Current scored count.
	 * @param float  $coverage   Current coverage %.
	 * @return array
	 */
	public static function remediation_summary( $from_mysql, $to_mysql, $with_alt, $scored, $coverage ) {
		global $wpdb;

		$empty = [
			'images_fixed'     => 0,
			'content_changes'  => 0,
			'batch_count'      => 0,
			'batches'          => [],
			'coverage_before'  => null,
			'coverage_after'   => round( (float) $coverage, 1 ),
			'gained_alt'       => 0,
		];

		if ( ! class_exists( 'ALTPOST_History' ) ) {
			return $empty;
		}

		$table = ALTPOST_History::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			return $empty;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom history table; no WP API.
		$images_fixed = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT attachment_id) FROM %i WHERE created_at BETWEEN %s AND %s AND ( change_type = %s OR change_type = \'\' OR change_type IS NULL )',
				$table,
				$from_mysql,
				$to_mysql,
				ALTPOST_History::CHANGE_ATTACHMENT
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom history table; no WP API.
		$content_changes = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE created_at BETWEEN %s AND %s AND change_type = %s',
				$table,
				$from_mysql,
				$to_mysql,
				ALTPOST_History::CHANGE_CONTENT
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom history table; no WP API.
		$gained = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT attachment_id) FROM %i WHERE created_at BETWEEN %s AND %s AND ( change_type = %s OR change_type = \'\' OR change_type IS NULL ) AND ( old_alt IS NULL OR TRIM(old_alt) = \'\' ) AND new_alt IS NOT NULL AND TRIM(new_alt) <> \'\'',
				$table,
				$from_mysql,
				$to_mysql,
				ALTPOST_History::CHANGE_ATTACHMENT
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom history table; no WP API.
		$batch_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT batch_id, MIN(created_at) AS first_at, COUNT(*) AS changes FROM %i WHERE created_at BETWEEN %s AND %s GROUP BY batch_id ORDER BY first_at DESC LIMIT 50',
				$table,
				$from_mysql,
				$to_mysql
			),
			ARRAY_A
		);

		$batches = [];
		foreach ( (array) $batch_rows as $row ) {
			$batches[] = [
				'batch_id' => (string) ( $row['batch_id'] ?? '' ),
				'date'     => (string) ( $row['first_at'] ?? '' ),
				'changes'  => (int) ( $row['changes'] ?? 0 ),
			];
		}

		$coverage_before = null;
		if ( $scored > 0 && $gained > 0 ) {
			$before_with     = max( 0, (int) $with_alt - $gained );
			$coverage_before = self::coverage_percent( $before_with, $scored );
		}

		return [
			'images_fixed'    => $images_fixed,
			'content_changes' => $content_changes,
			'batch_count'     => count( $batches ),
			'batches'         => $batches,
			'coverage_before' => $coverage_before,
			'coverage_after'  => round( (float) $coverage, 1 ),
			'gained_alt'      => $gained,
		];
	}

	/**
	 * @return int
	 */
	private static function count_decorative() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = %s
				 WHERE p.post_type = %s AND p.post_status = %s AND p.post_mime_type LIKE %s
				   AND pm.meta_value <> '' AND pm.meta_value <> '0'",
				'_altpost_decorative',
				'attachment',
				'inherit',
				'image/%'
			)
		);
	}

	/**
	 * @return int
	 */
	private static function count_all_images() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts}
				 WHERE post_type = %s AND post_status = %s AND post_mime_type LIKE %s",
				'attachment',
				'inherit',
				'image/%'
			)
		);
	}

	/**
	 * Build appendix rows (capped).
	 *
	 * @param int $cap Max rows.
	 * @return array{rows:array,total:int}
	 */
	private static function build_appendix( $cap = 500 ) {
		$health = class_exists( 'ALTPOST_Health' ) ? ALTPOST_Health::get_score( false ) : [];
		$issue_map = [];
		foreach ( (array) ( $health['issues'] ?? [] ) as $slug => $data ) {
			foreach ( (array) ( $data['ids'] ?? [] ) as $id ) {
				$id = (int) $id;
				if ( $id && ! isset( $issue_map[ $id ] ) ) {
					$issue_map[ $id ] = (string) $slug;
				}
			}
		}

		$query = new WP_Query(
			[
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => 'image',
				'posts_per_page'         => max( 1, (int) $cap ),
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => false,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			]
		);

		$total = (int) $query->found_posts;
		$rows  = [];
		$labels = class_exists( 'ALTPOST_Health' ) ? ALTPOST_Health::issue_labels() : [];

		foreach ( (array) $query->posts as $id ) {
			$id = (int) $id;
			$alt = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
			$status = 'OK';
			if ( class_exists( 'ALTPOST_Health' ) && ALTPOST_Health::is_decorative( $id ) ) {
				$status = 'decorative';
			} elseif ( isset( $issue_map[ $id ] ) ) {
				$slug   = $issue_map[ $id ];
				$status = $labels[ $slug ] ?? $slug;
			} elseif ( '' === trim( $alt ) ) {
				$status = $labels['missing'] ?? 'missing';
			}

			$modified = get_post_modified_time( 'Y-m-d H:i:s', true, $id );
			$gen      = get_post_meta( $id, '_altpost_generated_at', true );
			$updated  = $gen ? gmdate( 'Y-m-d H:i:s', (int) $gen ) : (string) $modified;

			$rows[] = [
				'id'       => $id,
				'filename' => wp_basename( get_attached_file( $id ) ?: '' ),
				'alt'      => $alt,
				'status'   => $status,
				'updated'  => $updated,
			];
		}

		wp_reset_postdata();

		return [
			'rows'  => $rows,
			'total' => $total,
		];
	}
}
