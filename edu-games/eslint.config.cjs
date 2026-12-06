const wordpress = require( '@wordpress/scripts/config/eslint.config.cjs' );
const globals = require( 'globals' );

module.exports = [
	...wordpress,
	{
		// WordPress 6.6, the minimum supported host, provides React 18.3.
		// https://make.wordpress.org/core/2024/06/07/preparation-for-react-19-upgrade/
		settings: { react: { version: '18.3' } },
	},
	{
		files: [ 'assets/**/*.js', 'blocks/**/*.js', 'resources/**/*.js' ],
		languageOptions: {
			globals: {
				...globals.browser,
				wp: 'readonly',
				OJP: 'readonly',
				Chart: 'readonly',
			},
		},
	},
	{
		files: [
			'realtime-server/**/*.js',
			'scripts/**/*.{js,cjs}',
			'**/*.cjs',
		],
		languageOptions: { globals: globals.node },
		rules: {
			// These entry points report test results or server readiness on stdout.
			'no-console': [
				'error',
				{ allow: [ 'log', 'info', 'warn', 'error', 'debug' ] },
			],
		},
	},
	{ files: [ '**/*.cjs' ], languageOptions: { sourceType: 'commonjs' } },
	{
		// Playwright serializes these callbacks into an actual browser document.
		files: [ 'tests/**/*.cjs', 'docs/**/*.cjs' ],
		languageOptions: { globals: { ...globals.node, ...globals.browser } },
	},
];
