<?php
/**
 * Part of WP Post Sync.
 *
 * @package   WP_Post_Sync
 * @author    Agilesoft <https://agilesoft.vn/>
 * @copyright 2026 Agilesoft (https://agilesoft.vn/)
 * @license   GPL-2.0-or-later
 */

/**

 * Security helpers: at-rest encryption for secrets + hardening utilities.
 *
 * Application Passwords for destination sites are stored encrypted (AES-256-GCM
 * when available, else AES-256-CBC) using a key derived from this site's
 * WordPress salts. If salts are rotated the stored secrets become unreadable and
 * must be re-entered — that is the intended behaviour.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPS_Security {

	const PREFIX = 'wppsenc::';

	/**
	 * Derive a 256-bit key from WP auth salts (never leaves the DB/filesystem).
	 */
	private static function key() {
		$material = '';
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT' ) as $c ) {
			if ( defined( $c ) ) {
				$material .= constant( $c );
			}
		}
		if ( '' === $material ) {
			$material = wp_salt( 'secure_auth' ); // fallback
		}
		return hash( 'sha256', 'wpps|' . $material, true );
	}

	/**
	 * Encrypt a string. Returns a self-describing token or '' on failure.
	 */
	public static function encrypt( $plaintext ) {
		if ( '' === (string) $plaintext || ! function_exists( 'openssl_encrypt' ) ) {
			return (string) $plaintext;
		}
		$key = self::key();

		$methods = openssl_get_cipher_methods();
		if ( in_array( 'aes-256-gcm', array_map( 'strtolower', $methods ), true ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$ct  = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			if ( false === $ct ) {
				return '';
			}
			return self::PREFIX . 'g:' . base64_encode( $iv . $tag . $ct );
		}

		// Fallback: AES-256-CBC + HMAC (encrypt-then-MAC).
		$iv  = random_bytes( 16 );
		$ct  = openssl_encrypt( $plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $ct ) {
			return '';
		}
		$mac = hash_hmac( 'sha256', $iv . $ct, $key, true );
		return self::PREFIX . 'c:' . base64_encode( $iv . $mac . $ct );
	}

	/**
	 * Decrypt a token produced by encrypt(). Returns plaintext (or input unchanged
	 * if it was never encrypted).
	 */
	public static function decrypt( $token ) {
		if ( ! is_string( $token ) || 0 !== strpos( $token, self::PREFIX ) ) {
			return $token; // legacy plaintext or empty
		}
		$body = substr( $token, strlen( self::PREFIX ) );
		$mode = substr( $body, 0, 2 ); // "g:" or "c:"
		$raw  = base64_decode( substr( $body, 2 ), true );
		if ( false === $raw ) {
			return '';
		}
		$key = self::key();

		if ( 'g:' === $mode ) {
			$iv  = substr( $raw, 0, 12 );
			$tag = substr( $raw, 12, 16 );
			$ct  = substr( $raw, 28 );
			$pt  = openssl_decrypt( $ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			return false === $pt ? '' : $pt;
		}

		if ( 'c:' === $mode ) {
			$iv       = substr( $raw, 0, 16 );
			$mac      = substr( $raw, 16, 32 );
			$ct       = substr( $raw, 48 );
			$expected = hash_hmac( 'sha256', $iv . $ct, $key, true );
			if ( ! hash_equals( $expected, $mac ) ) {
				return ''; // tampered
			}
			$pt = openssl_decrypt( $ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
			return false === $pt ? '' : $pt;
		}

		return '';
	}

	/**
	 * Is a stored value already encrypted?
	 */
	public static function is_encrypted( $value ) {
		return is_string( $value ) && 0 === strpos( $value, self::PREFIX );
	}

	/**
	 * Mask a secret for display (show length only).
	 */
	public static function mask( $value ) {
		return '' === (string) $value ? '' : str_repeat( '•', 12 );
	}

	/**
	 * Require HTTPS for a destination URL (Application Passwords mandate TLS).
	 */
	public static function is_secure_url( $url ) {
		return 0 === stripos( (string) $url, 'https://' );
	}
}
