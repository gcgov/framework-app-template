# Running tests in Claude Code on the web

## PHP 8.4 is required

`composer.json` requires `php >=8.4`. `gcgov/framework` v7 uses PHP 8.4 syntax.
The cloud sandbox image is Ubuntu 24.04, which ships PHP 8.3. Under PHP 8.3:

- `composer install` fails on the platform check.
- Most tests fail with `ParseError: syntax error, unexpected token "{"`.

Do not work around this with `composer install --ignore-platform-reqs`. The
install succeeds, but the tests still fail to parse.

## Automatic setup

The SessionStart hook `.claude/hooks/session-start.sh` installs PHP 8.4 when
`php` is older than 8.4. The hook then installs the extensions, a source
checkout of `phpstan/phpstan`, and the composer dependencies. Check `php -v`
first. If it reports 8.4, run the checks.

## Manual setup

If the hook did not run or failed, run these steps as root. They add the
`ondrej/php` PPA, install PHP 8.4 with the extensions the project needs, and
make 8.4 the default `php`.

```bash
curl -sSf "https://keyserver.ubuntu.com/pks/lookup?op=get&search=0x14AA40EC0831756756D7F66C4F4EA0AAE5267A6C" | gpg --dearmor --yes -o /usr/share/keyrings/ondrej-php.gpg
```

```bash
echo "deb [signed-by=/usr/share/keyrings/ondrej-php.gpg] https://ppa.launchpadcontent.net/ondrej/php/ubuntu noble main" > /etc/apt/sources.list.d/ondrej-php.list
```

```bash
apt-get update -qq
```

```bash
DEBIAN_FRONTEND=noninteractive apt-get install -y -qq php8.4-cli php8.4-mongodb php8.4-imagick php8.4-mbstring php8.4-xml php8.4-zip php8.4-gd php8.4-intl php8.4-curl php8.4-bcmath
```

```bash
update-alternatives --set php /usr/bin/php8.4
```

Then rerun the hook to set up `composer.json` and install the dependencies:

```bash
CLAUDE_CODE_REMOTE=true CLAUDE_PROJECT_DIR="$PWD" bash .claude/hooks/session-start.sh
```

The `add-apt-repository` command is not needed. The steps add the PPA key and
source by hand.

## Run the checks

```bash
COMPOSER_ALLOW_SUPERUSER=1 composer ci
```

`composer ci` runs phpstan, the format check, and the unit tests. To run the
integration tests as well, use `./vendor/bin/phpunit`. The integration tests
skip unless `APP_TEST_MONGO_URI` points to a live MongoDB replica set.
