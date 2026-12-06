'use strict';

const assert = require( 'node:assert/strict' );

// Measure the actual PHP and JS surfaces, with the current platform CSS loaded by the role fixture.
async function measureWorkbar( page, view ) {
	const old = page.viewportSize();
	const results = [];
	for ( const [ width, zoom ] of [
		[ 1440, 1 ],
		[ 768, 1 ],
		[ 390, 1 ],
		[ 320, 1 ],
		[ 1440, 2 ],
	] ) {
		await page.setViewportSize( {
			width,
			height: 900,
		} );
		await page.evaluate( ( z ) => {
			document.documentElement.style.zoom = z;
		}, zoom );
		const visibleBar = page.locator(
			view === 'practice' ? '[data-ojp-workbar]' : '.ojp-addon-workbench'
		);
		await visibleBar.scrollIntoViewIfNeeded();
		const m = await visibleBar.evaluate( ( bar ) => {
			const rect = bar.getBoundingClientRect();
			const elements = [
				...bar.querySelectorAll( 'h2, a, button, summary' ),
			].filter(
				( el ) =>
					el.checkVisibility() && el.offsetWidth && el.offsetHeight
			);
			const items = elements.map( ( el ) => el.getBoundingClientRect() );
			const covered = elements
				.filter(
					( el ) =>
						el.matches( 'a,button:enabled,summary' ) &&
						! el.closest( '[inert]' )
				)
				.filter( ( el ) => {
					const r = el.getBoundingClientRect();
					return ! el.contains(
						document.elementFromPoint(
							r.x + r.width / 2,
							r.y + r.height / 2
						)
					);
				} )
				.map( ( el ) => el.textContent.trim() || el.title );
			return {
				controlGeometry: elements.map( ( el, i ) => ( {
					tag: el.tagName,
					title: el.title,
					text: el.textContent.trim(),
					className: el.className,
					href: el.getAttribute( 'href' ),
					bounds: {
						x: items[ i ].x,
						y: items[ i ].y,
						width: items[ i ].width,
						height: items[ i ].height,
					},
					parent: el.parentElement.className,
				} ) ),
				height: rect.height,
				spread:
					Math.max( ...items.map( ( r ) => r.y + r.height / 2 ) ) -
					Math.min( ...items.map( ( r ) => r.y + r.height / 2 ) ),
				covered,
				pageWidth: document.documentElement.scrollWidth,
				barWidth: Math.round( rect.width ),
				outside: elements
					.filter(
						( _, i ) =>
							items[ i ].left < rect.left - 1 ||
							items[ i ].right > rect.right + 1 ||
							items[ i ].top < rect.top - 1 ||
							items[ i ].bottom > rect.bottom + 1
					)
					.map(
						( el ) =>
							el.tagName +
							':' +
							( el.title || el.dataset.action || '' )
					),
			};
		} );
		assert.ok(
			m.pageWidth <= width + 1 && ! m.outside.length,
			view +
				' viewport or controls overflow at ' +
				width +
				'/' +
				zoom +
				': ' +
				JSON.stringify( m )
		);
		assert.deepEqual(
			m.covered,
			[],
			view +
				' obscured controls at ' +
				width +
				'/' +
				zoom +
				': ' +
				JSON.stringify( m )
		);
		if ( width / zoom >= 720 ) {
			assert.ok(
				m.height / zoom <= 52 && m.spread / zoom <= 3,
				view +
					' not one desktop row at ' +
					width +
					'/' +
					zoom +
					': ' +
					JSON.stringify( m )
			);
		} else if ( view === 'practice' ) {
			assert.ok(
				m.height <= 96 && m.spread <= 49,
				'practice exceeds two touch rows: ' + JSON.stringify( m )
			);
		}
		results.push(
			width + ( zoom === 2 ? '@200%' : '' ) + ':' + Math.round( m.height )
		);
		if ( view === 'teacher-edit' && width === 320 ) {
			const stages = page.getByRole( 'navigation', {
				name: '평가 단계',
			} );
			assert.deepEqual(
				await stages.locator( 'button:visible' ).allTextContents(),
				[
					'평가 기준',
					'활동 설계',
					'검토',
					'배포',
					'제출 현황',
					'평가',
					'보고서',
				],
				'all seven current stage controls remain visible'
			);
			await stages.locator( '[aria-current=step]' ).focus();
			assert.ok(
				await stages.evaluate( ( el ) =>
					el.contains(
						document.documentElement.ownerDocument.activeElement
					)
				),
				'editor steps accept keyboard focus'
			);
		} else if ( view === 'teacher-list' && width === 320 ) {
			const refresh = visibleBar.getByRole( 'button', {
				name: '평가 목록 새로고침',
			} );
			await refresh.focus();
			assert.ok(
				await refresh.evaluate(
					( el ) =>
						el ===
						document.documentElement.ownerDocument.activeElement
				),
				'manual refresh is keyboard accessible'
			);
		} else if ( view.startsWith( 'teacher-' ) && width === 320 ) {
			const button = visibleBar.locator(
				'[data-view-toolbar]:visible button[popovertarget]'
			);
			await button.focus();
			await button.press( 'Enter' );
			const menu = page.locator(
				'#' + ( await button.getAttribute( 'popovertarget' ) )
			);
			const r = await menu.boundingBox();
			assert.ok(
				r &&
					r.x >= 0 &&
					r.x + r.width <= width + 1 &&
					r.y >= 0 &&
					r.y + r.height <= 900,
				'teacher popover clipped: ' + view
			);
			await page.keyboard.press( 'Tab' );
			assert.ok(
				await menu.evaluate( ( el ) =>
					el.contains(
						document.documentElement.ownerDocument.activeElement
					)
				),
				view + ' keyboard entry'
			);
			await page.keyboard.press( 'Escape' );
			assert.ok(
				await button.evaluate(
					( el ) =>
						el ===
						document.documentElement.ownerDocument.activeElement
				),
				view + ' keyboard return'
			);
		}
	}
	await page.evaluate( () => {
		document.documentElement.style.zoom = '';
	} );
	await page.setViewportSize( old );
	console.log( view + ' workbar px: ' + results.join( ', ' ) );
}
async function resultTool( page, action ) {
	const direct = page
		.locator( '[data-action="' + action + '"]:visible' )
		.first();
	if ( await direct.count() ) {
		await direct.click();
		return;
	}
	await page
		.getByRole( 'button', {
			name: '결과 도구',
			exact: true,
		} )
		.click();
	await page
		.locator( '#ete-result-tools [data-action="' + action + '"]' )
		.click();
}
async function studentMenu( page ) {
	const tools = page.getByRole( 'button', {
		name: '타이핑 도구',
		exact: true,
	} );
	await tools.focus();
	await tools.press( 'Enter' );
	return tools;
}
async function studentChecks( page ) {
	await measureWorkbar( page, 'practice' );
	const old = page.viewportSize();
	await page.setViewportSize( {
		width: 320,
		height: 844,
	} );
	const tools = await studentMenu( page );
	const menu = page.getByRole( 'navigation', {
		name: '타이핑 도구',
	} );
	const popup = await menu.boundingBox();
	assert.ok(
		popup &&
			popup.x >= 0 &&
			popup.x + popup.width <= 320 &&
			popup.y >= 0 &&
			popup.y + popup.height <= 844
	);
	await page.keyboard.press( 'Tab' );
	assert.ok(
		await menu.evaluate( ( el ) =>
			el.contains( document.documentElement.ownerDocument.activeElement )
		),
		'Tab must enter tools'
	);
	await page.keyboard.press( 'Escape' );
	assert.ok(
		await tools.evaluate(
			( el ) =>
				el === document.documentElement.ownerDocument.activeElement
		),
		'Escape must restore menu trigger'
	);
	await studentMenu( page );
	await menu
		.getByRole( 'button', {
			name: '순위와 기록',
		} )
		.click();
	assert.ok(
		await page
			.getByRole( 'dialog', {
				name: '순위와 기록',
			} )
			.isVisible()
	);
	await page.keyboard.press( 'Escape' );
	assert.ok(
		await tools.evaluate(
			( el ) =>
				el === document.documentElement.ownerDocument.activeElement
		),
		'dialog must restore a visible trigger'
	);
	for ( const name of [ 'stream', 'input', 'speed', 'accuracy', 'time' ] ) {
		assert.ok(
			await page
				.locator( '[data-field="' + name + '"]' )
				.first()
				.evaluate(
					( el ) =>
						!! el.closest( '[data-game-workspace=typing]' ) &&
						! el.closest( 'header,dialog,[popover]' )
				),
			name + ' belongs to typing body'
		);
	}
	await page.setViewportSize( old );
}
module.exports = {
	measureWorkbar,
	resultTool,
	studentMenu,
	studentChecks,
};
