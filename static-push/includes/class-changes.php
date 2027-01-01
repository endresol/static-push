<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

/**
 * Tells whether the site has changed since it was last published, by comparing a fingerprint of everything
 * that shapes the pages with the one from the last publish. Drafts, revisions and edit locks don't count.
 */
final class Changes {
	const OPTIONS = array( 'blogname', 'blogdescription', 'site_icon', 'template', 'stylesheet', 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'permalink_structure', 'category_base', 'tag_base', 'date_format', 'time_format', 'timezone_string', 'gmt_offset', 'WPLANG', 'sticky_posts', 'active_plugins', 'sidebars_widgets', 'etch_styles', 'etch_loops', 'etch_global_stylesheets', 'etch_settings', 'automatic_css_settings' );
	const META    = array( '_edit_lock', '_edit_last', '_pingme', '_encloseme', '_wp_old_date' );
	const TYPES   = array( 'revision', 'customize_changeset', 'oembed_cache', 'user_request' );

	/** Where the button publishes to: the last place used, else the first one that is set up. */
	public static function destination(): string {
		$last  = (array) get_option( 'static_push_last', array() );
		$ready = array_values( array_filter( array( 'cloudflare', 'github' ), array( Settings::class, 'ready' ) ) );
		usort( $ready, static fn( $a, $b ) => ( $last[ $b ]['finished'] ?? 0 ) <=> ( $last[ $a ]['finished'] ?? 0 ) );
		return $ready[0] ?? '';
	}

	/** A site that was never published, or was published before 0.3.0, counts as changed. */
	public static function any( string $destination ): bool {
		$last = (array) get_option( 'static_push_last', array() );
		return ( $last[ $destination ]['fingerprint'] ?? '' ) !== self::fingerprint();
	}

	public static function fingerprint(): string {
		global $wpdb;
		$quote = static fn( array $values ) => "'" . implode( "','", array_map( 'esc_sql', $values ) ) . "'";
		// One number per table, whatever order the rows come in.
		$sum   = static fn( string $columns ) => "COUNT(*), BIT_XOR(CAST(CONV(LEFT(MD5(CONCAT_WS('|', $columns)), 16), 16, 10) AS UNSIGNED))";
		$live  = "p.post_status IN ('publish', 'inherit') AND p.post_type NOT IN (" . $quote( self::TYPES ) . ')';

		// Media folders are taxonomies too, but filing an image changes no page.
		$taxonomies = array_keys( array_filter( get_taxonomies( array(), 'objects' ), static fn( $t ) => array( 'attachment' ) !== array_values( (array) $t->object_type ) ) );
		$in         = 'tt.taxonomy IN (' . $quote( $taxonomies ) . ')';

		$names   = (array) apply_filters( 'static_push_watched_options', array_merge( self::OPTIONS, array( 'theme_mods_' . get_option( 'stylesheet' ) ) ) );
		$like    = static fn( string $start ) => "option_name LIKE '" . esc_sql( $wpdb->esc_like( $start ) ) . "%'";
		$queries = array(
			'SELECT ' . $sum( "p.ID, p.post_type, p.post_title, p.post_content, p.post_excerpt, p.post_name, p.post_password, p.post_parent, p.menu_order, p.post_author, p.post_date, p.comment_count" ) . " FROM $wpdb->posts p WHERE $live",
			'SELECT ' . $sum( 'm.post_id, m.meta_key, m.meta_value' ) . " FROM $wpdb->postmeta m JOIN $wpdb->posts p ON p.ID = m.post_id WHERE $live AND m.meta_key NOT IN (" . $quote( self::META ) . ')',
			'SELECT ' . $sum( 't.term_id, t.name, t.slug, tt.taxonomy, tt.description, tt.parent' ) . " FROM $wpdb->terms t JOIN $wpdb->term_taxonomy tt ON tt.term_id = t.term_id WHERE $in",
			'SELECT ' . $sum( 'm.term_id, m.meta_key, m.meta_value' ) . " FROM $wpdb->termmeta m JOIN $wpdb->term_taxonomy tt ON tt.term_id = m.term_id WHERE $in",
			'SELECT ' . $sum( 'r.object_id, r.term_taxonomy_id, r.term_order' ) . " FROM $wpdb->term_relationships r JOIN $wpdb->term_taxonomy tt ON tt.term_taxonomy_id = r.term_taxonomy_id JOIN $wpdb->posts p ON p.ID = r.object_id WHERE $in AND $live",
			// options_ holds the fields of ACF and SCF options pages.
			'SELECT ' . $sum( 'option_name, option_value' ) . " FROM $wpdb->options WHERE option_name IN (" . $quote( $names ) . ') OR ' . $like( 'widget_' ) . ' OR ' . $like( 'options_' ),
		);
		$parts = array( VERSION );
		foreach ( $queries as $query ) {
			$row = $wpdb->get_row( $query, ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! $row ) {
				throw new \RuntimeException( 'Could not check for changes: ' . $wpdb->last_error );
			}
			$parts[] = implode( ':', $row );
		}
		$parts[] = wp_json_encode( array_diff_key( Settings::all(), array( 'cf_accounts' => 1 ) ) );
		return md5( implode( '|', array_merge( $parts, self::code() ) ) );
	}

	/** The theme, must-use plugins and the main file of each active plugin, by size and date. */
	private static function code(): array {
		$files = array_map( static fn( $plugin ) => WP_PLUGIN_DIR . '/' . $plugin, (array) get_option( 'active_plugins', array() ) );
		foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory(), WPMU_PLUGIN_DIR ) ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$tree = new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
				static fn( $file ) => '.' !== $file->getFilename()[0] && ! in_array( $file->getFilename(), array( 'node_modules', 'vendor' ), true )
			);
			foreach ( new \RecursiveIteratorIterator( $tree ) as $file ) {
				$files[] = $file->getPathname();
			}
		}
		sort( $files );
		return array_map( static fn( $f ) => is_file( $f ) ? $f . filesize( $f ) . filemtime( $f ) : $f, $files );
	}
}
