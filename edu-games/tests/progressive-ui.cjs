const fs = require( 'node:fs' ),
	path = require( 'node:path' ),
	vm = require( 'node:vm' ),
	assert = require( 'node:assert/strict' );
const root = path.resolve( __dirname, '..' ),
	read = ( file ) => fs.readFileSync( path.join( root, file ), 'utf8' );
let checks = 0;
const check = ( ok, label ) => {
	assert( ok, label );
	checks++;
};
const context = {
	window: {},
	document: { readyState: 'loading', addEventListener() {} },
};
vm.runInNewContext(
	read( 'blocks/code-typing/view.js' ).replace(
		'const init = () => {',
		'globalThis.TestTyping = CodeTypingGame; const init = () => {'
	),
	context
);
const g = Object.create( context.TestTyping.prototype );
let focused = null,
	prepared = 0;
g.state = { mode: 'short', status: 'idle' };
g.rules = { modes: { assessment: { records: true } } };
g.fields = {
	input: { value: 'old', focus: ( options ) => ( focused = options ) },
};
for ( const name of [
	'clearTimer',
	'resetAssessmentSession',
	'updateShellState',
	'renderAll',
	'setFeedback',
] ) {
	g[ name ] = () => {};
}
g.sessionTimeLimit = () => 0;
g.start();
check(
	focused?.preventScroll === true,
	'practice preparation focuses without scrolling'
);
check(
	g.state.status === 'idle' && g.state.startedAt === 0,
	'preparation never starts a timer'
);
g.state.mode = 'assessment';
g.verified = { prepare: () => prepared++ };
g.start();
check( prepared === 1, 'assessment preparation retains the verified path' );
const shell = read( 'assets/shell/shell.js' ),
	css = read( 'assets/shell/shell.css' ),
	typing = read( 'assets/typing/verified.js' ),
	renderer = read( 'src/Blocks/Code_Typing_Renderer.php' );
check(
	/dialog\.showModal\(\s*\)/.test( shell ) &&
		/dialog\.addEventListener\(\s*'cancel'/.test( shell ),
	'auxiliary windows use modal focus trapping and Escape'
);
check(
	/marker\.after\(\s*item\.node\s*\)/.test( shell ) &&
		shell.includes( 'data-typing-evaluation-selected' ),
	'selected assessments return to the board, not a hidden dialog'
);
check(
	renderer.includes( 'data-typing-assignment-toggle' ) &&
		! renderer.includes( '<details class="oj-typing-classroom"' ),
	'assessment entry stays a direct named button'
);
check(
	! /(?:fields\.input|\binput)\.focus\(\)/.test( typing ),
	'verified hidden-input focus never causes automatic page scrolling'
);
check(
	/max-height:\s*1px/.test( css ) &&
		/clip-path:\s*inset\(\s*50%\s*\)/.test( css ),
	'hidden typing input is spatially bounded'
);
check(
	shell.includes( 'syncDynamic' ) &&
		/item\.button\.remove\(\s*\)/.test( shell ),
	're-rendered team boards release obsolete panel triggers'
);
check(
	/form\.addEventListener\(\s*'submit'/.test( shell ) &&
		/event\.stopPropagation\(\s*\);\s*next\.click\(\s*\)/.test( shell ),
	'implicit Enter in first setup step advances, never creates a room'
);
check(
	css.includes( '.eg-tool-menu:not(:popover-open)' ) &&
		css.includes( '.eg-panel-dialog:not([open])' ),
	'closed menus and dialogs cannot cover toolbar commands'
);
const lab = fs.readFileSync(
	path.join( root, '../oj-concept-lab/resources/js/lab.js' ),
	'utf8'
);
check(
	lab.includes( "add(this.app.querySelector('details.cl-note')" ) &&
		lab.includes( 'this.closePanel(false)' ),
	'concept explanations use dismissible windows across re-renders'
);
console.log(
	'PASS: ' + checks + ' progressive UI and scroll-safe preparation contracts.'
);
