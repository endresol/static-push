<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

/** Saved choices, encrypted tokens and the working folder. */
final class Settings {
	const DEFAULTS = array(
		'address'     => '',
		'hidden'      => false, // Ask search engines to stay away from the copy.
		'cf_account'  => '',
		'cf_accounts' => array(),
		'cf_worker'   => '',
		'forms_to'    => '',
		'forms_from'  => '',
		'gh_repo'     => '',
		'gh_branch'   => 'main',
	);

	public static function all(): array {
		return array_merge( self::DEFAULTS, (array) get_option( 'static_push_settings', array() ) );
	}

	public static function save( array $changes ): void {
		update_option( 'static_push_settings', array_merge( self::all(), $changes ), false );
	}

	/** Returns a clean address without trailing slash, '' for none, or null when it is not an address. */
	public static function clean_address( string $value ): ?string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '#^https?://#i', $value ) ) {
			$value = 'https://' . $value;
		}
		$parts = wp_parse_url( $value );
		if ( empty( $parts['host'] ) || ! preg_match( '/^[a-z0-9.-]+$/i', $parts['host'] ) || isset( $parts['query'] ) || isset( $parts['user'] ) ) {
			return null;
		}
		return untrailingslashit( strtolower( $parts['scheme'] . '://' . $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '' ) );
	}

	private static function key(): string {
		return hash( 'sha256', 'static-push|' . wp_salt( 'auth' ), true );
	}

	/** A constant in wp-config.php wins: STATIC_PUSH_CLOUDFLARE_TOKEN or STATIC_PUSH_GITHUB_TOKEN. */
	public static function token( string $service ): string {
		$constant = 'STATIC_PUSH_' . strtoupper( $service ) . '_TOKEN';
		if ( defined( $constant ) ) {
			return (string) constant( $constant );
		}
		$sealed = base64_decode( (string) ( ( (array) get_option( 'static_push_tokens', array() ) )[ $service ] ?? '' ), true );
		if ( ! $sealed || strlen( $sealed ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $sealed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		return false === $plain ? '' : $plain;
	}

	public static function set_token( string $service, string $token ): void {
		$tokens = (array) get_option( 'static_push_tokens', array() );
		unset( $tokens[ $service ] );
		if ( '' !== $token ) {
			$nonce              = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$tokens[ $service ] = base64_encode( $nonce . sodium_crypto_secretbox( $token, $nonce, self::key() ) );
		}
		update_option( 'static_push_tokens', $tokens, false );
	}

	public static function ready( string $destination ): bool {
		$s = self::all();
		return match ( $destination ) {
			'cloudflare' => '' !== self::token( 'cloudflare' ) && $s['cf_account'] && $s['cf_worker'],
			'github'     => '' !== self::token( 'github' ) && $s['gh_repo'] && $s['gh_branch'],
			default      => 'zip' === $destination,
		};
	}

	/** Working folder in uploads, with a name nobody can guess. */
	public static function dir(): string {
		$name = (string) get_option( 'static_push_dir', '' );
		if ( ! preg_match( '/^static-push-[a-f0-9]{32}$/', $name ) ) {
			$name = 'static-push-' . bin2hex( random_bytes( 16 ) );
			update_option( 'static_push_dir', $name, false );
		}
		$dir = wp_upload_dir( null, false )['basedir'] . '/' . $name;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.php', "<?php\n" );
			file_put_contents( $dir . '/.htaccess', "Require all denied\n" );
		}
		return $dir;
	}
}
