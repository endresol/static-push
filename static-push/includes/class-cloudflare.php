<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

/** Publishes the built files as a Worker with static assets. Only files Cloudflare doesn't have are sent. */
final class Cloudflare {
	const API   = 'https://api.cloudflare.com/client/v4';
	const CHUNK = 16 * MB_IN_BYTES;
	const TYPES = array(
		'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
		'json' => 'application/json', 'map' => 'application/json', 'webmanifest' => 'application/manifest+json', 'xml' => 'application/xml', 'xsl' => 'application/xml', 'txt' => 'text/plain; charset=utf-8',
		'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif', 'ico' => 'image/x-icon', 'bmp' => 'image/bmp',
		'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf', 'eot' => 'application/vnd.ms-fontobject',
		'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'ogv' => 'video/ogg', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'vtt' => 'text/vtt',
		'pdf' => 'application/pdf', 'zip' => 'application/zip', 'csv' => 'text/csv', 'ics' => 'text/calendar', 'vcf' => 'text/vcard', 'wasm' => 'application/wasm',
	);

	public function __construct( private array &$state ) {}

	/** One API call. Returns the "result" part; throws with Cloudflare's own explanation. */
	public static function api( string $method, string $path, $body = null, string $type = 'application/json', string $bearer = '' ) {
		$response = wp_remote_request(
			self::API . $path,
			array(
				'method'      => $method,
				'timeout'     => 120,
				'redirection' => 0,
				'headers'     => array( 'Authorization' => 'Bearer ' . ( $bearer ? $bearer : Settings::token( 'cloudflare' ) ), 'Content-Type' => $type ),
				'body'        => is_array( $body ) ? wp_json_encode( $body ) : $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new Retry( 'Could not reach Cloudflare: ' . $response->get_error_message(), 5 );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 429 === $code || $code >= 500 ) {
			throw new Retry( "Cloudflare is busy (error $code)", max( 5, (int) wp_remote_retrieve_header( $response, 'retry-after' ) ) );
		}
		if ( $code >= 300 || empty( $data['success'] ) ) {
			$why  = implode( ' ', array_filter( array_column( (array) ( $data['errors'] ?? array() ), 'message' ) ) );
			$hint = in_array( $code, array( 401, 403 ), true ) || str_contains( $why, 'request headers' ) ? ' Check that the whole token was pasted, that it is still valid, and that it may edit Workers Scripts.' : '';
			throw new \RuntimeException( 'Cloudflare said no: ' . ( $why ? $why : "error $code" ) . '.' . $hint, $code );
		}
		return $data['result'] ?? array();
	}

	/** Accounts the token can reach: array( id => name ). */
	public static function accounts(): array {
		return array_column( self::api( 'GET', '/accounts?per_page=50' ), 'name', 'id' );
	}

	public static function token_url(): string {
		$keys = array( array( 'key' => 'workers_scripts', 'type' => 'edit' ), array( 'key' => 'account_settings', 'type' => 'read' ) );
		return 'https://dash.cloudflare.com/profile/api-tokens?permissionGroupKeys=' . rawurlencode( wp_json_encode( $keys ) ) . '&accountId=*&zoneId=all&name=' . rawurlencode( 'Static Push' );
	}

	private function worker(): string {
		return '/accounts/' . $this->state['cf_account'] . '/workers/scripts/' . $this->state['cf_worker'];
	}

	private function key(): string {
		return 'worker:' . $this->state['cf_account'] . '/' . $this->state['cf_worker'];
	}

	/** Things to ask about before the first publish: array( key => sentence ). Refuses a Worker that does other work. */
	public function warnings(): array {
		try {
			$settings = self::api( 'GET', $this->worker() . '/settings' );
		} catch ( \RuntimeException $e ) {
			if ( 404 === $e->getCode() ) {
				$this->state['pub']['new'] = true;
				return array();
			}
			throw $e;
		}
		foreach ( (array) ( $settings['bindings'] ?? array() ) as $binding ) {
			if ( ! in_array( $binding['type'] ?? '', array( 'assets', 'send_email', 'ratelimit' ), true ) ) {
				throw new \RuntimeException( 'The Worker "' . $this->state['cf_worker'] . '" is connected to other things (' . $binding['type'] . '), so it is not a plain website. Choose another Worker name.' );
			}
		}
		return array( $this->key() => 'The Worker "' . $this->state['cf_worker'] . '" already exists on Cloudflare. Everything it shows now will be replaced with this site.' );
	}

	public static function manifest( array $files ): array {
		$out = array();
		foreach ( $files as $name => $file ) {
			if ( '_redirects' === $name || '_headers' === $name ) {
				continue;
			}
			$out[ '/' . Urls::encode( $name ) ] = array(
				'hash' => substr( hash( 'sha256', base64_encode( file_get_contents( $file ) ) . Urls::extension( $name ) ), 0, 32 ),
				'size' => filesize( $file ),
			);
		}
		return $out;
	}

	public function step(): bool {
		$pub   = &$this->state['pub'];
		$files = Crawler::files();
		if ( ! isset( $pub['jwt'] ) ) {
			$this->state['message'] = 'Asking Cloudflare which files are new';
			$manifest               = self::manifest( $files );
			$session                = self::api( 'POST', $this->worker() . '/assets-upload-session', array( 'manifest' => $manifest ) );
			$pub['jwt']             = (string) ( $session['jwt'] ?? '' );
			$pub['todo']            = array_merge( array(), ...(array) ( $session['buckets'] ?? array() ) );
			$pub['total']           = count( $pub['todo'] );
			$pub['done']            = $pub['todo'] ? '' : $pub['jwt'];
			foreach ( $manifest as $path => $file ) {
				$pub['by_hash'][ $file['hash'] ] = rawurldecode( ltrim( $path, '/' ) );
			}
			return true;
		}
		if ( $pub['todo'] ) {
			$this->upload( $files );
			$this->state['message'] = 'Sent ' . ( $pub['total'] - count( $pub['todo'] ) ) . ' of ' . $pub['total'] . ' new files to Cloudflare';
			return true;
		}
		if ( '' === $pub['done'] ) {
			throw new \RuntimeException( 'Cloudflare did not confirm the upload. Nothing was changed; try again.' );
		}
		if ( empty( $pub['live'] ) ) {
			$this->go_live( $files );
			return true;
		}
		$this->address();
		return false;
	}

	private function upload( array $files ): void {
		$pub      = &$this->state['pub'];
		$boundary = 'static-push-' . bin2hex( random_bytes( 12 ) );
		$body     = '';
		$count    = 0;
		foreach ( $pub['todo'] as $hash ) {
			$name = $pub['by_hash'][ $hash ] ?? '';
			if ( ! isset( $files[ $name ] ) ) {
				throw new \RuntimeException( 'Cloudflare asked for a file that is not in this build. Publish again.' );
			}
			if ( $count && strlen( $body ) + 1.4 * filesize( $files[ $name ] ) > self::CHUNK ) {
				break;
			}
			$type  = self::TYPES[ Urls::extension( $name ) ] ?? 'application/octet-stream';
			$body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$hash\"; filename=\"$hash\"\r\nContent-Type: $type\r\n\r\n" . base64_encode( file_get_contents( $files[ $name ] ) ) . "\r\n";
			++$count;
		}
		$result = self::api( 'POST', '/accounts/' . $this->state['cf_account'] . '/workers/assets/upload?base64=true', $body . "--$boundary--\r\n", "multipart/form-data; boundary=$boundary", $pub['jwt'] );
		if ( ! empty( $result['jwt'] ) ) {
			$pub['done'] = $result['jwt'];
		}
		$pub['todo'] = array_slice( $pub['todo'], $count );
	}

	private function go_live( array $files ): void {
		$pub    = &$this->state['pub'];
		$config = array(
			'html_handling'      => str_ends_with( (string) get_option( 'permalink_structure' ), '/' ) ? 'auto-trailing-slash' : 'drop-trailing-slash',
			'not_found_handling' => '404-page',
		);
		foreach ( array( '_redirects', '_headers' ) as $name ) {
			if ( isset( $files[ $name ] ) ) {
				$config[ $name ] = file_get_contents( $files[ $name ] );
			}
		}
		$metadata = array( 'compatibility_date' => '2026-09-01' );
		$modules  = array();
		if ( $this->state['form_defs'] ) {
			$worker                     = Forms::worker( $this->state );
			$modules                    = $worker['modules'];
			$config['run_worker_first'] = array( Forms::PATH );
			$metadata                  += array( 'main_module' => 'form-worker.js', 'bindings' => $worker['bindings'], 'observability' => array( 'enabled' => true ) );
		}
		$metadata['assets'] = array( 'jwt' => $pub['done'], 'config' => $config );
		$boundary           = 'static-push-' . bin2hex( random_bytes( 12 ) );
		$body               = "--$boundary\r\nContent-Disposition: form-data; name=\"metadata\"\r\nContent-Type: application/json\r\n\r\n" . wp_json_encode( $metadata ) . "\r\n";
		foreach ( $modules as $name => $code ) {
			$body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"; filename=\"$name\"\r\nContent-Type: application/javascript+module\r\n\r\n$code\r\n";
		}
		$body .= "--$boundary--\r\n";
		self::api( 'PUT', $this->worker(), $body, "multipart/form-data; boundary=$boundary" );
		$pub['live']            = true;
		Job::remember( array( $this->key() ) ); // Ours from now on: no need to ask next time.
		$this->state['message'] = 'Live on Cloudflare';
	}

	/** A new Worker gets its workers.dev address switched on. An existing one is left as it is. */
	private function address(): void {
		try {
			if ( ! empty( $this->state['pub']['new'] ) ) {
				self::api( 'POST', $this->worker() . '/subdomain', array( 'enabled' => true, 'previews_enabled' => false ) );
			}
			$on  = self::api( 'GET', $this->worker() . '/subdomain' );
			$sub = self::api( 'GET', '/accounts/' . $this->state['cf_account'] . '/workers/subdomain' );
			if ( ! empty( $on['enabled'] ) && ! empty( $sub['subdomain'] ) ) {
				$this->state['links']['workers.dev address'] = 'https://' . $this->state['cf_worker'] . '.' . $sub['subdomain'] . '.workers.dev/';
			}
		} catch ( Retry $e ) {
			throw $e;
		} catch ( \RuntimeException $e ) {
			$this->state['notes'][] = 'The site is published, but its workers.dev address could not be read or switched on: ' . $e->getMessage();
		}
		$this->state['links']['Worker on Cloudflare'] = 'https://dash.cloudflare.com/' . $this->state['cf_account'] . '/workers/services/view/' . $this->state['cf_worker'];
	}
}
