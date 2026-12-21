<?php

declare(strict_types=1);

namespace app\tests\Unit;

use gcgov\framework\models\unifiedConfig;
use gcgov\framework\services\environment\configLoader;
use gcgov\framework\services\environment\dotEnvLoader;
use gcgov\framework\services\environment\environmentException;
use PHPUnit\Framework\TestCase;

/**
 * Pins the contract of the committed config.json.
 *
 * Every %env() reference is required, so the failure mode this guards against is a clean
 * checkout — or the image built from it — refusing to boot because a variable nobody
 * documented is missing. The manifest is derived from config.json itself, so this test
 * asserts the derivation rather than a hand-written list.
 */
final class ConfigFilesTest extends TestCase {

	private const string ROOT = __DIR__ . '/../..';

	/** The values a developer supplies. Deliberately written out, so adding a required reference fails here first. */
	private const array DEV_ENVIRONMENT = [
		'APP_TYPE'                  => 'local',
		'APP_ROOT_URL'              => 'http://localhost:8080',
		'APP_BASE_PATH'             => '/',
		'APP_REDIRECT_AFTER_LOGIN'  => 'http://localhost:5173/auth/sign-in',
		'APP_REDIRECT_AFTER_LOGOUT' => 'http://localhost:5173/auth/sign-out',
		'MONGO_DATABASE'            => 'app',
		'MONGO_URI'                 => 'mongodb://mongodb:27017/?replicaSet=rs0',
		'APP_JWT_KEY_PATH'          => '/var/www/app/srv/jwtCertificates/',
	];

	/**
	 * The variables whose correct value differs between the host gf CLI and the php
	 * container, so docker-compose.yml pins them and .env carries the host's value.
	 *
	 * @var array<string, string>
	 */
	private const array CONTAINER_PINNED = [
		'APP_JWT_KEY_PATH' => '/var/www/app/srv/jwtCertificates/',
		'MONGO_URI'        => 'mongodb://mongodb:27017/?replicaSet=rs0',
	];

	/** @var array<string, string> */
	private array $envSnapshot = [];


	protected function setUp(): void {
		$this->envSnapshot = $_ENV;
		foreach( self::DEV_ENVIRONMENT as $name => $value ) {
			$this->setEnv( $name, $value );
		}

		// Prime the .env load while every documented variable is set, so a developer's
		// own .env cannot later satisfy a reference this test deliberately clears.
		// loadOnce() is a no-op after the first call, and the real environment always
		// beats a file, so the values above are what config.json resolves against.
		dotEnvLoader::loadOnce( self::ROOT );
	}


	protected function tearDown(): void {
		foreach( array_keys( $_ENV ) as $key ) {
			if( !array_key_exists( $key, $this->envSnapshot ) ) {
				putenv( $key );
				unset( $_SERVER[ $key ] );
			}
		}
		$_ENV = $this->envSnapshot;
	}


	private function setEnv( string $name, string $value ): void {
		$_ENV[ $name ] = $value;
		putenv( $name . '=' . $value );
	}


	private function clearEnv( string $name ): void {
		unset( $_ENV[ $name ], $_SERVER[ $name ] );
		putenv( $name );
	}


	public function testConfigResolvesWithTheDocumentedDeveloperEnvironment(): void {
		$config = configLoader::load( self::ROOT );

		$this->assertInstanceOf( unifiedConfig::class, $config );
		$this->assertSame( 'local', $config->type );
		$this->assertSame( 'mongodb://mongodb:27017/?replicaSet=rs0', $config->mongoDatabases[ 0 ]->uri );
		$this->assertSame( 'app', $config->mongoDatabases[ 0 ]->database );
		$this->assertSame( 'Application', $config->app->title, 'the placeholder `gf init --title` overwrites' );
	}


	/**
	 * The manifest and the config file cannot drift, because the manifest IS the config
	 * file. If this list changes, `gf env --init` changes with it automatically.
	 */
	public function testConfigReferencesExactlyTheDocumentedVariables(): void {
		$references = configLoader::references( self::ROOT );

		// Compared as a set: the order is config.json's key order, which is a formatting
		// choice, not a contract.
		$referenced = array_keys( $references );
		$documented = array_keys( self::DEV_ENVIRONMENT );
		sort( $referenced );
		sort( $documented );
		$this->assertSame( $documented, $referenced );
		$this->assertTrue( $references[ 'MONGO_URI' ], 'the connection string is a secret' );
		$this->assertFalse( $references[ 'APP_TYPE' ] );
	}


	/** Each reference is required: dropping any one of them must stop the application. */
	public function testEveryReferenceIsRequired(): void {
		foreach( array_keys( self::DEV_ENVIRONMENT ) as $name ) {
			$this->clearEnv( $name );

			try {
				configLoader::load( self::ROOT );
				$this->fail( 'config.json resolved without ' . $name . ' — every reference is supposed to be required' );
			}
			catch( environmentException $e ) {
				$this->assertStringContainsString( $name, $e->getMessage() );
			}
			finally {
				$this->setEnv( $name, self::DEV_ENVIRONMENT[ $name ] );
			}
		}
	}


	/**
	 * The production path: the connection string arrives as a provisioned file rather than
	 * an environment variable, and the same committed config.json reads it.
	 */
	public function testMongoUriCanBeSuppliedAsAProvisionedSecretFile(): void {
		$secretFile = tempnam( sys_get_temp_dir(), 'mongo' );
		$this->assertIsString( $secretFile );
		file_put_contents( $secretFile, "mongodb+srv://user:pass@cluster/\n" );

		$this->clearEnv( 'MONGO_URI' );
		$this->setEnv( 'MONGO_URI_FILE', $secretFile );

		try {
			$config = configLoader::load( self::ROOT );
			$this->assertSame( 'mongodb+srv://user:pass@cluster/', $config->mongoDatabases[ 0 ]->uri );
		}
		finally {
			$this->clearEnv( 'MONGO_URI_FILE' );
			unlink( $secretFile );
		}
	}


	/**
	 * The container's output is the log: gcgov/deploy keeps it in the host's journal across
	 * deploys. A file in logs/ would need a volume and a rotation rule, and would never
	 * reach the journal.
	 */
	public function testLoggingGoesToStderr(): void {
		$this->assertSame( 'stderr', configLoader::load( self::ROOT )->logging->destination );
	}


	/** No optional integration blocks: an application adds what it actually uses. */
	public function testTemplateShipsNoUnusedIntegrationBlocks(): void {
		$raw = json_decode( (string)file_get_contents( self::ROOT . '/config.json' ), true );
		$this->assertIsArray( $raw );

		// settings held only useSession, which the framework removed; cronMonitor was
		// registered as a service but never given a url, so it did nothing. Both would now
		// be present-and-blank blocks, which is what this test exists to prevent.
		foreach( [ 'microsoft', 'payjunction', 'sqlDatabases', 'environments', 'settings', 'cronMonitor' ] as $absent ) {
			$this->assertArrayNotHasKey( $absent, $raw );
		}
		foreach( [ 'serverName', 'cookieUrl', 'phpPath', 'baseUrl' ] as $removed ) {
			$this->assertArrayNotHasKey( $removed, $raw );
		}
	}


	/**
	 * Which Framework Services this application runs, asserted against the real committed
	 * config.json — this is the only place that fact is now recorded.
	 */
	public function testEnabledServicesAreAuthUserCrudAndDocumentation(): void {
		$services = configLoader::load( self::ROOT )->services;

		$this->assertNotNull( $services->auth );
		$this->assertSame( 'oauth', $services->auth->provider );
		$this->assertTrue( $services->auth->isOauth() );
		$this->assertNotNull( $services->userCrud );
		$this->assertNotNull( $services->documentation );
	}


	/** Selecting a provider selects its block and only its block. */
	public function testOnlyTheSelectedAuthProviderIsConfigured(): void {
		$auth = configLoader::load( self::ROOT )->services->auth;

		$this->assertNotNull( $auth->oauth, 'the selected provider hydrates to its defaults when omitted' );
		$this->assertNull( $auth->msFront );
	}


	/**
	 * Shipped blank, these would be configuration that looks deliberate and is not. They
	 * take their defaults; README documents them for an application that wants to change them.
	 */
	public function testNewUserProvisioningTakesItsFailClosedDefaults(): void {
		$auth = configLoader::load( self::ROOT )->services->auth;

		$this->assertTrue( $auth->blockNewUsers, 'only users already in the database may sign in' );
		$this->assertSame( [], $auth->defaultNewUserRoles );
	}


	/** A missing section must hydrate to its defaults rather than fataling. */
	public function testAbsentSectionsHydrateToDefaults(): void {
		$config = configLoader::load( self::ROOT );

		$this->assertSame( '', $config->microsoft->clientId );
		$this->assertSame( '', $config->payjunction->username );
		$this->assertSame( [], $config->sqlDatabases );
	}


	/** Issuer and audience are not configured separately — they derive from the app's own urls. */
	public function testJwtIssuerAndAudienceDeriveFromTheApplicationUrls(): void {
		$config = configLoader::load( self::ROOT );

		$this->assertSame( 'http://localhost:8080', $config->getTokenIssuedBy() );
		$this->assertSame( '/', $config->getTokenPermittedFor() );
	}


	/**
	 * MongoDB must run as a replica set, and nothing else in the stack says so out loud.
	 *
	 * Every write the framework makes opens a transaction, which MongoDB offers only on a
	 * replica set or a sharded cluster. A standalone mongod serves every read and fails
	 * every write — so dropping this flag leaves a stack that starts, answers /health, lists
	 * widgets, and cannot save one. That is a regression a smoke test does not catch, which
	 * is what earns it a test.
	 */
	public function testTheLocalStackRunsMongoAsAReplicaSet(): void {
		$mongo = $this->composeService( 'mongodb' );

		$this->assertContains( '--replSet', $mongo[ 'command' ] ?? [], 'a standalone mongod cannot serve any write this framework makes' );
		$this->assertSame( 'service_healthy', $this->composeService( 'php' )[ 'depends_on' ][ 'mongodb' ][ 'condition' ] ?? null, 'the healthcheck is what initiates the set, so php must wait for it rather than for the process' );
	}


	/**
	 * The variables one .env cannot get right for both sides are pinned in the compose file.
	 *
	 * .env is read by the host gf CLI and by the container. MONGO_URI must name localhost on
	 * one and the compose service on the other; APP_JWT_KEY_PATH must name a host-relative
	 * and a container-absolute path. Pinning them under `environment:` (which beats
	 * `env_file:`) is what lets one file serve both — and losing either pin is silent, since
	 * the host's value resolves perfectly well inside the container and simply points nowhere.
	 */
	public function testTheContainerPinsTheVariablesThatDifferBySide(): void {
		$environment = $this->composeService( 'php' )[ 'environment' ] ?? [];

		foreach( self::CONTAINER_PINNED as $name => $value ) {
			$this->assertSame( $value, $environment[ $name ] ?? null, $name . ' must be pinned in docker-compose.yml: .env cannot hold a value correct on both the host and the container' );
		}
	}


	/** Every pinned variable is one config.json actually reads. */
	public function testEveryPinnedVariableIsReferencedByConfig(): void {
		$references = configLoader::references( self::ROOT );

		foreach( array_keys( self::CONTAINER_PINNED ) as $name ) {
			$this->assertArrayHasKey( $name, $references );
		}
	}


	/**
	 * .env.example must declare every variable docker compose interpolates.
	 *
	 * Compose reads `.env` and only `.env`, so `cp .env.example .env` is the whole supply
	 * chain for these. A ${VAR} the example file does not declare silently falls back to its
	 * default — no warning, no error — which is how a published port or a CORS origin ends up
	 * ignored.
	 */
	public function testEnvExampleDeclaresEveryVariableComposeInterpolates(): void {
		$compose = (string)file_get_contents( self::ROOT . '/docker-compose.yml' );
		$example = (string)file_get_contents( self::ROOT . '/.env.example' );

		preg_match_all( '/\$\{([A-Z0-9_]+)(?::-[^}]*)?}/', $compose, $matches );
		$interpolated = array_unique( $matches[ 1 ] );
		$this->assertNotEmpty( $interpolated );

		foreach( $interpolated as $name ) {
			$this->assertMatchesRegularExpression( '/^' . preg_quote( $name, '/' ) . '=/m', $example, $name . ' is interpolated by docker-compose.yml but .env.example does not declare it' );
		}
	}


	/**
	 * The CORS origins become keys in an nginx `map`, and a duplicate key stops nginx
	 * from starting - so equal defaults are a stack that will not boot.
	 */
	public function testTheCorsOriginsAreDistinct(): void {
		$environment = $this->composeService( 'nginx' )[ 'environment' ] ?? [];
		$origins     = [];
		foreach( $environment as $name => $value ) {
			if( str_starts_with( (string)$name, 'CORS_ORIGIN_' ) ) {
				$origins[] = $value;
			}
		}

		$this->assertNotEmpty( $origins );
		$this->assertSame( $origins, array_unique( $origins ), 'a duplicate nginx map key is fatal at container start' );
	}


	/**
	 * .env.example declares every config.json reference with a local value, so a fresh
	 * `cp .env.example .env` boots and `gf env --init` has nothing to add. A reference
	 * added to config.json without a line here fails this test rather than the first boot.
	 */
	public function testEnvExampleDeclaresEveryConfigReference(): void {
		$example = (string)file_get_contents( self::ROOT . '/.env.example' );

		foreach( array_keys( configLoader::references( self::ROOT ) ) as $name ) {
			$this->assertMatchesRegularExpression( '/^' . preg_quote( $name, '/' ) . '=\S/m', $example, $name . ' is referenced by config.json but .env.example gives it no local value' );
		}
	}


	/**
	 * PHP records REMOTE_ADDR in the audit log and on each refresh token. Behind Traefik that is Traefik's
	 * address, unless nginx takes the client address from X-Forwarded-For. It may trust that header from a
	 * private address only, and it must take the last address in it: a client can write the others.
	 */
	public function testNginxTakesTheClientAddressFromATrustedProxyOnly(): void {
		$template = (string)file_get_contents( self::ROOT . '/docker/nginx/default.conf.template' );

		$this->assertMatchesRegularExpression( '/^    real_ip_header\s+X-Forwarded-For;$/m', $template );
		$this->assertDoesNotMatchRegularExpression( '/^\s*real_ip_recursive\s+on;/m', $template, 'recursive mode can return an address the client wrote' );

		preg_match_all( '/^    set_real_ip_from\s+(\S+);$/m', $template, $matches );
		$this->assertEqualsCanonicalizing( [ '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7' ], $matches[ 1 ], 'only private ranges may be trusted' );
	}


	/**
	 * Behind the Cloudflare proxy, the address Traefik saw is a Cloudflare server, and the visitor's address is
	 * in CF-Connecting-IP. An internal user reaches Traefik directly and can write that header. So nginx may
	 * read it only on a request that carries Traefik's proof of the edge client certificate, the header
	 * X-Forwarded-Tls-Client-Cert-Info, which a client cannot write. Traefik writes it only on port 8443, which
	 * Cloudflare reaches and which requires the edge client certificate (gcgov/deploy, ADR 0017 and ADR 0018).
	 * The template holds no Cloudflare address. Each PHP location must pass the result as REMOTE_ADDR.
	 * tests/nginx-client-address.sh runs the same rules in a real nginx and PHP-FPM.
	 */
	public function testNginxTakesTheCloudflareVisitorAddressOnlyWithTheEdgeProof(): void {
		$template = (string)file_get_contents( self::ROOT . '/docker/nginx/default.conf.template' );

		$this->assertSame( 1, preg_match( '/^map \$http_x_forwarded_tls_client_cert_info \$edge_proof \{\n(.*?)^\}$/ms', $template, $proof ) );
		$this->assertMatchesRegularExpression( '/^\s+""\s+0;$/m', $proof[ 1 ], 'no proof header means no proof' );
		$this->assertMatchesRegularExpression( '/^\s+default\s+1;$/m', $proof[ 1 ] );

		$this->assertSame( 1, preg_match( '/^map "\$edge_proof:\$http_cf_connecting_ip" \$client_addr \{\n(.*?)^\}$/ms', $template, $map ) );
		$this->assertMatchesRegularExpression( '/^\s+default\s+\$remote_addr;$/m', $map[ 1 ] );
		$this->assertMatchesRegularExpression( '/^\s+"~\^1:\(\?<visitor>\[0-9A-Fa-f\.:\]\{2,45\}\)\$"\s+\$visitor;$/m', $map[ 1 ], 'only one address, and only with the proof' );
		$this->assertSame( 2, preg_match_all( '/^\s+\S+\s+\S+;$/m', $map[ 1 ] ), 'no other rule can set the address' );

		$this->assertDoesNotMatchRegularExpression( '/^\s*geo\s/m', $template, 'an address list here would need an update each time Cloudflare changes a range' );
		$this->assertDoesNotMatchRegularExpression( '/\$http_cf_connecting_ip(?!" \$client_addr)/', $template, 'CF-Connecting-IP is read in the one map' );

		preg_match_all( '/^    location [^{\n]+\{\n(.*?)^    \}$/ms', $template, $blocks );
		$phpBlocks = array_values( array_filter( $blocks[ 1 ], static fn( string $block ): bool => preg_match( '/^\s+include\s+fastcgi_params;$/m', $block ) === 1 ) );
		$this->assertCount( 1, $phpBlocks, 'the front controller' );
		foreach( $phpBlocks as $block ) {
			$this->assertMatchesRegularExpression( '/include\s+fastcgi_params;.*^\s+fastcgi_param\s+REMOTE_ADDR\s+\$client_addr;$/ms', $block, 'each PHP location replaces REMOTE_ADDR after fastcgi_params' );
		}
	}


	/**
	 * Read one service out of the committed compose file.
	 *
	 * @return array<string, mixed>
	 */
	private function composeService( string $name ): array {
		/** @var array<string, mixed> $parsed */
		$parsed = \Symfony\Component\Yaml\Yaml::parseFile( self::ROOT . '/docker-compose.yml' );
		$this->assertArrayHasKey( $name, $parsed[ 'services' ] );

		return $parsed[ 'services' ][ $name ];
	}

}
