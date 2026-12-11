<?php
/**
 * ALTPOST_CLI — WP-CLI commands (loaded only when WP_CLI is defined).
 *
 * ## EXAMPLES
 *
 *     wp altpost scan
 *     wp altpost scan --format=json
 *     wp altpost generate --limit=10 --missing-only --dry-run
 *     wp altpost generate --limit=25 --force
 *     wp altpost rollback --last --yes
 *     wp altpost rollback --batch=<uuid>
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ALTPOST_CLI {

	/**
	 * Register the `wp altpost` command group.
	 */
	public static function register() {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		WP_CLI::add_command( 'altpost', __CLASS__ );
	}

	/**
	 * Scan the media library for alt-text issues.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format: table, json, or csv.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp altpost scan
	 *     wp altpost scan --format=json
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public function scan( $args, $assoc_args ) {
		if ( ! class_exists( 'ALTPOST_Health' ) ) {
			WP_CLI::error( 'AltPost Health module is not available.' );
		}

		$score  = ALTPOST_Health::get_score( true );
		$issues = is_array( $score['issues'] ?? null ) ? $score['issues'] : [];

		$rows = [
			[
				'metric' => 'missing_alt',
				'count'  => (int) ( $issues[ ALTPOST_Health::ISSUE_MISSING ]['count'] ?? 0 ),
			],
			[
				'metric' => 'filename_based',
				'count'  => (int) ( $issues[ ALTPOST_Health::ISSUE_FILENAME ]['count'] ?? 0 ),
			],
			[
				'metric' => 'duplicated',
				'count'  => (int) ( $issues[ ALTPOST_Health::ISSUE_DUPLICATE ]['count'] ?? 0 ),
			],
			[
				'metric' => 'too_long',
				'count'  => (int) ( $issues[ ALTPOST_Health::ISSUE_TOO_LONG ]['count'] ?? 0 ),
			],
			[
				'metric' => 'scored_images',
				'count'  => (int) ( $score['scored'] ?? 0 ),
			],
			[
				'metric' => 'health_score',
				'count'  => (int) ( $score['score'] ?? 0 ),
			],
		];

		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		WP_CLI\Utils\format_items( $format, $rows, [ 'metric', 'count' ] );
	}

	/**
	 * Generate alt text for images (respects API credit quota).
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Maximum images to process.
	 * ---
	 * default: 10
	 * ---
	 *
	 * [--missing-only]
	 * : Only process images with empty alt text (default behavior unless --force).
	 *
	 * [--dry-run]
	 * : List images that would be processed without calling the API.
	 *
	 * [--force]
	 * : Overwrite existing alt text.
	 *
	 * ## EXAMPLES
	 *
	 *     wp altpost generate --limit=5 --dry-run
	 *     wp altpost generate --limit=20 --missing-only
	 *     wp altpost generate --limit=10 --force
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public function generate( $args, $assoc_args ) {
		$limit        = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 10;
		$force        = isset( $assoc_args['force'] );
		$missing_only = isset( $assoc_args['missing-only'] ) || ! $force;
		$dry_run      = isset( $assoc_args['dry-run'] );
		$overwrite    = $force && ! isset( $assoc_args['missing-only'] );

		if ( ! class_exists( 'ALTPOST_Runner' ) || ! class_exists( 'ALTPOST_License' ) ) {
			WP_CLI::error( 'AltPost runner is not available.' );
		}

		if ( ! ALTPOST_License::can_generate() ) {
			WP_CLI::error( 'Registration or license required before generating alt text.', true );
		}

		$ids = self::collect_generate_ids( $limit, $overwrite, $missing_only );
		if ( empty( $ids ) ) {
			WP_CLI::success( 'No images matched the current filters.' );
			return;
		}

		if ( $dry_run ) {
			WP_CLI::log( sprintf( 'Dry run: %d image(s) would be processed.', count( $ids ) ) );
			foreach ( $ids as $id ) {
				$alt = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
				WP_CLI::log(
					sprintf(
						'#%d %s (alt: %s)',
						$id,
						wp_basename( get_attached_file( $id ) ?: '' ),
						'' === $alt ? '(empty)' : $alt
					)
				);
			}
			WP_CLI::success( 'Dry run complete. No API calls made.' );
			return;
		}

		$batch_id = '';
		if ( class_exists( 'ALTPOST_History' ) ) {
			$batch_id = ALTPOST_History::begin_batch();
			ALTPOST_History::upsert_batch_meta(
				$batch_id,
				[
					'label'  => __( 'WP-CLI generate', 'altpost' ),
					'status' => 'running',
				]
			);
		}

		$progress = \WP_CLI\Utils\make_progress_bar( 'Generating alt text', count( $ids ) );
		$ok       = 0;
		$fail     = 0;
		$quota    = false;

		foreach ( $ids as $id ) {
			$result = ALTPOST_Runner::process_single( (int) $id, $overwrite );
			$progress->tick();

			if ( is_wp_error( $result ) ) {
				++$fail;
				$code = $result->get_error_code();
				$msg  = $result->get_error_message();

				if ( in_array( $code, [ 'quota_exceeded', 'invalid_license', 'license_suspended', 'registration_required' ], true ) ) {
					$quota = ( 'quota_exceeded' === $code );
					$progress->finish();
					if ( class_exists( 'ALTPOST_History' ) && '' !== $batch_id ) {
						ALTPOST_History::finish_batch(
							$batch_id,
							[
								'processed'     => $ok + $fail,
								'succeeded'     => $ok,
								'failed'        => $fail,
								'quota_reached' => $quota,
							]
						);
					}
					WP_CLI::error(
						sprintf( 'Stopped: %s (%s). Processed %d, succeeded %d. Batch: %s', $msg, $code, $ok + $fail, $ok, $batch_id ?: 'n/a' ),
						true
					);
				}

				WP_CLI::warning( sprintf( '#%d: %s', $id, $msg ) );
				continue;
			}

			++$ok;
		}

		$progress->finish();

		if ( class_exists( 'ALTPOST_History' ) && '' !== $batch_id ) {
			ALTPOST_History::finish_batch(
				$batch_id,
				[
					'processed' => $ok + $fail,
					'succeeded' => $ok,
					'failed'    => $fail,
				]
			);
		}

		if ( class_exists( 'ALTPOST_Health' ) ) {
			ALTPOST_Health::clear_cache();
		}

		WP_CLI::success(
			sprintf(
				'Done. Succeeded: %d, failed: %d. Batch ID: %s',
				$ok,
				$fail,
				$batch_id ?: 'n/a'
			)
		);
	}

	/**
	 * Undo a previous generate batch.
	 *
	 * ## OPTIONS
	 *
	 * [--batch=<id>]
	 * : Batch UUID to undo.
	 *
	 * [--last]
	 * : Undo the most recent batch.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp altpost rollback --last --yes
	 *     wp altpost rollback --batch=xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public function rollback( $args, $assoc_args ) {
		if ( ! class_exists( 'ALTPOST_History' ) ) {
			WP_CLI::error( 'AltPost history is not available.' );
		}

		$batch_id = '';
		if ( ! empty( $assoc_args['batch'] ) ) {
			$batch_id = sanitize_text_field( (string) $assoc_args['batch'] );
		} elseif ( isset( $assoc_args['last'] ) ) {
			$batch_id = ALTPOST_History::latest_batch_id();
		}

		if ( '' === $batch_id ) {
			WP_CLI::error( 'Provide --batch=<id> or --last.' );
		}

		$batches = ALTPOST_History::list_batches();
		if ( empty( $batches[ $batch_id ] ) ) {
			WP_CLI::error( sprintf( 'Batch not found: %s', $batch_id ) );
		}

		if ( ! isset( $assoc_args['yes'] ) ) {
			WP_CLI::confirm( sprintf( 'Undo batch %s? This restores previous alt text (and content sync changes).', $batch_id ) );
		}

		$result = ALTPOST_History::undo_batch( $batch_id );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success(
			sprintf(
				'Rollback complete. Restored: %d, skipped: %d.',
				(int) ( $result['restored'] ?? 0 ),
				(int) ( $result['skipped'] ?? 0 )
			)
		);
	}

	/**
	 * Collect attachment IDs for generate / dry-run.
	 *
	 * @param int  $limit        Max IDs.
	 * @param bool $overwrite    Include images that already have alt.
	 * @param bool $missing_only Prefer missing-only queue.
	 * @return int[]
	 */
	public static function collect_generate_ids( $limit, $overwrite, $missing_only = true ) {
		global $wpdb;

		$limit = max( 1, (int) $limit );
		$not_decorative = "AND NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} dm
				 WHERE dm.post_id = p.ID
				   AND dm.meta_key = '_altpost_decorative'
				   AND dm.meta_value = '1'
			)";
		if ( $missing_only || ! $overwrite ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- decorative exclusion is a fixed SQL fragment.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 LEFT JOIN {$wpdb->postmeta} pm
					        ON p.ID = pm.post_id AND pm.meta_key = %s
					 WHERE p.post_type = %s
					   AND p.post_status != %s
					   AND p.post_mime_type LIKE %s
					   AND ( pm.meta_value IS NULL OR TRIM( pm.meta_value ) = '' )
					   {$not_decorative}
					 ORDER BY p.ID DESC
					 LIMIT %d",
					'_wp_attachment_image_alt',
					'attachment',
					'trash',
					'image/%',
					$limit
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- decorative exclusion is a fixed SQL fragment.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p
					 WHERE p.post_type = %s
					   AND p.post_status != %s
					   AND p.post_mime_type LIKE %s
					   {$not_decorative}
					 ORDER BY p.ID DESC
					 LIMIT %d",
					'attachment',
					'trash',
					'image/%',
					$limit
				)
			);
		}

		return array_map( 'absint', (array) $ids );
	}
}
