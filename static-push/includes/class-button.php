<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

/** The publish button in the admin bar and in the Etch builder. */
final class Button {
	public static function boot(): void {
		add_action( 'admin_bar_menu', array( self::class, 'admin_bar' ), 90 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
	}

	/** Same test as Etch itself uses. */
	private static function in_etch(): bool {
		return ! is_admin() && 'magic' === ( $_GET['etch'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/** Not on our own page, which has its own buttons. */
	private static function wanted(): bool {
		return current_user_can( Admin::CAP ) && ( self::in_etch() || is_admin_bar_showing() )
			&& ! ( is_admin() && Admin::PAGE === ( $_GET['page'] ?? '' ) ) // phpcs:ignore WordPress.Security.NonceVerification
			&& '' !== Changes::destination();
	}

	public static function admin_bar( \WP_Admin_Bar $bar ): void {
		if ( self::wanted() ) {
			$bar->add_node(
				array(
					'id'    => 'static-push',
					'title' => '<span class="ab-icon dashicons dashicons-cloud-upload" aria-hidden="true"></span><span class="ab-label">Static Push</span>',
					'href'  => Admin::url(),
				)
			);
		}
	}

	public static function assets(): void {
		if ( ! self::wanted() ) {
			return;
		}
		Admin::enqueue( 'button', array( 'etch' => self::in_etch(), 'page' => Admin::url(), 'destination' => Changes::destination() ) );
	}
}
