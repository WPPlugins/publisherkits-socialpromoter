<?php
/**
 * PK Core at-rest encryption for secrets (0.9.29), moved from NewsDesk's
 * PKND_Crypto so every desk stores mailbox passwords the same way.
 *
 * Each plugin passes its OWN marker and key-derivation context, so one
 * plugin can never read another plugin's secrets: the same wp-config salts
 * yield a different key per context. The key is derived from the wp-config
 * secret keys and salts, so the database alone (a backup, an SQL dump) is not
 * enough to read a stored value; changing those salts makes stored values
 * unreadable, and decrypt() then says so.
 *
 * Stored values carry the marker prefix, so an encrypted value is always
 * detectable and a plaintext value is never mistaken for one. Sodium
 * secretbox is preferred (native ext-sodium, or the sodium_compat copy
 * WordPress bundles); OpenSSL AES-256-GCM is the fallback. With neither,
 * encrypt() refuses rather than storing plaintext. The format is byte for
 * byte the one NewsDesk has stored since 1.0, so its saved passwords still
 * read.
 *
 * @package PublisherKits\Core
 * @since   0.9.29
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'PKCORE_Crypto' ) ) {

	/**
	 * Class PKCORE_Crypto
	 */
	class PKCORE_Crypto {

		/**
		 * Whether this server can encrypt at all.
		 *
		 * @return bool
		 */
		public static function available() {
			return function_exists( 'sodium_crypto_secretbox' ) || self::openssl_available();
		}

		/**
		 * Whether a stored value carries the marker.
		 *
		 * @param mixed  $value  Stored value.
		 * @param string $marker The plugin's marker, e.g. 'pkfd-enc:v1:'.
		 * @return bool
		 */
		public static function is_encrypted( $value, $marker ) {
			return is_string( $value ) && '' !== (string) $marker && 0 === strpos( $value, (string) $marker );
		}

		/**
		 * Encrypt a secret for storage.
		 *
		 * @param string $plain   Secret.
		 * @param string $marker  The plugin's marker.
		 * @param string $context The plugin's key-derivation context.
		 * @param string $prefix  Prefix for WP_Error codes.
		 * @return string|WP_Error Marked ciphertext.
		 */
		public static function encrypt( $plain, $marker, $context, $prefix = 'pkcore_crypto' ) {
			$plain = (string) $plain;
			$key   = self::key( $context );

			if ( function_exists( 'sodium_crypto_secretbox' ) ) {
				$nonce  = random_bytes( 24 );
				$cipher = sodium_crypto_secretbox( $plain, $nonce, $key );
				return $marker . 's.' . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext to a storable string, not obfuscation.
			}

			if ( self::openssl_available() ) {
				$iv     = random_bytes( 12 );
				$tag    = '';
				$cipher = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
				if ( false !== $cipher ) {
					return $marker . 'o.' . base64_encode( $iv . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext to a storable string, not obfuscation.
				}
			}

			return new WP_Error( $prefix . '_unavailable', __( 'This server cannot encrypt the password (PHP has neither the sodium nor the OpenSSL extension), so it will not be stored. Ask your host to enable one of them.', 'publisherkits-socialpromoter' ) );
		}

		/**
		 * Decrypt a stored secret.
		 *
		 * @param string $stored  Marked ciphertext.
		 * @param string $marker  The plugin's marker.
		 * @param string $context The plugin's key-derivation context.
		 * @param string $prefix  Prefix for WP_Error codes.
		 * @return string|WP_Error
		 */
		public static function decrypt( $stored, $marker, $context, $prefix = 'pkcore_crypto' ) {
			if ( ! self::is_encrypted( $stored, $marker ) ) {
				return new WP_Error( $prefix . '_unmarked', __( 'The stored value is not an encrypted secret.', 'publisherkits-socialpromoter' ) );
			}

			$body = substr( (string) $stored, strlen( $marker ) );
			$kind = substr( $body, 0, 2 );
			$raw  = base64_decode( substr( $body, 2 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading our own stored ciphertext.
			$key  = self::key( $context );

			$plain = false;
			if ( false !== $raw && 's.' === $kind && function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $raw ) > 24 ) {
				$plain = sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), $key );
			} elseif ( false !== $raw && 'o.' === $kind && self::openssl_available() && strlen( $raw ) > 28 ) {
				$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			}

			if ( false === $plain || null === $plain ) {
				return new WP_Error( $prefix . '_unreadable', __( 'The stored password can no longer be read. This happens when the secret keys in wp-config.php change (for example after a security reset or a site move). Enter the password again in Settings.', 'publisherkits-socialpromoter' ) );
			}

			return (string) $plain;
		}

		/**
		 * The 32-byte key for a context, derived from the wp-config secrets.
		 *
		 * @param string $context Key-derivation context.
		 * @return string
		 */
		private static function key( $context ) {
			$material = wp_salt( 'secure_auth' ) . '|' . wp_salt( 'auth' );
			if ( function_exists( 'hash_hkdf' ) ) {
				return hash_hkdf( 'sha256', $material, 32, (string) $context );
			}
			return hash_hmac( 'sha256', (string) $context, $material, true );
		}

		/**
		 * Whether OpenSSL AES-256-GCM is usable.
		 *
		 * @return bool
		 */
		private static function openssl_available() {
			return function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
		}
	}
}
