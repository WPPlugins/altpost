<?php
/**
 * ALTPOST_History — Batch/per-image alt change history and undo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ALTPOST_History {

	const TABLE_SUFFIX   = 'altpost_history';
	const BATCHES_OPTION = 'altpost_batches';
	const MAX_BATCHES    = 20;
	const CRON_HOOK      = 'altpost_prune_history';
	const CURRENT_BATCH  = 'altpost_current_batch_id';

	const CHANGE_ATTACHMENT = 'attachment';
	const CHANGE_CONTENT    = 'content';

	/**
	 * Full table name with blog prefix.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}


	/**
	 * Create / upgrade the history table via dbDelta.
	 */
	public static function install() {
		global $wpdb;

		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			batch_id char(36) NOT NULL,
			attachment_id bigint(20) unsigned NOT NULL,
			old_alt longtext NULL,
			new_alt longtext NULL,
			change_type varchar(20) NOT NULL DEFAULT 'attachment',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			extra_data longtext NULL,
			lang varchar(20) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY batch_id (batch_id),
			KEY attachment_id (attachment_id),
			KEY created_at (created_at),
			KEY change_type (change_type),
			KEY lang (lang)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		self::migrate_prev_alt_meta();
		self::schedule_prune();
	}

	/**
	 * Seed history from existing `_altpost_prev_alt` meta (one row per attachment).
	 */
	public static function migrate_prev_alt_meta() {
		global $wpdb;

		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-shot migration.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			return;
		}

		$cache_key = 'altpost_history_migrate_count';
		$count     = wp_cache_get( $cache_key, 'altpost' );
		if ( false === $count ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; one-shot migration.
			$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(1) FROM %i', self::table_name() ) );
			wp_cache_set( $cache_key, $count, 'altpost', MINUTE_IN_SECONDS );
		}
		if ( $count > 0 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_altpost_prev_alt' LIMIT 5000",
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return;
		}

		$batch_id = self::new_batch_id();
		$now      = current_time( 'mysql', true );
		$migrated = 0;

		foreach ( $rows as $row ) {
			$aid = (int) $row['post_id'];
			if ( $aid <= 0 || ! wp_attachment_is_image( $aid ) ) {
				continue;
			}
			$new_alt = (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );
			self::record( $batch_id, $aid, (string) $row['meta_value'], $new_alt, $now );
			++$migrated;
		}

		if ( $migrated > 0 ) {
			self::upsert_batch_meta(
				$batch_id,
				[
					'status'     => 'migrated',
					'processed'  => $migrated,
					'succeeded'  => $migrated,
					'failed'     => 0,
					'credits'    => 0,
					'started_at' => time(),
					'ended_at'   => time(),
					'label'      => __( 'Migrated from previous alt values', 'altpost' ),
				]
			);
		}
	}

	/**
	 * @return string UUID v4-ish.
	 */
	public static function new_batch_id() {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}
		$data = random_bytes( 16 );
		$data[6] = chr( ( ord( $data[6] ) & 0x0f ) | 0x40 );
		$data[8] = chr( ( ord( $data[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
	}

	/**
	 * Start a new batch run (fresh Start click).
	 *
	 * @return string batch_id
	 */
	public static function begin_batch() {
		$batch_id = self::new_batch_id();
		set_transient( self::CURRENT_BATCH, $batch_id, 6 * HOUR_IN_SECONDS );
		self::upsert_batch_meta(
			$batch_id,
			[
				'status'     => 'running',
				'processed'  => 0,
				'succeeded'  => 0,
				'failed'     => 0,
				'credits'    => 0,
				'started_at' => time(),
				'ended_at'   => 0,
				'label'      => '',
			]
		);
		return $batch_id;
	}

	/**
	 * @return string Current batch id or empty.
	 */
	public static function current_batch_id() {
		$id = get_transient( self::CURRENT_BATCH );
		return is_string( $id ) && '' !== $id ? $id : '';
	}

	/**
	 * Record one attachment alt change. Also mirrors `_altpost_prev_alt` for single rollback.
	 *
	 * @param string $batch_id       Batch UUID.
	 * @param int    $attachment_id  Attachment ID.
	 * @param string $old_alt        Previous alt.
	 * @param string $new_alt        New alt.
	 * @param string $created_at     Optional MySQL UTC datetime.
	 * @param string $lang           Language code (empty = site default).
	 */
	public static function record( $batch_id, $attachment_id, $old_alt, $new_alt, $created_at = '', $lang = '' ) {
		global $wpdb;

		$attachment_id = (int) $attachment_id;
		$batch_id      = sanitize_text_field( (string) $batch_id );
		if ( $attachment_id <= 0 || '' === $batch_id ) {
			return;
		}

		if ( '' === $created_at ) {
			$created_at = current_time( 'mysql', true );
		}

		if ( '' === $lang && class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active() ) {
			$lang = ALTPOST_Multilingual::default_language();
		}
		$lang = sanitize_text_field( (string) $lang );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- history write.
		$wpdb->insert(
			self::table_name(),
			[
				'batch_id'      => $batch_id,
				'attachment_id' => $attachment_id,
				'old_alt'       => (string) $old_alt,
				'new_alt'       => (string) $new_alt,
				'change_type'   => self::CHANGE_ATTACHMENT,
				'post_id'       => 0,
				'extra_data'    => null,
				'lang'          => $lang,
				'created_at'    => $created_at,
			],
			[ '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s' ]
		);

		$prev_key = class_exists( 'ALTPOST_Multilingual' )
			? ALTPOST_Multilingual::prev_meta_key( $lang )
			: '_altpost_prev_alt';
		update_post_meta( $attachment_id, $prev_key, (string) $old_alt );
	}

	/**
	 * Record a post-content / Elementor alt sync change for undo.
	 *
	 * @param string $batch_id      Batch UUID.
	 * @param int    $attachment_id Attachment ID.
	 * @param int    $post_id       Post ID whose content was updated.
	 * @param string $old_alt       Sample previous alt (or empty).
	 * @param string $new_alt       New alt text.
	 * @param array  $extra         Must include field, old_content, new_content.
	 * @param string $created_at    Optional MySQL UTC datetime.
	 */
	public static function record_content( $batch_id, $attachment_id, $post_id, $old_alt, $new_alt, array $extra, $created_at = '' ) {
		global $wpdb;

		$attachment_id = (int) $attachment_id;
		$post_id       = (int) $post_id;
		$batch_id      = sanitize_text_field( (string) $batch_id );
		if ( $attachment_id <= 0 || $post_id <= 0 || '' === $batch_id ) {
			return;
		}

		if ( '' === $created_at ) {
			$created_at = current_time( 'mysql', true );
		}

		$json = wp_json_encode( $extra );
		if ( false === $json ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- history write.
		$wpdb->insert(
			self::table_name(),
			[
				'batch_id'      => $batch_id,
				'attachment_id' => $attachment_id,
				'old_alt'       => (string) $old_alt,
				'new_alt'       => (string) $new_alt,
				'change_type'   => self::CHANGE_CONTENT,
				'post_id'       => $post_id,
				'extra_data'    => $json,
				'created_at'    => $created_at,
			],
			[ '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s' ]
		);
	}

	/**
	 * Update batch summary option (newest first, max MAX_BATCHES).
	 *
	 * @param string $batch_id Batch id.
	 * @param array  $meta     Meta fields to merge.
	 */
	public static function upsert_batch_meta( $batch_id, array $meta ) {
		$batches = get_option( self::BATCHES_OPTION, [] );
		if ( ! is_array( $batches ) ) {
			$batches = [];
		}

		$existing = isset( $batches[ $batch_id ] ) && is_array( $batches[ $batch_id ] )
			? $batches[ $batch_id ]
			: [];

		$batches[ $batch_id ] = array_merge(
			[
				'batch_id'   => $batch_id,
				'status'     => 'running',
				'processed'  => 0,
				'succeeded'  => 0,
				'failed'     => 0,
				'credits'    => 0,
				'started_at' => time(),
				'ended_at'   => 0,
				'label'      => '',
			],
			$existing,
			$meta,
			[ 'batch_id' => $batch_id ]
		);

		// Sort newest first by started_at.
		uasort(
			$batches,
			static function ( $a, $b ) {
				return (int) ( $b['started_at'] ?? 0 ) <=> (int) ( $a['started_at'] ?? 0 );
			}
		);

		if ( count( $batches ) > self::MAX_BATCHES ) {
			$batches = array_slice( $batches, 0, self::MAX_BATCHES, true );
		}

		update_option( self::BATCHES_OPTION, $batches, false );
	}

	/**
	 * Mark batch finished.
	 *
	 * @param string $batch_id Batch id.
	 * @param array  $totals   Runner totals.
	 */
	public static function finish_batch( $batch_id, array $totals = [] ) {
		if ( '' === $batch_id ) {
			return;
		}
		self::upsert_batch_meta(
			$batch_id,
			[
				'status'    => ! empty( $totals['quota_reached'] ) ? 'quota_reached' : 'completed',
				'processed' => (int) ( $totals['processed'] ?? 0 ),
				'succeeded' => (int) ( $totals['succeeded'] ?? 0 ),
				'failed'    => (int) ( $totals['failed'] ?? 0 ),
				'credits'   => (int) ( $totals['succeeded'] ?? 0 ),
				'ended_at'  => time(),
			]
		);
		delete_transient( self::CURRENT_BATCH );
	}

	/**
	 * @return array<string,array> Batches keyed by id, newest first.
	 */
	public static function list_batches() {
		$batches = get_option( self::BATCHES_OPTION, [] );
		return is_array( $batches ) ? $batches : [];
	}

	/**
	 * Most recent batch id (for CLI --last).
	 *
	 * @return string
	 */
	public static function latest_batch_id() {
		$batches = self::list_batches();
		if ( empty( $batches ) ) {
			return '';
		}
		$keys = array_keys( $batches );
		return (string) $keys[0];
	}

	/**
	 * Rows for a batch.
	 *
	 * @param string $batch_id Batch UUID.
	 * @return array<int,object>
	 */
	public static function get_batch_rows( $batch_id ) {
		global $wpdb;

		$batch_id = sanitize_text_field( (string) $batch_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; no WP API.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, batch_id, attachment_id, old_alt, new_alt, change_type, post_id, extra_data, lang, created_at FROM %i WHERE batch_id = %s ORDER BY id ASC',
				self::table_name(),
				$batch_id
			)
		);

		return $rows;
	}

	/**
	 * Undo an entire batch: restore attachment meta and content changes.
	 *
	 * @param string $batch_id Batch UUID.
	 * @return array{restored:int,skipped:int}|WP_Error
	 */
	public static function undo_batch( $batch_id ) {
		$batch_id = sanitize_text_field( (string) $batch_id );
		$batches  = self::list_batches();

		if ( empty( $batches[ $batch_id ] ) ) {
			return new WP_Error( 'unknown_batch', __( 'Batch not found.', 'altpost' ) );
		}

		if ( 'reverted' === ( $batches[ $batch_id ]['status'] ?? '' ) ) {
			return new WP_Error( 'already_reverted', __( 'This batch was already undone.', 'altpost' ) );
		}

		$rows = self::get_batch_rows( $batch_id );
		if ( empty( $rows ) ) {
			return new WP_Error( 'empty_batch', __( 'No changes recorded for this batch.', 'altpost' ) );
		}

		$restored = 0;
		$skipped  = 0;

		// Reverse order so content restores after attachment when mixed; content first is safer for display.
		$rows_rev = array_reverse( $rows );

		foreach ( $rows_rev as $row ) {
			$type = isset( $row->change_type ) && '' !== (string) $row->change_type
				? (string) $row->change_type
				: self::CHANGE_ATTACHMENT;

			if ( self::CHANGE_CONTENT === $type ) {
				if ( class_exists( 'ALTPOST_Content_Sync' ) && ALTPOST_Content_Sync::restore_content_row( $row ) ) {
					++$restored;
				} else {
					++$skipped;
				}
				continue;
			}

			$aid = (int) $row->attachment_id;
			if ( $aid <= 0 || ! get_post( $aid ) ) {
				++$skipped;
				continue;
			}

			$lang = isset( $row->lang ) ? (string) $row->lang : '';
			$current = class_exists( 'ALTPOST_Multilingual' )
				? ALTPOST_Multilingual::get_alt( $aid, $lang !== '' ? $lang : ALTPOST_Multilingual::default_language() )
				: (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );

			// Only restore if current alt still matches what we wrote (avoid clobbering newer edits).
			if ( $current !== (string) $row->new_alt && '' !== (string) $row->new_alt ) {
				++$skipped;
				continue;
			}

			if ( class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active() ) {
				$write_lang = '' !== $lang ? $lang : ALTPOST_Multilingual::default_language();
				ALTPOST_Multilingual::set_alt( $aid, $write_lang, (string) $row->old_alt );
				update_post_meta( $aid, ALTPOST_Multilingual::prev_meta_key( $write_lang ), (string) $row->new_alt );
			} else {
				update_post_meta( $aid, '_wp_attachment_image_alt', (string) $row->old_alt );
				update_post_meta( $aid, '_altpost_prev_alt', (string) $row->new_alt );
			}
			clean_attachment_cache( $aid );
			wp_cache_delete( $aid, 'post_meta' );
			++$restored;
		}

		self::upsert_batch_meta(
			$batch_id,
			[
				'status'    => 'reverted',
				'ended_at'  => time(),
				'restored'  => $restored,
				'skip_undo' => $skipped,
			]
		);

		if ( class_exists( 'ALTPOST_Health' ) ) {
			ALTPOST_Health::clear_cache();
		}

		return [
			'restored' => $restored,
			'skipped'  => $skipped,
		];
	}

	/**
	 * Per-image rollback using the latest attachment history row (and related content rows).
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $lang          Optional language code.
	 * @return string|WP_Error Restored alt.
	 */
	public static function rollback_attachment( $attachment_id, $lang = '' ) {
		global $wpdb;

		$attachment_id = (int) $attachment_id;
		$lang          = sanitize_text_field( (string) $lang );

		if ( '' !== $lang ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; no WP API.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, batch_id, old_alt, new_alt, change_type, lang FROM %i WHERE attachment_id = %d AND lang = %s AND ( change_type = %s OR change_type = \'\' OR change_type IS NULL ) ORDER BY id DESC LIMIT 1',
					self::table_name(),
					$attachment_id,
					$lang,
					self::CHANGE_ATTACHMENT
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; no WP API.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, batch_id, old_alt, new_alt, change_type, lang FROM %i WHERE attachment_id = %d AND ( change_type = %s OR change_type = \'\' OR change_type IS NULL ) ORDER BY id DESC LIMIT 1',
					self::table_name(),
					$attachment_id,
					self::CHANGE_ATTACHMENT
				)
			);
		}

		if ( $row ) {
			$write_lang = isset( $row->lang ) && '' !== (string) $row->lang
				? (string) $row->lang
				: ( class_exists( 'ALTPOST_Multilingual' ) ? ALTPOST_Multilingual::default_language() : '' );
			$current = class_exists( 'ALTPOST_Multilingual' )
				? ALTPOST_Multilingual::get_alt( $attachment_id, $write_lang )
				: (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
			$prev = (string) $row->old_alt;

			if ( class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active() ) {
				ALTPOST_Multilingual::set_alt( $attachment_id, $write_lang, $prev );
				update_post_meta( $attachment_id, ALTPOST_Multilingual::prev_meta_key( $write_lang ), $current );
			} else {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', $prev );
				update_post_meta( $attachment_id, '_altpost_prev_alt', $current );
			}
			clean_attachment_cache( $attachment_id );
			wp_cache_delete( $attachment_id, 'post_meta' );

			// Restore content changes from the same batch for this attachment.
			if ( ! empty( $row->batch_id ) && class_exists( 'ALTPOST_Content_Sync' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; no WP API.
				$content_rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT id, batch_id, attachment_id, old_alt, new_alt, change_type, post_id, extra_data, lang, created_at FROM %i WHERE batch_id = %s AND attachment_id = %d AND change_type = %s ORDER BY id DESC',
						self::table_name(),
						(string) $row->batch_id,
						$attachment_id,
						self::CHANGE_CONTENT
					)
				);
				foreach ( (array) $content_rows as $crow ) {
					ALTPOST_Content_Sync::restore_content_row( $crow );
				}
			}

			return $prev;
		}

		// Legacy meta-only path.
		$prev_key = class_exists( 'ALTPOST_Multilingual' ) && '' !== $lang
			? ALTPOST_Multilingual::prev_meta_key( $lang )
			: '_altpost_prev_alt';
		$prev = get_post_meta( $attachment_id, $prev_key, true );
		if ( ! is_string( $prev ) ) {
			return new WP_Error( 'no_prev', __( 'No previous alt text stored.', 'altpost' ) );
		}
		if ( class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active() && '' !== $lang ) {
			ALTPOST_Multilingual::set_alt( $attachment_id, $lang, $prev );
		} else {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $prev );
		}
		return $prev;
	}

	/**
	 * Keep only the last MAX_BATCHES batches; delete older history rows.
	 */
	public static function prune() {
		global $wpdb;

		$batches = self::list_batches();
		$keep    = array_slice( array_keys( $batches ), 0, self::MAX_BATCHES );

		if ( count( $batches ) > self::MAX_BATCHES ) {
			$batches = array_intersect_key( $batches, array_flip( $keep ) );
			update_option( self::BATCHES_OPTION, $batches, false );
		}

		if ( empty( $keep ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; no WP API.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table_name() ) );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; no WP API.
		$existing = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT batch_id FROM %i', self::table_name() ) );
		foreach ( (array) $existing as $batch_id ) {
			if ( in_array( (string) $batch_id, $keep, true ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; no WP API.
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE batch_id = %s',
					self::table_name(),
					(string) $batch_id
				)
			);
		}
	}

	public static function schedule_prune() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule_prune() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Drop table on uninstall.
	 */
	public static function drop_table() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall drop of plugin table.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table_name() ) );
		delete_option( self::BATCHES_OPTION );
		delete_transient( self::CURRENT_BATCH );
	}
}
