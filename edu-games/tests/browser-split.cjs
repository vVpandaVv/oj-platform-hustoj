const assert = require( 'node:assert/strict' ),
	fs = require( 'node:fs' ),
	path = require( 'node:path' );
const { playwright, startPreview } = require( './preview-support.cjs' );
const { chromium } = playwright();
const runtime = path.resolve( __dirname, '../../_notes/tmp/edu-split-preview' );
const out = process.env.SPLIT_SCREENSHOTS || runtime;
fs.mkdirSync( out, {
	recursive: true,
} );
async function main() {
	const preview = await startPreview(),
		base = preview.split;
	const browser = await chromium
			.launch( {
				headless: true,
				executablePath:
					process.env.BROWSER_EXECUTABLE ||
					'C:/Users/user/AppData/Local/ms-playwright/chromium_headless_shell-1223/chrome-headless-shell-win64/chrome-headless-shell.exe',
			} )
			.catch( async ( error ) => {
				await preview.close();
				throw error;
			} ),
		context = await browser.newContext( {
			viewport: {
				width: 1280,
				height: 800,
			},
		} ),
		page = await context.newPage(),
		errors = [];
	let checks = 0;
	page.on( 'pageerror', ( e ) => errors.push( e.message ) );
	page.setDefaultTimeout( 12000 );
	const lab = () => page.locator( '[data-concept-lab]' ),
		game = () => page.locator( '[data-edu-arcade]' );
	const state = () => game().evaluate( ( r ) => r.__Arcade.state ),
		wait = () =>
			page.waitForFunction(
				() =>
					! document.querySelector( '[data-edu-arcade]' ).__Arcade
						.pending
			);
	const check = async () => {
		const overflow = await page.evaluate(
			() => document.documentElement.scrollWidth - innerWidth
		);
		assert( overflow <= 1, 'horizontal overflow ' + overflow );
		checks++;
	};
	try {
		await page.goto( base + '/oj-addons/oj-concept-lab/activities' );
		await page.waitForSelector( '.cl-activity' );
		assert.equal( await page.locator( '.cl-activity' ).count(), 11 );
		checks++;
		const activities = await lab().evaluate( ( r ) =>
			Object.keys( r.__ConceptLab.cfg.activities )
		);
		let samples = 0;
		for ( const id of activities ) {
			await page.goto( base + '/?activity=' + id );
			await page.waitForSelector( '[data-cl-board]' );
			const n = await lab().evaluate(
				( r ) => r.__ConceptLab.bank.length
			);
			samples += n;
			for ( let i = 0; i < n; i++ ) {
				await page
					.locator( '[data-field=example]' )
					.selectOption( String( i ) );
				assert(
					( await page.locator( '[data-cl-board]' ).innerHTML() )
						.length > 100
				);
				checks++;
				if ( await page.locator( 'canvas' ).count() ) {
					const colored = await page
						.locator( 'canvas' )
						.evaluate( ( c ) => {
							const d = c
								.getContext( '2d' )
								.getImageData( 0, 0, c.width, c.height ).data;
							for (
								let iLocal = 3;
								iLocal < d.length;
								iLocal += 4
							) {
								if ( d[ iLocal ] ) {
									return true;
								}
							}
							return false;
						} );
					assert( colored, 'nonblank chart ' + id + ' ' + i );
					checks++;
				}
			}
			await check();
			await page.setViewportSize( {
				width: 390,
				height: 844,
			} );
			await check();
			await page.screenshot( {
				path: path.join( out, 'concept-' + id + '-mobile.png' ),
				fullPage: true,
			} );
			await page.setViewportSize( {
				width: 1280,
				height: 800,
			} );
		}
		assert.equal( samples, 156 );
		checks++;
		console.log(
			'Concept banks: ' + samples + ' examples, 11 activities rendered.'
		);
		await page.goto( base + '/?activity=network-routing' );
		await page.locator( '[data-cl=route][data-id=X]' ).click();
		await page.locator( '[data-cl=route][data-id=A]' ).click();
		assert.equal(
			await lab().evaluate( ( r ) => r.__ConceptLab.route().cost ),
			6
		);
		await page.locator( '[data-cl=route-cancel]' ).click();
		assert.deepEqual(
			await lab().evaluate( ( r ) => r.__ConceptLab.s.path ),
			[ 'S' ]
		);
		checks += 2;
		await page.locator( '[data-cl=route][data-id=Y]' ).click();
		await page.locator( '[data-cl=route][data-id=B]' ).click();
		await page.locator( '[data-cl=route][data-id=A]' ).click();
		await page.locator( '[data-cl=send]' ).click();
		const receipt = await lab().evaluate(
			( r ) => r.__ConceptLab.s.receipts[ 0 ]
		);
		assert.equal( receipt.cost, 6 );
		assert.deepEqual( receipt.path, [ 'S', 'Y', 'B', 'A' ] );
		assert( await page.locator( '[data-cl=undo]' ).isDisabled() );
		assert.deepEqual(
			await lab().evaluate( ( r ) => r.__ConceptLab.s.receipts[ 0 ] ),
			receipt
		);
		assert.equal(
			await lab().evaluate( ( r ) => 'budget' in r.__ConceptLab.s ),
			false,
			'Concept experiment retains path/cost receipts without invented game resources'
		);
		checks += 2;
		await page.screenshot( {
			path: path.join( out, 'concept-network.png' ),
			fullPage: true,
		} );
		await page.goto( base + '/?activity=data-structure-lab' );
		await page.locator( '[data-field=example]' ).selectOption( '0' );
		for ( const v of [ 'A', 'B' ] ) {
			await page.locator( '[data-entry=value]' ).fill( v );
			await page.locator( '[data-cl=push]' ).click();
		}
		await page.locator( '[data-cl=pop]' ).click();
		assert.deepEqual(
			await lab().evaluate( ( r ) => r.__ConceptLab.s.output ),
			[ 'B' ]
		);
		await page.locator( '[data-cl=undo]' ).click();
		assert.equal( await page.locator( '.cl-token' ).count(), 2 );
		checks += 2;
		await page.goto( base + '/?activity=run-length-encoding' );
		await page.locator( '[data-entry=raw]' ).fill( 'AAAABBBCCCCD' );
		await page.locator( '[data-cl=raw]' ).click();
		const encoded = page.locator( '[aria-label="처리된 부호"]' ),
			decoded = page.locator( '[aria-label="복호화 결과"]' );
		await page.locator( '[data-cl=run-step]' ).focus();
		await page.keyboard.press( 'Enter' );
		assert.equal(
			await lab().evaluate( ( r ) => r.__ConceptLab.s.runCount ),
			1
		);
		assert.equal( await encoded.textContent(), '4A' );
		const conceptMenu = page.getByRole( 'button', {
			name: '체험 메뉴',
			exact: true,
		} );
		await conceptMenu.click();
		await page
			.getByRole( 'button', { name: '부호화 과정', exact: true } )
			.click();
		assert.deepEqual(
			await page
				.getByRole( 'table', { name: '부호화 과정' } )
				.locator( 'tbody td' )
				.allTextContents(),
			[ '0…3', 'A', '4', '4A' ]
		);
		await page.keyboard.press( 'Escape' );
		assert(
			await conceptMenu.evaluate(
				( element ) => element === element.ownerDocument.activeElement
			)
		);
		assert.deepEqual(
			await page.locator( '.cl-value.is-selected b' ).allTextContents(),
			[ 'B', 'B', 'B' ]
		);
		await page.locator( '[data-cl=undo]' ).click();
		assert.equal(
			await lab().evaluate( ( r ) => r.__ConceptLab.s.runCount ),
			0
		);
		assert.equal( await encoded.textContent(), '—' );
		await page.locator( '[data-cl=redo]' ).focus();
		await page.keyboard.press( 'Enter' );
		assert.equal(
			await lab().evaluate( ( r ) => r.__ConceptLab.s.runCount ),
			1
		);
		assert.equal( await encoded.textContent(), '4A' );
		await page.locator( '[data-cl=run-all]' ).click();
		assert.equal(
			await lab().evaluate( ( r ) => r.__ConceptLab.s.runCount ),
			4
		);
		assert.equal( await encoded.textContent(), '4A3B4C1D' );
		assert( await page.locator( '[data-cl=run-step]' ).isDisabled() );
		assert( await page.locator( '[data-cl=run-all]' ).isDisabled() );
		assert.equal( await decoded.textContent(), 'AAAABBBCCCCD' );
		await page.locator( '[data-field=decodeInput]' ).fill( '2Z1A' );
		await page
			.locator( '[data-field=decodeInput]' )
			.dispatchEvent( 'change' );
		assert.equal( await decoded.textContent(), 'ZZA' );
		await page.locator( '[data-field=decodeInput]' ).fill( '0A' );
		await page
			.locator( '[data-field=decodeInput]' )
			.dispatchEvent( 'change' );
		assert.equal(
			await decoded.textContent(),
			'형식: 개수+대문자 · 예: 4A3B'
		);
		checks += 15;
		await page.goto( base + '/?game=cipher-vault' );
		await page.waitForSelector( '[data-vault-id]' );
		assert.equal( await page.locator( '[data-vault-id]' ).count(), 24 );
		await page.locator( '[data-vault-id="0"]' ).focus();
		await page.keyboard.press( 'ArrowRight' );
		assert.equal(
			await page.evaluate(
				() =>
					document.documentElement.ownerDocument.activeElement.dataset
						.vaultId
			),
			'1'
		);
		await page.keyboard.press( 'Enter' );
		await page.waitForSelector( '[data-vault-answer]' );
		await wait();
		assert.equal( ( await state() ).active, 1 );
		checks += 3;
		await page.locator( '[data-vault-answer]' ).fill( 'WRONG' );
		await page.keyboard.press( 'Enter' );
		await wait();
		assert.equal( ( await state() ).score, 0 );
		assert.equal( ( await state() ).wrong, 1 );
		checks += 2;
		const solve = async () => {
			let s = await state();
			if ( s.problem.masked ) {
				const code = await game().evaluate(
					( r ) =>
						r.__Arcade.cfg.codebook[
							r.__Arcade.state.problem.backup.symbol
						]
				);
				await page.locator( '[data-vault-code]' ).fill( code );
				await page.keyboard.press( 'Enter' );
				await wait();
				s = await state();
			}
			const answer = await game().evaluate( ( r ) => {
				const a = r.__Arcade,
					p = a.state.problem,
					book = a.cfg.codebook,
					inverse = Object.fromEntries(
						Object.entries( book ).map( ( [ k, v ] ) => [ v, k ] )
					);
				return p.mode === 'encode'
					? p.packets
							.map(
								( x ) =>
									book[ x.value === '공백' ? ' ' : x.value ]
							)
							.join( ' ' )
					: p.packets.map( ( x ) => inverse[ x.value ] ).join( '' );
			} );
			await page.locator( '[data-vault-answer]' ).fill( answer );
			await page.keyboard.press( 'Enter' );
			await wait();
		};
		await solve();
		assert( ( await state() ).score > 0 );
		assert.notEqual(
			await page.evaluate(
				() =>
					document.documentElement.ownerDocument.activeElement.dataset
						.vaultId
			),
			undefined
		);
		await page.screenshot( {
			path: path.join( out, 'vault-desktop.png' ),
		} );
		checks += 2;
		const token = ( await state() ).token;
		await page.reload();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-edu-arcade]' )?.__Arcade.state
					?.token
		);
		assert.equal( ( await state() ).token, token );
		assert.equal( ( await state() ).correct, 1 );
		checks += 2;
		await page.setViewportSize( {
			width: 390,
			height: 844,
		} );
		await page.waitForTimeout( 100 );
		await check();
		assert.equal(
			await page.locator( '[data-vault-id]:visible' ).count(),
			12
		);
		await page.locator( '[data-vault-page="1"]' ).click();
		assert( await page.locator( '[data-vault-id="12"]' ).isVisible() );
		await page.screenshot( {
			path: path.join( out, 'vault-mobile.png' ),
		} );
		checks += 2;
		await page.setViewportSize( {
			width: 1280,
			height: 800,
		} );
		for ( let i = 0; i < 24; i++ ) {
			const s = await state();
			if ( s.vaults[ i ].opened ) {
				continue;
			}
			await page.locator( `[data-vault-id="${ i }"]` ).click();
			await wait();
			await solve();
		}
		assert.equal( ( await state() ).status, 'finished' );
		assert.equal( ( await state() ).correct, 24 );
		await page.locator( '[data-eg-panel-open=arcade-records]' ).click();
		await page.getByRole( 'dialog', { name: '순위와 내 기록' } ).waitFor();
		await page
			.getByRole( 'heading', { name: '오늘의 완주 순위' } )
			.waitFor();
		await page.waitForSelector( '.ea-record-table tbody tr' );
		assert(
			( await page.locator( '.ea-record-table' ).innerText() ).includes(
				'Test student'
			)
		);
		checks += 3;
		await page.goto( base + '/?game=dance-bot' );
		await page.locator( '[data-ea=start]' ).click();
		await wait();
		for ( let round = 0; round < 8; round++ ) {
			const s = await state(),
				target = s.target;
			let period = target.length;
			for ( let n = 1; n < target.length; n++ ) {
				if (
					target.length % n === 0 &&
					target.every( ( v, i ) => v === target[ i % n ] )
				) {
					period = n;
					break;
				}
			}
			for ( const m of target.slice( 0, period ) ) {
				await page.locator( `[data-dance-add="${ m }"]` ).click();
			}
			await page
				.locator( '[data-dance-repeat="0"]' )
				.fill( String( target.length / period ) );
			await page
				.locator( '[data-dance-repeat="0"]' )
				.dispatchEvent( 'change' );
			if ( round === 0 ) {
				await page.locator( '[data-ea=run]' ).click();
				await page.waitForTimeout( 400 );
				await page.screenshot( {
					path: path.join( out, 'dance-running.png' ),
				} );
			} else {
				await page.locator( '[data-ea=run]' ).click();
			}
			await page.waitForFunction(
				( n ) =>
					document.querySelector( '[data-edu-arcade]' ).__Arcade.state
						?.correct === n,
				round + 1,
				{
					timeout: 18000,
				}
			);
			assert( ( await state() ).lastResult.correct );
			checks++;
			if ( round < 7 ) {
				await page.locator( '[data-ea=next]' ).click();
				await wait();
			}
		}
		assert.equal( ( await state() ).status, 'finished' );
		assert( ( await state() ).score > 0 );
		await page.screenshot( {
			path: path.join( out, 'dance-finished.png' ),
		} );
		checks += 2;
		await page.goto( base + '/?game=cipher-team' );
		await page.locator( '[data-eg-panel-open=team-create]' ).click();
		await page.waitForSelector( '[data-bt-form=create]' );
		await page
			.getByRole( 'button', { name: '다음: 경기 설정', exact: true } )
			.click();
		await page.locator( '[data-bt-form=create] [type=submit]' ).click();
		await page.waitForSelector( '[data-bt=practice-start]' );
		await page.locator( '[data-bt=practice-start]' ).click();
		await page.waitForFunction(
			() =>
				document.querySelector( '[data-binary-team]' ).__BinaryTeam.room
					?.status === 'playing'
		);
		await page.waitForSelector( '[data-vault-id]' );
		assert.equal( await page.locator( '[data-vault-id]' ).count(), 24 );
		assert.equal( await page.locator( '[data-vt-item]' ).count(), 5 );
		checks += 2;
		await page.waitForTimeout( 3200 );
		await page.locator( '[data-vault-id]:not([disabled])' ).first().click();
		await page.waitForSelector( '[data-vault-answer]' );
		await page.locator( '[data-vault-answer]' ).fill( 'DRAFT' );
		await page.waitForTimeout( 2200 );
		assert.equal(
			await page.locator( '[data-vault-answer]' ).inputValue(),
			'DRAFT'
		);
		await page.screenshot( {
			path: path.join( out, 'vault-team.png' ),
		} );
		checks++;
		assert.deepEqual( errors, [] );
		console.log(
			'PASS: ' + checks + ' split concept/game browser checks.'
		);
	} finally {
		await browser.close();
		await preview.close();
	}
}
main().catch( ( e ) => {
	console.error( e );
	process.exitCode = 1;
} );
