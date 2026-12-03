# Contributing

## Style

The codebase uses a consistent, deliberately non-PSR-12 house style:

- Hard tabs for indentation, LF line endings, a final newline on every file.
- K&R braces: opening braces stay on the same line as the class/function/control
  structure they belong to.
- `catch` goes on its own line, under the closing `}` of the `try` block.
- Spaces inside the parens of an "expressive" call (`label( 'Id' )`,
  `if( $widget->active )`) and inside array subscripts (`$_GET[ 'limit' ]`), but not
  inside `declare()`, PHP attributes (`#[CoversClass(x::class)]`), or short 0/1-arg
  utility calls.
- Class and file names are lowercase (`class widget`, `widget.php`) - this matches
  gcgov/framework's own convention and must not be "modernized" to StudlyCase; doing
  so breaks PSR-4 autoloading.
- Related assignments are hand-aligned on `=` (see the property list of
  `app/models/widget.php`).

`.php-cs-fixer.dist.php` enforces the subset of this that a fixer can express
unambiguously: tabs, line endings, final newline, K&R braces, `catch` on its own
line. It codifies the style, it does not impose a new one. The rest (expressive-call spacing, subscript spacing, aligned assignments)
stays convention-by-review: PHP-CS-Fixer's rules for these are all-or-nothing and
would either rewrite code that already follows the style or fight it, so enforcing
them isn't worth the diff. Follow the surrounding code.

## Setup

```
composer install                # from the committed composer.lock
cp .env.example .env            # local values for compose and config.json
vendor/bin/gf env --init        # append any reference .env lacks
vendor/bin/gf env               # confirm the configuration resolves
vendor/bin/gf cert:generate-auth  # JWT signing keys (gitignored, never in an image)
```

The MongoDB you point it at must be a **replica set** — every write the framework makes
runs in a transaction, so a standalone serves every read and fails every write. The
compose stack in [LOCAL-DEVELOPMENT.md](LOCAL-DEVELOPMENT.md) runs one, and that page is
the full walkthrough (including creating the first user, which nothing else can do).

`config.json` at the repository root is the whole configuration. Everything that varies
by deployment, and every secret, is a required `%env(...)%` reference — so a missing
variable is a startup failure that names itself, not a half-configured process. Do not
add a value to `config.json` that differs between a developer machine and production;
add the reference, give it a local value in `.env.example`, and let `gf env --init` put
it in `.env` — and if the right value
differs between the host and the container, pin the container's in `docker-compose.yml`
and add it to `ConfigFilesTest::CONTAINER_PINNED`. See [DOCKER.md](DOCKER.md).

## Commands

```
composer format        # apply the fixer
composer format:check  # dry-run; what CI runs
composer phpstan        # static analysis
composer test            # unit suite (tests/Unit) - no database needed
composer test:integration # integration suite (tests/Integration) - needs
                           # APP_TEST_MONGO_URI pointed at a replica-set Mongo
composer ci               # phpstan + format:check + test - run this before pushing
```

## Testing

- **Unit tests** (`tests/Unit`) are pure PHP - no network, no database. When the
  `mongodb` extension isn't loaded, `tests/Shims/MongoDBShims.php` provides
  runtime-functional stand-ins for `MongoDB\BSON\ObjectId` / `UTCDateTime` so these
  tests run the same with or without the extension.
- **Integration tests** (`tests/Integration`) exercise controllers against a real
  MongoDB replica set (every framework write runs in a transaction, which needs
  one). They `markTestSkipped` automatically when
  `APP_TEST_MONGO_URI` isn't set or the ping fails, so they're a no-op in a
  sandbox without Mongo. Point them at a single-node replica set by starting
  `mongod --replSet rs0` and running `php tools/init-mongo-replica-set.php` once
  against it - replication is a startup flag, so a mongod started without
  `--replSet` rejects `replSetInitiate` outright. In CI, the `phpunit` job starts
  `mongo:7` with that flag itself (a `services:` container can't pass arguments to
  the image's command) and runs the same script.
- Coverage floors ratchet up as tests are added (`tools/coverage-check.php`,
  invoked by `composer coverage:check`) - bump the floor in the same PR that adds
  the tests that justify it, to just below the newly measured number.
- A thin wrapper over a live external service (Microsoft Graph, headless Chrome)
  with no local injection point can be excluded from coverage scope with an
  `<exclude>` in `phpunit.xml.dist`'s `<source>`.

No pre-commit hooks are configured - CI is the gate.
