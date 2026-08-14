<?php
/**
 * AltPost distribution edition flag.
 *
 * WordPress.org builds set ALTPOST_ORG_DIST to true via build/build-wordpress-org.ps1.
 * The paid distribution from a63.ai leaves this false.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'ALTPOST_ORG_DIST' ) ) {
	define( 'ALTPOST_ORG_DIST', true );
}
