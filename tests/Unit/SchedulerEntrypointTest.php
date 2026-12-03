<?php

declare(strict_types=1);

namespace app\tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins docker/scheduler/gcgov-scheduler, the entrypoint of the scheduler service that
 * gcgov/deploy runs from the php image.
 *
 * The script reads SCHEDULE, which lives in gcgov/deploy, and it fails closed: a line it
 * cannot read stops the container, and the deploy rolls back. These tests run the real
 * script under bash. In run mode, a stand-in `supercronic` on PATH and a stand-in
 * `vendor/bin/gf` under a temporary application root take the place of the image's.
 */
final class SchedulerEntrypointTest extends TestCase {

	private const string ROOT   = __DIR__ . '/../..';
	private const string SCRIPT = self::ROOT . '/docker/scheduler/gcgov-scheduler';

	/** What `gf cli:list` prints: a Symfony table, the route in the first column. */
	private const string CLI_LIST = <<<'TABLE'
		+---------------------------+----------------------------------------+-----------------------------------------------+
		| Route                     | Handler                                | Description                                   |
		+---------------------------+----------------------------------------+-----------------------------------------------+
		| /cli/ensure-indexes       | \app\controllers\cli\ensureIndexes::run | Create the MongoDB indexes the app relies on  |
		| /cli/widgets-purge        | \app\controllers\cli\widgetsPurge::run  | Delete stale widgets (not /cli/absent)        |
		+---------------------------+----------------------------------------+-----------------------------------------------+

		Run a route with: gf cli <route>
		TABLE;

	private string $work = '';


	protected function tearDown(): void {
		if( $this->work!=='' ) {
			exec( 'rm -rf ' . escapeshellarg( $this->work ) );
		}
	}


	public function testACliTaskBecomesACrontabLineInTheScheduleZone(): void {
		$result = $this->run_( [ '--check' ], [
			'TZ'       => 'America/New_York',
			'SCHEDULE' => "# widgets\n*/5 * * * *   cli   /cli/widgets-purge\n\n@daily cli /cli/widgets?dryRun=1&limit=5\n",
		] );

		$this->assertSame( 0, $result[ 'exit' ], $result[ 'stderr' ] );
		$this->assertSame(
			"CRON_TZ=America/New_York\n"
			. "*/5 * * * * cd /var/www/app && exec vendor/bin/gf cli '/cli/widgets-purge'\n"
			. "@daily cd /var/www/app && exec vendor/bin/gf cli '/cli/widgets?dryRun=1&limit=5'\n",
			$result[ 'stdout' ],
			'the route is quoted, so & and ? in its query string never reach the shell as operators'
		);
	}


	/**
	 * @return array<string, array{string, string}>
	 */
	public static function refusedLines(): array {
		return [
			'no target'                     => [ '*/5 * * * * cli', 'takes one target' ],
			'four fields'                   => [ '* * * * cli /cli/x', 'not a kind of task' ],
			'a field that is not cron'      => [ '* * * * {1} cli /cli/x', 'is not a cron field' ],
			'@every, which reads like Go'   => [ '@every 5m cli /cli/x', 'is not one of' ],
			'@reboot, which has no meaning' => [ '@reboot cli /cli/x', 'is not one of' ],
			'the planned script kind'       => [ '@daily script nightly.sh', 'planned, not built' ],
			'an unknown kind'               => [ '@daily shell /cli/x', 'not a kind of task' ],
			'a quote in the route'          => [ "@daily cli /cli/x'y", 'is not a CLI route' ],
			'a substitution in the route'   => [ '@daily cli /cli/$(id)', 'is not a CLI route' ],
			'a relative route'              => [ '@daily cli cli/x', 'is not a CLI route' ],
			'a dot-dot segment'             => [ '@daily cli /cli/../x', 'no empty, . or .. segment' ],
			'a second target'               => [ '@daily cli /cli/x /cli/y', 'takes one target' ],
		];
	}


	#[DataProvider( 'refusedLines' )]
	public function testALineTheScriptCannotReadStopsIt( string $line, string $reason ): void {
		$result = $this->run_( [ '--check' ], [ 'TZ' => 'UTC', 'SCHEDULE' => "@hourly cli /cli/ok\n" . $line ] );

		$this->assertSame( 1, $result[ 'exit' ], 'accepted: ' . $result[ 'stdout' ] );
		$this->assertStringContainsString( 'SCHEDULE line 2', $result[ 'stderr' ], 'the error names the line' );
		$this->assertStringContainsString( $reason, $result[ 'stderr' ] );
	}


	public function testAnUnsetScheduleIsAMistakeButAnEmptyOneIsADecision(): void {
		$unset = $this->run_( [ '--check' ], [ 'TZ' => 'UTC' ] );
		$this->assertSame( 1, $unset[ 'exit' ] );
		$this->assertStringContainsString( 'SCHEDULE is not set', $unset[ 'stderr' ] );

		$empty = $this->run_( [ '--check' ], [ 'TZ' => 'UTC', 'SCHEDULE' => "\n# paused\n  \n" ] );
		$this->assertSame( 0, $empty[ 'exit' ], $empty[ 'stderr' ] );
		$this->assertSame( "CRON_TZ=UTC\n", $empty[ 'stdout' ] );
	}


	public function testTheZoneIsRequiredAndMustBeAZoneName(): void {
		$missing = $this->run_( [ '--check' ], [ 'SCHEDULE' => '@hourly cli /cli/x' ] );
		$this->assertSame( 1, $missing[ 'exit' ] );
		$this->assertStringContainsString( 'TZ is not set', $missing[ 'stderr' ] );

		$garbled = $this->run_( [ '--check' ], [ 'TZ' => 'America/New York', 'SCHEDULE' => '@hourly cli /cli/x' ] );
		$this->assertSame( 1, $garbled[ 'exit' ] );
		$this->assertStringContainsString( 'is not a time zone name', $garbled[ 'stderr' ] );
	}


	public function testRunModeChecksTheCrontabThenHandsItToSupercronic(): void {
		$this->fakeImage();

		$result = $this->run_( [], [ 'TZ' => 'America/New_York', 'SCHEDULE' => '*/5 * * * * cli /cli/widgets-purge' ] );

		$this->assertSame( 0, $result[ 'exit' ], $result[ 'stderr' ] );
		$this->assertSame( 0, $this->run_( [ '--health' ], [] )[ 'exit' ], 'healthy once the schedule runs' );
		$calls = (string) file_get_contents( $this->work . '/supercronic.log' );
		$this->assertMatchesRegularExpression( '/^-test \S+\n\S+\n$/', $calls, 'supercronic -test first, then supercronic on the same file' );
		$this->assertStringContainsString( "cd {$this->work}/app && exec vendor/bin/gf cli '/cli/widgets-purge'", $result[ 'stdout' ] );
	}


	public function testARouteThisReleaseDoesNotHaveStopsTheScheduler(): void {
		$this->fakeImage();
		// left by an earlier run of the same container, which a restart keeps
		touch( $this->work . '/ready' );

		// /cli/absent appears in the table, in a description; only the first column counts.
		$result = $this->run_( [], [ 'TZ' => 'UTC', 'SCHEDULE' => "@hourly cli /cli/widgets-purge\n@daily cli /cli/absent?dryRun=1" ] );

		$this->assertSame( 1, $result[ 'exit' ] );
		$this->assertStringContainsString( "'/cli/absent' is not a CLI route of this Release", $result[ 'stderr' ] );
		$this->assertFileDoesNotExist( $this->work . '/supercronic.log', 'nothing may start when one route is missing' );
		$this->assertSame( 1, $this->run_( [ '--health' ], [] )[ 'exit' ], 'never healthy, so the deploy fails rather than waits out a restart loop it cannot see' );
	}


	public function testTheImagesCarryTheRunnerAndTheEntrypoint(): void {
		$dockerfile = (string) file_get_contents( self::ROOT . '/Dockerfile' );

		$this->assertMatchesRegularExpression( '/^FROM golang:\S+ AS supercronic$/m', $dockerfile );
		$this->assertMatchesRegularExpression( '/^ARG SUPERCRONIC_VERSION=v\d+\.\d+\.\d+$/m', $dockerfile, 'an exact version: go install checks it against the checksum database' );
		$this->assertStringContainsString( '-tags timetzdata', $dockerfile, 'the zone database travels in the binary' );

		foreach( [ 'dev', 'php' ] as $stage ) {
			$body = $this->stage( $dockerfile, $stage );
			$this->assertStringContainsString( 'COPY --from=supercronic /out/supercronic /usr/local/bin/supercronic', $body, $stage );
			$this->assertStringContainsString( 'COPY --chmod=0755 docker/scheduler/gcgov-scheduler /usr/local/bin/gcgov-scheduler', $body, $stage );
		}
	}


	/** The text of one build stage, from its FROM line to the next. */
	private function stage( string $dockerfile, string $name ): string {
		$this->assertMatchesRegularExpression( '/^FROM \S+ AS ' . $name . '$/m', $dockerfile );
		preg_match( '/^FROM \S+ AS ' . $name . '$(.*?)(?=^FROM |\z)/ms', $dockerfile, $match );

		return $match[ 1 ] ?? '';
	}


	/** A stand-in application root and supercronic, for run mode. */
	private function fakeImage(): void {
		$this->work = sys_get_temp_dir() . '/scheduler-test-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->work . '/app/vendor/bin', 0700, true );
		mkdir( $this->work . '/bin', 0700 );

		file_put_contents( $this->work . '/cli-list.txt', self::CLI_LIST . "\n" );
		$this->executable( $this->work . '/app/vendor/bin/gf', "#!/bin/sh\n[ \"\$1\" = cli:list ] || exit 2\ncat " . escapeshellarg( $this->work . '/cli-list.txt' ) . "\n" );
		// Records each call. In run mode it prints the crontab rather than running it.
		$this->executable( $this->work . '/bin/supercronic', "#!/bin/sh\necho \"\$*\" >> " . escapeshellarg( $this->work . '/supercronic.log' ) . "\n[ \"\$1\" = -test ] && exit 0\ncat \"\$1\"\n" );
	}


	private function executable( string $path, string $content ): void {
		file_put_contents( $path, $content );
		chmod( $path, 0700 );
	}


	/**
	 * @param string[]              $arguments
	 * @param array<string, string> $environment
	 *
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private function run_( array $arguments, array $environment ): array {
		$environment[ 'PATH' ] = ( $this->work!=='' ? $this->work . '/bin:' : '' ) . '/usr/local/bin:/usr/bin:/bin';
		if( $this->work!=='' ) {
			$environment[ 'SCHEDULER_APP_ROOT' ]  = $this->work . '/app';
			$environment[ 'SCHEDULER_READY_FILE' ] = $this->work . '/ready';
		}

		$command = array_merge( [ 'bash', self::SCRIPT ], $arguments );
		$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, null, $environment );
		$this->assertIsResource( $process );

		$stdout = (string) stream_get_contents( $pipes[ 1 ] );
		$stderr = (string) stream_get_contents( $pipes[ 2 ] );
		fclose( $pipes[ 1 ] );
		fclose( $pipes[ 2 ] );

		return [ 'exit' => proc_close( $process ), 'stdout' => $stdout, 'stderr' => $stderr ];
	}

}
