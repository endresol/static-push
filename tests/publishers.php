<?php
/**
 * Runs real builds of the current site against stand-ins for the Cloudflare and GitHub APIs.
 * Nothing leaves the computer; saved settings are put back afterwards.
 *   wp eval-file tests/publishers.php
 */
namespace NormadicStudio\StaticPush;

define( 'STATIC_PUSH_CLOUDFLARE_TOKEN', 'cf-test' );
define( 'STATIC_PUSH_GITHUB_TOKEN', 'gh-test' );
$keep = array();
foreach ( array( 'settings', 'job', 'accepted', 'last' ) as $name ) {
	$keep[ $name ] = get_option( "static_push_$name", null );
}
$fails = 0;
$check = static function ( string $what, bool $ok ) use ( &$fails ) {
	$fails += $ok ? 0 : 1;
	echo $ok ? 'ok    ' : 'FAIL  ', $what, "\n";
};

$cf = (object) array( 'exists' => false, 'bindings' => array( array( 'type' => 'assets' ) ), 'have' => array(), 'want' => array(), 'manifest' => array(), 'live' => null, 'subdomain' => false, 'hiccups' => 1, 'requests' => 0 );
$gh = (object) array( 'objects' => array(), 'refs' => array(), 'limit' => 1, 'requests' => 0, 'blob_posts' => 0 );

$reply = static fn( int $code, $data, array $headers = array() ) => array( 'response' => array( 'code' => $code, 'message' => '' ), 'headers' => $headers, 'body' => wp_json_encode( $data ), 'cookies' => array(), 'filename' => null );

add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $cf, $gh, $reply ) {
	if ( str_starts_with( $url, Cloudflare::API ) ) {
		++$cf->requests;
		$path = substr( $url, strlen( Cloudflare::API ) );
		$ok   = static fn( $result, $code = 200 ) => $reply( $code, array( 'success' => true, 'errors' => array(), 'result' => $result ) );
		$no   = static fn( $code, $why ) => $reply( $code, array( 'success' => false, 'errors' => array( array( 'message' => $why ) ), 'result' => null ) );
		$auth = $args['headers']['Authorization'];
		if ( str_contains( $path, '/workers/assets/upload' ) ) {
			if ( 'Bearer upload-jwt' !== $auth ) {
				return $no( 401, 'wrong upload token' );
			}
			if ( $cf->hiccups-- > 0 ) {
				return $reply( 503, null );
			}
			preg_match( '/boundary=(.+)$/', $args['headers']['Content-Type'], $b );
			foreach ( array_slice( explode( '--' . $b[1], $args['body'] ), 1, -1 ) as $part ) {
				list( $head, $content ) = explode( "\r\n\r\n", $part, 2 );
				preg_match( '/name="([a-f0-9]{32})"/', $head, $n );
				$cf->have[ $n[1] ] = strlen( base64_decode( substr( $content, 0, -2 ), true ) );
			}
			return array_diff( $cf->want, array_keys( $cf->have ) ) ? $ok( array(), 202 ) : $ok( array( 'jwt' => 'done-jwt' ), 201 );
		}
		if ( 'Bearer cf-test' !== $auth ) {
			return $no( 401, 'wrong token' );
		}
		if ( str_ends_with( $path, '/settings' ) ) {
			return $cf->exists ? $ok( array( 'bindings' => $cf->bindings ) ) : $no( 404, 'This Worker does not exist' );
		}
		if ( str_ends_with( $path, '/assets-upload-session' ) ) {
			$cf->manifest = json_decode( $args['body'], true )['manifest'];
			$cf->want     = array_values( array_diff( array_unique( array_column( $cf->manifest, 'hash' ) ), array_keys( $cf->have ) ) );
			return $ok( array( 'jwt' => $cf->want ? 'upload-jwt' : 'done-jwt', 'buckets' => $cf->want ? array_chunk( $cf->want, 50 ) : array() ) );
		}
		if ( str_ends_with( $path, '/workers/subdomain' ) ) {
			return $ok( array( 'subdomain' => 'me' ) );
		}
		if ( str_ends_with( $path, '/subdomain' ) ) {
			$cf->subdomain = 'POST' === $args['method'] ? true : $cf->subdomain;
			return $ok( array( 'enabled' => $cf->subdomain ) );
		}
		if ( 'PUT' === $args['method'] ) {
			preg_match( '/\r\n\r\n(\{.*?\})\r\n--/s', $args['body'], $m );
			$cf->code   = $args['body'];
			$cf->live   = json_decode( $m[1], true );
			$cf->exists = true;
			return $ok( array( 'id' => 'x' ) );
		}
		return $no( 400, "unexpected $path" );
	}
	if ( str_starts_with( $url, GitHub::API ) ) {
		++$gh->requests;
		$path  = substr( $url, strlen( GitHub::API . '/repos/me/site' ) );
		$body  = json_decode( (string) $args['body'], true );
		$store = static function ( $type, $value ) use ( $gh ) {
			$sha = 'blob' === $type ? sha1( 'blob ' . strlen( $value ) . "\0" . $value ) : sha1( $type . serialize( $value ) );
			$gh->objects[ $sha ] = $value;
			return $sha;
		};
		if ( '' === $path ) {
			return $reply( 200, array( 'name' => 'site' ) );
		}
		if ( ! $gh->objects && ! str_starts_with( $path, '/contents/' ) ) {
			return $reply( 409, array( 'message' => 'Git Repository is empty.' ) );
		}
		if ( str_starts_with( $path, '/contents/' ) ) {
			$tree = $store( 'tree', array( '.nojekyll' => $store( 'blob', '' ) ) );
			$gh->refs[ $body['branch'] ] = $store( 'commit', array( 'tree' => $tree, 'parents' => array() ) );
			return $reply( 201, array() );
		}
		if ( preg_match( '#^/git/ref/heads/(.+)$#', $path, $m ) ) {
			return isset( $gh->refs[ $m[1] ] ) ? $reply( 200, array( 'object' => array( 'sha' => $gh->refs[ $m[1] ] ) ) ) : $reply( 404, array( 'message' => 'Not Found' ) );
		}
		if ( preg_match( '#^/git/commits/(\w+)$#', $path, $m ) ) {
			return $reply( 200, array( 'tree' => array( 'sha' => $gh->objects[ $m[1] ]['tree'] ) ) );
		}
		if ( preg_match( '#^/git/trees/(\w+)\?recursive=1$#', $path, $m ) ) {
			$list = array();
			foreach ( $gh->objects[ $m[1] ] as $p => $sha ) {
				$list[] = array( 'path' => $p, 'type' => 'blob', 'sha' => $sha );
			}
			return $reply( 200, array( 'tree' => $list, 'truncated' => false ) );
		}
		if ( preg_match( '#^/git/blobs/(\w+)$#', $path, $m ) ) {
			return $reply( 200, array( 'content' => chunk_split( base64_encode( $gh->objects[ $m[1] ] ), 60, "\n" ) ) );
		}
		if ( '/git/blobs' === $path ) {
			if ( 5 === ++$gh->blob_posts && $gh->limit-- > 0 ) {
				return $reply( 403, array( 'message' => 'You have exceeded a secondary rate limit' ), array( 'retry-after' => '1' ) );
			}
			return $reply( 201, array( 'sha' => $store( 'blob', base64_decode( $body['content'], true ) ) ) );
		}
		if ( '/git/trees' === $path ) {
			$tree = isset( $body['base_tree'] ) ? $gh->objects[ $body['base_tree'] ] : array();
			foreach ( $body['tree'] as $e ) {
				if ( array_key_exists( 'sha', $e ) && null === $e['sha'] ) {
					if ( ! isset( $tree[ $e['path'] ] ) ) {
						return $reply( 422, array( 'message' => 'no such file ' . $e['path'] ) );
					}
					unset( $tree[ $e['path'] ] );
				} else {
					$tree[ $e['path'] ] = isset( $e['content'] ) ? $store( 'blob', $e['content'] ) : $e['sha'];
				}
			}
			ksort( $tree );
			return $reply( 201, array( 'sha' => $store( 'tree', $tree ) ) );
		}
		if ( '/git/commits' === $path ) {
			return $reply( 201, array( 'sha' => $store( 'commit', $body ) ) );
		}
		if ( 'PATCH' === $args['method'] && preg_match( '#^/git/refs/heads/(.+)$#', $path, $m ) ) {
			$gh->refs[ $m[1] ] = $body['sha'];
			return $reply( 200, array() );
		}
		if ( '/git/refs' === $path ) {
			$gh->refs[ substr( $body['ref'], 11 ) ] = $body['sha'];
			return $reply( 201, array() );
		}
		return $reply( 400, array( 'message' => "unexpected $path" ) );
	}
	return $pre;
}, 10, 3 );

$run = static function ( string $to, bool $yes = true ): array {
	$state = Job::start( $to );
	while ( Job::active( $state ) ) {
		if ( 'ask' === $state['stage'] ) {
			if ( ! $yes ) {
				$asked = $state['questions'];
				return array( 'asked' => $asked ) + Job::cancel();
			}
			$state = Job::accept();
		}
		usleep( $state['wait_until'] > time() ? 300000 : 0 );
		$state = Job::step( 2 );
	}
	return $state;
};
$branch = static fn( $name ) => $gh->objects[ $gh->objects[ $gh->refs[ $name ] ]['tree'] ];
$keys   = static fn( $state ) => implode( ' ', array_keys( $state['asked'] ?? array() ) );

try {
	update_option( 'static_push_settings', array( 'address' => 'https://example.com', 'cf_account' => str_repeat( 'a', 32 ), 'cf_worker' => 'test-site', 'gh_repo' => 'me/site', 'gh_branch' => 'main', 'forms_to' => 'to@example.com', 'forms_from' => 'from@example.com' ), false );
	delete_option( 'static_push_accepted' );
	if ( Job::active( Job::get() ) ) {
		Job::cancel();
	}

	$s = $run( 'cloudflare' );
	$check( 'Cloudflare: new Worker is published ' . $s['error'], 'done' === $s['stage'] );
	$check( 'Cloudflare: every file arrived whole', $cf->manifest && ! array_filter( $cf->manifest, static fn( $f ) => ( $cf->have[ $f['hash'] ] ?? -1 ) !== $f['size'] ) );
	$check( 'Cloudflare: rules are sent as settings, not as files', isset( $cf->live['assets']['config']['_headers'] ) && ! isset( $cf->manifest['/_headers'] ) && 'done-jwt' === $cf->live['assets']['jwt'] );
	$check( 'Cloudflare: workers.dev address is switched on and shown', $cf->subdomain && in_array( 'https://test-site.me.workers.dev/', $s['links'], true ) );
	$check( 'Cloudflare: the front page is the built one', $cf->manifest['/index.html']['size'] === filesize( Crawler::files_dir() . '/index.html' ) );
	$page  = '<html lang="nb"><body><form data-static-form="Tips" data-success="Takk!" enctype="x" class="a>b"><label for="n">Navn <i>Valgfritt</i></label><input id="n" name="navn" maxlength="9"><fieldset><legend>Hva?</legend><label><input type="checkbox" name="k[]" value="Å">Å</label><label><input type="checkbox" name="k[]" value="B">B</label></fieldset><button>Send</button></form><form action="/other"></form></body></html>';
	$found = array();
	$html  = Forms::connect( $page, '/tips/', $found );
	$form  = current( $found );
	$check( 'Forms: marked form is pointed at the Worker, others are left alone', str_contains( $html, 'action="/static-push/form"' ) && ! str_contains( $html, 'enctype' ) && str_contains( $html, '<form action="/other">' ) && 1 === count( $found ) && 1 === substr_count( $html, 'form.js' ) );
	$check( 'Forms: fields are read with labels and choices', 'Navn' === $form['fields'][0]['label'] && 9 === $form['fields'][0]['max'] && 'Hva?' === $form['fields'][1]['label'] && array( 'Å', 'B' ) === $form['fields'][1]['options'] && 'Takk!' === $form['messages']['success'] );
	if ( $s['form_defs'] ) {
		$check( 'Forms: the Worker gets its code and its connections', array( 'assets', 'send_email', 'ratelimit' ) === array_column( $cf->live['bindings'], 'type' ) && array( Forms::PATH ) === $cf->live['assets']['config']['run_worker_first'] && str_contains( $cf->code, 'to@example.com' ) && isset( $cf->manifest[ Forms::SCRIPT ] ) );
		$check( 'Forms: the email address is not in any public file', ! array_filter( Crawler::files(), static fn( $f ) => str_contains( file_get_contents( $f ), 'to@example.com' ) ) );
	}
	$cf->live = null;
	delete_option( 'static_push_accepted' );
	$s = $run( 'cloudflare', false );
	$check( 'Cloudflare: asks before replacing an existing Worker', str_contains( $keys( $s ), 'worker:' ) && null === $cf->live && 'cancelled' === $s['stage'] );
	$have = count( $cf->have );
	$s    = $run( 'cloudflare' );
	$check( 'Cloudflare: second publish sends next to nothing (' . ( count( $cf->have ) - $have ) . ' files)', 'done' === $s['stage'] && count( $cf->have ) - $have < 5 );
	$cf->live     = null;
	$cf->bindings = array( array( 'type' => 'kv_namespace' ) );
	$s            = $run( 'cloudflare' );
	$check( 'Cloudflare: refuses a Worker that does other work', 'failed' === $s['stage'] && null === $cf->live );

	$s = $run( 'github' );
	$check( 'GitHub: empty repository is published ' . $s['error'], 'done' === $s['stage'] );
	$check( 'GitHub: the branch holds exactly the built files', ! array_diff_key( Crawler::files(), $branch( 'main' ) ) && count( $branch( 'main' ) ) === count( Crawler::files() ) + 2 );
	$check( 'GitHub: files arrived whole', ! array_filter( Crawler::files(), static fn( $f, $n ) => $gh->objects[ $branch( 'main' )[ $n ] ] !== file_get_contents( $f ), ARRAY_FILTER_USE_BOTH ) );
	$head = $gh->refs['main'];
	$s    = $run( 'github' );
	$check( 'GitHub: nothing changed, no commit ' . $s['error'], 'done' === $s['stage'] && $head === $gh->refs['main'] );

	// Someone else's file stays; a page that is gone from the site goes.
	$tree                = $branch( 'main' );
	$tree['README.md']   = sha1( "blob 2\0hi" );
	$tree['old/index.html'] = sha1( "blob 2\0hi" );
	$gh->objects[ $tree['README.md'] ] = 'hi';
	$list                = json_decode( $gh->objects[ $tree[ GitHub::LIST ] ], true );
	$list['files'][]     = 'old/index.html';
	$tree[ GitHub::LIST ] = 'list2';
	$gh->objects['list2'] = wp_json_encode( $list );
	$gh->objects['tree2'] = $tree;
	$gh->objects['commit2'] = array( 'tree' => 'tree2', 'parents' => array() );
	$gh->refs['main']    = 'commit2';
	$s                   = $run( 'github' );
	$check( 'GitHub: removes our old page, keeps README.md ' . $s['error'], 'done' === $s['stage'] && isset( $branch( 'main' )['README.md'] ) && ! isset( $branch( 'main' )['old/index.html'] ) );

	$gh->objects['tree3']   = array( 'index.html' => $tree['README.md'] );
	$gh->objects['commit3'] = array( 'tree' => 'tree3', 'parents' => array() );
	$gh->refs['main']       = 'commit3';
	delete_option( 'static_push_accepted' );
	$s = $run( 'github', false );
	$check( 'GitHub: asks before writing into a branch with other files', str_contains( $keys( $s ), 'github:' ) && 'commit3' === $gh->refs['main'] );
	$gh->refs['other'] = 'commit3';
	unset( $gh->refs['main'] );
	$s = $run( 'github' );
	$check( 'GitHub: makes the branch when it is missing ' . $s['error'], 'done' === $s['stage'] && isset( $gh->refs['main'] ) && array() === $gh->objects[ $gh->refs['main'] ]['parents'] );

	// Changes. Uses one temporary post, removed again below.
	$cf->bindings = array( array( 'type' => 'assets' ) );
	$s     = $run( 'cloudflare' );
	$dirty = static fn() => Changes::any( 'cloudflare' );
	$check( 'Changes: none right after publishing ' . $s['error'], 'done' === $s['stage'] && ! $dirty() );
	$check( 'Changes: a place never published to counts as changed', Changes::any( 'nowhere' ) );
	$temp = wp_insert_post( array( 'post_title' => 'Static Push test', 'post_type' => 'page', 'post_status' => 'draft' ) );
	update_post_meta( $temp, '_edit_lock', time() . ':1' );
	$check( 'Changes: a draft does not count', ! $dirty() );
	wp_update_post( array( 'ID' => $temp, 'post_status' => 'publish' ) );
	$check( 'Changes: a published page does', $dirty() );
	$print = Changes::fingerprint();
	update_post_meta( $temp, '_edit_lock', time() . ':2' );
	$check( 'Changes: having it open in the editor does not', Changes::fingerprint() === $print );
	update_post_meta( $temp, 'field', 'x' );
	$check( 'Changes: a field value does', Changes::fingerprint() !== $print );
	wp_delete_post( $temp, true );
	$temp = 0;
	$check( 'Changes: gone again when it is undone', ! $dirty() );
	Settings::save( array( 'hidden' => true ) );
	$check( 'Changes: our own settings count', $dirty() );
	Settings::save( array( 'hidden' => false ) );
	$time = microtime( true );
	Changes::fingerprint();
	$check( 'Changes: checking is quick (' . round( 1000 * ( microtime( true ) - $time ) ) . ' ms)', microtime( true ) - $time < 1 );

	// Addresses.
	$u = new Urls( 'http://a.local', 'https://b.no' );
	$check( 'Addresses: every way of writing them', '"https://b.no/x" "https:\/\/b.no\/x" https%3A%2F%2Fb.no%2Fx "https://b.no" http://a.local.evil.no/ me@a.local' === $u->swap( '"http://a.local/x" "http:\/\/a.local\/x" http%3A%2F%2Fa.local%2Fx "//a.local" http://a.local.evil.no/ me@a.local' ) );
	$check( 'Addresses: without a domain', 'href="/" href="/x/"' === ( new Urls( 'http://a.local', '' ) )->swap( 'href="http://a.local" href="http://a.local/x/"' ) );
	$check( 'Addresses: moved into a folder', '<a href="/repo/x">' === ( new Urls( 'http://a.local', 'https://me.github.io/repo' ) )->move_root( '<a href="/x">', 'html' ) );
	$check( 'Addresses: can not climb out', '/etc/passwd' === $u->resolve( '/../../etc/passwd' ) && null === $u->resolve( 'https://other.no/x' ) && '/a/c.css' === $u->resolve( '../c.css', '/a/b/x.css' ) );
} finally {
	if ( ! empty( $temp ) ) {
		wp_delete_post( $temp, true );
	}
	foreach ( $keep as $name => $value ) {
		null === $value ? delete_option( "static_push_$name" ) : update_option( "static_push_$name", $value, false );
	}
}
echo $fails ? "$fails failed\n" : "All passed\n";
