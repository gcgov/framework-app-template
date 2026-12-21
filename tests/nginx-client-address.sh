#!/usr/bin/env bash
#
# PHP writes REMOTE_ADDR to the audit log and to each refresh token. This checks, in a real
# nginx and a real PHP-FPM, which address docker/nginx/default.conf.template gives PHP.
#
# Behind the Cloudflare proxy, the visitor's address is in CF-Connecting-IP, and nginx may read
# it only on a request that carries Traefik's proof of the edge client certificate, the header
# X-Forwarded-Tls-Client-Cert-Info (gcgov/deploy, ADR 0017 and ADR 0018). Traefik writes it only
# on port 8443, which Cloudflare reaches. An internal user reaches Traefik on port 443, can
# write CF-Connecting-IP, and has no proof.
#
# tests/Unit/ConfigFilesTest.php reads the same rules as text. That test cannot show what the
# rules do, and one of them depends on PHP-FPM: each PHP location sets REMOTE_ADDR a second
# time, after fastcgi_params, and PHP-FPM keeps the last value.
#
# The requests come from the PHP container, which plays Traefik: a peer with a private address
# that writes the address it saw as the last entry of X-Forwarded-For.
#
# Needs Docker. The images are the two that the Dockerfile builds on. To take them from
# another registry, such as where Docker Hub refuses the pull, set NGINX_IMAGE and PHP_IMAGE.
#
# Run: tests/nginx-client-address.sh

set -uo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
NGINX_IMAGE="${NGINX_IMAGE:-$(sed -n 's/^FROM \(nginx:[^ ]*\) AS nginx$/\1/p' "$REPO_ROOT/Dockerfile")}"
PHP_IMAGE="${PHP_IMAGE:-$(sed -n 's/^FROM \(php:[^ ]*\) AS base$/\1/p' "$REPO_ROOT/Dockerfile")}"
if [ -z "$NGINX_IMAGE" ] || [ -z "$PHP_IMAGE" ]; then
	echo 'nginx-client-address: the Dockerfile names no nginx or php base image' >&2
	exit 1
fi

NAME="nginx-client-address-$$"
WORK="$(mktemp -d)"
cleanup() {
	docker rm -f "$NAME-nginx" "$NAME-php" >/dev/null 2>&1
	docker network rm "$NAME" >/dev/null 2>&1
	rm -rf "$WORK"
}
trap cleanup EXIT

failures=0
pass() { printf '  ok    %s\n' "$1"; }
fail() { printf '  FAIL  %s\n     %s\n' "$1" "$2"; failures=$(( failures + 1 )); }

# The front controller of the test: it prints the address PHP was given.
mkdir -p "$WORK/www"
# shellcheck disable=SC2016  # PHP code, not a shell expansion
echo '<?php header( "Content-Type: text/plain" ); echo $_SERVER[ "REMOTE_ADDR" ] ?? "none";' > "$WORK/www/index.php"
chmod -R a+rX "$WORK"

docker network create "$NAME" >/dev/null || { echo 'nginx-client-address: could not create the network' >&2; exit 1; }
docker run -d --name "$NAME-php" --network "$NAME" --network-alias php \
	-v "$WORK/www:/var/www/app/www:ro" "$PHP_IMAGE" >/dev/null \
	|| { echo "nginx-client-address: could not start $PHP_IMAGE" >&2; exit 1; }
docker run -d --name "$NAME-nginx" --network "$NAME" --network-alias nginx \
	-e PHP_FPM_HOST=php:9000 \
	-e CORS_ORIGIN_APP=http://localhost:8080 \
	-e CORS_ORIGIN_FRONTEND=http://localhost:5173 \
	-e CORS_ORIGIN_SWAGGER=http://localhost:8081 \
	-e NGINX_ENVSUBST_FILTER='^(CORS_ORIGIN_|PHP_FPM_HOST)' \
	-v "$REPO_ROOT/docker/nginx/default.conf.template:/etc/nginx/templates/default.conf.template:ro" \
	"$NGINX_IMAGE" >/dev/null \
	|| { echo "nginx-client-address: could not start $NGINX_IMAGE" >&2; exit 1; }

# address <path> [curl arguments] prints the address PHP was given for one request.
address() {
	local path="$1"
	shift
	docker exec "$NAME-php" curl -s --max-time 5 "$@" "http://nginx$path"
}

PEER=203.0.113.7
VISITOR=198.51.100.7
PROOF='X-Forwarded-Tls-Client-Cert-Info: Subject%3D%22CN%3Dgcgov+bridge+edge+client%22'

got=''
for _ in $(seq 50); do
	got="$(address /wait -H "X-Forwarded-For: $PEER")"
	[ "$got" = "$PEER" ] && break
	sleep 0.2
done
if [ "$got" = "$PEER" ]; then
	pass 'PHP gets the address Traefik saw'
else
	fail 'PHP gets the address Traefik saw' "got: ${got:-no answer}; the nginx log follows"
	docker logs "$NAME-nginx" 2>&1 | tail -15
	exit 1
fi

expect() {
	local label="$1" want="$2" path="$3" got
	shift 3
	got="$(address "$path" "$@")"
	if [ "$got" = "$want" ]; then
		pass "$label"
	else
		fail "$label" "want $want, got: ${got:-no answer}"
	fi
}

echo 'nginx client address: a request with no proof, such as an internal user'
expect 'CF-Connecting-IP is ignored' "$PEER" /a \
	-H "X-Forwarded-For: $PEER" -H "CF-Connecting-IP: $VISITOR"
expect 'an address the client wrote in X-Forwarded-For is ignored' "$PEER" /a \
	-H "X-Forwarded-For: $VISITOR, $PEER" -H "CF-Connecting-IP: $VISITOR"

echo 'nginx client address: a request with the proof, through Cloudflare'
expect 'PHP gets the visitor from CF-Connecting-IP' "$VISITOR" /a \
	-H "X-Forwarded-For: $PEER" -H "$PROOF" -H "CF-Connecting-IP: $VISITOR"
expect 'an IPv6 visitor' 2001:db8::7 /a \
	-H "X-Forwarded-For: $PEER" -H "$PROOF" -H 'CF-Connecting-IP: 2001:db8::7'
expect 'a value that is not one address keeps the address Traefik saw' "$PEER" /a \
	-H "X-Forwarded-For: $PEER" -H "$PROOF" -H "CF-Connecting-IP: $VISITOR, 192.0.2.1"
expect 'no CF-Connecting-IP keeps the address Traefik saw' "$PEER" /a \
	-H "X-Forwarded-For: $PEER" -H "$PROOF"

echo
if [ "$failures" -eq 0 ]; then
	echo 'all nginx client address checks passed'
else
	echo "$failures nginx client address check(s) failed"
	exit 1
fi
