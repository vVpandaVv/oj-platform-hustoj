( () => {
	'use strict';
	let scriptPromise;
	window.EduTypingWorkflow = {
		close( host ) {
			if ( ! host ) {
				return;
			}
			host.__workflowTicket = ( host.__workflowTicket || 0 ) + 1;
			if ( host.__workflowController ) {
				host.__workflowController.destroy();
			}
			host.__workflowController = null;
			host.__workflowKey = '';
			host.hidden = true;
		},
		async open( host, options ) {
			const key = JSON.stringify( [
				options.context.source,
				options.context.evaluation,
				options.context.assignment,
				options.step,
			] );
			host.hidden = false;
			if ( host.__workflowKey === key && host.__workflowController ) {
				return;
			}
			this.close( host );
			host.hidden = false;
			const ticket = host.__workflowTicket;
			host.textContent = '평가를 불러오는 중…';
			host.setAttribute( 'aria-busy', 'true' );
			const context = {
				...options.context,
				student:
					options.step === 'definition'
						? 0
						: Math.max(
								0,
								Number(
									new URL( location.href ).searchParams.get(
										'student'
									) ||
										new URL(
											location.href
										).searchParams.get( 'gradingStudent' )
								) || 0
							),
			};
			try {
				const view = await options.transport( {
					action: 'read',
					context,
				} );
				const assets = view.clientAssets;
				if ( ! assets?.script ) {
					throw Error( '공통 평가 도구를 연결하세요.' );
				}
				if ( ! window.OJP?.assessmentWorkflow ) {
					if ( ! scriptPromise ) {
						scriptPromise = new Promise( ( resolve, reject ) => {
							const script = document.createElement( 'script' );
							script.src = assets.script;
							script.onload = resolve;
							script.onerror = () => {
								scriptPromise = null;
								reject(
									Error(
										'평가 도구를 불러오지 못했습니다. 다시 시도하세요.'
									)
								);
							};
							document.head.append( script );
						} );
					}
					await scriptPromise;
				}
				if ( ticket !== host.__workflowTicket || ! host.isConnected ) {
					return;
				}
				host.__workflowController = window.OJP.assessmentWorkflow.mount(
					host,
					{
						actor: view.actor,
						state: view,
						assets,
						step: options.step || 'grading',
						steps: [
							'definition',
							'grading',
							'feedback',
							'note',
							'report',
							'publication',
						],
						workbenchUrl: location.pathname + location.search,
						resultUrl: options.resultUrl,
						transport: options.transport,
						onStudentChange( student ) {
							const url = new URL( location.href );
							url.searchParams.set(
								'gradingStudent',
								String( student )
							);
							url.searchParams.set(
								'student',
								String( student )
							);
							history.replaceState( null, '', url );
						},
					}
				);
				host.__workflowKey = key;
			} catch ( error ) {
				if ( ticket !== host.__workflowTicket ) {
					return;
				}
				host.replaceChildren();
				const message = document.createElement( 'p' );
				message.setAttribute( 'role', 'alert' );
				message.textContent = error.message;
				const retry = document.createElement( 'button' );
				retry.type = 'button';
				retry.className = 'ojp-button';
				retry.textContent = '평가 다시 불러오기';
				retry.addEventListener( 'click', () =>
					this.open( host, options )
				);
				host.append( message, retry );
			} finally {
				if ( ticket === host.__workflowTicket ) {
					host.removeAttribute( 'aria-busy' );
				}
			}
		},
	};
} )();
