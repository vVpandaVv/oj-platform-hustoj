const assert = require( 'node:assert/strict' ),
	path = require( 'node:path' );
module.exports = async ( {
	out,
	user,
	state,
	done,
	advance,
	wsMode,
	setup,
	getDb,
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
	for ( const mode of [ 'items', 'speed' ] ) {
		const r = setup( {
			title: '개인 판 ' + mode,
			mode: 'official',
			teams: 2,
			capacity: 1,
			participate: false,
			assignment: 'auto',
			vaultFormat: 'race',
			itemMode: mode,
			duration: 180,
			difficulty: 'standard',
			op: 'race-browser-' + mode,
		} );
		await advance( r.startedAt + 1000 );
		const a = await user( 1 ),
			b = await user( 2 );
		for ( const p of [ a, b ] ) {
			await p
				.locator( '[data-binary-team]' )
				.evaluate( ( root, code ) => {
					root.__BinaryTeam.code = code;
					return root.__BinaryTeam.poll();
				}, r.code );
			await p.waitForSelector( '[data-vault-id]' );
			if ( wsMode ) {
				await p.waitForFunction(
					() =>
						document.querySelector( '[data-binary-team]' )
							.__BinaryTeam.socket?.ready
				);
			}
		}
		assert.notEqual(
			( await state( a ) ).myTeam,
			( await state( b ) ).myTeam
		);
		assert.equal( await a.locator( '[data-vault-id]' ).count(), 24 );
		assert(
			( await a.locator( '[data-bt-room-label]' ).innerText() ).includes(
				'개인'
			)
		);
		checks += 3;
		const revision = ( await state( a ) ).revision;
		await a.keyboard.press( 'ArrowRight' );
		assert.equal(
			await a
				.locator( '.ea-player-marker' )
				.evaluate(
					( e ) => e.closest( '[data-vault-id]' ).dataset.vaultId
				),
			'1'
		);
		assert.equal( ( await state( a ) ).revision, revision );
		checks += 2;
		await a
			.getByRole( 'button', {
				name: '내 캐릭터 선택',
				exact: true,
			} )
			.click();
		await a
			.getByRole( 'button', {
				name: '루비',
				exact: true,
			} )
			.click();
		assert(
			(
				await a
					.locator( '.ea-player-marker use' )
					.getAttribute( 'href' )
			).endsWith( '#ruby' )
		);
		checks++;
		await a.keyboard.press( 'ArrowLeft' );
		await a.keyboard.press( 'Enter' );
		await settled( a );
		await b.keyboard.press( 'Enter' );
		await settled( b );
		assert.equal( ( await state( a ) ).board.active, 0 );
		assert.equal( ( await state( b ) ).board.active, 0 );
		checks += 2;
		const answer = await a
			.locator( '[data-binary-team]' )
			.evaluate( ( root ) => {
				const t = root.__BinaryTeam,
					inv = Object.fromEntries(
						Object.entries( t.room.codebook ).map(
							( [ aLocal, bLocal ] ) => [ bLocal, aLocal ]
						)
					);
				return t.room.board.problem.packets
					.map( ( p ) => inv[ p.value ] )
					.join( '' );
			} );
		await a.keyboard.type( answer );
		await a.keyboard.press( 'Enter' );
		await settled( a );
		await poll( b );
		assert.equal( ( await state( a ) ).board.correct, 1 );
		assert.equal( ( await state( b ) ).board.correct, 0 );
		checks += 2;
		await b.keyboard.press( 'Escape' );
		await settled( b );
		if ( mode === 'items' ) {
			const target = Number(
				( await a.locator( '[data-vt-target]' ).inputValue() ).split(
					':'
				)[ 1 ]
			);
			await a.keyboard.press( 'Alt+Digit1' );
			await settled( a );
			await poll( b );
			await b.waitForFunction(
				( id ) =>
					document
						.querySelector( '[data-binary-team]' )
						.__BinaryTeam.room.board.vaults.find(
							( v ) => v.id === id
						)?.effect === 'shuffle',
				target
			);
			checks++;
			await a.locator( '[data-vt-target]' ).focus();
			await poll( a );
			assert(
				await a
					.locator( '[data-vt-target]' )
					.evaluate(
						( e ) =>
							e ===
							document.documentElement.ownerDocument.activeElement
					)
			);
			checks++;
		} else {
			assert( await a.locator( '.vt-inventory' ).isHidden() );
			assert.equal(
				await a.locator( '[data-eg-panel-open=shop]:visible' ).count(),
				0
			);
			assert.equal( ( await state( a ) ).board.coins, 0 );
			await a.keyboard.press( 'Alt+Digit1' );
			assert(
				(
					await a.locator( '[data-bt-board-status]' ).innerText()
				).includes( '스피드전' )
			);
			checks += 4;
		}
		assert( getDb().rooms[ r.code ].vaultPacked );
		checks++;
		await a.keyboard.press( 'Alt+KeyG' );
		await a.screenshot( {
			path: path.join(
				out,
				'race-' + mode + '-' + ( wsMode ? 'socket' : 'http' ) + '.png'
			),
		} );
		await a.close();
		await b.close();
	}
	const creator = await user( 7 );
	await creator.locator( '[data-eg-panel-open=team-create]' ).click();
	await creator.locator( '[name=vaultFormat]' ).selectOption( 'race' );
	await creator
		.getByRole( 'button', {
			name: '다음: 경기 설정',
			exact: true,
		} )
		.click();
	await creator.locator( '[name=itemMode]' ).selectOption( 'speed' );
	await creator.locator( '[data-bt-form=create] [type=submit]' ).click();
	await creator.waitForSelector( '[data-bt=practice-start]' );
	await creator.locator( '[data-bt=practice-start]' ).click();
	await creator.waitForSelector( '[data-vault-id]' );
	assert.equal( ( await state( creator ) ).players.length, 2 );
	assert.equal( ( await state( creator ) ).config.vaultFormat, 'race' );
	assert.equal( ( await state( creator ) ).config.itemMode, 'speed' );
	checks += 3;
	await creator.close();
	console.log(
		'PASS: ' +
			checks +
			' private-board race, local avatars, independent answers, attacks, speed mode, practice setup and ' +
			( wsMode ? 'WebSocket' : 'HTTP' ) +
			' browser checks.'
	);
};
