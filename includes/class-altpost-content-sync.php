<?php
/**
 * ALTPOST_Content_Sync — Push attachment alt text into post content usages.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ALTPOST_Content_Sync {

	const PAGE_SIZE = 100;

	/**
	 * Whether content sync is enabled and confirmed.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$opts = get_option( ALTPOST_OPTIONS_KEY, [] );
		return ! empty( $opts['sync_content_alt'] ) && ! empty( $opts['sync_content_confirmed'] );
	}

	/**
	 * Whether the setting is on but waiting for dry-run confirmation.
	 *
	 * @return bool
	 */
	public static function needs_confirmation() {
		$opts = get_option( ALTPOST_OPTIONS_KEY, [] );
		return ! empty( $opts['sync_content_alt'] ) && empty( $opts['sync_content_confirmed'] );
	}

	/**
	 * Collect public image URLs for an attachment (all registered sizes + full).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string[]
	 */
	public static function attachment_urls( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$urls          = [];

		$full = wp_get_attachment_url( $attachment_id );
		if ( $full ) {
			$urls[] = $full;
		}

		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( array_keys( $meta['sizes'] ) as $size_name ) {
				$u = wp_get_attachment_image_url( $attachment_id, $size_name );
				if ( $u ) {
					$urls[] = $u;
				}
			}
		}

		return array_values( array_unique( array_filter( $urls ) ) );
	}

	/**
	 * Dry-run: count occurrences and posts that would be updated.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param string $new_alt New alt text.
	 * @return array{posts:int,occurrences:int,post_ids:int[]}
	 */
	public static function preview( $attachment_id, $new_alt = '' ) {
		$attachment_id = (int) $attachment_id;
		$new_alt       = (string) $new_alt;
		if ( '' === $new_alt ) {
			$new_alt = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		}

		$post_ids     = [];
		$occurrences  = 0;
		$urls         = self::attachment_urls( $attachment_id );

		foreach ( self::find_post_ids( $attachment_id, $urls ) as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post || 'revision' === $post->post_type ) {
				continue;
			}
			if ( ! self::user_can_sync_post( $post_id ) ) {
				continue;
			}

			$content = (string) $post->post_content;
			$updated = self::update_post_content_string( $content, $attachment_id, $new_alt, $urls );
			$count   = (int) ( $updated['occurrences'] ?? 0 );

			$el_count = 0;
			$el_raw   = get_post_meta( $post_id, '_elementor_data', true );
			if ( is_string( $el_raw ) && '' !== $el_raw ) {
				$el = self::update_elementor_data( $el_raw, $attachment_id, $new_alt );
				$el_count = (int) ( $el['occurrences'] ?? 0 );
			}

			$total = $count + $el_count;
			if ( $total > 0 ) {
				$post_ids[]    = $post_id;
				$occurrences  += $total;
			}
		}

		return [
			'posts'       => count( $post_ids ),
			'occurrences' => $occurrences,
			'post_ids'    => $post_ids,
		];
	}

	/**
	 * Site-wide dry-run sample for settings UI (scans recent attachments with alt).
	 *
	 * @param int $sample_limit Max attachments to sample.
	 * @return array{posts:int,occurrences:int,attachments:int}
	 */
	public static function preview_site( $sample_limit = 50 ) {
		$query = new WP_Query(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => max( 1, min( 100, (int) $sample_limit ) ),
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- intentional settings preview sample.
					[
						'key'     => '_wp_attachment_image_alt',
						'compare' => 'EXISTS',
					],
				],
			]
		);

		$posts = [];
		$occs  = 0;
		$atts  = 0;

		foreach ( (array) $query->posts as $aid ) {
			$aid = (int) $aid;
			$alt = (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );
			if ( '' === trim( $alt ) ) {
				continue;
			}
			++$atts;
			$p = self::preview( $aid, $alt );
			$occs += (int) $p['occurrences'];
			foreach ( $p['post_ids'] as $pid ) {
				$posts[ $pid ] = true;
			}
		}

		return [
			'posts'       => count( $posts ),
			'occurrences' => $occs,
			'attachments' => $atts,
		];
	}

	/**
	 * Sync attachment alt into all content usages. Logs content history rows.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $new_alt       New alt text.
	 * @param string $batch_id      Batch UUID.
	 * @return array{posts:int,occurrences:int}
	 */
	/**
	 * Whether the current actor may modify a post during content sync.
	 *
	 * Requires edit_post on the target so Authors cannot rewrite other users'
	 * published content (or strip unfiltered HTML via content_save_pre) when
	 * regenerating alt text for an attachment they own.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function user_can_sync_post( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return false;
		}
		if ( current_user_can( 'edit_post', $post_id ) ) {
			return true;
		}
		// WP-CLI without --user and scheduled cron have no logged-in user.
		// Those operator contexts may sync; AJAX Authors still need edit_post.
		if ( ! get_current_user_id() ) {
			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				return true;
			}
			if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
				return true;
			}
		}
		return false;
	}

	public static function sync_attachment( $attachment_id, $new_alt, $batch_id = '' ) {
		if ( ! self::is_enabled() ) {
			return [ 'posts' => 0, 'occurrences' => 0 ];
		}

		$attachment_id = (int) $attachment_id;
		$new_alt       = (string) $new_alt;
		$batch_id      = (string) $batch_id;
		if ( '' === $batch_id && class_exists( 'ALTPOST_History' ) ) {
			$batch_id = ALTPOST_History::current_batch_id();
		}
		if ( '' === $batch_id && class_exists( 'ALTPOST_History' ) ) {
			$batch_id = ALTPOST_History::new_batch_id();
		}

		$urls        = self::attachment_urls( $attachment_id );
		$posts_touched = 0;
		$occurrences   = 0;

		foreach ( self::find_post_ids( $attachment_id, $urls ) as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post || 'revision' === $post->post_type ) {
				continue;
			}
			if ( ! self::user_can_sync_post( $post_id ) ) {
				continue;
			}

			$changed_here = 0;

			// post_content (classic + Gutenberg).
			$content = (string) $post->post_content;
			$updated = self::update_post_content_string( $content, $attachment_id, $new_alt, $urls );
			if ( ! empty( $updated['changed'] ) && $updated['content'] !== $content ) {
				if ( class_exists( 'ALTPOST_History' ) && '' !== $batch_id ) {
					ALTPOST_History::record_content(
						$batch_id,
						$attachment_id,
						$post_id,
						(string) ( $updated['old_alt_sample'] ?? '' ),
						$new_alt,
						[
							'field'       => 'post_content',
							'old_content' => $content,
							'new_content' => $updated['content'],
						]
					);
				}
				wp_update_post(
					[
						'ID'           => $post_id,
						'post_content' => wp_slash( $updated['content'] ),
					]
				);
				$changed_here += (int) $updated['occurrences'];
			}

			// Elementor JSON.
			$el_raw = get_post_meta( $post_id, '_elementor_data', true );
			if ( is_string( $el_raw ) && '' !== $el_raw ) {
				$el = self::update_elementor_data( $el_raw, $attachment_id, $new_alt );
				if ( ! empty( $el['changed'] ) && isset( $el['data'] ) && $el['data'] !== $el_raw ) {
					if ( class_exists( 'ALTPOST_History' ) && '' !== $batch_id ) {
						ALTPOST_History::record_content(
							$batch_id,
							$attachment_id,
							$post_id,
							(string) ( $el['old_alt_sample'] ?? '' ),
							$new_alt,
							[
								'field'       => '_elementor_data',
								'old_content' => $el_raw,
								'new_content' => $el['data'],
							]
						);
					}
					self::persist_elementor_data( $post_id, $el['data'], $el['decoded'] ?? null );
					$changed_here += (int) $el['occurrences'];
				}
			}

			if ( $changed_here > 0 ) {
				++$posts_touched;
				$occurrences += $changed_here;
				clean_post_cache( $post_id );
				/**
				 * Fires after AltPost syncs alt text into a post's content.
				 *
				 * @param int $post_id       Post ID.
				 * @param int $attachment_id Attachment ID.
				 * @param string $new_alt    New alt text.
				 */
				do_action( 'altpost_content_synced', $post_id, $attachment_id, $new_alt );
			}
		}

		return [
			'posts'       => $posts_touched,
			'occurrences' => $occurrences,
		];
	}

	/**
	 * Paginated post ID search by LIKE against post_content.
	 *
	 * @param string[] $types     Public post type slugs.
	 * @param string   $like      LIKE pattern (already passed through esc_like + wildcards).
	 * @param int      $max_pages Safety cap.
	 * @return int[]
	 */
	private static function query_post_ids_like( array $types, $like, $max_pages ) {
		global $wpdb;

		$types = array_values( $types );
		if ( empty( $types ) ) {
			return [];
		}

		$found = [];
		$page  = 0;
		$rows  = [];

		do {
			$offset = $page * self::PAGE_SIZE;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- batched content scan; $wpdb->posts is a core table.
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status NOT IN ('trash','auto-draft','inherit') AND post_content LIKE %s ORDER BY ID ASC LIMIT %d OFFSET %d",
					...array_merge( $types, [ $like, self::PAGE_SIZE, $offset ] )
				)
			);
			foreach ( (array) $rows as $id ) {
				$found[ (int) $id ] = true;
			}
			++$page;
		} while ( count( $rows ) === self::PAGE_SIZE && $page < (int) $max_pages );

		return array_keys( $found );
	}

	/**
	 * Find post IDs that likely reference this attachment (batched).
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $urls          Image URLs.
	 * @return int[]
	 */
	public static function find_post_ids( $attachment_id, array $urls ) {
		global $wpdb;

		$attachment_id = (int) $attachment_id;
		$types         = get_post_types( [ 'public' => true ], 'names' );
		unset( $types['attachment'] );
		$types = array_values( $types );
		if ( empty( $types ) ) {
			return [];
		}

		$found  = [];
		$needle = 'wp-image-' . $attachment_id;

		foreach ( self::query_post_ids_like( $types, '%' . $wpdb->esc_like( $needle ) . '%', 200 ) as $id ) {
			$found[ (int) $id ] = true;
		}

		// Search by URL fragments (basename is enough and cheaper).
		foreach ( $urls as $url ) {
			$path = wp_parse_url( $url, PHP_URL_PATH );
			$base = $path ? wp_basename( $path ) : '';
			if ( '' === $base || strlen( $base ) < 5 ) {
				continue;
			}
			foreach ( self::query_post_ids_like( $types, '%' . $wpdb->esc_like( $base ) . '%', 100 ) as $id ) {
				$found[ (int) $id ] = true;
			}
		}

		// Elementor meta references.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$el_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta}
				 WHERE meta_key = '_elementor_data' AND meta_value LIKE %s
				 LIMIT 500",
				'%"id":' . $attachment_id . '%'
			)
		);
		// Also match "id":"123" string form.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$el_ids2 = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta}
				 WHERE meta_key = '_elementor_data' AND meta_value LIKE %s
				 LIMIT 500",
				'%"id":"' . $attachment_id . '"%'
			)
		);
		foreach ( array_merge( (array) $el_ids, (array) $el_ids2 ) as $id ) {
			$found[ (int) $id ] = true;
		}

		return array_keys( $found );
	}

	/**
	 * Update img alts + Gutenberg block comment JSON in post_content.
	 *
	 * @param string   $content        Post content.
	 * @param int      $attachment_id  Attachment ID.
	 * @param string   $new_alt        New alt.
	 * @param string[] $urls           Attachment URLs.
	 * @return array{content:string,changed:bool,occurrences:int,old_alt_sample:string}
	 */
	public static function update_post_content_string( $content, $attachment_id, $new_alt, array $urls = [] ) {
		$attachment_id = (int) $attachment_id;
		$new_alt       = (string) $new_alt;
		$occurrences   = 0;
		$old_sample    = '';
		$changed       = false;
		$class_needle  = 'wp-image-' . $attachment_id;

		// Gutenberg block comments: <!-- wp:image {...} --> and gallery.
		$content = preg_replace_callback(
			'/<!--\s+wp:(image|gallery)\s+(\{.*?\})\s+(\/?)?-->/s',
			static function ( $m ) use ( $attachment_id, $new_alt, &$occurrences, &$old_sample, &$changed ) {
				$json = json_decode( $m[2], true );
				if ( ! is_array( $json ) ) {
					return $m[0];
				}
				$block_changed = false;
				if ( 'image' === $m[1] ) {
					$id = isset( $json['id'] ) ? (int) $json['id'] : 0;
					if ( $id === $attachment_id ) {
						if ( isset( $json['alt'] ) && '' === $old_sample ) {
							$old_sample = (string) $json['alt'];
						}
						if ( ( $json['alt'] ?? null ) !== $new_alt ) {
							$json['alt']   = $new_alt;
							$block_changed = true;
							++$occurrences;
						}
					}
				} elseif ( 'gallery' === $m[1] && ! empty( $json['ids'] ) && is_array( $json['ids'] ) ) {
					// Gallery blocks store ids; alt often lives on inner img tags only.
					if ( in_array( $attachment_id, array_map( 'intval', $json['ids'] ), true ) ) {
						// No alt field at gallery root in core; leave JSON, imgs handled below.
					}
				}
				if ( ! $block_changed ) {
					return $m[0];
				}
				$changed = true;
				$encoded = wp_json_encode( $json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				$slash   = ! empty( $m[3] ) ? '/' : '';
				return '<!-- wp:' . $m[1] . ' ' . $encoded . ' ' . $slash . '-->';
			},
			$content
		);

		// <img> tags with wp-image-{ID} or matching src URL.
		$content = preg_replace_callback(
			'/<img\b[^>]*>/i',
			static function ( $m ) use ( $class_needle, $urls, $new_alt, &$occurrences, &$old_sample, &$changed ) {
				$tag = $m[0];
				$hit = false;
				if ( false !== strpos( $tag, $class_needle ) ) {
					$hit = true;
				} else {
					// Match image URL attributes only — never alt/title/etc.
					// Supports quoted/unquoted values and common lazy-load attrs.
					$src_blob = '';
					if ( preg_match_all(
						'/\b(?:src|srcset|data-src|data-srcset)\s*=\s*(?:(["\'])(.*?)\1|([^\s>]+))/i',
						$tag,
						$sm,
						PREG_SET_ORDER
					) ) {
						foreach ( $sm as $srow ) {
							$val = ( isset( $srow[2] ) && '' !== $srow[2] ) ? $srow[2] : ( $srow[3] ?? '' );
							$src_blob .= ' ' . $val;
						}
					}
					foreach ( $urls as $url ) {
						if ( $url && $src_blob && false !== strpos( $src_blob, $url ) ) {
							$hit = true;
							break;
						}
						$path = wp_parse_url( $url, PHP_URL_PATH );
						$base = $path ? wp_basename( $path ) : '';
						// Basename must be a path/file token in src/srcset, not a substring
						// of another filename (e.g. photo.jpg vs photo.jpg.webp / my-photo.jpg).
						// Allow comma so srcset candidates ending before ", 2x" still match.
						if ( $base && $src_blob && preg_match(
							'/(?:^|["\'=\/\s,])' . preg_quote( $base, '/' ) . '(?:["\'?\s,#]|$)/i',
							$src_blob
						) ) {
							$hit = true;
							break;
						}
					}
				}
				if ( ! $hit ) {
					return $tag;
				}

				if ( preg_match( '/\balt=(["\'])(.*?)\1/i', $tag, $am ) ) {
					if ( '' === $old_sample ) {
						$old_sample = html_entity_decode( $am[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					}
					if ( html_entity_decode( $am[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === $new_alt ) {
						return $tag;
					}
					$tag = preg_replace(
						'/\balt=(["\']).*?\1/i',
						'alt=' . $am[1] . esc_attr( $new_alt ) . $am[1],
						$tag,
						1
					);
				} else {
					$tag = preg_replace( '/<img\b/i', '<img alt="' . esc_attr( $new_alt ) . '"', $tag, 1 );
				}
				$changed = true;
				++$occurrences;
				return $tag;
			},
			$content
		);

		return [
			'content'        => $content,
			'changed'        => $changed,
			'occurrences'    => $occurrences,
			'old_alt_sample' => $old_sample,
		];
	}

	/**
	 * Update Elementor JSON data string for matching image widgets.
	 *
	 * @param string $json_string Elementor data JSON (may be slashed).
	 * @param int    $attachment_id Attachment ID.
	 * @param string $new_alt New alt.
	 * @return array{data:string,changed:bool,occurrences:int,old_alt_sample:string}
	 */
	public static function update_elementor_data( $json_string, $attachment_id, $new_alt ) {
		$attachment_id = (int) $attachment_id;
		$new_alt       = (string) $new_alt;
		$raw           = $json_string;
		$decoded       = json_decode( $json_string, true );
		if ( ! is_array( $decoded ) ) {
			$unslashed = wp_unslash( $json_string );
			$decoded   = json_decode( $unslashed, true );
			if ( is_array( $decoded ) ) {
				$json_string = $unslashed;
			}
		}
		if ( ! is_array( $decoded ) ) {
			return [
				'data'           => $raw,
				'changed'        => false,
				'occurrences'    => 0,
				'old_alt_sample' => '',
			];
		}

		$occurrences = 0;
		$old_sample  = '';
		$changed     = self::walk_elementor_elements( $decoded, $attachment_id, $new_alt, $occurrences, $old_sample );

		if ( ! $changed ) {
			return [
				'data'           => $raw,
				'changed'        => false,
				'occurrences'    => 0,
				'old_alt_sample' => '',
			];
		}

		$encoded = wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $encoded ) {
			return [
				'data'           => $raw,
				'changed'        => false,
				'occurrences'    => 0,
				'old_alt_sample' => '',
			];
		}

		return [
			'data'           => $encoded,
			'decoded'        => $decoded,
			'changed'        => true,
			'occurrences'    => $occurrences,
			'old_alt_sample' => $old_sample,
		];
	}

	/**
	 * Persist Elementor data via Elementor document API when available.
	 *
	 * @param int         $post_id  Post ID.
	 * @param string      $encoded  JSON string.
	 * @param array|null  $decoded  Decoded elements array.
	 */
	public static function persist_elementor_data( $post_id, $encoded, $decoded = null ) {
		$post_id = (int) $post_id;
		$saved   = false;

		if ( is_array( $decoded ) && class_exists( '\Elementor\Plugin' ) ) {
			try {
				$documents = \Elementor\Plugin::$instance->documents ?? null;
				if ( $documents && method_exists( $documents, 'get' ) ) {
					$document = $documents->get( $post_id );
					if ( $document && method_exists( $document, 'save' ) ) {
						$document->save( [ 'elements' => $decoded ] );
						$saved = true;
					}
				}
			} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- fall through to meta update.
				$saved = false;
			}
		}

		if ( ! $saved ) {
			update_post_meta( $post_id, '_elementor_data', wp_slash( $encoded ) );
		}

		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
	}

	/**
	 * @param array  $elements Elements tree (by ref).
	 * @param int    $attachment_id Attachment ID.
	 * @param string $new_alt New alt.
	 * @param int    $occurrences Counter.
	 * @param string $old_sample First old alt.
	 * @return bool Whether anything changed.
	 */
	private static function walk_elementor_elements( array &$elements, $attachment_id, $new_alt, &$occurrences, &$old_sample ) {
		$changed = false;
		foreach ( $elements as &$el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : null;
			if ( $settings ) {
				$img_id = 0;
				if ( isset( $settings['image']['id'] ) ) {
					$img_id = (int) $settings['image']['id'];
				} elseif ( isset( $settings['image']['url'] ) && isset( $settings['id'] ) ) {
					$img_id = (int) $settings['id'];
				}
				// Common widget shapes.
				if ( ! $img_id && isset( $settings['gallery'] ) && is_array( $settings['gallery'] ) ) {
					foreach ( $settings['gallery'] as &$gal_item ) {
						if ( ! is_array( $gal_item ) ) {
							continue;
						}
						$gid = isset( $gal_item['id'] ) ? (int) $gal_item['id'] : 0;
						if ( $gid === $attachment_id ) {
							if ( isset( $gal_item['alt'] ) && '' === $old_sample ) {
								$old_sample = (string) $gal_item['alt'];
							}
							if ( ( $gal_item['alt'] ?? null ) !== $new_alt ) {
								$gal_item['alt'] = $new_alt;
								++$occurrences;
								$changed = true;
							}
						}
					}
					unset( $gal_item );
				}
				if ( $img_id === $attachment_id ) {
					if ( isset( $settings['image']['alt'] ) && '' === $old_sample ) {
						$old_sample = (string) $settings['image']['alt'];
					} elseif ( isset( $settings['alt_text'] ) && '' === $old_sample ) {
						$old_sample = (string) $settings['alt_text'];
					}
					if ( isset( $settings['image'] ) && is_array( $settings['image'] ) ) {
						if ( ( $settings['image']['alt'] ?? null ) !== $new_alt ) {
							$settings['image']['alt'] = $new_alt;
							++$occurrences;
							$changed = true;
						}
					}
					if ( array_key_exists( 'alt_text', $settings ) && (string) $settings['alt_text'] !== $new_alt ) {
						$settings['alt_text'] = $new_alt;
						++$occurrences;
						$changed = true;
					}
					$el['settings'] = $settings;
				}
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				if ( self::walk_elementor_elements( $el['elements'], $attachment_id, $new_alt, $occurrences, $old_sample ) ) {
					$changed = true;
				}
			}
		}
		unset( $el );
		return $changed;
	}

	/**
	 * Restore a content history row.
	 *
	 * @param object $row History row with extra_data / post_id.
	 * @return bool
	 */
	public static function restore_content_row( $row ) {
		$post_id = (int) ( $row->post_id ?? 0 );
		if ( $post_id <= 0 ) {
			return false;
		}
		if ( ! self::user_can_sync_post( $post_id ) ) {
			return false;
		}
		$extra = [];
		if ( ! empty( $row->extra_data ) ) {
			$decoded = json_decode( (string) $row->extra_data, true );
			if ( is_array( $decoded ) ) {
				$extra = $decoded;
			}
		}
		$field = $extra['field'] ?? 'post_content';
		$old   = $extra['old_content'] ?? null;
		if ( null === $old ) {
			return false;
		}

		if ( 'post_content' === $field ) {
			wp_update_post(
				[
					'ID'           => $post_id,
					'post_content' => wp_slash( $old ),
				]
			);
		} elseif ( '_elementor_data' === $field ) {
			$decoded = json_decode( $old, true );
			if ( ! is_array( $decoded ) ) {
				$decoded = json_decode( wp_unslash( $old ), true );
			}
			self::persist_elementor_data( $post_id, $old, is_array( $decoded ) ? $decoded : null );
		} else {
			return false;
		}

		clean_post_cache( $post_id );
		do_action( 'altpost_content_synced', $post_id, (int) ( $row->attachment_id ?? 0 ), (string) ( $row->old_alt ?? '' ) );
		return true;
	}
}
