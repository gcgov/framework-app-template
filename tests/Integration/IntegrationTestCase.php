<?php

declare(strict_types=1);

namespace app\tests\Integration;

use gcgov\framework\services\mongodb\tools\mdb;
use PHPUnit\Framework\TestCase;

/**
 * Base class for the integration suite. Skips (rather than fails) when no live
 * MongoDB is reachable - APP_TEST_MONGO_URI unset, or the ping fails - so the
 * suite is a safe no-op in sandboxes without a Mongo service and only exercises
 * real database behavior in CI and local development.
 *
 * The database must be a replica set: every write the framework makes runs in a
 * transaction. tools/init-mongo-replica-set.php prepares one.
 */
abstract class IntegrationTestCase extends TestCase {

	/** Every collection the application writes to - emptied before each test for isolation. Add yours here. */
	private const array COLLECTIONS = [
		\app\models\widget::_COLLECTION,
	];


	protected function setUp(): void {
		$uri = getenv( 'APP_TEST_MONGO_URI' );
		if( $uri === false || $uri === '' ) {
			$this->markTestSkipped( 'APP_TEST_MONGO_URI is not set - integration tests require a live MongoDB replica set.' );
		}

		try {
			$mdb = new mdb();
			$mdb->db->command( [ 'ping' => 1 ] );
		}
		catch( \Throwable $e ) {
			$this->markTestSkipped( 'Could not reach the test MongoDB instance: ' . $e->getMessage() );
		}

		foreach( self::COLLECTIONS as $collection ) {
			( new mdb( collection: $collection ) )->collection->deleteMany( [] );
		}
	}

}
