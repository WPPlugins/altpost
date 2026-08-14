<?php
/**
 * WPML driver for AltPost multilingual alt text.
 *
 * @package AltPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ALTPOST_ML_Driver_WPML implements ALTPOST_ML_Driver {

	public function is_available() {
		return defined( 'ICL_SITEPRESS_VERSION' )
			|| class_exists( 'SitePress', false )
			|| has_filter( 'wpml_active_languages' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
	}

	public function slug() {
		return 'wpml';
	}

	public function default_language() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
		$code = apply_filters( 'wpml_default_language', null );
		return is_string( $code ) && '' !== $code ? $code : 'en';
	}

	public function current_language() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
		$code = apply_filters( 'wpml_current_language', null );
		return is_string( $code ) && '' !== $code ? $code : $this->default_language();
	}

	public function languages() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
		$raw = apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] );
		$out = [];
		if ( ! is_array( $raw ) ) {
			$def = $this->default_language();
			$out[ $def ] = [
				'code'   => $def,
				'name'   => strtoupper( $def ),
				'locale' => $def,
			];
			return $out;
		}
		foreach ( $raw as $code => $info ) {
			$code = is_array( $info ) && isset( $info['code'] ) ? (string) $info['code'] : (string) $code;
			$out[ $code ] = [
				'code'   => $code,
				'name'   => is_array( $info ) ? (string) ( $info['native_name'] ?? $info['translated_name'] ?? $code ) : $code,
				'locale' => is_array( $info ) ? (string) ( $info['default_locale'] ?? $code ) : $code,
			];
		}
		return $out;
	}

	/**
	 * WPML Media Translation duplicates attachments per language when active.
	 */
	public function uses_duplicated_media() {
		if ( defined( 'WPML_MEDIA_VERSION' ) || class_exists( 'WPML_Media', false ) ) {
			return true;
		}
		return (bool) apply_filters( 'altpost_wpml_duplicated_media', true );
	}

	public function translated_attachment_id( $attachment_id, $lang ) {
		$attachment_id = (int) $attachment_id;
		$lang          = (string) $lang;
		if ( $attachment_id <= 0 || '' === $lang ) {
			return $attachment_id;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
		$translated = apply_filters( 'wpml_object_id', $attachment_id, 'attachment', false, $lang );
		return $translated ? (int) $translated : $attachment_id;
	}
}
