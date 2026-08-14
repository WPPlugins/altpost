<?php
/**
 * Driver contract for multilingual plugins (WPML / Polylang).
 *
 * @package AltPost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ALTPOST_ML_Driver {

	/**
	 * Whether this driver can operate on the current site.
	 *
	 * @return bool
	 */
	public function is_available();

	/**
	 * Plugin slug for diagnostics: wpml|polylang.
	 *
	 * @return string
	 */
	public function slug();

	/**
	 * Default / primary language code (e.g. en, fr, de_DE).
	 *
	 * @return string
	 */
	public function default_language();

	/**
	 * Current frontend/admin language code.
	 *
	 * @return string
	 */
	public function current_language();

	/**
	 * Active languages as code => [ 'code'=>, 'name'=>, 'locale'=> ].
	 *
	 * @return array<string,array{code:string,name:string,locale:string}>
	 */
	public function languages();

	/**
	 * True when each language has its own attachment post (WPML Media Translation).
	 * False when one attachment is shared and per-language alts live in meta.
	 *
	 * @return bool
	 */
	public function uses_duplicated_media();

	/**
	 * Resolve the attachment ID that stores alt for $lang (may equal $attachment_id).
	 *
	 * @param int    $attachment_id Source attachment.
	 * @param string $lang          Language code.
	 * @return int
	 */
	public function translated_attachment_id( $attachment_id, $lang );
}
