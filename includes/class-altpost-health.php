<?php
/**
 * ALTPOST_Health — Alt Text Health Score (0–100) for the media library.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ALTPOST_Health {

	const TRANSIENT_KEY = 'altpost_health_score';
	const CACHE_TTL     = 12 * HOUR_IN_SECONDS;
	const PAGE_SIZE     = 500;
	/** Cap cached IDs per issue to keep the transient small on large libraries. */
	const MAX_ISSUE_IDS = 250;

	/**
	 * Issue type slugs used in UI filters and AJAX.
	 */
	const ISSUE_MISSING       = 'missing';
	const ISSUE_FILENAME      = 'filename';
	const ISSUE_DUPLICATE     = 'duplicate';
	const ISSUE_TOO_LONG      = 'too_long';
	const ISSUE_SAME_AS_TITLE = 'same_as_title';
	const ISSUE_UNTRANSLATED  = 'untranslated';

	/**
	 * Cached score payload, or null if not scanned yet.
	 *
	 * @return array|null
	 */
	public static function get_cached() {
		$cached = get_transient( self::TRANSIENT_KEY );
		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * Return cached score or run a fresh scan.
	 *
	 * @param bool $force Force a rescan.
	 * @return array
	 */
	public static function get_score( $force = false ) {
		if ( ! $force ) {
			$cached = self::get_cached();
			if ( null !== $cached ) {
				return $cached;
			}
		}

		$result = self::scan();
		set_transient( self::TRANSIENT_KEY, $result, self::CACHE_TTL );

		return $result;
	}

	/**
	 * Clear the cached score.
	 */
	public static function clear_cache() {
		delete_transient( self::TRANSIENT_KEY );
	}

	/**
	 * Scan all image attachments in pages of PAGE_SIZE via WP_Query.
	 *
	 * Score starts from the percentage of images with non-empty alt text,
	 * then subtracts one percentage-point-equivalent per penalty instance
	 * (filename-based, duplicate, too long, same as title), clamped to 0–100.
	 * Decorative images (`_altpost_decorative`) are excluded.
	 *
	 * @return array{
	 *   score:int,
	 *   scored:int,
	 *   with_alt:int,
	 *   coverage:float,
	 *   issues:array<string,array{count:int,ids:int[]}>,
	 *   scanned_at:int
	 * }
	 */
	public static function scan() {
		$issues = [
			self::ISSUE_MISSING       => [ 'count' => 0, 'ids' => [] ],
			self::ISSUE_FILENAME      => [ 'count' => 0, 'ids' => [] ],
			self::ISSUE_DUPLICATE     => [ 'count' => 0, 'ids' => [] ],
			self::ISSUE_TOO_LONG      => [ 'count' => 0, 'ids' => [] ],
			self::ISSUE_SAME_AS_TITLE => [ 'count' => 0, 'ids' => [] ],
			self::ISSUE_UNTRANSLATED  => [ 'count' => 0, 'ids' => [] ],
		];

		$ml_active = class_exists( 'ALTPOST_Multilingual' ) && ALTPOST_Multilingual::is_active();
		$ml_langs  = $ml_active ? ALTPOST_Multilingual::enabled_languages_for_generation() : [];
		$ml_default = $ml_active ? ALTPOST_Multilingual::default_language() : '';
		$by_lang   = [];
		foreach ( $ml_langs as $code ) {
			$by_lang[ $code ] = [
				'scored'   => 0,
				'with_alt' => 0,
				'coverage' => 100.0,
				'score'    => 100,
			];
		}

		$alt_map   = []; // normalized alt => [attachment_ids]
		$scored    = 0;
		$with_alt  = 0;
		$page      = 1;

		do {
			$query = new WP_Query(
				[
					'post_type'              => 'attachment',
					'post_status'            => 'inherit',
					'post_mime_type'         => 'image',
					'posts_per_page'         => self::PAGE_SIZE,
					'paged'                  => $page,
					'fields'                 => 'ids',
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => false,
					'update_post_meta_cache' => true,
					'update_post_term_cache' => false,
				]
			);

			$ids = array_map( 'absint', (array) $query->posts );

			foreach ( $ids as $id ) {
				if ( self::is_decorative( $id ) ) {
					continue;
				}

				++$scored;

				$alt   = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
				$alt_t = trim( $alt );

				if ( $ml_active && ! empty( $ml_langs ) ) {
					$missing_langs = false;
					foreach ( $ml_langs as $code ) {
						$lang_alt = trim( ALTPOST_Multilingual::get_alt( $id, $code ) );
						++$by_lang[ $code ]['scored'];
						if ( '' !== $lang_alt ) {
							++$by_lang[ $code ]['with_alt'];
						} elseif ( $code !== $ml_default ) {
							$missing_langs = true;
						}
					}
					if ( $missing_langs ) {
						$issues[ self::ISSUE_UNTRANSLATED ]['ids'][] = $id;
					}
				}

				if ( '' === $alt_t ) {
					$issues[ self::ISSUE_MISSING ]['ids'][] = $id;
					continue;
				}

				++$with_alt;

				if ( class_exists( 'ALTPOST_Runner' ) && ALTPOST_Runner::is_filename_like( $id, $alt_t ) ) {
					$issues[ self::ISSUE_FILENAME ]['ids'][] = $id;
				}

				if ( mb_strlen( $alt_t ) > 125 ) {
					$issues[ self::ISSUE_TOO_LONG ]['ids'][] = $id;
				}

				$title = trim( (string) get_the_title( $id ) );
				if ( '' !== $title && 0 === strcasecmp( $alt_t, $title ) ) {
					$issues[ self::ISSUE_SAME_AS_TITLE ]['ids'][] = $id;
				}

				$key = mb_strtolower( $alt_t );
				if ( ! isset( $alt_map[ $key ] ) ) {
					$alt_map[ $key ] = [];
				}
				$alt_map[ $key ][] = $id;
			}

			$found = (int) $query->found_posts;
			$max   = (int) $query->max_num_pages;
			wp_reset_postdata();
			++$page;
		} while ( $page <= $max && $page <= 10000 );

		foreach ( $alt_map as $ids_for_alt ) {
			if ( count( $ids_for_alt ) < 2 ) {
				continue;
			}
			foreach ( $ids_for_alt as $dup_id ) {
				$issues[ self::ISSUE_DUPLICATE ]['ids'][] = (int) $dup_id;
			}
		}

		foreach ( $issues as $type => $data ) {
			$unique                   = array_values( array_unique( array_map( 'absint', $data['ids'] ) ) );
			$issues[ $type ]['count'] = count( $unique );
			// Keep accurate counts; only sample IDs for queue deep-links.
			$issues[ $type ]['ids']   = array_slice( $unique, 0, self::MAX_ISSUE_IDS );
			$issues[ $type ]['truncated'] = count( $unique ) > self::MAX_ISSUE_IDS;
		}

		$coverage = ( $scored > 0 ) ? ( ( $with_alt / $scored ) * 100 ) : 100.0;
		$penalty  = 0;
		if ( $scored > 0 ) {
			$unit = 100 / $scored;
			foreach ( [ self::ISSUE_FILENAME, self::ISSUE_DUPLICATE, self::ISSUE_TOO_LONG, self::ISSUE_SAME_AS_TITLE, self::ISSUE_UNTRANSLATED ] as $type ) {
				$penalty += $issues[ $type ]['count'] * $unit;
			}
		}

		$score = (int) max( 0, min( 100, round( $coverage - $penalty ) ) );

		foreach ( $by_lang as $code => $data ) {
			$sc = (int) $data['scored'];
			$wa = (int) $data['with_alt'];
			$cov = $sc > 0 ? round( ( $wa / $sc ) * 100, 1 ) : 100.0;
			$by_lang[ $code ]['coverage'] = $cov;
			$by_lang[ $code ]['score']    = (int) max( 0, min( 100, round( $cov ) ) );
		}

		return [
			'score'       => $score,
			'scored'      => $scored,
			'with_alt'    => $with_alt,
			'coverage'    => round( $coverage, 1 ),
			'issues'      => $issues,
			'scanned_at'  => time(),
			'by_language' => $by_lang,
		];
	}

	/**
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_decorative( $attachment_id ) {
		return (bool) get_post_meta( (int) $attachment_id, '_altpost_decorative', true );
	}

	/**
	 * Mark / unmark an attachment as decorative (intentional empty alt, WCAG).
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $decorative    True to mark decorative.
	 * @return bool
	 */
	public static function set_decorative( $attachment_id, $decorative ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 || ! wp_attachment_is_image( $attachment_id ) ) {
			return false;
		}
		if ( $decorative ) {
			$current = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
			if ( '' !== trim( $current ) ) {
				update_post_meta( $attachment_id, '_altpost_decorative_prev_alt', $current );
			}
			update_post_meta( $attachment_id, '_altpost_decorative', 1 );
			// Decorative images should have empty alt (WCAG).
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', '' );
		} else {
			delete_post_meta( $attachment_id, '_altpost_decorative' );
			$prev = (string) get_post_meta( $attachment_id, '_altpost_decorative_prev_alt', true );
			if ( '' !== $prev ) {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', $prev );
				delete_post_meta( $attachment_id, '_altpost_decorative_prev_alt' );
			}
		}
		self::clear_cache();
		return true;
	}

	/**
	 * Attachment IDs for an issue type from the cached scan (empty if unknown).
	 *
	 * @param string $issue Issue slug.
	 * @return int[]
	 */
	public static function get_issue_ids( $issue ) {
		$cached = self::get_score( false );
		if ( empty( $cached['issues'][ $issue ]['ids'] ) || ! is_array( $cached['issues'][ $issue ]['ids'] ) ) {
			return [];
		}
		return array_map( 'absint', $cached['issues'][ $issue ]['ids'] );
	}

	/**
	 * Human labels for issue types.
	 *
	 * @return array<string,string>
	 */
	public static function issue_labels() {
		return [
			self::ISSUE_MISSING       => __( 'Missing alt text', 'altpost' ),
			self::ISSUE_FILENAME      => __( 'Filename-based alt text', 'altpost' ),
			self::ISSUE_DUPLICATE     => __( 'Duplicate alt text', 'altpost' ),
			self::ISSUE_TOO_LONG      => __( 'Alt text over 125 characters', 'altpost' ),
			self::ISSUE_SAME_AS_TITLE => __( 'Alt text same as image title', 'altpost' ),
			self::ISSUE_UNTRANSLATED  => __( 'Untranslated alt text', 'altpost' ),
		];
	}

	/**
	 * Total distinct images with at least one issue (approx via sum of counts).
	 *
	 * @param array $result Scan result.
	 * @return int
	 */
	public static function total_issue_count( array $result ) {
		$total = 0;
		if ( empty( $result['issues'] ) || ! is_array( $result['issues'] ) ) {
			return 0;
		}
		foreach ( $result['issues'] as $data ) {
			$total += (int) ( $data['count'] ?? 0 );
		}
		return $total;
	}
}
