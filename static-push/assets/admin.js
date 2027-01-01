( () => {
	const { call, follow, running, el, names, zip, state: first } = window.staticPush;
	const box = document.getElementById( 'sp-status' );
	const buttons = [ ...document.querySelectorAll( '[data-publish]' ) ];
	const wasDisabled = new Map( buttons.map( ( b ) => [ b, b.disabled ] ) );

	const button = ( text, run, primary = false ) => el( 'button', { type: 'button', className: primary ? 'button button-primary' : 'button', textContent: text, onclick: run } );
	const list = ( items ) => el( 'ul', {}, ...items.map( ( text ) => el( 'li', { textContent: text } ) ) );

	function show( s ) {
		buttons.forEach( ( b ) => ( b.disabled = running( s ) || s.stage === 'ask' || wasDisabled.get( b ) ) );
		box.hidden = s.stage === 'none';
		box.dataset.stage = s.stage;
		const title = el( 'h2', { textContent: s.message } );
		const parts = [ title ];
		if ( running( s ) ) {
			parts.push( el( 'progress', { max: 100, value: s.percent, ariaLabel: 'Progress' } ) );
			parts.push( el( 'div', { className: 'sp-row' }, button( 'Cancel', () => act( 'cancel' ) ), el( 'span', { className: 'sp-help', textContent: 'Keep this page open.' } ) ) );
		} else if ( s.stage === 'ask' ) {
			title.textContent = s.destination === 'zip' ? 'Before the zip is made' : 'Before this goes live';
			parts.push( list( s.questions ), el( 'div', { className: 'sp-row' }, button( s.destination === 'zip' ? 'Make it anyway' : 'Publish anyway', () => act( 'accept' ), true ), button( 'Cancel', () => act( 'cancel' ) ) ) );
		} else if ( s.stage === 'failed' ) {
			title.textContent = `Not published to ${ names[ s.destination ] }`;
			parts.push( el( 'p', { textContent: s.error } ) );
		} else if ( s.stage === 'done' ) {
			parts.push( el( 'p', { textContent: `${ s.pages } pages, ${ s.files } files, ${ s.seconds } seconds.` } ) );
			const row = el( 'div', { className: 'sp-row' } );
			if ( s.destination === 'zip' ) {
				row.append( el( 'a', { className: 'button button-primary', href: zip, textContent: 'Download the zip' } ) );
			}
			Object.entries( s.links ).forEach( ( [ text, href ] ) => row.append( el( 'a', { href, target: '_blank', rel: 'noopener', textContent: text } ) ) );
			parts.push( row );
		}
		if ( s.remarks?.length ) {
			parts.push( list( s.remarks ) );
		}
		box.replaceChildren( ...parts );
	}

	const problem = ( message ) => {
		box.hidden = false;
		box.dataset.stage = 'failed';
		box.replaceChildren( el( 'h2', { textContent: 'That did not work' } ), el( 'p', { textContent: message } ) );
		buttons.forEach( ( b ) => ( b.disabled = wasDisabled.get( b ) ) );
	};

	const loop = ( s ) => follow( s, show ).catch( ( error ) => problem( error.message ) );

	async function act( action, extra ) {
		try {
			const s = await call( action, extra );
			show( s );
			loop( s );
		} catch ( error ) {
			problem( error.message );
		}
	}

	buttons.forEach( ( b ) => b.addEventListener( 'click', () => {
		buttons.forEach( ( other ) => ( other.disabled = true ) );
		act( 'start', { destination: b.dataset.publish } );
	} ) );
	show( first );
	loop( first );
} )();
