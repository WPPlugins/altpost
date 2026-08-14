<?php
/**
 * Polylang driver for AltPost multilingual alt text.
 *
 * @package AltPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ALTPOST_ML_Driver_Polylang implements ALTPOST_ML_Driver {

	public function is_available() {
		return function_exists( 'pll_languages_list' )
			&& function_exists( 'pll_default_language' );
	}

	public function slug() {
		return 'polylang';
	}

	public function default_language() {
		$code = function_exists( 'pll_default_language' ) ? pll_default_language( 'slug' ) : '';
		return is_string( $code ) && '' !== $code ? $code : 'en';
	}

	public function current_language() {
		if ( function_exists( 'pll_current_language' ) ) {
			$code = pll_current_language( 'slug' );
			if ( is_string( $code ) && '' !== $code ) {
				return $code;
			}
		}
		return $this->default_language();
	}

	public function languages() {
		$out   = [];
		$slugs = function_exists( 'pll_languages_list' ) ? pll_languages_list( [ 'fields' => 'slug' ] ) : [];
		if ( ! is_array( $slugs ) || empty( $slugs ) ) {
			$def = $this->default_language();
			return [
				$def => [
					'code'   => $def,
					'name'   => strtoupper( $def ),
					'locale' => $def,
				],
			];
		}

		$names   = function_exists( 'pll_languages_list' ) ? pll_languages_list( [ 'fields' => 'name' ] ) : [];
		$locales = function_exists( 'pll_languages_list' ) ? pll_languages_list( [ 'fields' => 'locale' ] ) : [];

		foreach ( array_values( $slugs ) as $i => $code ) {
			$code = (string) $code;
			$out[ $code ] = [
				'code'   => $code,
				'name'   => isset( $names[ $i ] ) ? (string) $names[ $i ] : $code,
				'locale' => isset( $locales[ $i ] ) ? (string) $locales[ $i ] : $code,
			];
		}
		return $out;
	}

	/**
	 * Polylang usually shares one media file; Pro may translate the attachment CPT.
	 */
	public function uses_duplicated_media() {
		if ( function_exists( 'pll_is_translated_post_type' ) && pll_is_translated_post_type( 'attachment' ) ) {
			return true;
		}
		return false;
	}

	public function translated_attachment_id( $attachment_id, $lang ) {
		$attachment_id = (int) $attachment_id;
		$lang          = (string) $lang;
		if ( $attachment_id <= 0 || '' === $lang ) {
			return $attachment_id;
		}
		if ( ! $this->uses_duplicated_media() || ! function_exists( 'pll_get_post' ) ) {
			return $attachment_id;
		}
		$translated = pll_get_post( $attachment_id, $lang );
		return $translated ? (int) $translated : $attachment_id;
	}
}
