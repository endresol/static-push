<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

/** A service asked us to wait, or didn't answer. The job tries again after the pause. */
final class Retry extends \RuntimeException {
	public function __construct( string $message, public int $seconds ) {
		parent::__construct( $message );
	}
}

/**
 * One publish run: crawl, ask (only when something needs a yes), publish, done.
 * Runs in short steps, called by the open admin page or by WP-CLI.
 */
final class Job {
	const OPTION  = 'static_push_job';
	const RETRIES = 6;
	const LABELS  = array( 'cloudflare' => 'Cloudflare', 'github' => 'GitHub', 'zip' => 'Zip' );

	public static function get(): array {
		return (array) get_option( self::OPTION, array() );
	}

	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	public static function active( array $state ): bool {
		return in_array( $state['stage'] ?? '', array( 'crawl', 'check', 'ask', 'publish' ), true );
	}

	/** Runs $work while no other request touches the job. MySQL frees the lock even if PHP dies. */
	private static function locked( callable $work ) {
		global $wpdb;
		$name = 'static_push_' . md5( DB_NAME . $wpdb->prefix );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 60)', $name ) ) ) {
			throw new \RuntimeException( 'Another publish is busy. Wait a moment and try again.' );
		}
		try {
			wp_cache_delete( self::OPTION, 'options' );
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	public static function start( string $destination ): array {
		return self::locked(
			static function () use ( $destination ) {
				if ( ! Settings::ready( $destination ) ) {
					throw new \RuntimeException( 'Set up ' . ( self::LABELS[ $destination ] ?? 'a destination' ) . ' first.' );
				}
				$settings = Settings::all();
				if ( 'cloudflare' === $destination && '' === $settings['address'] ) {
					throw new \RuntimeException( 'Fill in the site address first. It goes into the sitemap and into links when pages are shared.' );
				}
				if ( self::active( self::get() ) ) {
					throw new \RuntimeException( 'A publish is already running. Cancel it first.' );
				}
				$state = array(
					'id'          => bin2hex( random_bytes( 8 ) ),
					'destination' => $destination,
					'stage'       => 'crawl',
					'started'     => time(),
					'fingerprint' => Changes::fingerprint(), // From before the crawl: later edits still count as changes.
					'message'     => 'Listing the pages',
					'max_file'    => array( 'cloudflare' => 25, 'github' => 50, 'zip' => 1024 )[ $destination ] * MB_IN_BYTES,
					'pages'       => 0,
					'retries'     => 0,
					'wait_until'  => 0,
					'error'       => '',
				) + array_intersect_key( $settings, array_flip( array( 'address', 'cf_account', 'cf_worker', 'forms_to', 'forms_from', 'gh_repo', 'gh_branch' ) ) )
				+ array_fill_keys( array( 'queue', 'seen', 'redirects', 'headers', 'forms', 'form_defs', 'broken', 'failed', 'protected', 'too_large', 'leftover', 'questions', 'pub', 'links', 'notes' ), array() );
				( new Crawler( $state ) )->start();
				self::save( $state );
				return $state;
			}
		);
	}

	/** Works for about $seconds, then returns where things stand. */
	public static function step( int $seconds = 8 ): array {
		return self::locked(
			static function () use ( $seconds ) {
				$state    = self::get();
				$deadline = microtime( true ) + $seconds;
				if ( function_exists( 'set_time_limit' ) ) {
					set_time_limit( 300 );
				}
				wp_raise_memory_limit( 'admin' );
				try {
					while ( in_array( $state['stage'] ?? '', array( 'crawl', 'check', 'publish' ), true ) && $state['wait_until'] <= time() && microtime( true ) < $deadline ) {
						self::advance( $state );
						$state['retries'] = 0;
					}
				} catch ( Retry $e ) {
					if ( ++$state['retries'] > self::RETRIES ) {
						self::fail( $state, $e->getMessage() . '. Gave up after ' . self::RETRIES . ' tries.' );
					} else {
						$state['wait_until'] = time() + $e->seconds;
						$state['message']    = $e->getMessage() . '. Trying again at ' . wp_date( 'H:i:s', $state['wait_until'] );
					}
				} catch ( \Throwable $e ) {
					self::fail( $state, $e->getMessage() );
				}
				self::save( $state );
				return $state;
			}
		);
	}

	private static function fail( array &$state, string $why ): void {
		$state['stage']   = 'failed';
		$state['error']   = $why;
		$state['message'] = 'Stopped';
		self::slim( $state );
	}

	/** Working data is only needed while the job runs. */
	private static function slim( array &$state ): void {
		$state['queue'] = array();
		$state['seen']  = array();
		$state['pub']   = array();
	}

	private static function publisher( array &$state ) {
		return match ( $state['destination'] ) {
			'cloudflare' => new Cloudflare( $state ),
			'github'     => new GitHub( $state ),
			'zip'        => new Zip( $state ),
		};
	}

	private static function advance( array &$state ): void {
		if ( 'crawl' === $state['stage'] ) {
			$crawler = new Crawler( $state );
			if ( $crawler->step() ) {
				$state['message'] = 'Saved ' . $state['pages'] . ' pages, ' . count( $state['queue'] ) . ' addresses to go';
				return;
			}
			$crawler->finish();
			$state['stage']   = 'check';
			$state['message'] = 'Checking';
			return;
		}
		if ( 'check' === $state['stage'] ) {
			$questions = self::publisher( $state )->warnings();
			if ( $state['forms'] ) {
				ksort( $state['forms'] );
				$pages = array_keys( $state['forms'] );
				$questions[ 'forms:' . $state['destination'] . implode( ' ', $pages ) ] = 'Forms on these pages will not work on the static copy: ' . implode( ', ', array_slice( $pages, 0, 10 ) ) . ( count( $pages ) > 10 ? ' and ' . ( count( $pages ) - 10 ) . ' more' : '' ) . '. ' . ( 'cloudflare' === $state['destination'] ? 'Fill in Forms on this page, and mark the form with the attribute data-static-form.' : 'Only the copy on Cloudflare can send forms.' );
			}
			$state['questions'] = array_diff_key( $questions, array_flip( (array) get_option( 'static_push_accepted', array() ) ) );
			$state['stage']     = $state['questions'] ? 'ask' : 'publish';
			$state['message']   = $state['questions'] ? 'Waiting for you' : 'Publishing';
			return;
		}
		if ( self::publisher( $state )->step() ) {
			return;
		}
		$state['files']    = count( Crawler::files() );
		$state['stage']    = 'done';
		$state['finished'] = time();
		$state['message']  = 'zip' === $state['destination'] ? 'The zip is ready' : 'Published';
		if ( 'zip' !== $state['destination'] && '' !== $state['address'] ) {
			$state['links'] = array( 'Your domain (once connected to this Worker or repository)' => $state['address'] . '/' ) + $state['links'];
		}
		self::slim( $state );
		$last                          = (array) get_option( 'static_push_last', array() );
		$last[ $state['destination'] ] = array_intersect_key( $state, array_flip( array( 'finished', 'pages', 'files', 'fingerprint' ) ) );
		update_option( 'static_push_last', $last, false );
	}

	public static function remember( array $keys ): void {
		update_option( 'static_push_accepted', array_values( array_unique( array_merge( (array) get_option( 'static_push_accepted', array() ), $keys ) ) ), false );
	}

	/** Yes to the questions. They are not asked again for the same Worker, branch or pages. */
	public static function accept(): array {
		return self::locked(
			static function () {
				$state = self::get();
				if ( 'ask' === ( $state['stage'] ?? '' ) ) {
					self::remember( array_keys( $state['questions'] ) );
					$state['stage']   = 'publish';
					$state['message'] = 'Publishing';
					self::save( $state );
				}
				return $state;
			}
		);
	}

	public static function cancel(): array {
		return self::locked(
			static function () {
				$state = self::get();
				if ( self::active( $state ) ) {
					$live             = ! empty( $state['pub']['live'] );
					$state['stage']   = 'cancelled';
					$state['message'] = $live ? 'Cancelled, but the new version was already live' : 'Cancelled. Nothing was published';
					self::slim( $state );
					self::save( $state );
				}
				return $state;
			}
		);
	}

	/** Things worth knowing afterwards, as plain sentences. */
	public static function remarks( array $state ): array {
		$list = static fn( array $paths ) => implode( ', ', array_slice( $paths, 0, 8 ) ) . ( count( $paths ) > 8 ? ' and ' . ( count( $paths ) - 8 ) . ' more' : '' );
		$out  = $state['notes'] ?? array();
		if ( ! empty( $state['broken'] ) ) {
			$rows = array();
			foreach ( $state['broken'] as $path => $from ) {
				$rows[] = "$path (on $from)";
			}
			$out[] = 'Links or files that lead nowhere: ' . $list( $rows );
		}
		if ( ! empty( $state['protected'] ) ) {
			$out[] = 'Left out because they have a password: ' . $list( $state['protected'] );
		}
		if ( ! empty( $state['too_large'] ) ) {
			$out[] = 'Left out because the file is over ' . size_format( $state['max_file'] ) . ': ' . $list( $state['too_large'] );
		}
		if ( ! empty( $state['leftover'] ) ) {
			$out[] = 'Still mention the WordPress address: ' . $list( $state['leftover'] );
		}
		if ( ! empty( $state['form_defs'] ) ) {
			$out[] = 'Forms that are emailed to ' . $state['forms_to'] . ': ' . $list( array_map( static fn( $f ) => $f['name'] . ' (' . $f['page'] . ')', array_values( $state['form_defs'] ) ) );
		}
		if ( ! empty( $state['forms'] ) ) {
			$out[] = 'Forms that do not work on the copy: ' . $list( array_keys( $state['forms'] ) );
		}
		if ( 'done' === ( $state['stage'] ?? '' ) && Settings::all()['hidden'] ) {
			$out[] = 'The copy asks search engines to stay away. Untick that under the site address when the site should be found.';
		}
		return $out;
	}

	/** What the browser gets to see. */
	public static function view( array $state ): array {
		if ( ! $state ) {
			return array( 'stage' => 'none' );
		}
		$total   = count( $state['seen'] );
		$percent = match ( $state['stage'] ) {
			'crawl'   => $total ? (int) ( 50 * ( $total - count( $state['queue'] ) ) / $total ) : 0,
			'publish' => 55 + ( empty( $state['pub']['total'] ) ? 0 : (int) ( 40 * ( 1 - count( $state['pub']['todo'] ) / $state['pub']['total'] ) ) ),
			'done'    => 100,
			default   => 50,
		};
		return array(
			'stage'       => $state['stage'],
			'destination' => $state['destination'],
			'message'     => $state['message'],
			'error'       => $state['error'],
			'percent'     => $percent,
			'wait'        => max( 0, $state['wait_until'] - time() ),
			'questions'   => array_values( $state['questions'] ),
			'pages'       => $state['pages'],
			'files'       => $state['files'] ?? 0,
			'seconds'     => ( $state['finished'] ?? time() ) - $state['started'],
			'links'       => $state['links'],
			'remarks'     => in_array( $state['stage'], array( 'done', 'failed' ), true ) ? self::remarks( $state ) : array(),
		);
	}
}
