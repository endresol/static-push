<?php
namespace NormadicStudio\StaticPush;

defined( 'ABSPATH' ) || exit;

/** The one admin page, its two forms and the calls its script makes. */
final class Admin {
	const PAGE = 'static-push';
	const CAP  = 'manage_options';

	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_ajax_static_push', array( self::class, 'ajax' ) );
		add_action( 'admin_post_static_push_save', array( self::class, 'save' ) );
		add_action( 'admin_post_static_push_zip', array( self::class, 'download' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( dirname( __DIR__ ) . '/static-push.php' ), static fn( $links ) => array_merge( array( '<a href="' . esc_url( self::url() ) . '">Publish</a>' ), $links ) );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'admin.php' ) );
	}

	public static function menu(): void {
		add_menu_page( 'Static Push', 'Static Push', self::CAP, self::PAGE, array( self::class, 'page' ), 'dashicons-cloud-upload', 3 );
	}

	public static function assets( string $hook ): void {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}
		self::enqueue(
			'admin',
			array(
				'zip'   => wp_nonce_url( admin_url( 'admin-post.php?action=static_push_zip' ), 'static_push_zip' ),
				'state' => Job::view( Job::get() ),
			)
		);
	}

	/** Loads $name.css and $name.js, with the part that talks to the job in front. */
	public static function enqueue( string $name, array $data ): void {
		$url     = plugins_url( 'assets/', __DIR__ );
		$version = static fn( string $file ) => (string) filemtime( dirname( __DIR__ ) . "/assets/$file" );
		$data   += array( 'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'static_push' ) );
		wp_enqueue_style( "static-push-$name", "$url$name.css", array(), $version( "$name.css" ) );
		wp_enqueue_script( 'static-push-client', $url . 'client.js', array(), $version( 'client.js' ), true );
		wp_add_inline_script( 'static-push-client', 'window.staticPush = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_enqueue_script( "static-push-$name", "$url$name.js", array( 'static-push-client' ), $version( "$name.js" ), true );
	}

	public static function ajax(): void {
		check_ajax_referer( 'static_push' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'You are not allowed to do this.', 403 );
		}
		try {
			if ( 'status' === ( $_POST['do'] ?? '' ) ) {
				wp_send_json_success( array( 'changed' => Changes::any( sanitize_key( $_POST['destination'] ?? '' ) ), 'job' => Job::view( Job::get() ) ) );
			}
			$state = match ( sanitize_key( $_POST['do'] ?? '' ) ) {
				'start'  => Job::start( sanitize_key( $_POST['destination'] ?? '' ) ),
				'step'   => Job::step(),
				'accept' => Job::accept(),
				'cancel' => Job::cancel(),
				default  => Job::get(),
			};
			wp_send_json_success( Job::view( $state ) );
		} catch ( \Throwable $e ) {
			wp_send_json_error( $e->getMessage() );
		}
	}

	public static function save(): void {
		check_admin_referer( 'static_push_save' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You are not allowed to do this.' );
		}
		$in    = array_map( static fn( $v ) => is_string( $v ) ? trim( $v ) : '', wp_unslash( $_POST ) );
		$what  = sanitize_key( $in['section'] ?? '' );
		$error = '';
		try {
			if ( Job::active( Job::get() ) ) {
				throw new \RuntimeException( 'Wait until the publish is finished, or cancel it, before changing settings.' );
			}
			match ( $what ) {
				'address'    => self::save_address( $in ),
				'cloudflare' => self::save_cloudflare( $in ),
				'github'     => self::save_github( $in ),
				'forms'      => self::save_forms( $in ),
				default      => throw new \RuntimeException( 'Unknown form.' ),
			};
		} catch ( \RuntimeException $e ) {
			$error = $e->getMessage();
		}
		set_transient( 'static_push_notice_' . get_current_user_id(), array( $what, $error ), 60 );
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function save_address( array $in ): void {
		$address = Settings::clean_address( $in['address'] ?? '' );
		if ( null === $address ) {
			throw new \RuntimeException( 'That does not look like a web address. Write it like https://example.com.' );
		}
		if ( '' !== $address && wp_parse_url( $address, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			throw new \RuntimeException( 'That is the address WordPress itself runs on. Fill in where the static copy will live.' );
		}
		Settings::save( array( 'address' => $address, 'hidden' => ! empty( $in['hidden'] ) ) );
	}

	/** Saves a pasted token only when $works accepts it; puts the old one back otherwise. */
	private static function try_token( string $service, string $token, callable $works ): void {
		$old = Settings::token( $service );
		if ( '' !== $token ) {
			Settings::set_token( $service, $token );
		} elseif ( '' === $old ) {
			throw new \RuntimeException( 'Paste a token first.' );
		}
		try {
			$works();
		} catch ( \RuntimeException $e ) {
			if ( '' !== $token ) {
				Settings::set_token( $service, $old );
			}
			throw $e;
		}
	}

	private static function save_cloudflare( array $in ): void {
		if ( ! empty( $in['disconnect'] ) ) {
			Settings::set_token( 'cloudflare', '' );
			Settings::save( array( 'cf_account' => '', 'cf_accounts' => array() ) );
			return;
		}
		$worker = strtolower( $in['cf_worker'] ?? '' );
		if ( ! preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,52}[a-z0-9])?$/', $worker ) ) {
			throw new \RuntimeException( 'A Worker name can only have small letters, numbers and hyphens.' );
		}
		self::try_token(
			'cloudflare',
			$in['token'] ?? '',
			static function () use ( $in, $worker ) {
				$accounts = Cloudflare::accounts();
				if ( ! $accounts ) {
					throw new \RuntimeException( 'This token can not see any Cloudflare account. Make one with the link below the field.' );
				}
				$account = $in['cf_account'] ?? '';
				if ( ! isset( $accounts[ $account ] ) ) {
					$account = 1 === count( $accounts ) ? array_key_first( $accounts ) : '';
				}
				Settings::save( array( 'cf_accounts' => $accounts, 'cf_account' => $account, 'cf_worker' => $worker ) );
			}
		);
		if ( '' === Settings::all()['cf_account'] ) {
			throw new \RuntimeException( 'The token works, and it reaches several accounts. Choose one and save again.' );
		}
	}

	private static function save_github( array $in ): void {
		if ( ! empty( $in['disconnect'] ) ) {
			Settings::set_token( 'github', '' );
			return;
		}
		$repo   = preg_replace( '#^(?:https?://)?github\.com/|(?:\.git)?/?$#i', '', $in['gh_repo'] ?? '' );
		$branch = $in['gh_branch'] ?? '';
		if ( ! preg_match( '#^[\w-]+/[\w.-]+$#', $repo ) ) {
			throw new \RuntimeException( 'Write the repository as owner/name.' );
		}
		if ( ! preg_match( '#^[\w-][\w.-]*(?:/[\w-][\w.-]*)*$#', $branch ) || str_contains( $branch, '..' ) ) {
			throw new \RuntimeException( 'That is not a valid branch name.' );
		}
		self::try_token( 'github', $in['token'] ?? '', static fn() => GitHub::api( 'GET', "/repos/$repo" ) );
		Settings::save( array( 'gh_repo' => $repo, 'gh_branch' => $branch ) );
	}

	private static function save_forms( array $in ): void {
		$to   = $in['forms_to'] ?? '';
		$from = $in['forms_from'] ?? '';
		if ( '' !== $to . $from && ( ! is_email( $to ) || ! is_email( $from ) ) ) {
			throw new \RuntimeException( 'Fill in two email addresses, or leave both empty to switch forms off.' );
		}
		Settings::save( array( 'forms_to' => $to, 'forms_from' => $from ) );
	}

	public static function download(): void {
		check_admin_referer( 'static_push_zip' );
		if ( ! current_user_can( self::CAP ) || ! is_readable( Zip::file() ) ) {
			wp_die( 'There is no zip to download. Make a new one.' );
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_title( get_bloginfo( 'name' ), 'site' ) . '-' . wp_date( 'Y-m-d' ) . '.zip"' );
		header( 'Content-Length: ' . filesize( Zip::file() ) );
		readfile( Zip::file() );
		exit;
	}

	/* ---------- The page ---------- */

	private static function open_form( string $section ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sp-form"><input type="hidden" name="action" value="static_push_save"><input type="hidden" name="section" value="' . esc_attr( $section ) . '">';
		wp_nonce_field( 'static_push_save' );
	}

	private static function notice( string $section, array $notice ): void {
		if ( $section === ( $notice[0] ?? '' ) ) {
			printf( '<p class="sp-notice %s" role="status">%s</p>', $notice[1] ? 'is-error' : 'is-ok', esc_html( $notice[1] ? $notice[1] : 'Saved.' ) );
		}
	}

	private static function last( array $last, string $destination ): string {
		return isset( $last[ $destination ] )
			? sprintf( 'Last: %s, %d pages', wp_date( 'j M Y H:i', $last[ $destination ]['finished'] ), $last[ $destination ]['pages'] )
			: '';
	}

	public static function page(): void {
		$s      = Settings::all();
		$last   = (array) get_option( 'static_push_last', array() );
		$key    = 'static_push_notice_' . get_current_user_id();
		$notice = (array) get_transient( $key );
		delete_transient( $key );
		$cf = Settings::ready( 'cloudflare' );
		$gh = Settings::ready( 'github' );
		?>
		<div class="wrap sp">
			<h1>Static Push</h1>
			<p class="sp-lead">Publish a static copy of this site. Visitors get plain files; you keep working in WordPress.</p>

			<section class="sp-card" aria-label="Site address">
				<?php self::open_form( 'address' ); ?>
					<label for="sp-address">Site address</label>
					<div class="sp-row">
						<input id="sp-address" name="address" type="text" inputmode="url" placeholder="https://example.com" value="<?php echo esc_attr( $s['address'] ); ?>">
						<button class="button">Save</button>
					</div>
					<p class="sp-help">Where the static copy lives. It is used in the sitemap and when pages are shared.</p>
					<label class="sp-check"><input type="checkbox" name="hidden" value="1" <?php checked( $s['hidden'] ); ?>> Ask search engines to stay away from the static copy</label>
				</form>
				<?php self::notice( 'address', $notice ); ?>
			</section>

			<section id="sp-status" class="sp-card sp-status" aria-live="polite" hidden></section>

			<div class="sp-grid">
				<section class="sp-card">
					<h2>Cloudflare</h2>
					<p><?php echo $cf ? 'To the Worker <strong>' . esc_html( $s['cf_worker'] ) . '</strong>.' : 'Free hosting. Connect once, then publish with one click.'; ?></p>
					<p class="sp-help"><?php echo esc_html( self::last( $last, 'cloudflare' ) ); ?></p>
					<button class="button button-primary button-hero" data-publish="cloudflare" <?php disabled( ! $cf ); ?>>Publish to Cloudflare</button>
					<?php self::notice( 'cloudflare', $notice ); ?>
					<details <?php echo ! $cf && 'github' !== ( $notice[0] ?? '' ) || 'cloudflare' === ( $notice[0] ?? '' ) && $notice[1] ? 'open' : ''; ?>>
						<summary><?php echo $cf ? 'Settings' : 'Connect'; ?></summary>
						<?php self::open_form( 'cloudflare' ); ?>
							<label for="sp-cf-token">API token</label>
							<input id="sp-cf-token" name="token" type="password" autocomplete="off" placeholder="<?php echo Settings::token( 'cloudflare' ) ? 'Saved. Paste a new one to replace it' : ''; ?>">
							<p class="sp-help"><a href="<?php echo esc_url( Cloudflare::token_url() ); ?>" target="_blank" rel="noopener">Make a token</a>: the right permissions are already filled in. Click Continue, then Create, and paste it here.</p>
							<?php if ( count( $s['cf_accounts'] ) > 1 ) : ?>
								<label for="sp-cf-account">Account</label>
								<select id="sp-cf-account" name="cf_account">
									<option value="">Choose</option>
									<?php foreach ( $s['cf_accounts'] as $id => $name ) : ?>
										<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $id, $s['cf_account'] ); ?>><?php echo esc_html( $name ); ?></option>
									<?php endforeach; ?>
								</select>
							<?php endif; ?>
							<label for="sp-cf-worker">Worker name</label>
							<input id="sp-cf-worker" name="cf_worker" type="text" value="<?php echo esc_attr( $s['cf_worker'] ? $s['cf_worker'] : trim( substr( sanitize_title( get_bloginfo( 'name' ), 'my-site' ), 0, 50 ), '-' ) ); ?>">
							<p class="sp-help">A new name makes a new site. An existing one is replaced, and you are asked first. Connect your domain to the Worker in Cloudflare, under Settings, Domains.</p>
							<div class="sp-row"><button class="button">Save and test</button>
							<?php if ( Settings::token( 'cloudflare' ) ) : ?><button class="button-link button-link-delete" name="disconnect" value="1">Forget token</button><?php endif; ?></div>
						</form>
					</details>
				</section>

				<section class="sp-card">
					<h2>GitHub</h2>
					<p><?php echo $gh ? 'To <strong>' . esc_html( $s['gh_repo'] ) . '</strong>, branch ' . esc_html( $s['gh_branch'] ) . '.' : 'Each publish is one commit, so you can see what changed.'; ?></p>
					<p class="sp-help"><?php echo esc_html( self::last( $last, 'github' ) ); ?></p>
					<button class="button button-primary button-hero" data-publish="github" <?php disabled( ! $gh ); ?>>Publish to GitHub</button>
					<?php self::notice( 'github', $notice ); ?>
					<details <?php echo 'github' === ( $notice[0] ?? '' ) && $notice[1] ? 'open' : ''; ?>>
						<summary><?php echo $gh ? 'Settings' : 'Connect'; ?></summary>
						<?php self::open_form( 'github' ); ?>
							<label for="sp-gh-repo">Repository</label>
							<input id="sp-gh-repo" name="gh_repo" type="text" placeholder="owner/name" value="<?php echo esc_attr( $s['gh_repo'] ); ?>">
							<label for="sp-gh-branch">Branch</label>
							<input id="sp-gh-branch" name="gh_branch" type="text" value="<?php echo esc_attr( $s['gh_branch'] ); ?>">
							<label for="sp-gh-token">Access token</label>
							<input id="sp-gh-token" name="token" type="password" autocomplete="off" placeholder="<?php echo Settings::token( 'github' ) ? 'Saved. Paste a new one to replace it' : ''; ?>">
							<p class="sp-help"><a href="https://github.com/settings/personal-access-tokens/new" target="_blank" rel="noopener">Make a fine-grained token</a> for this one repository, with Contents set to "Read and write".</p>
							<div class="sp-row"><button class="button">Save and test</button>
							<?php if ( Settings::token( 'github' ) ) : ?><button class="button-link button-link-delete" name="disconnect" value="1">Forget token</button><?php endif; ?></div>
						</form>
					</details>
				</section>

				<section class="sp-card">
					<h2>Zip</h2>
					<p>The whole site as files, for any host.</p>
					<p class="sp-help"><?php echo esc_html( self::last( $last, 'zip' ) ); ?></p>
					<button class="button button-primary button-hero" data-publish="zip">Make a zip</button>
				</section>

				<section class="sp-card">
					<h2>Forms</h2>
					<p><?php echo $s['forms_to'] ? 'Emailed to <strong>' . esc_html( $s['forms_to'] ) . '</strong>.' : 'Get forms on the Cloudflare copy by email.'; ?></p>
					<?php self::notice( 'forms', $notice ); ?>
					<details <?php echo 'forms' === ( $notice[0] ?? '' ) && $notice[1] ? 'open' : ''; ?>>
						<summary><?php echo $s['forms_to'] ? 'Settings' : 'Set up'; ?></summary>
						<?php self::open_form( 'forms' ); ?>
							<label for="sp-forms-to">Send to</label>
							<input id="sp-forms-to" name="forms_to" type="email" value="<?php echo esc_attr( $s['forms_to'] ); ?>">
							<p class="sp-help">Must be a verified destination address in Cloudflare, under Email.</p>
							<label for="sp-forms-from">Send from</label>
							<input id="sp-forms-from" name="forms_from" type="email" value="<?php echo esc_attr( $s['forms_from'] ); ?>">
							<p class="sp-help">An address on a domain that has email set up in Cloudflare.</p>
							<p class="sp-help">Mark each form with the attribute <code>data-static-form</code> and a name, such as "Contact". Publish after changing anything here.</p>
							<div class="sp-row"><button class="button">Save</button></div>
						</form>
					</details>
				</section>
			</div>
		</div>
		<?php
	}
}
