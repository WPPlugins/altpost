<?php
/**
 * ALTPOST_Secrets — Encrypt API keys at rest in wp_options.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ALTPOST_Secrets {

    const PREFIX = 'enc:';

    /**
     * Encrypt a plaintext string for storage.
     *
     * @param string $plain
     * @return string
     */
    public static function encrypt( $plain ) {
        $plain = (string) $plain;
        if ( '' === $plain ) {
            return '';
        }

        if ( ! function_exists( 'openssl_encrypt' ) ) {
            return $plain;
        }

        $key = self::encryption_key();
        $iv  = random_bytes( 16 );
        $raw = openssl_encrypt( $plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );

        if ( false === $raw ) {
            return $plain;
        }

        return self::PREFIX . base64_encode( $iv . $raw );
    }

    /**
     * Decrypt a stored value. Plaintext passthrough for legacy keys.
     *
     * @param string $stored
     * @return string
     */
    public static function decrypt( $stored ) {
        $stored = (string) $stored;
        if ( '' === $stored ) {
            return '';
        }

        if ( 0 !== strpos( $stored, self::PREFIX ) ) {
            return $stored;
        }

        if ( ! function_exists( 'openssl_decrypt' ) ) {
            return '';
        }

        $payload = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
        if ( false === $payload || strlen( $payload ) < 17 ) {
            return '';
        }

        $iv  = substr( $payload, 0, 16 );
        $raw = substr( $payload, 16 );
        $out = openssl_decrypt( $raw, 'AES-256-CBC', self::encryption_key(), OPENSSL_RAW_DATA, $iv );

        return false === $out ? '' : $out;
    }

    /**
     * Mask a key for display (last 4 chars only).
     */
    public static function mask( $plain ) {
        $plain = (string) $plain;
        if ( strlen( $plain ) <= 4 ) {
            return $plain ? '••••' : '';
        }
        return '••••••••' . substr( $plain, -4 );
    }

    /**
     * Derive a stable 32-byte key from WordPress salts.
     */
    private static function encryption_key() {
        return hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
    }
}
