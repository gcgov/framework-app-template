<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// In the production / CI environment the mongodb extension is loaded and the
// real MongoDB\BSON classes are available. In the sandbox / local environment
// the extension may be missing, so provide runtime-functional shims.
if ( !extension_loaded( 'mongodb' ) ) {
	require __DIR__ . '/Shims/MongoDBShims.php';
}

// Seed a minimal unifiedConfig so framework code that reads configuration doesn't
// go looking for config.json - and, more to the point, doesn't require the
// %env(...) variables that file declares. Since v7 there is one configuration
// object hanging off \gcgov\framework\config.
$config           = new \gcgov\framework\models\unifiedConfig();
$config->type     = 'local';
$config->basePath = 'api';

// v7 logs to stderr by default. A suite that exercises a failure path that logs would
// bury the test output on stderr. Send the records to logs/{channel}.log (gitignored)
// for the duration of a test run instead.
$config->logging->destination = \gcgov\framework\models\config\environment\logging::DESTINATION_FILE;

// The integration suite (tests/Integration) needs a real default mongoDatabase
// connector - exactly what mdb::getConnector() reads. Unit tests never touch
// this: they stay driverless, and the integration tests skip when the variable is unset.
$testMongoUri = getenv( 'APP_TEST_MONGO_URI' );
if( $testMongoUri !== false && $testMongoUri !== '' ) {
	$testDatabase           = new \gcgov\framework\models\config\environment\mongoDatabase();
	$testDatabase->default  = true;
	$testDatabase->uri      = $testMongoUri;
	$testDatabase->database = 'appTest';
	$testDatabase->audit    = false;
	$testDatabase->encryption->useEncryption = false;
	$config->mongoDatabases = [ $testDatabase ];
}

$prop = new \ReflectionProperty( \gcgov\framework\config::class, 'unifiedConfig' );
$prop->setValue( null, $config );
