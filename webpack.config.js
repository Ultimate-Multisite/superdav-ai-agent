const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );
const path = require( 'path' );

const standardConfig = {
	...defaultConfig,
	name: 'standard',
	entry: {
		'admin-page': path.resolve(
			process.cwd(),
			'src/admin-page',
			'index.js'
		),
		'floating-widget': path.resolve(
			process.cwd(),
			'src/floating-widget',
			'index.js'
		),
		'embed-widget': path.resolve(
			process.cwd(),
			'src/embed-widget',
			'index.js'
		),
		'elementor-editor-mcp': path.resolve(
			process.cwd(),
			'src/elementor-editor-mcp',
			'index.js'
		),
		'unified-admin': path.resolve(
			process.cwd(),
			'src/unified-admin',
			'index.js'
		),
		'block-validator': path.resolve(
			process.cwd(),
			'src/block-validator',
			'index.js'
		),
		'superdav-connector-card': path.resolve(
			process.cwd(),
			'src/superdav-connector-card',
			'index.js'
		),
	},
};

const entityActionsConfig = {
	name: 'entity-actions',
	dependencies: [ 'standard' ],
	mode: defaultConfig.mode,
	entry: {
		'entity-actions': path.resolve(
			process.cwd(),
			'src/entity-actions',
			'index.js'
		),
	},
	experiments: {
		outputModule: true,
	},
	output: {
		path: defaultConfig.output.path,
		filename: '[name].js',
		clean: false,
		library: {
			type: 'module',
		},
		module: true,
	},
	plugins: [ new DependencyExtractionWebpackPlugin() ],
};

module.exports = [ standardConfig, entityActionsConfig ];
