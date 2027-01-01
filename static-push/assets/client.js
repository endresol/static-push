// Talks to the publish job. Used by the plugin's own page and by the button.
( () => {
	const { ajax, nonce } = window.staticPush;
	const wait = ( ms ) => new Promise( ( done ) => setTimeout( done, ms ) );
	const running = ( s ) => [ 'crawl', 'check', 'publish' ].includes( s.stage );
	let looping = false;

	async function call( action, extra = {} ) {
		const response = await fetch( ajax, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams( { action: 'static_push', _ajax_nonce: nonce, do: action, ...extra } ) } );
		let data;
		try {
			data = await response.json();
		} catch {
			throw Object.assign( new Error( `WordPress gave an unexpected answer (${ response.status }). Reload the page; the publish goes on where it was.` ), { server: true } );
		}
		if ( ! data?.success ) {
			throw Object.assign( new Error( typeof data?.data === 'string' ? data.data : 'Your session has expired. Reload the page.' ), { server: true } );
		}
		return data.data;
	}

	/** Keeps the job going until it stops or needs an answer. */
	async function follow( s, show ) {
		if ( looping ) {
			return;
		}
		looping = true;
		let lost = 0;
		try {
			while ( running( s ) ) {
				if ( s.wait ) {
					await wait( Math.min( s.wait, 5 ) * 1000 );
				}
				try {
					s = await call( 'step' );
					lost = 0;
				} catch ( error ) {
					if ( error.server || ++lost > 5 ) {
						throw error;
					}
					await wait( 3000 ); // The connection dropped; the job itself is saved.
					continue;
				}
				show( s );
			}
		} finally {
			looping = false;
		}
	}

	const el = ( tag, props = {}, ...children ) => {
		const node = Object.assign( document.createElement( tag ), props );
		node.append( ...children );
		return node;
	};

	window.addEventListener( 'beforeunload', ( event ) => looping && event.preventDefault() );
	Object.assign( window.staticPush, { call, follow, running, el, names: { cloudflare: 'Cloudflare', github: 'GitHub', zip: 'zip' } } );
} )();
