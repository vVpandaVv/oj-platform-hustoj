const assert = require( 'node:assert/strict' );
function wav( bpm ) {
	const rate = 16000,
		seconds = 12,
		buf = Buffer.alloc( 44 + seconds * rate * 2 );
	buf.write( 'RIFF' );
	buf.writeUInt32LE( buf.length - 8, 4 );
	buf.write( 'WAVEfmt ', 8 );
	buf.writeUInt32LE( 16, 16 );
	buf.writeUInt16LE( 1, 20 );
	buf.writeUInt16LE( 1, 22 );
	buf.writeUInt32LE( rate, 24 );
	buf.writeUInt32LE( rate * 2, 28 );
	buf.writeUInt16LE( 2, 32 );
	buf.writeUInt16LE( 16, 34 );
	buf.write( 'data', 36 );
	buf.writeUInt32LE( buf.length - 44, 40 );
	if ( bpm ) {
		for ( let i = 0; i < rate * seconds; i++ ) {
			const t = i / rate - 0.38,
				phase = t % ( 60 / bpm );
			if ( t < 0 || phase > 0.09 ) {
				continue;
			}
			buf.writeInt16LE(
				Math.round(
					24000 *
						Math.sin( phase * 2 * Math.PI * 160 ) *
						Math.exp( -phase * 45 )
				),
				44 + i * 2
			);
		}
	}
	return buf;
}
module.exports = async ( browser ) => {
	const page = await browser.newPage(),
		errors = [],
		writes = [];
	page.on( 'pageerror', ( e ) => errors.push( e.message ) );
	await page.goto( process.env.RHYTHM_URL );
	page.on( 'request', ( req ) => {
		if ( req.method() === 'POST' ) {
			writes.push( req.url() );
		}
	} );
	const panel = page.locator( '.et-rhythm' ),
		r = ( k ) => panel.locator( '[data-r="' + k + '"]' );
	for ( const bpm of [ 90, 136 ] ) {
		if ( bpm === 136 ) {
			await r( 'back' ).click();
		}
		await r( 'file' ).setInputFiles( {
			name: 'beat-' + bpm + '.wav',
			mimeType: 'audio/wav',
			buffer: wav( bpm ),
		} );
		await page.waitForFunction(
			() => ! document.querySelector( '[data-r=play]' ).disabled
		);
		assert.equal(
			await r( 'title' ).textContent(),
			'beat-' + bpm,
			await r( 'notice' ).textContent()
		);
		const detected = Number(
			( await r( 'tempo' ).textContent() ).match( /[\d.]+/ )[ 0 ]
		);
		assert(
			Math.abs( detected - bpm ) < 3,
			'detected ' + detected + ' for ' + bpm
		);
	}
	await r( 'layout' ).selectOption( 'digits', { force: true } );
	await r( 'rate' ).selectOption( '0.85', { force: true } );
	await r( 'scroll' ).focus();
	await page.keyboard.press( 'ArrowRight' );
	assert.equal( await r( 'speedLabel' ).textContent(), '1.1×' );
	assert.equal( await r( 'title' ).textContent(), 'beat-136' );
	await r( 'play' ).click();
	await page.waitForFunction(
		() => document.querySelector( '.et-rhythm' ).dataset.state === 'playing'
	);
	await page.waitForFunction( () =>
		document
			.querySelector( '[data-r=cue]' )
			.textContent.includes( '/ 15초' )
	);
	await r( 'play' ).click();
	assert.equal( await panel.getAttribute( 'data-state' ), 'paused' );
	await r( 'play' ).click();
	await r( 'sound' ).click();
	assert.equal( await r( 'sound' ).getAttribute( 'aria-pressed' ), 'false' );
	await page.waitForFunction(
		() => document.querySelector( '.et-rhythm' ).dataset.state === 'done',
		null,
		{ timeout: 21000 }
	);
	await r( 'back' ).click();
	await r( 'file' ).setInputFiles( {
		name: 'silence.wav',
		mimeType: 'audio/wav',
		buffer: wav( 0 ),
	} );
	await page.waitForFunction(
		() => ! document.querySelector( '[data-r=play]' ).disabled
	);
	assert.match( await r( 'notice' ).textContent(), /박자/ );
	assert.equal( await r( 'title' ).textContent(), 'beat-136' );
	assert.equal( await r( 'library' ).locator( '[data-song]' ).count(), 8 );
	await r( 'library' ).locator( '[data-song="one-more-stop"]' ).click();
	await r( 'deck' ).waitFor();
	assert.equal( await r( 'title' ).textContent(), '한 정거장 더' );
	assert.deepEqual( errors, [] );
	assert.deepEqual( writes, [] );
	await page.close();
};
