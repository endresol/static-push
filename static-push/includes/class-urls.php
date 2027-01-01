<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

/** Finds this site's own addresses in text, and swaps them for the published address. */
final class Urls {
	/** Safe to copy straight from disk: public by nature. */
	const DISK = array( 'css', 'js', 'mjs', 'map', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp4', 'm4v', 'mov', 'webm', 'ogv', 'mp3', 'm4a', 'ogg', 'wav', 'vtt' );
	/** Fetched over HTTP, so a file the web server protects stays protected. */
	const HTTP = array( 'pdf', 'zip', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'csv', 'json', 'xml', 'xsl', 'txt', 'vcf', 'ics', 'gpx', 'kml', 'epub', 'webmanifest', 'wasm', 'lottie', 'glb' );

	private string $host;
	private string $base;

	/** @param string $home Address WordPress runs on. @param string $target Published address, or '' for addresses without a domain. */
	public function __construct( private string $home, private string $target ) {
		$parts      = wp_parse_url( $home );
		$this->host = $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$this->base = rtrim( $parts['path'] ?? '', '/' );
	}

	public static function extension( string $path ): string {
		return strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
	}

	public static function is_asset( string $path ): bool {
		return in_array( self::extension( $path ), array_merge( self::DISK, self::HTTP ), true );
	}

	public static function encode( string $path ): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/** Regex for "this site's address" with the given way of writing a slash. */
	private function own( string $slash, string $scheme ): string {
		$s = preg_quote( $slash, '#' );
		return "(?:$scheme)$s$s" . preg_quote( $this->host, '#' ) . '(?![\w-]|\.\w|:\d)' . preg_quote( str_replace( '/', $slash, $this->base ), '#' );
	}

	/** Turns a reference found on a page into a decoded path on this site, or null when it leads elsewhere. */
	public function resolve( string $ref, string $from = '/' ): ?string {
		$ref = trim( $ref );
		if ( '' === $ref || '#' === $ref[0] || '?' === $ref[0] ) {
			return null;
		}
		if ( preg_match( '#^(?:https?:)?//#i', $ref ) ) {
			if ( ! preg_match( '#^' . $this->own( '/', '(?:https?:)?' ) . '(?=[/?\#]|$)#i', $ref, $m ) ) {
				return null;
			}
			$ref = '/' . ltrim( substr( $ref, strlen( $m[0] ) ), '/' );
		} elseif ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $ref ) ) {
			return null;
		} elseif ( '/' === $ref[0] ) {
			if ( '' !== $this->base ) {
				if ( ! str_starts_with( $ref, $this->base . '/' ) ) {
					return null;
				}
				$ref = substr( $ref, strlen( $this->base ) );
			}
		} else {
			$ref = substr( $from, 0, strrpos( $from, '/' ) + 1 ) . $ref;
		}
		$path = rawurldecode( preg_replace( '/[?#].*$/s', '', $ref ) );
		if ( preg_match( '/[\x00-\x1f\\\\<>"{}]/', $path ) || ! preg_match( '//u', $path ) ) {
			return null;
		}
		$out = array();
		foreach ( explode( '/', $path ) as $part ) {
			if ( '..' === $part ) {
				array_pop( $out );
			} elseif ( '.' !== $part && '' !== $part ) {
				$out[] = $part;
			}
		}
		return '/' . implode( '/', $out ) . ( $out && str_ends_with( $path, '/' ) ? '/' : '' );
	}

	/** Everything a piece of text points at on this site: array( path => 'page' | 'asset' ). */
	public function references( string $text, string $kind, string $from ): array {
		$pages = array();
		$files = array();
		if ( 'html' === $kind ) {
			$tags = new \WP_HTML_Tag_Processor( $text );
			while ( $tags->next_tag() ) {
				$tag = $tags->get_tag();
				foreach ( array( 'href', 'src', 'poster', 'data-src', 'data-href', 'data-bg', 'content', 'data' ) as $name ) {
					$value = $tags->get_attribute( $name );
					if ( ! is_string( $value ) || ( 'content' === $name && ! preg_match( '#^(?:https?:)?/#', $value ) ) ) {
						continue;
					}
					$files[] = $value;
					if ( 'href' === $name && in_array( $tag, array( 'A', 'AREA' ), true )
						|| 'src' === $name && 'IFRAME' === $tag
						|| 'href' === $name && 'LINK' === $tag && preg_match( '/^(?:next|prev|alternate|canonical)$/i', (string) $tags->get_attribute( 'rel' ) ) ) {
						$pages[] = $value;
					}
				}
				foreach ( array( 'srcset', 'data-srcset', 'imagesrcset' ) as $name ) {
					$value = $tags->get_attribute( $name );
					if ( is_string( $value ) && preg_match_all( '/(\S+?)(?:\s+[\d.]+[wxh])?\s*(?:,\s|,$|$)/', $value, $m ) ) {
						$files = array_merge( $files, $m[1] );
					}
				}
			}
		}
		if ( 'html' === $kind || 'css' === $kind ) {
			preg_match_all( '#url\(\s*(?:"([^"]*)"|\'([^\']*)\'|&quot;(.*?)&quot;|([^)\s"\']*))\s*\)#i', $text, $m, PREG_SET_ORDER );
			foreach ( $m as $hit ) {
				$files[] = html_entity_decode( end( $hit ), ENT_QUOTES | ENT_HTML5 );
			}
		}
		if ( 'css' === $kind && preg_match_all( '#@import\s+["\']([^"\']+)#i', $text, $m ) ) {
			$files = array_merge( $files, $m[1] );
		}
		if ( 'js' === $kind && preg_match_all( '#(?:\bfrom|\bimport)\s*\(?\s*["\'](\.{1,2}/[^"\']+)#', $text, $m ) ) {
			$files = array_merge( $files, $m[1] );
		}
		if ( 'xml' === $kind ) {
			preg_match_all( '#<(?:\w+:)?loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+)|<\?xml-stylesheet[^>]*href="([^"]+)#i', $text, $m, PREG_SET_ORDER );
			foreach ( $m as $hit ) {
				$pages[] = $files[] = html_entity_decode( end( $hit ), ENT_QUOTES | ENT_XML1 );
			}
		}
		// Full addresses anywhere else, such as in settings a script reads.
		foreach ( array( '/', '\/' ) as $slash ) {
			preg_match_all( '#(?<!sourceURL=)(?<!sourceURL=http:)(?<!sourceURL=https:)' . $this->own( $slash, '(?:https?:)?' ) . '(?:[^\s"\'<>()\\\\]|\\\\/)+#i', $text, $m );
			foreach ( $m[0] as $hit ) {
				$hit     = html_entity_decode( str_replace( '\/', '/', $hit ), ENT_QUOTES | ENT_HTML5 );
				$files[] = rtrim( preg_split( '/["\'\s<>]/', $hit )[0], ',;' );
			}
		}
		$found = array();
		foreach ( array_unique( $files ) as $ref ) {
			$path = $this->resolve( $ref, $from );
			if ( null !== $path && self::is_asset( $path ) ) {
				$found[ $path ] = 'asset';
			}
		}
		foreach ( array_unique( $pages ) as $ref ) {
			$path = $this->resolve( $ref, $from );
			if ( null !== $path && ! isset( $found[ $path ] ) && ! self::wordpress_only( $path ) ) {
				$found[ $path ] = 'page';
			}
		}
		return $found;
	}

	/** Addresses that only mean something while WordPress answers. */
	public static function wordpress_only( string $path ): bool {
		return (bool) preg_match( '#^/(?:wp-admin|wp-json|wp-login\.php|wp-signup\.php|xmlrpc\.php)(?:/|$)|\.php$|(?:^|/)(?:feed|embed|trackback)(?:/|$)#i', $path );
	}

	/** Swaps this site's address for the published one, however it is written. */
	public function swap( string $text ): string {
		foreach ( array(
			array( '/', '(?:https?:)?' ),
			array( '\/', '(?:https?:)?' ),
			array( '%2F', 'https?%3A' ),
		) as list( $slash, $scheme ) ) {
			if ( '%2F' === $slash && '' === $this->target ) {
				continue; // Share links need a full address; the leftover count reports them.
			}
			$target = '%2F' === $slash ? rawurlencode( $this->target ) : str_replace( '/', $slash, $this->target );
			$text   = preg_replace_callback(
				'#' . $this->own( $slash, $scheme ) . '(' . preg_quote( $slash, '#' ) . ')?#i',
				static fn( $m ) => $target . ( isset( $m[1] ) || '' === $target ? $slash : '' ),
				$text
			) ?? $text;
		}
		return $text;
	}

	/** Root-relative addresses need a prefix when a folder is added or dropped (example.com/blog, user.github.io/repo). */
	public function move_root( string $text, string $kind ): string {
		$to = rtrim( (string) wp_parse_url( $this->target, PHP_URL_PATH ), '/' );
		if ( $to === $this->base ) {
			return $text;
		}
		$from = preg_quote( $this->base, '#' );
		if ( 'html' === $kind ) {
			$text = preg_replace( '#(\s(?:href|src|action|poster|data-src)\s*=\s*["\'])' . $from . '/(?!/)#i', '${1}' . $to . '/', $text );
			$text = preg_replace_callback(
				'#\s(?:srcset|imagesrcset|data-srcset)\s*=\s*"[^"]*"#i',
				static fn( $m ) => preg_replace( '#(["\s,])' . $from . '/(?!/)#', '${1}' . $to . '/', $m[0] ),
				$text
			);
		}
		if ( 'html' === $kind || 'css' === $kind ) {
			$text = preg_replace( '#(url\(\s*(?:["\']|&quot;)?)' . $from . '/(?!/)#i', '${1}' . $to . '/', $text );
		}
		return $text;
	}

	public function count_left( string $text ): int {
		return substr_count( strtolower( $text ), strtolower( $this->host ) );
	}
}
