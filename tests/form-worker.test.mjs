// node --test tests/form-worker.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, copyFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const messages = { sending: '...', success: 'Takk <3', error: 'Feil', rate: 'Vent', check: 'Sjekk:', back: 'Tilbake' };
const config = {
	path: '/static-push/form', site: 'https://a.no', name: 'Site', to: 'to@a.no', from: 'from@a.no',
	forms: { f1: { name: 'Tips', lang: 'nb', messages, fields: [
		{ name: 'sted', label: 'Hva heter stedet?', type: 'text', required: true, multiple: false, max: 10 },
		{ name: 'kategori[]', label: 'Hva gjør man?', type: 'checkbox', required: false, multiple: true, max: 5000, options: [ 'Mat', 'Vin' ] },
		{ name: 'email', label: 'E-post', type: 'email', required: false, multiple: false, max: 254 },
	] } },
};
const dir = mkdtempSync( join( tmpdir(), 'sp-' ) );
writeFileSync( join( dir, 'package.json' ), '{"type":"module"}' );
writeFileSync( join( dir, 'form-config.js' ), `export default ${ JSON.stringify( config ) };` );
copyFileSync( new URL( '../static-push/assets/form-worker.js', import.meta.url ), join( dir, 'form-worker.js' ) );
const worker = ( await import( join( dir, 'form-worker.js' ) ) ).default;

async function post( fields, { headers = {}, allow = true, fail = false, json = true } = {} ) {
	const sent = [];
	const body = new FormData();
	for ( const [ k, v ] of [ [ '_form', 'f1' ], [ '_page', '/tips-oss/' ], ...fields ] ) {
		body.append( k, v );
	}
	const request = new Request( 'https://a.no/static-push/form', { method: 'POST', body, headers: { Origin: 'https://a.no', ...( json ? { Accept: 'application/json' } : {} ), ...headers } } );
	const env = { LIMIT: { limit: async () => ( { success: allow } ) }, EMAIL: { send: async ( m ) => { if ( fail ) { throw new Error( 'no' ); } sent.push( m ); } }, ASSETS: { fetch: async () => new Response( 'file' ) } };
	const response = await worker.fetch( request, env );
	return { status: response.status, text: await response.text(), sent };
}

test( 'sends a readable email that can be answered', async () => {
	const r = await post( [ [ 'sted', ' Bar ' ], [ 'kategori[]', 'Mat' ], [ 'kategori[]', 'Vin' ], [ 'email', 'x@y.no' ], [ 'extra', 'ignored' ] ] );
	assert.equal( r.status, 200 );
	assert.deepEqual( r.sent, [ { to: 'to@a.no', from: { email: 'from@a.no', name: 'Site' }, subject: 'Tips: Bar', replyTo: 'x@y.no', text: 'Hva heter stedet?\nBar\n\nHva gjør man?\nMat, Vin\n\nE-post\nx@y.no\n\n--\nhttps://a.no/tips-oss/' } ] );
} );
test( 'refuses missing, too long, unknown and malformed values', async () => {
	for ( const fields of [ [], [ [ 'sted', 'x'.repeat( 11 ) ] ], [ [ 'sted', 'a' ], [ 'kategori[]', 'Annet' ] ], [ [ 'sted', 'a' ], [ 'email', 'a@b.no, c@d.no' ] ] ] ) {
		const r = await post( fields );
		assert.equal( r.status, 422 );
		assert.equal( r.sent.length, 0 );
	}
} );
test( 'a robot that fills the hidden field is told it worked, but nothing is sent', async () => {
	const r = await post( [ [ 'sted', 'a' ], [ '_contact_url', 'http://spam' ] ] );
	assert.deepEqual( [ r.status, r.sent.length ], [ 200, 0 ] );
} );
test( 'refuses other sites, too many messages, big bodies and unknown forms', async () => {
	assert.equal( ( await post( [ [ 'sted', 'a' ] ], { headers: { Origin: 'https://evil.no' } } ) ).status, 403 );
	assert.equal( ( await post( [ [ 'sted', 'a' ] ], { allow: false } ) ).status, 429 );
	assert.equal( ( await post( [ [ 'sted', 'a'.repeat( 70000 ) ] ] ) ).status, 413 );
	const body = new URLSearchParams( { _form: '__proto__' } );
	assert.equal( ( await worker.fetch( new Request( 'https://a.no/static-push/form', { method: 'POST', body, headers: { Origin: 'https://a.no' } } ), {} ) ).status, 400 );
} );
test( 'says so when the email could not be sent', async () => {
	const r = await post( [ [ 'sted', 'a' ] ], { fail: true } );
	assert.deepEqual( [ r.status, JSON.parse( r.text ).ok ], [ 502, false ] );
} );
test( 'without JavaScript the answer is a page, with text escaped', async () => {
	const r = await post( [ [ 'sted', 'a' ] ], { json: false } );
	assert.match( r.text, /<!doctype html>.*Takk &#60;3/s );
} );
test( 'everything else is a plain file', async () => {
	assert.equal( await ( await worker.fetch( new Request( 'https://a.no/x' ), { ASSETS: { fetch: async () => new Response( 'file' ) } } ) ).text(), 'file' );
} );
