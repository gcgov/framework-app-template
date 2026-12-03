<?php

declare(strict_types=1);

// Parses a Clover coverage report and fails the build if line coverage
// drops below the given floor percentage. PHPUnit has no built-in threshold
// enforcement, so this fills that gap in CI.

if( $argc < 3 ) {
	fwrite( STDERR, "usage: php tools/coverage-check.php <clover.xml> <floor>\n" );
	exit( 1 );
}

$cloverPath = $argv[ 1 ];
$floor      = (float)$argv[ 2 ];

if( !is_file( $cloverPath ) ) {
	fwrite( STDERR, "coverage-check: clover report not found at $cloverPath\n" );
	exit( 1 );
}

$xml = simplexml_load_file( $cloverPath );
if( $xml === false ) {
	fwrite( STDERR, "coverage-check: failed to parse $cloverPath\n" );
	exit( 1 );
}

$metrics = $xml->project->metrics ?? null;
if( $metrics === null ) {
	fwrite( STDERR, "coverage-check: no <metrics> found in $cloverPath\n" );
	exit( 1 );
}

$statements        = (int)$metrics[ 'statements' ];
$coveredStatements = (int)$metrics[ 'coveredstatements' ];

if( $statements === 0 ) {
	fwrite( STDERR, "coverage-check: report contains no statements\n" );
	exit( 1 );
}

$percent = $coveredStatements / $statements * 100;

printf( "coverage-check: %.2f%% statements covered (%d/%d), floor %.2f%%\n", $percent, $coveredStatements, $statements, $floor );

if( $percent < $floor ) {
	fwrite( STDERR, sprintf( "coverage-check: FAILED — %.2f%% is below the floor of %.2f%%\n", $percent, $floor ) );
	exit( 1 );
}

echo "coverage-check: OK\n";
