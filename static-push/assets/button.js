( () => {
	const { call, follow, running, el, names, etch, page, destination } = window.staticPush;
	const place = names[ destination ];
	const svg = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 18a4.5 4.5 0 0 1-.6-8.96 6 6 0 0 1 11.5 1.02A4 4 0 0 1 17.5 18"/><path d="M12 20v-8m-3 3 3-3 3 3"/></svg>';
	const panel = el( 'div', { className: 'sp-panel', hidden: true, role: 'status' } );
	let state = { stage: 'none' };
	let changed = null; // null: not known yet.
	let mine = false; // This tab is showing the running publish.
	let button;
	let label;

	const close = () => ( panel.hidden = true );
	const action = ( text, run, main = false ) => el( 'button', { type: 'button', className: main ? 'sp-main' : '', textContent: text, onclick: run } );
	const list = ( items ) => el( 'ul', {}, ...items.map( ( text ) => el( 'li', { textContent: text } ) ) );

	function say( kind, title, parts = [], actions = [] ) {
		panel.dataset.kind = kind;
		panel.replaceChildren( el( 'strong', { textContent: title } ), ...parts, el( 'div', { className: 'sp-actions' }, ...actions, action( 'Close', close ) ) );
		panel.hidden = false;
		const box = button.getBoundingClientRect();
		panel.style.right = `${ Math.max( 8, Math.min( innerWidth - box.right, innerWidth - panel.offsetWidth - 8 ) ) }px`;
		panel.style[ etch ? 'bottom' : 'top' ] = `${ ( etch ? innerHeight - box.top : box.bottom ) + 8 }px`;
	}

	function draw() {
		if ( ! button ) {
			return;
		}
		const busy = running( state );
		const look = busy ? 'busy' : state.stage === 'ask' ? 'ask' : changed === null ? 'unknown' : changed ? 'changed' : 'clean';
		const text = { busy: `Publishing ${ state.percent ?? 0 }%`, ask: 'Publish: answer needed', unknown: 'Static Push', changed: 'Publish changes', clean: 'Published' }[ look ];
		const hint = { busy: state.message, ask: 'Static Push has a question', unknown: 'Checking for changes', changed: `Publish the saved changes to ${ place }`, clean: `No changes since the last publish to ${ place }` }[ look ];
		if ( button.dataset.look !== look ) {
			button.dataset.look = look;
		}
		label.textContent = text;
		button.title = hint;
		if ( etch ) {
			button.disabled = look === 'clean' || look === 'unknown' || look === 'busy';
			button.ariaLabel = `${ text }. ${ hint }`;
		}
	}

	function show( s ) {
		state = s;
		draw();
		if ( s.stage === 'ask' && mine ) {
			say( 'ask', 'Before this goes live', [ list( s.questions ) ], [ action( 'Publish anyway', () => act( 'accept' ), true ), action( 'Cancel', () => act( 'cancel' ) ) ] );
		} else if ( s.stage === 'failed' && mine ) {
			problem( s.error );
		} else if ( s.stage === 'done' && mine ) {
			const url = Object.values( s.links )[ 0 ];
			say( 'done', 'Published', [ el( 'p', { textContent: `${ s.pages } pages in ${ s.seconds } seconds.` } ) ], url ? [ el( 'a', { href: url, target: '_blank', rel: 'noopener', textContent: 'Open the site' } ) ] : [] );
		}
		if ( ! running( s ) && s.stage !== 'ask' ) {
			mine = false;
		}
	}

	const problem = ( message ) => say( 'failed', 'Not published', [ el( 'p', { textContent: message } ) ], [ el( 'a', { href: page, target: '_blank', textContent: 'Open Static Push' } ) ] );

	async function act( what, extra ) {
		mine = true;
		close();
		try {
			const s = await call( what, extra );
			show( s );
			await follow( s, show );
		} catch ( error ) {
			problem( error.message );
		}
		check();
	}

	/** Etch answers the browser's own "leave this page?" question when something isn't saved. */
	function unsaved() {
		const ask = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( ask );
		return ask.defaultPrevented;
	}

	const publish = () => act( 'start', { destination } );

	async function saveFirst() {
		close();
		try {
			await window.etch.saveAsync();
		} catch ( error ) {
			problem( `Etch could not save. ${ error.message }` );
			return;
		}
		if ( unsaved() ) {
			problem( 'Etch still has unsaved changes. Save in Etch, then publish.' );
			return;
		}
		publish();
	}

	function click( event ) {
		if ( state.stage === 'ask' ) {
			event.preventDefault();
			mine = true;
			show( state );
		} else if ( running( state ) ) {
			event.preventDefault();
		} else if ( changed ) {
			event.preventDefault();
			if ( etch && unsaved() ) {
				say( 'ask', 'You have unsaved changes', [ el( 'p', { textContent: 'Only saved work is published.' } ) ], [ ...( window.etch?.saveAsync ? [ action( 'Save and publish', saveFirst, true ) ] : [] ), action( 'Publish without them', publish ) ] );
			} else {
				publish();
			}
		} // Otherwise the admin bar link opens the Static Push page.
	}

	let checking = false;
	let again = false;
	async function check() {
		if ( checking ) {
			again = true;
			return;
		}
		if ( running( state ) && mine ) {
			return;
		}
		checking = true;
		try {
			const now = await call( 'status', { destination } );
			changed = now.changed;
			if ( ! mine ) {
				state = now.job;
				if ( running( state ) ) { // Started elsewhere, or before this page was opened: help it along.
					follow( state, show ).catch( () => {} ).finally( check );
				}
			}
		} catch {
			changed ??= true; // Not knowing must not block publishing.
		}
		checking = false;
		draw();
		if ( again ) {
			again = false;
			check();
		}
	}

	function attach() {
		if ( button?.isConnected ) {
			return;
		}
		if ( etch ) {
			const bar = document.querySelector( '.action-bar__section.right' );
			if ( ! bar?.lastElementChild ) {
				return;
			}
			if ( ! button ) {
				label = el( 'span' );
				button = el( 'button', { type: 'button', className: 'sp-etch', onclick: click } );
				button.innerHTML = svg;
				button.append( label );
			}
			bar.insertBefore( button, bar.lastElementChild ); // Just before Save.
		} else {
			button = document.querySelector( '#wp-admin-bar-static-push > a' );
			if ( ! button ) {
				return;
			}
			label = button.querySelector( '.ab-label' );
			button.addEventListener( 'click', click );
		}
		draw();
	}

	function begin() {
		panel.classList.toggle( 'sp-dark', etch );
		document.body.append( panel );
		document.addEventListener( 'keydown', ( event ) => event.key === 'Escape' && close() );
		attach();
		if ( etch ) { // Etch draws its bar late, and again when the view changes.
			new MutationObserver( attach ).observe( document.body, { childList: true, subtree: true } );
		}
		check();
		// Look again when something was saved here (Etch and the block editor use the REST API) or in another tab.
		let timer;
		new PerformanceObserver( ( seen ) => {
			if ( seen.getEntries().some( ( e ) => [ 'fetch', 'xmlhttprequest' ].includes( e.initiatorType ) && /\/wp-json\/|rest_route=/.test( e.name ) ) ) {
				clearTimeout( timer );
				timer = setTimeout( check, 1500 );
			}
		} ).observe( { type: 'resource' } );
		document.addEventListener( 'visibilitychange', () => document.hidden || check() );
	}

	document.readyState === 'loading' ? document.addEventListener( 'DOMContentLoaded', begin ) : begin();
} )();
