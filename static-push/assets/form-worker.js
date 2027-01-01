// Runs inside the site's own Worker on Cloudflare. It only answers the form address; everything else is a
// plain file. Nothing is stored: a message is emailed, or the visitor is told it was not sent.
import config from './form-config.js';

const MAX_BYTES = 64 * 1024;
const escape = ( text ) => text.replace( /[&<>"']/g, ( c ) => `&#${ c.charCodeAt( 0 ) };` );
const oneLine = ( text ) => text.replace( /\s+/g, ' ' ).trim();

export default {
	async fetch( request, env ) {
		if ( new URL( request.url ).pathname !== config.path ) {
			return env.ASSETS.fetch( request );
		}
		if ( request.method !== 'POST' ) {
			return new Response( null, { status: 405, headers: { Allow: 'POST' } } );
		}
		// Only from our own pages.
		if ( request.headers.get( 'Origin' ) !== new URL( request.url ).origin ) {
			return new Response( 'Forbidden', { status: 403 } );
		}
		let data;
		try {
			const bytes = await readLimited( request );
			if ( ! bytes ) {
				return new Response( 'Too large', { status: 413 } );
			}
			data = await new Response( bytes, { headers: { 'Content-Type': request.headers.get( 'Content-Type' ) || '' } } ).formData();
		} catch {
			return new Response( 'Bad request', { status: 400 } );
		}
		const form = Object.hasOwn( config.forms, String( data.get( '_form' ) ) ) ? config.forms[ data.get( '_form' ) ] : null;
		if ( ! form ) {
			return new Response( 'Unknown form', { status: 400 } );
		}
		const say = ( status, message ) => answer( request, form, status, message );
		if ( data.get( '_contact_url' ) ) {
			return say( 200, form.messages.success ); // A field people don't see: this is a robot.
		}
		const { values, wrong } = read( form, data );
		if ( wrong.length ) {
			return say( 422, `${ form.messages.check } ${ wrong.join( ', ' ) }` );
		}
		const { success: allowed } = await env.LIMIT.limit( { key: request.headers.get( 'CF-Connecting-IP' ) || 'unknown' } );
		if ( ! allowed ) {
			return say( 429, form.messages.rate );
		}
		try {
			await env.EMAIL.send( compose( form, values, String( data.get( '_page' ) || '' ) ) );
		} catch ( error ) {
			console.error( 'Form email not sent:', error.code || error.name, error.message );
			return say( 502, form.messages.error );
		}
		return say( 200, form.messages.success );
	},
};

async function readLimited( request ) {
	const chunks = [];
	let size = 0;
	for await ( const chunk of request.body ?? [] ) {
		size += chunk.byteLength;
		if ( size > MAX_BYTES ) {
			return null;
		}
		chunks.push( chunk );
	}
	return new Blob( chunks );
}

/** Takes only the fields the page has, and checks them the way the browser does. */
function read( form, data ) {
	const values = [];
	const wrong = [];
	for ( const field of form.fields ) {
		const got = data.getAll( field.name ).filter( ( v ) => typeof v === 'string' ).map( ( v ) => v.trim() ).filter( Boolean );
		const value = field.multiple ? got : got.slice( 0, 1 );
		const bad =
			( field.required && ! value.length ) ||
			value.some( ( v ) => v.replace( /\r\n/g, '\n' ).length > field.max ) ||
			( field.options && value.some( ( v ) => ! field.options.includes( v ) ) ) ||
			( field.type === 'email' && value.some( ( v ) => ! /^[^\s@<>,;]+@[^\s@<>,;]+\.[^\s@<>,;]+$/.test( v ) ) );
		if ( bad ) {
			wrong.push( field.label );
		} else if ( value.length ) {
			values.push( { ...field, value: value.join( ', ' ) } );
		}
	}
	return { values, wrong };
}

function compose( form, values, page ) {
	const text = values.map( ( f ) => `${ f.label }\n${ f.value }` ).join( '\n\n' );
	const from = page.startsWith( '/' ) ? `\n\n--\n${ config.site }${ oneLine( page ).slice( 0, 200 ) }` : '';
	const message = {
		to: config.to,
		from: { email: config.from, name: config.name },
		subject: oneLine( `${ form.name }: ${ values[ 0 ]?.value ?? '' }` ).slice( 0, 120 ),
		text: text + from,
	};
	const email = values.find( ( f ) => f.type === 'email' );
	if ( email ) {
		message.replyTo = email.value;
	}
	return message;
}

/** JSON for our script; a small page for visitors without JavaScript. */
function answer( request, form, status, message ) {
	const headers = { 'Cache-Control': 'no-store', 'X-Robots-Tag': 'noindex' };
	if ( ( request.headers.get( 'Accept' ) || '' ).includes( 'application/json' ) ) {
		return Response.json( { ok: status === 200, message }, { status, headers } );
	}
	const back = status === 200 ? `<a href="/">${ escape( config.name ) }</a>` : `<a href="javascript:history.back()">${ escape( form.messages.back ) }</a>`;
	return new Response(
		`<!doctype html><html lang="${ escape( form.lang ) }"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>${ escape( form.name ) }</title><body style="font:1.125rem/1.5 system-ui;max-width:36rem;margin:15vh auto;padding:0 1.5rem"><p>${ escape( message ) }</p><p>${ back }</p></body></html>`,
		{ status, headers: { ...headers, 'Content-Type': 'text/html; charset=utf-8' } }
	);
}
