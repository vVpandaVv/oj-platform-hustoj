const escapeHtml = ( value ) =>
	String( value || '' )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /"/g, '&quot;' );

// Platform sheet and toast (OJ Platform 2.1+); fall back to the browser dialogs.
const notify = ( message, tone ) => {
	if ( window.OJP && typeof window.OJP.toast === 'function' ) {
		window.OJP.toast( message, tone );
	} else if ( 'danger' === tone ) {
		// Preserve the original blocking confirmation/error acknowledgement before continuing.
		// eslint-disable-next-line no-alert
		window.alert( message );
	}
};
const emptyState = ( title, message = '' ) => `
    <div class="ojp-empty-state"><div><strong>${ escapeHtml( title ) }</strong>${ message ? `<p>${ escapeHtml( message ) }</p>` : '' }</div></div>
`;
class EduGamesConsole {
	constructor( root ) {
		this.root = root;
		this.config = this.readConfig();
		this.fields = {
			gamesTable: root.querySelector( '[data-field="games-table"]' ),
			saveStatus: root.querySelector( '[data-field="save-status"]' ),
			saveButton: root.querySelector(
				'[data-click-action="save-visibility"]'
			),
		};
		this.bindEvents();
		// The settings page reuses this script for the realtime section only.
		if ( this.fields.gamesTable ) {
			this.loadGames();
		}
		this.initRealtime();
	}
	async initRealtime() {
		const section = this.root.querySelector( '[data-eg-realtime]' );
		if ( ! section ) {
			return;
		}
		const form = section.querySelector( 'form' ),
			message = section.querySelector( '[data-eg-realtime-message]' );
		const paint = ( data ) => {
			form.elements.enabled.checked = data.enabled;
			form.elements.public_url.value = data.public_url;
			section.querySelector( '[data-eg-realtime-code]' ).value =
				data.installCode;
		};
		try {
			paint( await this.api( '/binary-team/realtime/settings' ) );
		} catch ( e ) {
			message.textContent = e.message;
		}
		form.addEventListener( 'submit', async ( event ) => {
			event.preventDefault();
			const button = form.querySelector( '[type=submit]' );
			button.disabled = true;
			try {
				paint(
					await this.api( '/binary-team/realtime/settings', {
						method: 'POST',
						body: JSON.stringify( {
							enabled: form.elements.enabled.checked,
							public_url: form.elements.public_url.value,
						} ),
					} )
				);
				message.textContent =
					'저장했습니다. 서버 등록 후 기존 게임 탭을 새로 고침하세요.';
			} catch ( e ) {
				message.textContent = e.message;
			} finally {
				button.disabled = false;
			}
		} );
		section
			.querySelector( '[data-eg-realtime-status]' )
			.addEventListener( 'click', async ( event ) => {
				const button = event.currentTarget;
				button.disabled = true;
				message.textContent = '연결 확인 중';
				try {
					const s = await this.api( '/binary-team/realtime/status' );
					message.textContent = `WebSocket 연결 정상 · 공용 서버 ${ s.version } · 에듀게임 ${ s.appVersion } · ${ s.connections }개 연결 · ${ s.rooms }개 방`;
				} catch ( e ) {
					message.textContent = e.message;
				} finally {
					button.disabled = false;
				}
			} );
	}
	readConfig() {
		try {
			return JSON.parse( this.root.dataset.config || '{}' );
		} catch {
			return {};
		}
	}
	headers() {
		const headers = {
			'Content-Type': 'application/json',
		};
		if ( this.config.nonce ) {
			headers[ 'X-WP-Nonce' ] = this.config.nonce;
		}
		return headers;
	}

	// D-013: the school whose default (or the teacher's own version) is edited.
	schoolQuery() {
		const school = this.config.school;
		return Number.isInteger( school ) ? `?school=${ school }` : '';
	}
	async api( path, options = {} ) {
		const response = await window.fetch(
			`${ this.config.restUrl }${ path }`,
			{
				credentials: 'same-origin',
				headers: this.headers(),
				...options,
			}
		);
		const data = await response.json().catch( () => ( {} ) );
		if ( ! response.ok ) {
			throw new Error(
				( data && data.message ) || '요청을 처리하지 못했습니다.'
			);
		}
		return data;
	}
	bindEvents() {
		this.root.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '[data-click-action]' );
			if ( button ) {
				this.handleClick( button );
			}
		} );
	}
	async loadGames() {
		this.fields.gamesTable.innerHTML =
			'<div class="ojp-loading-state" role="status">게임 목록을 불러오는 중입니다.</div>';
		try {
			this.games = await this.api(
				`/admin/games${ this.schoolQuery() }`
			);
			this.renderGames();
		} catch ( error ) {
			this.fields.gamesTable.innerHTML = `<div class="ojp-notice ojp-notice--danger" role="alert"><p>${ escapeHtml( error.message ) }</p></div>`;
		}
	}
	categoryLabel( category ) {
		const labels = this.config.categoryLabels || {};
		return labels[ category ] || category;
	}
	renderGames() {
		if ( ! this.games.length ) {
			this.fields.gamesTable.innerHTML =
				emptyState( '등록된 게임이 없습니다.' );
			this.fields.saveButton.hidden = true;
			return;
		}
		this.fields.gamesTable.innerHTML = `
            <div class="ojp-table-wrap">
                <table class="ojp-table">
                    <thead>
                        <tr><th scope="col">공개</th><th scope="col">게임</th><th scope="col">분류</th><th scope="col">상태</th></tr>
                    </thead>
                    <tbody>
                        ${ this.games
							.map(
								( game ) => `
                            <tr>
                                <td>
                                    <label class="ojp-toggle-row">
                                        <input class="ojp-input" type="checkbox" data-game-toggle value="${ escapeHtml( game.id ) }" ${ game.isOpen ? 'checked' : '' } />
                                        <span class="ojp-visually-hidden">${ escapeHtml( game.title ) } 공개</span>
                                    </label>
                                </td>
                                <td><strong>${ escapeHtml( game.title ) }</strong><span class="ojp-table-meta">${ escapeHtml( game.id ) }</span></td>
                                <td>${ escapeHtml( this.categoryLabel( game.category ) ) }</td>
                                <td><span class="ojp-status-badge ojp-status-badge--${ 'playable' === game.status ? 'success' : 'neutral' }">${ escapeHtml( game.statusLabel || game.status ) }</span></td>
                            </tr>
                        `
							)
							.join( '' ) }
                    </tbody>
                </table>
            </div>
        `;
		this.fields.saveButton.hidden = false;
	}
	async handleClick( button ) {
		const action = button.dataset.clickAction;
		try {
			if ( 'save-visibility' === action ) {
				const openIds = Array.from(
					this.root.querySelectorAll( '[data-game-toggle]:checked' )
				).map( ( input ) => input.value );
				this.fields.saveStatus.textContent = '';
				button.disabled = true;
				let result = {};
				try {
					const body = Number.isInteger( this.config.school )
						? {
								openIds,
								school: this.config.school,
							}
						: {
								openIds,
							};
					result = await this.api( '/admin/games/visibility', {
						method: 'POST',
						body: JSON.stringify( body ),
					} );
				} finally {
					button.disabled = false;
				}
				const banner = this.root.querySelector(
					'[data-field="fork-banner"]'
				);
				if ( banner && typeof result.bannerHtml === 'string' ) {
					banner.innerHTML = result.bannerHtml;
				}
				const saved = ( () => {
					if ( 'teacher' === result.target ) {
						return '내 버전으로 저장했습니다.';
					}
					if ( 'school' === result.target ) {
						return '학교 기본값으로 저장했습니다.';
					}
					return '저장했습니다.';
				} )();
				this.fields.saveStatus.textContent = saved;
				notify( saved.replace( /\.$/, '' ) );
			}
		} catch ( error ) {
			notify( error.message, 'danger' );
		}
	}
}
const init = () => {
	document
		.querySelectorAll( '[data-edu-games-console]' )
		.forEach( ( root ) => {
			if ( ! root.__EduGamesConsole ) {
				root.__EduGamesConsole = new EduGamesConsole( root );
			}
		} );
};
if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
