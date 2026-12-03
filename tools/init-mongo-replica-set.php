<?php

declare(strict_types=1);

// Initiates a single-node MongoDB replica set and waits for the node to be elected
// primary. The integration suite writes through the framework, and every framework write
// runs in a transaction, which mongod only offers on a replica set - a standalone rejects it.
//
// mongod has to already be running with --replSet: replication is a startup flag, so a
// server started without it answers replSetInitiate with "This node was not started
// with replication enabled" no matter how long the caller retries. CI starts the
// container that way (see .github/workflows/ci.yml); locally, start mongod with
// --replSet rs0 before running this.
//
// usage: php tools/init-mongo-replica-set.php [uri] [replicaSetName]
//        uri defaults to $APP_TEST_MONGO_URI, replicaSetName to rs0

const TIMEOUT_SECONDS = 60;

$fail = static function( string $message ): never {
	fwrite( STDERR, 'init-mongo-replica-set: ' . $message . "\n" );
	exit( 1 );
};

/** Runs a command against the admin database and returns the first reply document. */
$admin = static function( \MongoDB\Driver\Manager $manager, array $command ): object {
	return $manager->executeCommand( 'admin', new \MongoDB\Driver\Command( $command ) )->toArray()[ 0 ];
};

$uri = $argv[ 1 ] ?? getenv( 'APP_TEST_MONGO_URI' );
if( !is_string( $uri ) || $uri === '' ) {
	$fail( 'pass a connection string as the first argument or set APP_TEST_MONGO_URI' );
}

$replicaSetName = $argv[ 2 ] ?? 'rs0';
$deadline       = time() + TIMEOUT_SECONDS;

// An uninitiated member reports itself as neither primary nor secondary, so the
// discovery-based connection the tests use can't select it yet - everything up to the
// election has to go over a direct connection.
$direct = new \MongoDB\Driver\Manager( $uri, [ 'directConnection' => true ] );

// 1. Wait for mongod to accept commands - in CI the container is still booting.
while( true ) {
	try {
		$admin( $direct, [ 'ping' => 1 ] );
		break;
	}
	catch( \MongoDB\Driver\Exception\Exception $e ) {
		if( time() > $deadline ) {
			$fail( 'no mongod answered at ' . $uri . ' within ' . TIMEOUT_SECONDS . 's - ' . $e->getMessage() );
		}
		usleep( 500000 );
	}
}

// 2. Initiate the set, advertising the address the driver actually connected to: that
// is what replica set discovery hands back to clients, so it has to be reachable from
// here (in CI, the published port on the runner rather than an in-container hostname).
$server = $direct->getServers()[ 0 ] ?? $fail( 'the driver reported no server for ' . $uri );
$member = $server->getHost() . ':' . $server->getPort();

try {
	$admin( $direct, [
		'replSetInitiate' => [
			'_id'     => $replicaSetName,
			'members' => [ [ '_id' => 0, 'host' => $member ] ],
		],
	] );
}
catch( \MongoDB\Driver\Exception\CommandException $e ) {
	// 23 = AlreadyInitialized, which makes re-running this script a no-op. Anything
	// else - notably "not started with replication enabled" - is fatal and retrying
	// it would only stall the build.
	if( $e->getCode() !== 23 ) {
		$fail( 'replSetInitiate failed - ' . $e->getMessage() );
	}
}

// 3. Wait out the election. Transactions and majority writes need a primary, and the
// step up takes a moment after replSetInitiate returns.
while( true ) {
	try {
		$hello = $admin( $direct, [ 'hello' => 1 ] );
		if( !empty( $hello->isWritablePrimary ) ) {
			break;
		}
	}
	catch( \MongoDB\Driver\Exception\Exception $e ) {
		// in-flight connections are dropped as the node steps up - keep polling
	}

	if( time() > $deadline ) {
		$fail( $replicaSetName . ' did not elect a primary within ' . TIMEOUT_SECONDS . 's' );
	}
	usleep( 500000 );
}

// 4. Prove the set is usable the way the tests reach it. They skip rather than fail
// when MongoDB is unreachable, so without this check a broken database would surface
// as a silently empty integration run instead of a red step.
$discovered = new \MongoDB\Driver\Manager( $uri );
try {
	$hello = $admin( $discovered, [ 'hello' => 1 ] );
}
catch( \MongoDB\Driver\Exception\Exception $e ) {
	$fail( 'the replica set is not reachable at ' . $uri . ' - ' . $e->getMessage() );
}

if( empty( $hello->setName ) || empty( $hello->isWritablePrimary ) ) {
	$fail( 'expected a writable primary at ' . $uri . ', got ' . json_encode( $hello ) );
}

echo 'replica set ' . $hello->setName . ' ready - primary ' . $member . "\n";
