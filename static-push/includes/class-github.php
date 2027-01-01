<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

/** Publishes the built files as one commit. Files in the branch that Static Push didn't put there are left alone. */
final class GitHub {
	const API  = 'https://api.github.com';
	const LIST = '.static-push.json';
	const TEXT = array( 'html', 'css', 'js', 'mjs', 'svg', 'xml', 'xsl', 'txt', 'json', 'map', '' );

	public function __construct( private array &$state ) {}

	public static function api( string $method, string $path, ?array $body = null ): array {
		$response = wp_remote_request(
			self::API . $path,
			array(
				'method'      => $method,
				'timeout'     => 120,
				'redirection' => 0,
				'user-agent'  => 'static-push',
				'headers'     => array( 'Authorization' => 'Bearer ' . Settings::token( 'github' ), 'Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28', 'Content-Type' => 'application/json' ),
				'body'        => null === $body ? null : wp_json_encode( $body, JSON_UNESCAPED_SLASHES ),
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new Retry( 'Could not reach GitHub: ' . $response->get_error_message(), 5 );
		}
		$code  = (int) wp_remote_retrieve_response_code( $response );
		$data  = json_decode( wp_remote_retrieve_body( $response ), true );
		$after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
		$why   = (string) ( $data['message'] ?? '' );
		if ( 403 === $code && '0' === (string) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' ) ) {
			$after = max( 60, (int) wp_remote_retrieve_header( $response, 'x-ratelimit-reset' ) - time() );
		}
		if ( 429 === $code || $code >= 500 || ( 403 === $code && ( $after || stripos( $why, 'rate limit' ) !== false ) ) ) {
			throw new Retry( 'GitHub asked us to slow down', $after ? $after : ( $code >= 500 ? 10 : 60 ) );
		}
		if ( $code >= 300 ) {
			$hint = in_array( $code, array( 401, 403, 404 ), true ) ? ' Check the repository name, and that the token may read and write "Contents" in it.' : '';
			throw new \RuntimeException( 'GitHub said no: ' . ( $why ? $why : "error $code" ) . '.' . $hint, $code );
		}
		return (array) $data;
	}

	private function repo(): string {
		return '/repos/' . $this->state['gh_repo'];
	}

	/** Reads the branch: its commit, its tree and what we put there last time. */
	private function read_branch(): void {
		$pub = &$this->state['pub'];
		self::api( 'GET', $this->repo() );
		$pub['head'] = '';
		$pub['tree'] = '';
		$pub['had']  = array();
		$pub['ours'] = null;
		try {
			$pub['head'] = self::api( 'GET', $this->repo() . '/git/ref/heads/' . Urls::encode( $this->state['gh_branch'] ) )['object']['sha'];
		} catch ( \RuntimeException $e ) {
			if ( 409 === $e->getCode() ) {
				$pub['empty'] = true; // A repository without any commit.
			} elseif ( 404 !== $e->getCode() ) {
				throw $e;
			}
			return;
		}
		$pub['tree'] = self::api( 'GET', $this->repo() . '/git/commits/' . $pub['head'] )['tree']['sha'];
		$tree        = self::api( 'GET', $this->repo() . '/git/trees/' . $pub['tree'] . '?recursive=1' );
		if ( ! empty( $tree['truncated'] ) ) {
			throw new \RuntimeException( 'This branch has too many files for GitHub to list. Use a branch or repository only for the static site.' );
		}
		foreach ( $tree['tree'] as $entry ) {
			if ( 'blob' === $entry['type'] ) {
				$pub['had'][ $entry['path'] ] = $entry['sha'];
			}
		}
		if ( isset( $pub['had'][ self::LIST ] ) ) {
			$blob        = self::api( 'GET', $this->repo() . '/git/blobs/' . $pub['had'][ self::LIST ] );
			$pub['ours'] = (array) ( json_decode( base64_decode( $blob['content'] ), true )['files'] ?? array() );
		}
	}

	public function warnings(): array {
		$this->read_branch();
		$pub = $this->state['pub'];
		if ( null !== $pub['ours'] || ! $pub['had'] ) {
			return array();
		}
		return array( 'github:' . $this->state['gh_repo'] . '#' . $this->state['gh_branch'] => 'The branch "' . $this->state['gh_branch'] . '" in ' . $this->state['gh_repo'] . ' already has ' . count( $pub['had'] ) . ' file(s). Files with the same name will be overwritten, the rest stay.' );
	}

	/** What the branch should hold: the site plus two small files of our own. */
	private function files(): array {
		$files = Crawler::files();
		$list  = array_merge( array_keys( $files ), array( '.nojekyll', self::LIST ) );
		sort( $list );
		$dir = Settings::dir();
		file_put_contents( $dir . '/nojekyll', '' ); // GitHub Pages: serve files as they are.
		file_put_contents( $dir . '/list.json', wp_json_encode( array( 'about' => 'Files published by Static Push. Only these are removed when they disappear from the site.', 'files' => $list ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
		return $files + array( '.nojekyll' => $dir . '/nojekyll', self::LIST => $dir . '/list.json' );
	}

	public function step(): bool {
		$pub   = &$this->state['pub'];
		$files = $this->files();
		if ( ! isset( $pub['todo'] ) ) {
			if ( ! empty( $pub['empty'] ) ) { // Only this endpoint can make the first commit.
				self::api( 'PUT', $this->repo() . '/contents/.nojekyll', array( 'message' => 'Start of the static site', 'content' => '', 'branch' => $this->state['gh_branch'] ) );
				unset( $pub['empty'] );
				$this->read_branch();
			}
			$pub['todo'] = array();
			foreach ( $files as $name => $file ) {
				$body = file_get_contents( $file );
				if ( sha1( 'blob ' . strlen( $body ) . "\0" . $body ) !== ( $pub['had'][ $name ] ?? '' ) ) {
					$pub['todo'][] = $name;
				}
			}
			$pub['gone']  = array_values( array_diff( array_intersect( (array) $pub['ours'], array_keys( $pub['had'] ) ), array_keys( $files ) ) );
			$pub['total'] = count( $pub['todo'] );
			if ( ! $pub['todo'] && ! $pub['gone'] ) {
				$this->state['notes'][] = 'GitHub already had exactly these files, so no commit was made.';
				$this->links( $pub['head'] );
				return false;
			}
			return true;
		}
		if ( $pub['todo'] ) {
			$this->send( $files );
			$this->state['message'] = 'Sent ' . ( $pub['total'] - count( $pub['todo'] ) ) . ' of ' . $pub['total'] . ' changed files to GitHub';
			return true;
		}
		if ( $pub['gone'] ) {
			$pub['tree'] = $this->tree( array_map( static fn( $name ) => array( 'path' => $name, 'mode' => '100644', 'type' => 'blob', 'sha' => null ), $pub['gone'] ) );
			$pub['gone'] = array();
			return true;
		}
		$commit = self::api( 'POST', $this->repo() . '/git/commits', array( 'message' => 'Publish ' . $this->state['pages'] . ' pages with Static Push', 'tree' => $pub['tree'], 'parents' => $pub['head'] ? array( $pub['head'] ) : array() ) )['sha'];
		if ( $pub['head'] ) {
			self::api( 'PATCH', $this->repo() . '/git/refs/heads/' . Urls::encode( $this->state['gh_branch'] ), array( 'sha' => $commit, 'force' => false ) );
		} else {
			self::api( 'POST', $this->repo() . '/git/refs', array( 'ref' => 'refs/heads/' . $this->state['gh_branch'], 'sha' => $commit ) );
		}
		$this->links( $commit );
		return false;
	}

	/** Text goes along in the file list itself; other files one by one. Stops at about 4 MB or 10 binaries. */
	private function send( array $files ): void {
		$pub     = &$this->state['pub'];
		$entries = array();
		$bytes   = 0;
		$blobs   = 0;
		foreach ( $pub['todo'] as $name ) {
			$body = file_get_contents( $files[ $name ] );
			if ( $entries && ( $bytes + strlen( $body ) > 4 * MB_IN_BYTES || $blobs >= 10 ) ) {
				break;
			}
			$bytes += strlen( $body );
			$entry  = array( 'path' => $name, 'mode' => '100644', 'type' => 'blob' );
			if ( strlen( $body ) < MB_IN_BYTES && in_array( Urls::extension( $name ), self::TEXT, true ) && preg_match( '//u', $body ) && ! str_contains( $body, "\0" ) ) {
				$entry['content'] = $body;
			} else {
				if ( ! isset( $pub['sent'][ $name ] ) ) { // Kept, so a pause doesn't send them again.
					$pub['sent'][ $name ] = self::api( 'POST', $this->repo() . '/git/blobs', array( 'content' => base64_encode( $body ), 'encoding' => 'base64' ) )['sha'];
					++$blobs;
				}
				$entry['sha'] = $pub['sent'][ $name ];
			}
			$entries[] = $entry;
		}
		$pub['tree'] = $this->tree( $entries );
		$pub['todo'] = array_slice( $pub['todo'], count( $entries ) );
	}

	private function tree( array $entries ): string {
		$body = array( 'tree' => $entries );
		if ( $this->state['pub']['tree'] ) {
			$body['base_tree'] = $this->state['pub']['tree'];
		}
		return self::api( 'POST', $this->repo() . '/git/trees', $body )['sha'];
	}

	private function links( string $commit ): void {
		$this->state['links']['Commit on GitHub'] = 'https://github.com/' . $this->state['gh_repo'] . '/commit/' . $commit;
	}
}
