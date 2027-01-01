// Sends a form without leaving the page. Without this script the form still works, on a page of its own.
document.addEventListener( 'submit', async ( event ) => {
	const form = event.target;
	if ( ! form.matches( 'form[data-static-form]' ) ) {
		return;
	}
	event.preventDefault();
	if ( form.getAttribute( 'aria-busy' ) === 'true' ) {
		return;
	}
	let status = form.querySelector( '[data-form-status]' );
	if ( ! status ) {
		status = document.createElement( 'p' );
		status.dataset.formStatus = '';
		form.append( status );
	}
	status.setAttribute( 'role', 'status' );
	const show = ( state, text ) => {
		form.dataset.formState = state;
		status.textContent = text;
	};
	form.setAttribute( 'aria-busy', 'true' );
	show( 'sending', form.dataset.sending );
	try {
		const response = await fetch( form.getAttribute( 'action' ), { method: 'POST', body: new FormData( form ), headers: { Accept: 'application/json' } } );
		const result = await response.json();
		show( result.ok ? 'success' : 'error', result.message );
		if ( result.ok ) {
			form.reset();
		}
	} catch {
		show( 'error', form.dataset.error );
	}
	form.removeAttribute( 'aria-busy' );
	status.scrollIntoView( { block: 'nearest' } );
} );
