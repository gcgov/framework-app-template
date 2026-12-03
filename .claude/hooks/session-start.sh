#!/bin/bash
# SessionStart hook: make `composer ci` (phpstan + php-cs-fixer + phpunit) runnable
# in Claude Code on the web sandboxes.
#
# The sandbox differs from GitHub Actions CI in two ways this script papers over:
#   1. The php mongodb extension is not pre-installed.
#   2. The sandbox egress proxy 403s composer's dist (zipball) downloads from
#      api.github.com, so dependencies are installed --prefer-source. That works
#      for every package except phpstan/phpstan, which publishes no git source on
#      packagist — it is shallow-cloned at a matching tag and handed to composer
#      as a path repository through a sandbox-only manifest.
#
# That manifest (composer-sandbox.json) is a generated copy of composer.json, used
# via composer's COMPOSER environment variable, so the committed composer.json and
# composer.lock are never modified by a sandbox session. Since v7 there are no
# composer variants and no sibling framework repositories to check out: the
# framework is one published package installed from the committed lock.
set -euo pipefail

# Only needed in Claude Code on the web; local/production install from the lock.
if [ "${CLAUDE_CODE_REMOTE:-}" != "true" ]; then
	exit 0
fi

cd "$CLAUDE_PROJECT_DIR"
PARENT="$(dirname "$CLAUDE_PROJECT_DIR")"

SUDO=""
if [ "$(id -u)" != "0" ]; then
	SUDO="sudo -n"
fi

# --- 0. PHP 8.4 --------------------------------------------------------------
# composer.json requires php >=8.4 (gcgov/framework v7 uses PHP 8.4 syntax),
# but the Ubuntu 24.04 image ships PHP 8.3. Install
# 8.4 from the ondrej/php PPA and make it the default `php`. See
# .claude/CLAUDE.md for the same steps run by hand.
if ! php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' 2>/dev/null; then
	echo "Installing PHP 8.4 from the ondrej/php PPA"
	if [ ! -f /etc/apt/sources.list.d/ondrej-php.list ]; then
		curl -sSf --max-time 60 "https://keyserver.ubuntu.com/pks/lookup?op=get&search=0x14AA40EC0831756756D7F66C4F4EA0AAE5267A6C" \
			| $SUDO gpg --dearmor --yes -o /usr/share/keyrings/ondrej-php.gpg
		echo "deb [signed-by=/usr/share/keyrings/ondrej-php.gpg] https://ppa.launchpadcontent.net/ondrej/php/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") main" \
			| $SUDO tee /etc/apt/sources.list.d/ondrej-php.list >/dev/null
	fi
	$SUDO apt-get update -qq
	DEBIAN_FRONTEND=noninteractive $SUDO apt-get install -y -qq \
		php8.4-cli php8.4-mongodb php8.4-imagick php8.4-mbstring php8.4-xml \
		php8.4-zip php8.4-gd php8.4-intl php8.4-curl php8.4-bcmath
	$SUDO update-alternatives --set php /usr/bin/php8.4
fi

# --- 1. PHP extensions -------------------------------------------------------
PHPV="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
missing=()
php -m | grep -qix mongodb || missing+=("php${PHPV}-mongodb")
php -m | grep -qix zip || missing+=("php${PHPV}-zip")
if [ "${#missing[@]}" -gt 0 ]; then
	echo "Installing PHP extensions: ${missing[*]}"
	$SUDO apt-get update -qq
	$SUDO apt-get install -y -qq "${missing[@]}"
fi

# --- 2. phpstan/phpstan as a path repository ----------------------------------
if [ ! -d "$PARENT/phpstan" ]; then
	# The version the committed lock pins, so the sandbox analyses with what CI does.
	TAG="$(php -r '
		$l = json_decode(file_get_contents("composer.lock"), true);
		foreach (($l["packages-dev"] ?? []) as $p) { if ($p["name"] === "phpstan/phpstan") { echo ltrim($p["version"], "v"); break; } }
	' || true)"
	TAG="${TAG:-2.2.8}"
	echo "Cloning phpstan/phpstan at $TAG"
	git clone --depth 1 --branch "$TAG" https://github.com/phpstan/phpstan.git "$PARENT/phpstan"
	# Stamp an explicit version so the path repository resolves without git
	# metadata (the shallow clone is at a detached tag).
	TAG="$TAG" php -r '
		$f = $_SERVER["argv"][1];
		$p = json_decode(file_get_contents($f), true);
		$p["version"] = getenv("TAG");
		file_put_contents($f, json_encode($p, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
	' "$PARENT/phpstan/composer.json"
fi

# --- 3. composer-sandbox.json = composer.json + the phpstan path repo ---------
# Generated, gitignored, and selected through $COMPOSER below — the committed
# manifest and lock stay exactly as CI and the Docker build see them.
php -r '
	$c = json_decode(file_get_contents("composer.json"), true);
	$c["repositories"][] = ["type" => "path", "url" => "../phpstan", "options" => ["symlink" => false]];
	file_put_contents("composer-sandbox.json", json_encode($c, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
'

# --- 4. Install dependencies ---------------------------------------------------
export COMPOSER_ALLOW_SUPERUSER=1
export COMPOSER=composer-sandbox.json
install_deps() {
	composer install --no-interaction --no-progress --prefer-source
}
if ! install_deps; then
	# A sandbox lock resolved before the phpstan path repo existed (or a transient
	# proxy failure) can poison the install; re-resolve once.
	echo "composer install failed; removing composer-sandbox.lock and retrying"
	rm -f composer-sandbox.lock
	sleep 2
	install_deps
fi

# Let `composer ci` run as root in the sandbox, against the sandbox manifest.
if [ -n "${CLAUDE_ENV_FILE:-}" ]; then
	grep -qs 'COMPOSER_ALLOW_SUPERUSER' "$CLAUDE_ENV_FILE" || echo 'export COMPOSER_ALLOW_SUPERUSER=1' >> "$CLAUDE_ENV_FILE"
	grep -qs 'COMPOSER=composer-sandbox.json' "$CLAUDE_ENV_FILE" || echo 'export COMPOSER=composer-sandbox.json' >> "$CLAUDE_ENV_FILE"
fi

echo "composer ci prerequisites ready (run: composer ci)"
