<?php
namespace NormadicStudio\StaticPush;

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

defined( 'ABSPATH' ) || exit;

/** Offers new versions from the releases on GitHub, like any other plugin update. */
final class Updates {
	const REPO = 'https://github.com/endresol/static-push/';

	public static function boot(): void {
		require_once __DIR__ . '/plugin-update-checker/plugin-update-checker.php';
		// Only a release with our own zip will do: GitHub's source zip has the plugin one folder too deep.
		add_filter( 'puc_vcs_update_detection_strategies-static-push', static fn( $ways ) => array_intersect_key( $ways, array( 'latest_release' => 1 ) ) );
		$checker = PucFactory::buildUpdateChecker( self::REPO, dirname( __DIR__ ) . '/static-push.php', 'static-push' );
		$checker->setBranch( 'main' );
		$api = $checker->getVcsApi();
		$api->enableReleaseAssets( '/^static-push-[\d.]+\.zip$/', $api::REQUIRE_RELEASE_ASSETS );
	}
}
