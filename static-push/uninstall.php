<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$dir = get_option( 'static_push_dir' );
if ( is_string( $dir ) && preg_match( '/^static-push-[a-f0-9]{32}$/', $dir ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
	( new WP_Filesystem_Direct( null ) )->delete( wp_upload_dir( null, false )['basedir'] . '/' . $dir, true );
}
foreach ( array( 'settings', 'tokens', 'job', 'last', 'accepted', 'dir' ) as $name ) {
	delete_option( 'static_push_' . $name );
}
delete_site_option( 'external_updates-static-push' ); // Kept by the update checker.
