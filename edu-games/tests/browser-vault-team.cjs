const assert = require( 'node:assert/strict' ),
	path = require( 'node:path' );
module.exports = async ( {
	browser,
	base,
	out,
	user,
	state,
	done,
	advance,
	wsMode,
	setup,
} ) => {
	let checks = 0;
	const poll = ( p ) =>
		p
			.locator( '[data-binary-team]' )
			.evaluate( ( r ) => r.__BinaryTeam.poll() );
	const settled = async ( p ) => {
		await done( p );
		await p.waitForFunction(
			() =>
				! document.querySelector( '[data-binary-team]' ).__BinaryTeam
					.cardBoard.board?.sending
		);
	};
	const command = async ( p, move ) => {
		await p
			.locator( '[data-binary-team]' )
			.evaluate( ( r, m ) => r.__BinaryTeam.command( m ), move );
		await done( p );
	};
	const room = setup( {
		title: '금고 협력 검증',
		teams: 2,
		capacity: 6,
		duration: 180,
		difficulty: 'standard',
		mode: 'official',
		assignment: 'auto',
		participate: false,
		op: 'vault-classroom-test',
	} );
	await advance( room.startedAt + 1000 );
	const a = await user( 1 ),
		b = await user( 3 ),
		enemy = await user( 2 );
	for ( const p of [ a, b, enemy ] ) {
		await p.locator( '[data-binary-team]' ).evaluate( ( r, code ) => {
			r.__BinaryTeam.code = code;
			return r.__BinaryTeam.poll();
		}, room.code );
		await p.waitForSelector( '[data-vault-id]' );
	}
	assert.equal( ( await state( a ) ).myTeam, ( await state( b ) ).myTeam );
	assert.notEqual(
		( await state( a ) ).myTeam,
		( await state( enemy ) ).myTeam
	);
	assert.equal( await a.locator( '[data-vault-id]' ).count(), 48 );
	checks += 3;
	if ( wsMode ) {
		for ( const p of [ a, b, enemy ] ) {
			await p.waitForFunction(
				() =>
					document.querySelector( '[data-binary-team]' ).__BinaryTeam
						.socket?.ready
			);
		}
		checks++;
	}
	assert.equal(
		await a.evaluate(
			() =>
				document.documentElement.ownerDocument.activeElement.dataset
					.vaultId
		),
		'0'
	);
	await a.keyboard.press( 'Enter' );
	await done( a );
	await b.waitForFunction(
		() => document.querySelector( '[data-vault-id="0"]' )?.disabled
	);
	assert.equal( ( await state( b ) ).board.problem, null );
	assert.equal( ( await state( enemy ) ).board.problem, null );
	checks += 3;
	const answer = await a.locator( '[data-binary-team]' ).evaluate( ( r ) => {
		const t = r.__BinaryTeam,
			p = t.room.board.problem,
			inv = Object.fromEntries(
				Object.entries( t.room.codebook ).map(
					( [ aLocal, bLocal ] ) => [ bLocal, aLocal ]
				)
			);
		return p.packets.map( ( x ) => inv[ x.value ] ).join( '' );
	} );
	await a.locator( '[data-vault-answer]' ).fill( answer );
	await a.keyboard.press( 'Enter' );
	await done( a );
	await b.waitForFunction(
		() =>
			document.querySelector( '[data-binary-team]' ).__BinaryTeam.room
				.board.correct === 1
	);
	assert.equal( ( await state( b ) ).board.score, 100 );
	checks++;
	const target = ( await state( a ) ).targets[ 0 ],
		targetValue = `${ target.team }:${ target.vault }`;
	await a.keyboard.press( 'Alt+KeyT' );
	assert.notEqual(
		await a.locator( '[data-vt-target]' ).inputValue(),
		targetValue
	);
	await a.keyboard.press( 'Alt+Shift+KeyT' );
	assert.equal(
		await a.locator( '[data-vt-target]' ).inputValue(),
		targetValue
	);
	checks += 2;
	await a.locator( '[data-vt-target]' ).focus();
	await poll( a );
	assert(
		await a
			.locator( '[data-vt-target]' )
			.evaluate(
				( e ) =>
					e === document.documentElement.ownerDocument.activeElement
			)
	);
	checks++;
	await a.keyboard.press( 'Alt+Digit1' );
	await done( a );
	await poll( enemy );
	await enemy.keyboard.press( 'Enter' );
	await done( enemy );
	assert( ( await state( enemy ) ).board.problem.shuffled );
	assert( await enemy.locator( '[data-vault-answer]' ).isDisabled() );
	checks += 2;
	await enemy.keyboard.press( 'Enter' );
	assert.equal(
		await enemy.locator( '[aria-pressed=true][data-vault-packet]' ).count(),
		1
	);
	await enemy.keyboard.press( 'Escape' );
	assert.equal(
		await enemy.locator( '[aria-pressed=true][data-vault-packet]' ).count(),
		0
	);
	assert( ( await state( enemy ) ).board.problem.shuffled );
	checks += 3;
	let swaps = 0;
	while ( ( await state( enemy ) ).board.problem.shuffled ) {
		assert( swaps++ < 64, 'keyboard swap must make progress' );
		const packets = ( await state( enemy ) ).board.problem.packets,
			i = packets.findIndex( ( x, iLocal ) => x.position !== iLocal ),
			j = packets.findIndex( ( x ) => x.position === i );
		await enemy.keyboard.press( 'Home' );
		for ( let n = 0; n < i; n++ ) {
			await enemy.keyboard.press( 'ArrowRight' );
		}
		await enemy.keyboard.press( 'Enter' );
		await enemy.keyboard.press( 'Home' );
		for ( let n = 0; n < j; n++ ) {
			await enemy.keyboard.press( 'ArrowRight' );
		}
		await enemy.keyboard.press( 'Enter' );
		await settled( enemy );
	}
	assert( await enemy.locator( '[data-vault-answer]' ).isEnabled() );
	assert(
		await enemy
			.locator( '[data-vault-answer]' )
			.evaluate(
				( e ) =>
					e === document.documentElement.ownerDocument.activeElement
			)
	);
	checks += 2;
	await enemy.keyboard.press( 'Escape' );
	await done( enemy );
	assert.equal( ( await state( enemy ) ).board.active, null );
	checks++;
	await a.keyboard.press( 'Alt+Shift+Digit4' );
	await done( a );
	assert.equal( ( await state( a ) ).board.coins, 0 );
	assert.equal( ( await state( a ) ).board.items.shield, 1 );
	await a.keyboard.press( 'Alt+Digit4' );
	await done( a );
	assert( ( await state( a ) ).board.shield );
	checks += 3;
	await a.keyboard.press( 'Alt+Shift+Digit3' );
	assert(
		( await a.locator( '[data-bt-board-status]' ).innerText() ).includes(
			'5동전'
		)
	);
	assert.equal( ( await state( a ) ).board.items.key, 0 );
	checks += 2;
	await a.keyboard.press( 'Alt+KeyG' );
	await a.keyboard.press( 'Enter' );
	await done( a );
	const draft = a.locator( '[data-vault-answer]' );
	await draft.fill( 'KEPT' );
	await a.keyboard.press( 'Alt+KeyT' );
	assert.equal( await draft.inputValue(), 'KEPT' );
	assert(
		await draft.evaluate(
			( e ) => e === document.documentElement.ownerDocument.activeElement
		)
	);
	checks += 2;
	const before = ( await state( a ) ).board.items.erase;
	await draft.dispatchEvent( 'keydown', {
		key: '2',
		code: 'Digit2',
		altKey: true,
		isComposing: true,
	} );
	await draft.dispatchEvent( 'keydown', {
		key: '2',
		code: 'Digit2',
		altKey: true,
		repeat: true,
	} );
	assert.equal( ( await state( a ) ).board.items.erase, before );
	checks++;
	await a.keyboard.press( 'Escape' );
	await done( a );
	console.log( 'Vault shortcuts: attack/recovery and shield passed.' );
	for ( const id of [ 1, 2, 3 ] ) {
		await settled( a );
		await a.keyboard.press( 'Alt+KeyG' );
		let selected = Number(
				await a.evaluate(
					() =>
						document.documentElement.ownerDocument.activeElement
							.dataset.vaultId
				)
			),
			steps = 0;
		while ( selected !== id ) {
			assert(
				Number.isFinite( selected ) && steps++ < 48,
				'keyboard focus must reach vault ' + id + ', found ' + selected
			);
			await a.keyboard.press(
				selected < id ? 'ArrowRight' : 'ArrowLeft'
			);
			selected = Number(
				await a.evaluate(
					() =>
						document.documentElement.ownerDocument.activeElement
							.dataset.vaultId
				)
			);
		}
		await a.keyboard.press( 'Enter' );
		await settled( a );
		if ( ( await state( a ) ).board.problem.masked ) {
			const code = await a
				.locator( '[data-binary-team]' )
				.evaluate(
					( r ) =>
						r.__BinaryTeam.room.codebook[
							r.__BinaryTeam.room.board.problem.backup.symbol
						]
				);
			await a.keyboard.type( code );
			await a.keyboard.press( 'Enter' );
			await settled( a );
		}
		const answerLocal = await a
			.locator( '[data-binary-team]' )
			.evaluate( ( r ) => {
				const t = r.__BinaryTeam,
					p = t.room.board.problem,
					book = t.room.codebook,
					inv = Object.fromEntries(
						Object.entries( book ).map(
							( [ aLocalLocal, bLocalLocal ] ) => [
								bLocalLocal,
								aLocalLocal,
							]
						)
					);
				return p.mode === 'encode'
					? p.packets
							.map(
								( x ) =>
									book[ x.value === '공백' ? ' ' : x.value ]
							)
							.join( ' ' )
					: p.packets.map( ( x ) => inv[ x.value ] ).join( '' );
			} );
		await a.keyboard.press( 'Control+A' );
		await a.keyboard.press( 'Backspace' );
		await a.keyboard.type( answerLocal );
		await a.keyboard.press( 'Enter' );
		await settled( a );
		assert.equal(
			( await state( a ) ).board.active,
			null,
			'keyboard solved vault ' + id
		);
	}
	assert.equal( ( await state( a ) ).board.coins, 9 );
	await a.keyboard.press( 'Alt+Shift+Digit3' );
	await done( a );
	assert.equal( ( await state( a ) ).board.coins, 4 );
	const score = ( await state( a ) ).board.score;
	await a.keyboard.press( 'Alt+Digit3' );
	await done( a );
	assert.equal( ( await state( a ) ).board.score, score + 50 );
	checks += 3;
	await a.keyboard.press( 'Alt+Shift+Digit2' );
	await done( a );
	assert.equal( ( await state( a ) ).board.coins, 1 );
	await a.keyboard.press( 'Alt+Digit2' );
	await done( a );
	await poll( enemy );
	assert(
		( await state( enemy ) ).board.vaults.some(
			( v ) => v.effect === 'erase'
		)
	);
	checks += 2;
	await enemy.keyboard.press( 'Alt+Digit1' );
	await done( enemy );
	await poll( a );
	assert( ! ( await state( a ) ).board.shield );
	await enemy.keyboard.press( 'Alt+Digit2' );
	await done( enemy );
	await poll( a );
	assert(
		( await state( a ) ).board.vaults.some( ( v ) => v.effect === 'erase' )
	);
	await a.keyboard.press( 'Alt+Digit5' );
	await done( a );
	assert( ! ( await state( a ) ).board.vaults.some( ( v ) => v.effect ) );
	checks += 3;
	for ( const viewport of [
		{
			width: 1280,
			height: 720,
		},
		{
			width: 390,
			height: 844,
		},
	] ) {
		await a.setViewportSize( viewport );
		await a.waitForTimeout( 150 );
		await a.screenshot( {
			path: path.join( out, `vault-team-${ viewport.width }.png` ),
		} );
		const fit = await a.locator( '.eg-focus-area' ).evaluate( ( e ) => ( {
			x: e.scrollWidth - e.clientWidth,
			y: e.scrollHeight - e.clientHeight,
		} ) );
		assert(
			fit.x <= 1 && fit.y <= 1,
			'48-vault fit ' +
				JSON.stringify( {
					viewport,
					fit,
				} )
		);
		checks++;
	}
	const projector = await browser.newPage( {
		viewport: {
			width: 1280,
			height: 720,
		},
		extraHTTPHeaders: {
			'X-Test-User': '100',
		},
	} );
	try {
		await projector.goto(
			`${ base }/?user=100&screen=board&room=${ room.code }`
		);
		await projector.waitForSelector( '.bt-activity' );
		const v = await state( projector );
		assert( v.readOnly && v.board === null );
		assert(
			! JSON.stringify( v ).includes( 'packets' ) &&
				! JSON.stringify( v ).includes( 'codebook' ) &&
				! JSON.stringify( v ).includes( 'vaults' )
		);
		checks++;
		await projector.screenshot( {
			path: path.join( out, 'vault-projector.png' ),
		} );
	} finally {
		await projector.close();
	}
	await command( a, {
		type: 'open',
		vault: 4,
	} );
	await a.locator( '[data-vault-answer]' ).fill( 'KEPT' );
	await advance( room.startedAt + 5000 );
	await poll( a );
	assert.equal(
		await a.locator( '[data-vault-answer]' ).inputValue(),
		'KEPT'
	);
	checks++;
	console.log(
		'PASS: ' +
			checks +
			' vault keyboard navigation, shortcuts, collaboration, attack recovery, 48-safe sizing, projector and ' +
			( wsMode ? 'WebSocket' : 'HTTP' ) +
			' checks.'
	);
};
