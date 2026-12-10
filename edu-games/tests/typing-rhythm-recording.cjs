const assert = require( 'node:assert/strict' );
const chart = require( '../assets/typing/tracks/keep-moving.json' );
module.exports = async ( browser ) => {
	const page = await browser.newPage(),
		requests = [],
		workers = [],
		errors = [];
	try {
		page.on( 'pageerror', ( e ) => errors.push( e.message ) );
		page.on( 'worker', ( w ) => workers.push( w.url() ) );
		page.on( 'request', ( r ) => {
			if ( r.url().includes( '/tracks/' ) ) {
				requests.push( r.url() );
			}
		} );
		await page.addInitScript( () => {
			const start = AudioBufferSourceNode.prototype.start;
			AudioBufferSourceNode.prototype.start = function (
				when,
				offset,
				...rest
			) {
				if ( this.buffer.duration > 130 ) {
					window.issued = {
						when,
						offset,
						rate: this.playbackRate.value,
						ctx: this.context,
					};
				}
				return start.call( this, when, offset, ...rest );
			};
		} );
		await page.goto( process.env.RHYTHM_URL );
		const panel = page.locator( '.et-rhythm' ),
			r = ( k ) => panel.locator( '[data-r="' + k + '"]' );
		const pick = panel.locator( '[data-song="keep-moving"]' ),
			sample = panel.locator( '[data-preview="keep-moving"]' );
		assert.equal(
			await r( 'library' )
				.locator( '[data-song]' )
				.first()
				.getAttribute( 'data-song' ),
			'one-more-stop'
		);
		assert.equal( requests.length, 0 );
		await page.route(
			'**/tracks/keep-moving.json',
			( route ) => route.fulfill( { status: 503, body: '' } ),
			{ times: 1 }
		);
		await pick.click();
		await page.waitForFunction( () =>
			document
				.querySelector( '[data-r=notice]' )
				.textContent.includes( '다시 선택' )
		);
		assert( await pick.isEnabled() );
		await sample.click();
		await page.waitForFunction( () => window.issued?.offset > 1 );
		assert.equal(
			await page.evaluate( () => window.issued.offset ),
			chart.previewMs / 1000
		);
		await sample.click();
		const fetched = requests.length;
		await pick.click();
		await r( 'deck' ).waitFor();
		assert.equal( await r( 'title' ).textContent(), '우린 멈추지 않아' );
		for ( const level of [ 'normal', 'expert', 'easy' ] ) {
			await r( 'level' ).selectOption( level, { force: true } );
		}
		await r( 'rate' ).selectOption( '0.85', { force: true } );
		await r( 'play' ).click();
		await page.waitForFunction(
			() => Math.abs( window.issued?.rate - 0.85 ) < 1e-5
		);
		// Hit the first authored note against the real audio clock, not a mocked animation timer.
		await page.evaluate(
			async ( { first, key } ) => {
				const { ctx, when, rate } = window.issued,
					board = document.querySelector( '[data-r=board]' );
				const due = when + first / ( 1000 * rate );
				await new Promise( ( resolve ) => {
					const check = () => {
						if ( ctx.currentTime < due ) {
							return requestAnimationFrame( check );
						}
						for ( const type of [ 'keydown', 'keyup' ] ) {
							board.dispatchEvent(
								new KeyboardEvent( type, {
									key,
									code: 'Key' + key,
									bubbles: true,
								} )
							);
						}
						resolve();
					};
					check();
				} );
			},
			{
				first: chart.levels.easy[ 0 ][ 0 ],
				key: 'ASDFGHJKL'[ chart.levels.easy[ 0 ][ 1 ] ],
			}
		);
		assert.notEqual( await r( 'score' ).textContent(), '0' );
		const before = await r( 'score' ).textContent();
		await r( 'play' ).click();
		assert.equal( await panel.getAttribute( 'data-state' ), 'paused' );
		await r( 'play' ).click();
		await page.waitForFunction(
			() =>
				window.issued.offset > 1 &&
				Math.abs( window.issued.rate - 0.85 ) < 1e-5
		);
		assert.equal( await r( 'score' ).textContent(), before );
		assert.equal( requests.length, fetched );
		assert.deepEqual( workers, [] );
		assert.deepEqual( errors, [] );
		console.log(
			'PASS: packaged MP3, authored beat chart, retry, preview cache, real-clock hit and resume.'
		);
	} finally {
		await page.close();
	}
};
