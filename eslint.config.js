'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );
const noJquery = require( 'eslint-plugin-no-jquery' );

// Directories with their own config, which other configs don't apply to.
// These were directories with `"root": true` in .eslintrc.json.
const rootDirs = {
	maintenance: [ 'maintenance/**' ],
	resources: [ 'resources/**' ]
};

module.exports = defineConfig( [
	globalIgnores( [
		// Upstream code
		'resources/lib/video.js/',
		'resources/lib/dash.js/',
		'resources/lib/videojs-contrib-dash/',

		// Build
		'**/docs',
		'jsdoc-plugins/',
		'vendor/',

		// Language files written automatically by TranslateWiki
		'i18n/**/*.json',
		'!i18n/**/en.json',
		'!i18n/**/qqq.json'
	] ),

	// Gruntfile.js, etc.
	{
		ignores: Object.values( rootDirs ).flat(),
		extends: [ wikimedia( 'server' ) ]
	},

	{
		files: rootDirs.maintenance,
		extends: [ wikimedia( 'server' ) ],
		rules: {
			'no-restricted-properties': 'warn'
		}
	},

	// Code which runs in MediaWiki
	{
		files: rootDirs.resources,
		extends: [
			noJquery.configs[ 'flat/deprecated' ],
			noJquery.configs[ 'flat/slim' ],
			wikimedia( 'client', 'jquery', 'mediawiki' )
		],
		languageOptions: {
			sourceType: 'module',
			globals: {
				videojs: 'writable'
			}
		}
	},
	{
		files: [ 'resources/lib/foreign-resources.yaml' ],
		rules: {
			'yml/no-empty-mapping-value': 'off'
		}
	}
] );
