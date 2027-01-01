<?php
namespace NormadicStudio\StaticPush;

use WpOrg\Requests\Requests;

defined( 'ABSPATH' ) || exit;

/**
 * Visits the site the way a stranger would and saves what it gets. Nothing a logged-out visitor
 * can't see ends up in the copy. Works on the job's state array, a few addresses at a time.
 */
final class Crawler {
	const PARALLEL  = 6;
	const TRIES     = 3;
	const MAX_ITEMS = 50000;

	private Urls $urls;
	private string $home;

	public function __construct( private array &$state ) {
		$this->home = untrailingslashit( home_url() );
		$this->urls = new Urls( $this->home, $state['address'] );
	}

	public static function files_dir(): string {
		return Settings::dir() . '/files';
	}

	/** Empties the last build and lists where to start. */
	public function start(): void {
		if ( ! get_option( 'permalink_structure' ) ) {
			throw new \RuntimeException( 'Permalinks are set to "Plain". Choose another structure under Settings, Permalinks first.' );
		}
		self::clean();
		if ( Forms::on( $this->state ) ) { // Our own file, not one WordPress can answer.
			$this->state['seen'][ Forms::SCRIPT ] = 1;
			$this->write( Forms::SCRIPT, null, dirname( __DIR__ ) . '/assets/form.js' );
		}
		$this->add( '/', 'page', '' );
		$this->add( '/static-push-not-found/', '404', '' );
		if ( '' !== $this->state['address'] ) { // Sitemaps are only valid with full addresses.
			$this->add( '/robots.txt', 'raw', '' );
		}
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name || ! is_post_type_viewable( $type ) ) {
				continue;
			}
			if ( $type->has_archive ) {
				$this->add_url( get_post_type_archive_link( $type->name ) );
			}
			$ids = get_posts( array( 'post_type' => $type->name, 'post_status' => 'publish', 'has_password' => false, 'numberposts' => -1, 'fields' => 'ids', 'suppress_filters' => true ) );
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				_prime_post_caches( $chunk );
				foreach ( $chunk as $id ) {
					$this->add_url( get_permalink( $id ) );
				}
			}
		}
		foreach ( get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
			if ( ! is_taxonomy_viewable( $taxonomy ) || 'post_format' === $taxonomy ) {
				continue;
			}
			$terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => true ) );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$this->add_url( get_term_link( $term ) );
			}
		}
		foreach ( (array) apply_filters( 'static_push_extra_urls', array() ) as $url ) {
			$this->add_url( $url );
		}
		$this->old_addresses();
	}

	public static function clean(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$fs = new \WP_Filesystem_Direct( null );
		$fs->delete( self::files_dir(), true );
		$fs->delete( Zip::file() );
		wp_mkdir_p( self::files_dir() );
	}

	private function add_url( $url ): void {
		$path = is_string( $url ) && ! str_contains( $url, '?' ) ? $this->urls->resolve( $url ) : null;
		if ( null !== $path ) {
			$this->add( $path, 'page', '' );
		}
	}

	private function add( string $path, string $kind, string $from ): void {
		if ( isset( $this->state['seen'][ $path ] ) ) {
			return;
		}
		if ( count( $this->state['seen'] ) >= self::MAX_ITEMS ) {
			throw new \RuntimeException( 'Stopped at ' . self::MAX_ITEMS . ' addresses. Something on the site, such as a calendar, probably makes endless links.' );
		}
		$this->state['seen'][ $path ] = 1;
		$this->state['queue'][]       = array( $path, $kind, $from, 0 );
	}

	/** Posts whose slug was changed: the old address leads to the new one. */
	private function old_addresses(): void {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT m.post_id, m.meta_value FROM $wpdb->postmeta m JOIN $wpdb->posts p ON p.ID = m.post_id WHERE m.meta_key = '_wp_old_slug' AND m.meta_value <> '' AND p.post_status = 'publish'" );
		foreach ( $rows as $row ) {
			$new = $this->urls->resolve( (string) get_permalink( (int) $row->post_id ) );
			if ( $new && preg_match( '#^(.*/)[^/]+(/?)$#', $new, $m ) ) {
				$this->state['redirects'][ $m[1] . urldecode( $row->meta_value ) . $m[2] ] = array( Urls::encode( $new ), 301 );
			}
		}
	}

	/** Handles the next few addresses. Returns false when there is nothing left. */
	public function step(): bool {
		$batch = array();
		while ( $this->state['queue'] && count( $batch ) < self::PARALLEL ) {
			$item = array_shift( $this->state['queue'] );
			$file = 'asset' === $item[1] ? $this->on_disk( $item[0] ) : null;
			if ( ! $file ) {
				$batch[] = $item;
			} elseif ( filesize( $file ) > $this->state['max_file'] ) {
				$this->state['too_large'][] = $item[0];
			} elseif ( in_array( Urls::extension( $file ), array( 'css', 'js', 'mjs' ), true ) ) {
				$this->save_text( $item[0], file_get_contents( $file ), 'css' === Urls::extension( $file ) ? 'css' : 'js' );
			} else {
				$this->write( $item[0], null, $file );
			}
		}
		if ( $batch ) {
			foreach ( $this->fetch( $batch ) as $i => $response ) {
				$this->handle( $batch[ $i ], $response );
			}
		}
		return (bool) $this->state['queue'];
	}

	private function fetch( array $items ): array {
		$requests = array();
		foreach ( $items as $i => $item ) {
			$requests[ $i ] = array(
				'url'     => $this->home . Urls::encode( $item[0] ) . '?' . FRESH_ARG . '=' . render_key() . bin2hex( random_bytes( 5 ) ),
				'headers' => array( 'Cache-Control' => 'no-cache', 'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8' ),
			);
		}
		$options = apply_filters(
			'static_push_request_options',
			array(
				'timeout'          => 45,
				'follow_redirects' => false,
				'useragent'        => 'Static Push',
				'verify'           => apply_filters( 'https_local_ssl_verify', false, $this->home ) ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : false,
			)
		);
		return Requests::request_multiple( $requests, $options );
	}

	private function handle( array $item, $response ): void {
		list( $path, $kind, $from, $tries ) = $item;
		$status = $response instanceof \WpOrg\Requests\Response ? (int) $response->status_code : 0;
		if ( 0 === $status || 429 === $status || $status >= 500 ) {
			if ( $tries + 1 < self::TRIES ) {
				$this->state['queue'][] = array( $path, $kind, $from, $tries + 1 );
				return;
			}
			$this->state['failed'][ $path ] = $status ? "error $status" : 'no answer (' . ( $response instanceof \Throwable ? $response->getMessage() : 'unknown' ) . ')';
			return;
		}
		$body = $response->body;
		$type = strtolower( (string) $response->headers['content-type'] );
		if ( '404' === $kind ) {
			if ( 404 === $status && str_contains( $type, 'html' ) ) {
				$this->save_html( $path, $body, '/404.html' );
			}
			return;
		}
		if ( $status >= 300 && $status < 400 ) {
			if ( '/' === $path ) {
				throw new \RuntimeException( 'The front page sends visitors to ' . $response->headers['location'] . '. Is a "coming soon" or login plugin active?' );
			}
			$this->redirect( $path, (string) $response->headers['location'], $status );
			return;
		}
		if ( 200 !== $status ) {
			if ( '/' === $path ) {
				throw new \RuntimeException( "The front page answered with error $status, so nothing was published." );
			}
			if ( '' !== $from ) {
				$this->state['broken'][ $path ] = $from;
			}
			return;
		}
		if ( 'page' === $kind && str_contains( $type, 'html' ) ) {
			if ( preg_match( '/<input[^>]+name=["\']post_password["\']/i', $body ) ) {
				$this->state['protected'][] = $path;
				return;
			}
			++$this->state['pages'];
			$this->save_html( $path, $body, self::file_for( $path ) );
			return;
		}
		if ( 'page' !== $kind && str_contains( $type, 'html' ) ) { // An error page in place of a file.
			if ( '' !== $from ) {
				$this->state['broken'][ $path ] = $from;
			}
			return;
		}
		if ( strlen( $body ) > $this->state['max_file'] ) {
			$this->state['too_large'][] = $path;
			return;
		}
		if ( '/robots.txt' === $path && preg_match_all( '/^\s*sitemap:\s*(\S+)/im', $body, $m ) ) {
			foreach ( $m[1] as $url ) {
				$sitemap = $this->urls->resolve( $url );
				if ( $sitemap ) {
					$this->add( $sitemap, 'raw', '' );
				}
			}
		}
		$feed = (bool) preg_match( '#(?:^|/)feed/$#', $path );
		if ( $feed ) {
			$this->state['headers'][ $path ] = $type;
		}
		$kinds = array( 'css' => 'css', 'js' => 'js', 'mjs' => 'js', 'xml' => 'xml', 'xsl' => 'text', 'txt' => 'text', 'json' => 'text', 'webmanifest' => 'text' );
		$text  = $feed ? 'feed' : ( $kinds[ Urls::extension( $path ) ] ?? '' );
		if ( $text ) {
			$this->save_text( $path, $body, $text );
		} else {
			$this->write( $path, $body );
		}
	}

	private function redirect( string $path, string $location, int $status ): void {
		$to = $this->urls->resolve( $location, $path );
		if ( null === $to ) {
			if ( preg_match( '#^https?://#i', $location ) ) {
				$this->state['redirects'][ $path ] = array( $location, $status );
			}
			return;
		}
		if ( Urls::wordpress_only( $to ) ) {
			return;
		}
		$this->add( $to, Urls::is_asset( $to ) ? 'asset' : 'page', $path );
		if ( untrailingslashit( $to ) !== untrailingslashit( $path ) ) {
			$this->state['redirects'][ $path ] = array( Urls::encode( $to ), $status );
		}
	}

	private function save_html( string $path, string $html, string $file ): void {
		// Links in <head> that only WordPress can answer.
		$html = preg_replace_callback(
			'#<link\b[^>]*>\s*#i',
			function ( array $m ) {
				$tag = new \WP_HTML_Tag_Processor( $m[0] );
				$tag->next_tag();
				$rel  = strtolower( (string) $tag->get_attribute( 'rel' ) );
				$href = (string) $tag->get_attribute( 'href' );
				if ( in_array( $rel, array( 'https://api.w.org/', 'edituri', 'shortlink', 'pingback', 'wlwmanifest' ), true ) ) {
					return '';
				}
				if ( 'alternate' === $rel ) {
					if ( '/feed/' === $this->urls->resolve( $href ) ) {
						$this->add( '/feed/', 'raw', '' );
					} elseif ( preg_match( '#oembed|rss|atom|json#i', (string) $tag->get_attribute( 'type' ) ) && null !== $this->urls->resolve( $href ) ) {
						return '';
					}
				}
				return $m[0];
			},
			$html
		) ?? $html;
		if ( Forms::on( $this->state ) ) {
			$html = Forms::connect( $html, $path, $this->state['form_defs'] );
		}
		$this->find_forms( $path, $html );
		$html = (string) apply_filters( 'static_push_html', $html, $path );
		$this->save_text( $path, $html, 'html', $file );
	}

	/** Forms that are sent to WordPress: they stop working on a static copy. */
	private function find_forms( string $path, string $html ): void {
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'form' ) ) {
			$action = (string) $tags->get_attribute( 'action' );
			$post   = 'post' === strtolower( (string) $tags->get_attribute( 'method' ) );
			$own    = '' === $action || ! preg_match( '#^(?:https?:)?//#i', $action ) || null !== $this->urls->resolve( $action );
			if ( Forms::PATH === $action ) {
				continue;
			}
			$search = 'search' === $tags->get_attribute( 'role' );
			if ( $own && ( $post || $search || $tags->get_attribute( 'data-ewkc-form' ) || null !== $tags->get_attribute( 'data-static-form' ) ) ) {
				$this->state['forms'][ $path ] = 1;
			}
		}
	}

	private function save_text( string $path, string $text, string $kind, string $file = '' ): void {
		foreach ( $this->urls->references( $text, $kind, $path ) as $found => $as ) {
			if ( 'xml' === $kind && 'asset' === $as && in_array( Urls::extension( $found ), array( 'xml', 'xsl' ), true ) ) {
				$as = 'raw';
			}
			$this->add( $found, $as, 'xml' === $kind ? '' : $path );
		}
		$text = $this->urls->move_root( $this->urls->swap( $text ), $kind );
		if ( $this->urls->count_left( $text ) ) {
			$this->state['leftover'][] = $path;
		}
		$this->write( $file ? $file : $path, $text );
	}

	/** /about/ becomes /about/index.html, /about becomes /about.html. */
	public static function file_for( string $path ): string {
		if ( str_ends_with( $path, '/' ) ) {
			return $path . 'index.html';
		}
		return in_array( Urls::extension( $path ), array( 'html', 'htm' ), true ) ? $path : $path . '.html';
	}

	private function write( string $path, ?string $body, string $copy = '' ): void {
		$path   = str_ends_with( $path, '/' ) ? $path . 'index.html' : $path;
		$target = self::files_dir() . $path;
		if ( ! wp_mkdir_p( dirname( $target ) ) || ! ( $copy ? copy( $copy, $target ) : false !== file_put_contents( $target, $body ) ) ) {
			throw new \RuntimeException( "Could not write $path. Is the disk full, or the uploads folder read-only?" );
		}
	}

	/** The file behind an address, when it is an ordinary public file inside WordPress. */
	private function on_disk( string $path ): ?string {
		if ( ! in_array( Urls::extension( $path ), Urls::DISK, true ) || str_contains( $path, '/.' ) ) {
			return null;
		}
		$places = array(
			array( content_url(), WP_CONTENT_DIR ),
			array( includes_url(), ABSPATH . WPINC ),
			array( site_url(), ABSPATH ),
		);
		foreach ( $places as list( $url, $dir ) ) {
			$prefix = $this->urls->resolve( trailingslashit( $url ) );
			$root   = realpath( $dir );
			if ( null === $prefix || false === $root || ! str_starts_with( $path, $prefix ) ) {
				continue;
			}
			$file = realpath( $root . '/' . substr( $path, strlen( $prefix ) ) );
			if ( $file && is_file( $file ) && str_starts_with( $file, $root . DIRECTORY_SEPARATOR ) ) {
				return $file;
			}
		}
		return null;
	}

	/** Writes _redirects and _headers, which Cloudflare (and Netlify) read. */
	public function finish(): void {
		if ( $this->state['failed'] ) {
			$shown = array_slice( $this->state['failed'], 0, 5, true );
			$text  = implode( ', ', array_map( static fn( $p, $why ) => "$p: $why", array_keys( $shown ), $shown ) );
			throw new \RuntimeException( count( $this->state['failed'] ) . " address(es) did not load, so nothing was published. $text" );
		}
		$dir  = self::files_dir();
		$base = rtrim( (string) wp_parse_url( $this->state['address'], PHP_URL_PATH ), '/' );
		$lines = array();
		foreach ( $this->state['redirects'] as $from => list( $to, $status ) ) {
			if ( ! file_exists( $dir . $from ) && ! file_exists( $dir . self::file_for( $from ) ) ) {
				$lines[] = $base . Urls::encode( $from ) . ' ' . ( '/' === $to[0] ? $base . $to : $to ) . ' ' . $status;
			}
		}
		if ( $lines ) {
			file_put_contents( $dir . '/_redirects', implode( "\n", $lines ) . "\n" );
		}
		$headers = '';
		if ( ! str_ends_with( (string) wp_parse_url( $this->state['address'], PHP_URL_HOST ), '.workers.dev' ) && '' !== $this->state['address'] ) {
			$headers .= "https://:worker.:sub.workers.dev/*\n  X-Robots-Tag: noindex\n";
		}
		foreach ( $this->state['headers'] as $path => $type ) {
			$headers .= "$path\n  Content-Type: $type\n";
		}
		if ( $headers ) {
			file_put_contents( $dir . '/_headers', $headers );
		}
	}

	/** All built files: array( 'path/without/leading/slash' => absolute file ). */
	public static function files(): array {
		$dir   = self::files_dir();
		$files = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file->isFile() ) {
				$files[ str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) + 1 ) ) ] = $file->getPathname();
			}
		}
		ksort( $files );
		return $files;
	}
}
