<?php
/**
 * Seals the stored API key with libsodium (bundled with PHP 7.2+, polyfilled by WordPress).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Symmetric encryption bound to this site's salts.
 */
final class Crypto {

	const PREFIX = 'lp1:';

	/**
	 * Derives the 32-byte key from the site's auth salt. Changing the salts makes
	 * stored secrets unreadable, which the plugin treats as "connect again".
	 *
	 * @return string
	 */
	private static function key() {
		$material = wp_salt( 'auth' ) . '|llmpulse|' . ( defined( 'LLMPULSE_ENCRYPTION_KEY' ) ? LLMPULSE_ENCRYPTION_KEY : '' );
		return sodium_crypto_generichash( $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Encrypts a secret for storage.
	 *
	 * @param string $plain Secret.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext storage.
		return self::PREFIX . base64_encode( $nonce . $cipher );
	}

	/**
	 * Decrypts a stored secret. Returns null when it cannot be opened.
	 *
	 * @param string $sealed Stored value.
	 * @return string|null
	 */
	public static function decrypt( $sealed ) {
		$sealed = (string) $sealed;
		if ( '' === $sealed ) {
			return null;
		}
		if ( 0 !== strpos( $sealed, self::PREFIX ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext storage.
		$raw = base64_decode( substr( $sealed, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		try {
			$plain = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
		} catch ( \Throwable $e ) {
			return null;
		}
		return false === $plain ? null : $plain;
	}

	/**
	 * Masks a key for display: llmpulse_…a1b2.
	 *
	 * @param string $key API key.
	 * @return string
	 */
	public static function mask( $key ) {
		$key = (string) $key;
		if ( strlen( $key ) <= 8 ) {
			return str_repeat( '•', strlen( $key ) );
		}
		$prefix = strpos( $key, '_' ) !== false ? substr( $key, 0, strpos( $key, '_' ) + 1 ) : substr( $key, 0, 3 );
		return $prefix . '…' . substr( $key, -4 );
	}
}
