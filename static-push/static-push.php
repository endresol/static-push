<?php
/**
 * Plugin Name:       Static Push
 * Description:       Publishes a static copy of this site to Cloudflare or GitHub, or saves it as a zip. One page, one button.
 * Version:           0.4.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            NormadicStudio
 * Author URI:        https://normadicstudio.com
 * License:           GPL-2.0-or-later
 * Text Domain:       static-push
 * Update URI:        https://github.com/endresol/static-push
 */

namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

const VERSION   = '0.4.0';
const FRESH_ARG = 'static-push-fresh';

foreach ( array( 'urls', 'settings', 'forms', 'crawler', 'cloudflare', 'github', 'zip', 'changes', 'job', 'admin', 'button', 'updates' ) as $part ) {
	require __DIR__ . "/includes/class-$part.php";
}

/** Proves that a request comes from our own crawler. */
function render_key(): string {
	return substr( hash( 'sha256', 'render|' . get_option( 'static_push_dir' ) ), 0, 20 );
}

// Pages are fetched with a random query argument so no page cache answers. Hide it from WordPress,
// or it would turn up in page-number links and form addresses.
if ( isset( $_GET[ FRESH_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
	if ( is_string( $_GET[ FRESH_ARG ] ) && str_starts_with( $_GET[ FRESH_ARG ], render_key() ) ) {
		// "Discourage search engines" is about the WordPress site. The copy has its own setting.
		add_filter( 'pre_option_blog_public', static fn() => Settings::all()['hidden'] ? '0' : '1' );
	}
	unset( $_GET[ FRESH_ARG ], $_REQUEST[ FRESH_ARG ] );
	foreach ( array( 'REQUEST_URI', 'QUERY_STRING' ) as $key ) {
		if ( isset( $_SERVER[ $key ] ) ) {
			$_SERVER[ $key ] = rtrim( preg_replace( '/' . FRESH_ARG . '=[a-f0-9]*&?/', '', $_SERVER[ $key ] ), '?&' );
		}
	}
}

if ( is_admin() ) {
	Admin::boot();
}
Button::boot();
if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	Updates::boot();
}
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require __DIR__ . '/includes/class-cli.php';
	\WP_CLI::add_command( 'static-push', CLI::class );
}
