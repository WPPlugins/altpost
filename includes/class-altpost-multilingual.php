<?php
/**
 * ALTPOST_Multilingual — WPML / Polylang detection, alt storage, frontend filters.
 *
 * Media models
 * ------------
 * 1) Duplicated attachments (typical WPML Media Translation):
 *    Each language has its own attachment ID. Alt text is written to that
 *    attachment's `_wp_attachment_image_alt` meta as usual.
 *
 * 2) Shared attachment (typical Polylang / WPML without media duplication):
 *    One attachment is shared across languages. The site default language uses
 *    `_wp_attachment_image_alt`. Additional languages are stored in
 *    `_altpost_alt_{lang}` (e.g. `_altpost_alt_fr`). Frontend filters
 *    `wp_get_attachment_image_attributes` and `the_content` swap in the
 *    current-language alt so themes and the editor stay consistent.
 *
 * Enablement is gated by `altpost_multilingual_enabled` (default true) and by
 * an active WPML or Polylang driver. When neither plugin is active, multilingual
 * UI and generation stay hidden.
 *
 * @package AltPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ALTPOST_Multilingual {

	const META_PREFIX     = '_altpost_alt_';
	const PENDING_META    = '_altpost_ml_pending';
	const OPTION_LANGS    = 'multilingual_langs';

	/** @var ALTPOST_ML_Driver|null */
	private static $driver = null;

	/** @var bool|null */
	private static $resolved = null;

	/**
	 * Bootstrap frontend filters and WPML duplicate hooks.
	 */
	public static function init() {
		if ( ! self::is_enabled() ) {
			return;
		}

		add_filter( 'wp_get_attachment_image_attributes', [ __CLASS__, 'filter_image_attributes' ], 20, 3 );
		add_filter( 'the_content', [ __CLASS__, 'filter_content_alts' ], 20 );

		// Copy alts when WPML creates a media duplicate after AltPost already wrote values.
		add_action( 'wpml_media_create_duplicate', [ __CLASS__, 'on_wpml_media_duplicate' ], 10, 2 );
		add_action( 'wpml_after_update_attachment_texts', [ __CLASS__, 'on_wpml_attachment_texts' ], 10, 2 );
	}

	/**
	 * Feature flag + active driver.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		/**
		 * Filter whether multilingual features are active (safe rollout).
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! (bool) apply_filters( 'altpost_multilingual_enabled', true ) ) {
			return false;
		}
		return null !== self::driver();
	}

	/**
	 * Whether UI should show (enabled + multilingual plugin present).
	 *
	 * @return bool
	 */
	public static function is_active() {
		return self::is_enabled();
	}

	/**
	 * @return ALTPOST_ML_Driver|null
	 */
	public static function driver() {
		if ( null !== self::$resolved ) {
			return self::$driver;
		}
		self::$resolved = true;
		self::$driver   = self::detect_driver();
		return self::$driver;
	}

	/**
	 * Inject a driver (unit tests). Pass null to reset.
	 *
	 * @param ALTPOST_ML_Driver|null $driver Driver or null.
	 */
	public static function set_driver( $driver ) {
		self::$driver   = $driver;
		self::$resolved = true;
	}

	/**
	 * Reset detection cache.
	 */
	public static function reset() {
		self::$driver   = null;
		self::$resolved = null;
	}

	/**
	 * @return ALTPOST_ML_Driver|null
	 */
	private static function detect_driver() {
		$dir = ALTPOST_PATH . 'includes/multilingual/';
		require_once $dir . 'interface-altpost-ml-driver.php';
		require_once $dir . 'class-altpost-ml-driver-wpml.php';
		require_once $dir . 'class-altpost-ml-driver-polylang.php';

		$wpml = new ALTPOST_ML_Driver_WPML();
		if ( $wpml->is_available() ) {
			return $wpml;
		}
		$pll = new ALTPOST_ML_Driver_Polylang();
		if ( $pll->is_available() ) {
			return $pll;
		}
		return null;
	}

	/**
	 * Active languages map from the driver.
	 *
	 * @return array<string,array{code:string,name:string,locale:string}>
	 */
	public static function languages() {
		$d = self::driver();
		return $d ? $d->languages() : [];
	}

	/**
	 * @return string
	 */
	public static function default_language() {
		$d = self::driver();
		return $d ? $d->default_language() : 'en';
	}

	/**
	 * @return string
	 */
	public static function current_language() {
		$d = self::driver();
		return $d ? $d->current_language() : 'en';
	}

	/**
	 * Languages selected in settings for generation (falls back to default only).
	 *
	 * @return string[]
	 */
	public static function enabled_languages_for_generation() {
		if ( ! self::is_active() ) {
			return [ self::default_language() ];
		}

		$opts = get_option( ALTPOST_OPTIONS_KEY, [] );
		$sel  = isset( $opts[ self::OPTION_LANGS ] ) && is_array( $opts[ self::OPTION_LANGS ] )
			? array_values( array_filter( array_map( 'strval', $opts[ self::OPTION_LANGS ] ) ) )
			: [];

		$available = array_keys( self::languages() );
		$sel       = array_values( array_intersect( $sel, $available ) );

		if ( empty( $sel ) ) {
			$sel = [ self::default_language() ];
		}

		// Keep default language first for predictable primary results.
		$default = self::default_language();
		usort(
			$sel,
			static function ( $a, $b ) use ( $default ) {
				if ( $a === $default ) {
					return -1;
				}
				if ( $b === $default ) {
					return 1;
				}
				return strcmp( $a, $b );
			}
		);

		return $sel;
	}

	/**
	 * Human language name for the Managed API `language` parameter.
	 *
	 * @param string $code Lang code or locale.
	 * @return string
	 */
	public static function api_language_name( $code ) {
		$code = (string) $code;
		$langs = self::languages();
		if ( isset( $langs[ $code ]['name'] ) && '' !== $langs[ $code ]['name'] ) {
			$name = $langs[ $code ]['name'];
			// Prefer English labels for the API when we only have native names — still pass through.
			return $name;
		}

		$locale = isset( $langs[ $code ]['locale'] ) ? $langs[ $code ]['locale'] : $code;
		if ( class_exists( 'Locale', false ) ) {
			$display = \Locale::getDisplayLanguage( str_replace( '_', '-', $locale ), 'en' );
			if ( is_string( $display ) && '' !== $display && $display !== $locale ) {
				return $display;
			}
		}

		$map = [
			'en' => 'English', 'fr' => 'French', 'de' => 'German', 'es' => 'Spanish',
			'it' => 'Italian', 'nl' => 'Dutch', 'pt' => 'Portuguese', 'pl' => 'Polish',
			'ru' => 'Russian', 'ja' => 'Japanese', 'zh' => 'Chinese', 'ar' => 'Arabic',
			'sv' => 'Swedish', 'da' => 'Danish', 'fi' => 'Finnish', 'no' => 'Norwegian',
			'cs' => 'Czech', 'hu' => 'Hungarian', 'ro' => 'Romanian', 'tr' => 'Turkish',
			'uk' => 'Ukrainian', 'el' => 'Greek', 'he' => 'Hebrew', 'ko' => 'Korean',
			'vi' => 'Vietnamese', 'th' => 'Thai', 'id' => 'Indonesian', 'hi' => 'Hindi',
		];
		$short = strtolower( substr( preg_replace( '/[^a-zA-Z].*$/', '', $code ), 0, 2 ) );
		return $map[ $short ] ?? $code;
	}

	/**
	 * Whether the active driver duplicates media per language.
	 *
	 * @return bool
	 */
	public static function uses_duplicated_media() {
		$d = self::driver();
		return $d ? $d->uses_duplicated_media() : false;
	}

	/**
	 * Meta key for a non-default shared-attachment language.
	 *
	 * @param string $lang Language code.
	 * @return string
	 */
	public static function meta_key_for_lang( $lang ) {
		$lang = sanitize_key( str_replace( '-', '_', (string) $lang ) );
		return self::META_PREFIX . $lang;
	}

	/**
	 * Read alt for an attachment in a given language.
	 *
	 * @param int    $attachment_id Attachment ID (source).
	 * @param string $lang          Language code.
	 * @return string
	 */
	public static function get_alt( $attachment_id, $lang = '' ) {
		$attachment_id = (int) $attachment_id;
		$lang          = '' !== $lang ? (string) $lang : self::default_language();
		$default       = self::default_language();

		if ( ! self::is_active() || $lang === $default || self::uses_duplicated_media() ) {
			$target = self::is_active() && self::uses_duplicated_media()
				? self::driver()->translated_attachment_id( $attachment_id, $lang )
				: $attachment_id;
			return (string) get_post_meta( $target, '_wp_attachment_image_alt', true );
		}

		// Shared attachment: non-default languages live in _altpost_alt_{lang}.
		return (string) get_post_meta( $attachment_id, self::meta_key_for_lang( $lang ), true );
	}

	/**
	 * Write alt for an attachment in a given language. Returns target attachment ID written.
	 *
	 * @param int    $attachment_id Source attachment.
	 * @param string $lang          Language code.
	 * @param string $alt           Alt text.
	 * @return int Target attachment ID.
	 */
	public static function set_alt( $attachment_id, $lang, $alt ) {
		$attachment_id = (int) $attachment_id;
		$lang          = (string) $lang;
		$alt           = (string) $alt;
		$default       = self::default_language();

		if ( ! self::is_active() || $lang === $default || self::uses_duplicated_media() ) {
			$target = self::is_active() && self::uses_duplicated_media()
				? self::driver()->translated_attachment_id( $attachment_id, $lang )
				: $attachment_id;
			update_post_meta( $target, '_wp_attachment_image_alt', $alt );
			return $target;
		}

		update_post_meta( $attachment_id, self::meta_key_for_lang( $lang ), $alt );
		return $attachment_id;
	}

	/**
	 * Previous-alt meta key (per language for shared model).
	 *
	 * @param string $lang Language code.
	 * @return string
	 */
	public static function prev_meta_key( $lang ) {
		$default = self::default_language();
		if ( ! self::is_active() || $lang === $default || self::uses_duplicated_media() ) {
			return '_altpost_prev_alt';
		}
		return '_altpost_prev_alt_' . sanitize_key( str_replace( '-', '_', (string) $lang ) );
	}

	/**
	 * Mark languages still missing after a partial multi-lang run.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $missing       Lang codes.
	 */
	public static function set_pending_languages( $attachment_id, array $missing ) {
		$attachment_id = (int) $attachment_id;
		$missing       = array_values( array_filter( array_map( 'strval', $missing ) ) );
		if ( empty( $missing ) ) {
			delete_post_meta( $attachment_id, self::PENDING_META );
			return;
		}
		update_post_meta( $attachment_id, self::PENDING_META, $missing );
	}

	/**
	 * @param int $attachment_id Attachment ID.
	 * @return string[]
	 */
	public static function get_pending_languages( $attachment_id ) {
		$val = get_post_meta( (int) $attachment_id, self::PENDING_META, true );
		return is_array( $val ) ? array_values( array_filter( array_map( 'strval', $val ) ) ) : [];
	}

	/**
	 * Attachment IDs with incomplete multilingual generation.
	 *
	 * @param int $limit Max IDs.
	 * @return int[]
	 */
	public static function get_incomplete_attachment_ids( $limit = 500 ) {
		global $wpdb;
		$limit = max( 1, min( 2000, (int) $limit ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT %d",
				self::PENDING_META,
				$limit
			)
		);
		return array_map( 'absint', (array) $ids );
	}

	/**
	 * Credit estimate string for settings UI.
	 *
	 * @param int $images Image count (default 1).
	 * @return string
	 */
	public static function credit_estimate_label( $images = 1 ) {
		$images = max( 1, (int) $images );
		$langs  = count( self::enabled_languages_for_generation() );
		$total  = $images * max( 1, $langs );
		return sprintf(
			/* translators: 1: image count, 2: language count, 3: total credits */
			__( '%1$d image × %2$d languages = %3$d credits', 'altpost' ),
			$images,
			max( 1, $langs ),
			$total
		);
	}

	/**
	 * Frontend: serve current-language alt on attachment images (shared model).
	 *
	 * @param array   $attr       Attributes.
	 * @param WP_Post $attachment Attachment.
	 * @param string  $size       Size.
	 * @return array
	 */
	public static function filter_image_attributes( $attr, $attachment, $size = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! self::is_active() || self::uses_duplicated_media() ) {
			return $attr;
		}
		if ( ! is_array( $attr ) || ! $attachment || empty( $attachment->ID ) ) {
			return $attr;
		}
		$lang = self::current_language();
		if ( $lang === self::default_language() ) {
			return $attr;
		}
		$alt = self::get_alt( (int) $attachment->ID, $lang );
		if ( '' !== $alt ) {
			$attr['alt'] = $alt;
		}
		return $attr;
	}

	/**
	 * Frontend: rewrite img alts in post content for shared-attachment model.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function filter_content_alts( $content ) {
		if ( ! self::is_active() || self::uses_duplicated_media() || ! is_string( $content ) || '' === $content ) {
			return $content;
		}
		$lang = self::current_language();
		if ( $lang === self::default_language() ) {
			return $content;
		}

		return preg_replace_callback(
			'/<img\b[^>]*\bwp-image-(\d+)[^>]*>/i',
			static function ( $m ) use ( $lang ) {
				$id  = (int) $m[1];
				$alt = ALTPOST_Multilingual::get_alt( $id, $lang );
				if ( '' === $alt ) {
					return $m[0];
				}
				$tag = $m[0];
				if ( preg_match( '/\balt=(["\'])(.*?)\1/i', $tag ) ) {
					return preg_replace( '/\balt=(["\']).*?\1/i', 'alt="' . esc_attr( $alt ) . '"', $tag, 1 );
				}
				return preg_replace( '/<img\b/i', '<img alt="' . esc_attr( $alt ) . '"', $tag, 1 );
			},
			$content
		);
	}

	/**
	 * When WPML duplicates media, copy default-language alt onto the new attachment.
	 *
	 * @param int $attachment_id      Original.
	 * @param int $duplicated_attachment New.
	 */
	public static function on_wpml_media_duplicate( $attachment_id, $duplicated_attachment ) {
		$attachment_id         = (int) $attachment_id;
		$duplicated_attachment = (int) $duplicated_attachment;
		if ( $attachment_id <= 0 || $duplicated_attachment <= 0 ) {
			return;
		}
		$alt = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		if ( '' === $alt ) {
			return;
		}
		$existing = (string) get_post_meta( $duplicated_attachment, '_wp_attachment_image_alt', true );
		if ( '' === $existing ) {
			update_post_meta( $duplicated_attachment, '_wp_attachment_image_alt', $alt );
		}
		// Copy any shared-model language metas that may have been stored before duplication.
		$meta = get_post_meta( $attachment_id );
		if ( ! is_array( $meta ) ) {
			return;
		}
		foreach ( $meta as $key => $vals ) {
			if ( 0 !== strpos( (string) $key, self::META_PREFIX ) ) {
				continue;
			}
			$val = is_array( $vals ) ? (string) reset( $vals ) : (string) $vals;
			if ( '' !== $val && '' === (string) get_post_meta( $duplicated_attachment, $key, true ) ) {
				update_post_meta( $duplicated_attachment, $key, $val );
			}
		}
	}

	/**
	 * @param int   $attachment_id Attachment.
	 * @param array $data          WPML payload (unused).
	 */
	public static function on_wpml_attachment_texts( $attachment_id, $data = [] ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		// No-op placeholder for sites that fire this hook; duplicate handler covers the main path.
	}
}
