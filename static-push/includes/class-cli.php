<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

/** Publishes a static copy of this site. */
final class CLI {
	/**
	 * Builds the site and publishes it.
	 *
	 * ## OPTIONS
	 *
	 * <destination>
	 * : cloudflare, github or zip.
	 *
	 * [--yes]
	 * : Answer yes to questions, such as replacing an existing Worker.
	 */
	public function publish( array $args, array $flags ): void {
		try {
			$state = Job::start( $args[0] );
			$said  = '';
			while ( Job::active( $state ) ) {
				if ( 'ask' === $state['stage'] ) {
					foreach ( $state['questions'] as $question ) {
						\WP_CLI::warning( $question );
					}
					if ( empty( $flags['yes'] ) ) {
						Job::cancel();
						\WP_CLI::error( 'Nothing was published. Run again with --yes to go ahead.' );
					}
					$state = Job::accept();
				}
				if ( $state['wait_until'] > time() ) {
					sleep( 1 );
				}
				$state = Job::step( 2 );
				if ( $said !== $state['message'] ) {
					$said = $state['message'];
					\WP_CLI::log( $said );
				}
			}
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		foreach ( Job::remarks( $state ) as $remark ) {
			\WP_CLI::log( '- ' . $remark );
		}
		if ( 'done' !== $state['stage'] ) {
			\WP_CLI::error( $state['error'] ? $state['error'] : $state['message'] );
		}
		foreach ( $state['links'] as $label => $url ) {
			\WP_CLI::log( "$label: $url" );
		}
		if ( 'zip' === $state['destination'] ) {
			\WP_CLI::log( 'File: ' . Zip::file() );
		}
		\WP_CLI::success( $state['pages'] . ' pages, ' . $state['files'] . ' files, ' . ( $state['finished'] - $state['started'] ) . ' seconds.' );
	}
}
