#!/usr/bin/env node
/* eslint-env node */
/* eslint-disable no-console */

const fs = require( 'fs' );
const path = require( 'path' );
const zlib = require( 'zlib' );

const KIB = 1024;
const BUILD_DIR = 'build';
const ENTRYPOINT_JAVASCRIPT = new Set( [
	'admin-page.js',
	'block-validator.js',
	'embed-widget.js',
	'elementor-editor-mcp.js',
	'floating-widget.js',
	'superdav-connector-card.js',
	'unified-admin.js',
] );
const BUDGETS = [
	{
		name: 'floating-widget',
		file: 'build/floating-widget.js',
		minifiedBudgetKiB: 100,
		// Session agent restore/fallback (GH#2885): measured 28.12 KiB gzip.
		// Durable completion receipts + reload guards (GH#2873): 28.21 KiB.
		// Credit-exhausted add-credit popup (store prompt state + lazy host):
		// measured 28.31 KiB. Exact-request retry guards and checkout fallback
		// measure 28.4 KiB; the popup itself stays in a deferred chunk.
		// Sessions-slice retry queue handling on top: 28.7 KiB.
		gzipBudgetKiB: 28.8,
	},
	{
		name: 'widget-panel',
		file: 'build/widget-panel.js',
		// Advanced-install chip handling (message-items.js) added ~0.2 KiB to a
		// 99.9 KiB baseline; gzip stays at 26.8 KiB of its 28 KiB budget.
		// Retry queue handling in the shared store: 100.7 KiB minified.
		minifiedBudgetKiB: 100.8,
		gzipBudgetKiB: 28,
	},
];
const DEFERRED_JAVASCRIPT_BUDGET = {
	name: 'deferred-javascript',
	// MCP manager/sign-in (merged with main): measured 1736.9 KiB minified /
	// 531.9 KiB gzip. Only aggregate deferred growth changes; launch and
	// largest-asset caps stay fixed. Batched purge progress reporting
	// (GH#2878): measured 1738.2 KiB minified. Advanced one-click install
	// (account card button, focus refresh, settings tab deep link) on top:
	// measured 1739.5 KiB minified / 532.8 KiB gzip. Provider Trace source
	// filter (provider-trace-cache) on top: 1740.2 KiB / 532.9 KiB gzip.
	// Credit-exhausted add-credit popup (deferred 7 KiB chunk) on top:
	// measured 1747.5 KiB / 535.3 KiB gzip. Exact-request retry guards and
	// checkout fallback on top: 1748.3 KiB / 535.5 KiB gzip.
	// Rebased on main with retry queue handling: 1750.3 KiB / 536.1 KiB gzip.
	minifiedBudgetKiB: 1750.5,
	gzipBudgetKiB: 536.3,
	largestMinifiedBudgetKiB: 270,
	largestGzipBudgetKiB: 90,
};

/**
 * @param {number} bytes Byte count.
 * @return {string} Kibibytes formatted to one decimal place.
 */
function formatKiB( bytes ) {
	return ( bytes / KIB ).toFixed( 1 );
}

/**
 * @param {Object} budget Named entrypoint budget.
 * @return {Object} Measured bundle and failures.
 */
function checkBundle( budget ) {
	const filePath = path.resolve( process.cwd(), budget.file );

	if ( ! fs.existsSync( filePath ) ) {
		throw new Error( `${ budget.name }: missing bundle ${ budget.file }` );
	}

	const source = fs.readFileSync( filePath );
	const minifiedKiB = source.length / KIB;
	const gzipKiB = zlib.gzipSync( source ).length / KIB;
	const failures = [];

	if ( minifiedKiB > budget.minifiedBudgetKiB ) {
		failures.push(
			[
				'minified',
				`${ formatKiB( source.length ) } KiB exceeds`,
				`${ budget.minifiedBudgetKiB } KiB`,
			].join( ' ' )
		);
	}

	if ( gzipKiB > budget.gzipBudgetKiB ) {
		failures.push(
			[
				'gzip',
				`${ gzipKiB.toFixed( 1 ) } KiB exceeds`,
				`${ budget.gzipBudgetKiB } KiB`,
			].join( ' ' )
		);
	}

	return {
		...budget,
		minifiedKiB,
		gzipKiB,
		failures,
	};
}

/**
 * Guard the complete deferred JavaScript graph, including numeric webpack
 * chunks whose filenames are not stable across dependency changes.
 *
 * Aggregate gzip is the sum of individually compressed assets because browsers
 * download chunks as separate responses. Largest minified and gzip assets are
 * tracked independently because they need not be the same file.
 *
 * @param {Object} budget Deferred graph budget.
 * @return {Object} Measured deferred graph and failures.
 */
function checkDeferredJavaScript( budget ) {
	const buildPath = path.resolve( process.cwd(), BUILD_DIR );
	if ( ! fs.existsSync( buildPath ) ) {
		throw new Error( `${ budget.name }: missing build directory` );
	}

	const files = fs
		.readdirSync( buildPath )
		.filter(
			( file ) =>
				file.endsWith( '.js' ) && ! ENTRYPOINT_JAVASCRIPT.has( file )
		)
		.sort();
	if ( files.length === 0 ) {
		throw new Error(
			`${ budget.name }: no deferred JavaScript assets found`
		);
	}

	const assets = files.map( ( file ) => {
		const source = fs.readFileSync( path.join( buildPath, file ) );
		return {
			file,
			minifiedBytes: source.length,
			gzipBytes: zlib.gzipSync( source ).length,
		};
	} );
	const minifiedBytes = assets.reduce(
		( total, asset ) => total + asset.minifiedBytes,
		0
	);
	const gzipBytes = assets.reduce(
		( total, asset ) => total + asset.gzipBytes,
		0
	);
	const largestMinified = assets.reduce( ( largest, asset ) =>
		asset.minifiedBytes > largest.minifiedBytes ? asset : largest
	);
	const largestGzip = assets.reduce( ( largest, asset ) =>
		asset.gzipBytes > largest.gzipBytes ? asset : largest
	);
	const failures = [];

	if ( minifiedBytes / KIB > budget.minifiedBudgetKiB ) {
		failures.push(
			[
				'aggregate minified',
				`${ formatKiB( minifiedBytes ) } KiB exceeds`,
				`${ budget.minifiedBudgetKiB } KiB`,
			].join( ' ' )
		);
	}
	if ( gzipBytes / KIB > budget.gzipBudgetKiB ) {
		failures.push(
			[
				'aggregate gzip',
				`${ formatKiB( gzipBytes ) } KiB exceeds`,
				`${ budget.gzipBudgetKiB } KiB`,
			].join( ' ' )
		);
	}
	if (
		largestMinified.minifiedBytes / KIB >
		budget.largestMinifiedBudgetKiB
	) {
		failures.push(
			[
				`largest minified asset ${ largestMinified.file } is`,
				`${ formatKiB(
					largestMinified.minifiedBytes
				) } KiB, exceeding`,
				`${ budget.largestMinifiedBudgetKiB } KiB`,
			].join( ' ' )
		);
	}
	if ( largestGzip.gzipBytes / KIB > budget.largestGzipBudgetKiB ) {
		failures.push(
			[
				`largest gzip asset ${ largestGzip.file } is`,
				`${ formatKiB( largestGzip.gzipBytes ) } KiB, exceeding`,
				`${ budget.largestGzipBudgetKiB } KiB`,
			].join( ' ' )
		);
	}

	return {
		...budget,
		assetCount: assets.length,
		minifiedKiB: minifiedBytes / KIB,
		gzipKiB: gzipBytes / KIB,
		largestMinified,
		largestGzip,
		failures,
	};
}

/**
 * Print all bundle measurements and set a failing process exit code when a
 * budget is exceeded.
 */
function main() {
	const results = BUDGETS.map( checkBundle );
	const deferredResult = checkDeferredJavaScript(
		DEFERRED_JAVASCRIPT_BUDGET
	);
	let failed = false;

	for ( const result of results ) {
		const status = result.failures.length > 0 ? 'FAIL' : 'OK';
		const summary = [
			`${ status } ${ result.name }:`,
			`${ result.minifiedKiB.toFixed( 1 ) } KiB minified`,
			`(budget ${ result.minifiedBudgetKiB } KiB),`,
			`${ result.gzipKiB.toFixed( 1 ) } KiB gzip`,
			`(budget ${ result.gzipBudgetKiB } KiB)`,
		].join( ' ' );
		console.log( summary );

		if ( result.failures.length > 0 ) {
			failed = true;
			for ( const failure of result.failures ) {
				console.error( `  - ${ failure }` );
			}
		}
	}

	const deferredStatus = deferredResult.failures.length > 0 ? 'FAIL' : 'OK';
	const deferredSummary = [
		`${ deferredStatus } ${ deferredResult.name }:`,
		`${ deferredResult.assetCount } assets,`,
		`${ deferredResult.minifiedKiB.toFixed( 1 ) } KiB aggregate minified`,
		`(budget ${ deferredResult.minifiedBudgetKiB } KiB),`,
		`${ deferredResult.gzipKiB.toFixed( 1 ) } KiB aggregate gzip`,
		`(budget ${ deferredResult.gzipBudgetKiB } KiB)`,
	].join( ' ' );
	const largestSummary = [
		`  largest minified: ${ deferredResult.largestMinified.file }`,
		`${ formatKiB(
			deferredResult.largestMinified.minifiedBytes
		) } KiB (budget ${ deferredResult.largestMinifiedBudgetKiB } KiB);`,
		`largest gzip: ${ deferredResult.largestGzip.file }`,
		`${ formatKiB( deferredResult.largestGzip.gzipBytes ) } KiB`,
		`(budget ${ deferredResult.largestGzipBudgetKiB } KiB)`,
	].join( ' ' );
	console.log( deferredSummary );
	console.log( largestSummary );
	if ( deferredResult.failures.length > 0 ) {
		failed = true;
		for ( const failure of deferredResult.failures ) {
			console.error( `  - ${ failure }` );
		}
	}

	if ( failed ) {
		process.exitCode = 1;
	}
}

main();
