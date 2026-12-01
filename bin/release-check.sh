#!/usr/bin/env bash
# shellcheck disable=SC2030,SC2031,SC2329  # subshell exports are intentional; cleanup is called by the EXIT trap
# Release gate: checks that must pass before the repository is published or a release is cut.
#
# Usage: bin/release-check.sh [static|prod|demo|all]      (default: all; also: make release-check mode=static)
#
#   static  no containers except tool images: dependency audits, tracked-file deny list, forbidden strings, gitleaks,
#           actionlint and zizmor on the workflows
#   prod    builds the production image from a fresh clone of HEAD, inspects it, starts the production stack under a
#           gate project name with dummy secrets and probes it over HTTPS
#   demo    runs "make demo" in the fresh clone with empty API keys and then bin/demo-smoke.sh against it
#   all     static + prod + demo
#
# Host dependencies: bash, git, Docker with the Compose plugin. Everything else runs in containers.
#
# Environment:
#   RELEASE_CHECK_WORKTREE=1   also take uncommitted and untracked (not ignored) files into account: the tracked-file
#                              checks look at "git ls-files --cached --others --exclude-standard" and the fresh clone is
#                              overlaid with the working tree. For validating changes before they are committed. The
#                              gitleaks scan always covers committed history only.
#   RELEASE_CHECK_PROJECT      Compose project name of the gate stack (must start with "tcgs-gate"; default tcgs-gate-rc)
#   RELEASE_CHECK_HTTP_PORT / RELEASE_CHECK_HTTPS_PORT   host ports of the gate stack (default 28080 / 24431)
#   RELEASE_CHECK_POSTGRES_PORT / RELEASE_CHECK_MONGODB_PORT   database host ports of the demo stack (25432 / 27217)
#
# Exit status: 0 when every check passed or was skipped, 1 when one failed, 2 on a usage error.

set -u -o pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MODE="${1:-all}"

# Pinned tool images (tag + digest). Renovate does not track this file: bump them by hand.
GITLEAKS_IMAGE="ghcr.io/gitleaks/gitleaks:v8.30.0@sha256:691af3c7c5a48b16f187ce3446d5f194838f91238f27270ed36eef6359a574d9"
ACTIONLINT_IMAGE="rhysd/actionlint:1.7.12@sha256:b1934ee5f1c509618f2508e6eb47ee0d3520686341fec936f3b79331f9315667"
ZIZMOR_IMAGE="ghcr.io/zizmorcore/zizmor:1.33.1@sha256:ecd3ffe6158de1322e05a044ed43749bee12b1dccb7e1a7859bc6ac4b2a1c516"
# The bun image comes from the Dockerfile so the audit always runs with the toolchain that builds the assets.
BUN_IMAGE="$(awk '/^FROM oven\/bun/ {print $2; exit}' "${ROOT}/Dockerfile")"

GATE_PROJECT="${RELEASE_CHECK_PROJECT:-tcgs-gate-rc}"
GATE_HTTP_PORT="${RELEASE_CHECK_HTTP_PORT:-28080}"
GATE_HTTPS_PORT="${RELEASE_CHECK_HTTPS_PORT:-24431}"
GATE_POSTGRES_PORT="${RELEASE_CHECK_POSTGRES_PORT:-25432}"
GATE_MONGODB_PORT="${RELEASE_CHECK_MONGODB_PORT:-27217}"
GATE_IMAGES_PREFIX="${GATE_PROJECT}-"
AUDIT_IMAGE="${GATE_PROJECT}-audit-php:check"
WORKTREE="${RELEASE_CHECK_WORKTREE:-0}"

TMP=""
CLONE=""
STACK_STARTED=0
declare -a RESULTS=()
FAILED=0

# --- helpers -------------------------------------------------------------------------------------------------------

record() { # record <PASS|FAIL|SKIP> <check name> <reason>
	local status="$1" name="$2" reason="$3"
	RESULTS+=("${status}|${name}|${reason}")
	printf '%-5s %s: %s\n' "${status}" "${name}" "${reason}"
	if [ "${status}" = "FAIL" ]; then
		FAILED=$((FAILED + 1))
	fi
}

# Every tracked file, NUL separated, without files that no longer exist on disk.
tracked_files() {
	local flags=(--cached) file
	if [ "${WORKTREE}" = "1" ]; then
		flags=(--cached --others --exclude-standard)
	fi
	git -C "${ROOT}" ls-files -z "${flags[@]}" | while IFS= read -r -d '' file; do
		if [ -e "${ROOT}/${file}" ]; then
			printf '%s\0' "${file}"
		fi
	done
}

gate_compose() { # docker compose against the production stack in the fresh clone, under the gate project name
	(
		cd "${CLONE}" || exit 1
		export COMPOSE_PROJECT_NAME="${GATE_PROJECT}"
		export IMAGES_PREFIX="${GATE_IMAGES_PREFIX}"
		export HTTP_PORT="${GATE_HTTP_PORT}" HTTPS_PORT="${GATE_HTTPS_PORT}" HTTP3_PORT="${GATE_HTTPS_PORT}"
		export PROD_BIND_ADDRESS=127.0.0.1 # the gate stack carries a public dummy APP_SECRET: loopback only
		# Dummy secrets: compose.prod.yaml aborts when one is missing. None of these is a real credential.
		export APP_SECRET="release-check-secret-0123456789abcdef0123456789abcdef"
		export VOYAGE_API_KEY="release-check-dummy-key"
		export POSTGRES_USER="app" POSTGRES_PASSWORD="release-check-dummy-password" POSTGRES_DB="app"
		export MONGODB_USERNAME="root" MONGODB_PASSWORD="release-check-dummy-password" MONGODB_DB="app"
		docker compose -f compose.yaml -f compose.prod.yaml "$@"
	)
}

cleanup() {
	local status=$?
	if [ "${STACK_STARTED}" = "1" ] && [ -n "${CLONE}" ] && [ -d "${CLONE}" ]; then
		echo "Tearing down the gate stack (${GATE_PROJECT})..."
		gate_compose down --volumes --remove-orphans >/dev/null 2>&1
	fi
	if [ -n "${TMP}" ]; then
		# The demo's containers write root-owned files (vendor/, var/) into the clone; hand those back to this user first.
		if [ -n "${CLONE}" ] && [ -d "${CLONE}" ] && [ -n "${BUN_IMAGE}" ] && [ -n "$(find "${CLONE}" -maxdepth 2 -user 0 -print -quit 2>/dev/null)" ]; then
			docker run --rm -u 0 -v "${CLONE}:/gate-clone" "${BUN_IMAGE}" chown -R "$(id -u):$(id -g)" /gate-clone >/dev/null 2>&1
		fi
		rm -rf "${TMP}"
	fi
	exit "${status}"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

# --- fresh clone (shared by the prod and demo checks) ----------------------------------------------------------------

make_fresh_clone() {
	if [ -n "${CLONE}" ]; then
		return 0
	fi
	local file clone="${TMP}/clone"
	git clone --quiet --no-hardlinks "${ROOT}" "${clone}" || return 1
	git -C "${clone}" checkout --quiet --detach "$(git -C "${ROOT}" rev-parse HEAD)" || return 1
	if [ "${WORKTREE}" = "1" ]; then
		git -C "${ROOT}" ls-files -z --deleted | while IFS= read -r -d '' file; do rm -f "${clone:?}/${file}"; done
		tracked_files | while IFS= read -r -d '' file; do
			mkdir -p "${clone}/$(dirname "${file}")"
			cp -p "${ROOT}/${file}" "${clone}/${file}"
		done
	fi
	CLONE="${clone}"
}

# --- static checks ---------------------------------------------------------------------------------------------------

check_composer_audit() {
	local name="composer audit" out
	if ! docker build --quiet --target frankenphp_tools -t "${AUDIT_IMAGE}" "${ROOT}" >"${TMP}/audit-build.log" 2>&1; then
		record FAIL "${name}" "could not build the php image: $(tail -n 1 "${TMP}/audit-build.log")"
		return
	fi
	# Mounted outside /app: the image declares a volume at /app/var, which cannot be created inside a read-only mount.
	if out="$(docker run --rm -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -e COMPOSER_CACHE_DIR=/tmp/composer/cache \
		-v "${ROOT}:/audit:ro" -w /audit "${AUDIT_IMAGE}" composer audit --locked --no-interaction 2>&1)"; then
		record PASS "${name}" "no known vulnerabilities in composer.lock"
	else
		record FAIL "${name}" "composer audit --locked reported problems: $(printf '%s' "${out}" | head -n 6 | tr '\n' ' ')"
	fi
}

check_bun_audit() {
	local name="bun audit" out
	if [ -z "${BUN_IMAGE}" ]; then
		record FAIL "${name}" "no 'FROM oven/bun' line in the Dockerfile"
		return
	fi
	if out="$(docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -v "${ROOT}:/app:ro" -w /app "${BUN_IMAGE}" bun audit 2>&1)"; then
		record PASS "${name}" "no known vulnerabilities in bun.lock"
	else
		record FAIL "${name}" "$(printf '%s' "${out}" | grep -E 'vulnerabilit|^[a-z@].*@[0-9]' | tr '\n' ' ')"
	fi
}

# Paths that must never be tracked (extended regular expressions, matched against the repository-relative path).
TRACKED_DENY=(
	'(^|/)\.env\.local([.]|$)' # .env.local, .env.local.php
	'(^|/)\.env\..*\.local$'   # .env.test.local, ...
	'(^|/)docs/todo/'
	'(^|/)(findings|progress|task_plan)\.md$'
	'(^|/)composer\.phar$'
	'(^|/)\.claude/settings[^/]*\.json$'
	'(^|/)\.mcp\.json$'
	'(^|/)\.phpantom\.toml$'
	'(^|/)\.code-review-graph'
	'^backup/'
	'^files/'
	'\.sql$'
	'\.dump$'
	'(^|/)public/uploads/'
	'(^|/)public/build/'
	'(^|/)node_modules/'
	'^var/'
	'^vendor/'
	'\.pem$'
	'\.key$'
	'service-account[^/]*\.json$'
)

check_tracked_deny_list() {
	local name="tracked files deny list" hits="" pattern files
	files="$(tracked_files | tr '\0' '\n')"
	for pattern in "${TRACKED_DENY[@]}"; do
		hits+="$(printf '%s\n' "${files}" | grep -E -e "${pattern}" | sed 's/^/ /')"
	done
	hits="$(printf '%s' "${hits}" | tr '\n' ' ')"
	if [ -z "${hits// /}" ]; then
		record PASS "${name}" "$(printf '%s\n' "${files}" | wc -l | tr -d ' ') files, none matches the ${#TRACKED_DENY[@]} deny patterns"
	else
		record FAIL "${name}" "denied paths are tracked:${hits}"
	fi
}

# Strings that must not appear in tracked files. "i:" patterns match case-insensitively, "s:" patterns exactly.
FORBIDDEN_STRINGS=(
	'i:proprietary'
	'i:UNLICENSED'
	'i:Alle Rechte'
	'i:TCG-Hub'
	'i:tcg-hub.de'
	'i:esm.sh'
	'i:via.placeholder'
	's:console.log'
)
# Files that are never scanned: this script (it contains the strings) and lock files (hashes and third-party package
# metadata, for example a dependency's "license" field; the audits cover them instead).
FORBIDDEN_EXCLUDE_ALWAYS='^(bin/release-check\.sh|composer\.lock|symfony\.lock|bun\.lock|package-lock\.json|yarn\.lock)$'
# Any further exclusion goes here as "<path regex>|<reason>". Keep it empty unless a hit is a deliberate false positive.
FORBIDDEN_EXCLUDE_REASONS=(
)

check_forbidden_strings() {
	local name="forbidden strings" hits="" entry flag needle exclude files
	exclude="${FORBIDDEN_EXCLUDE_ALWAYS}"
	for entry in "${FORBIDDEN_EXCLUDE_REASONS[@]}"; do
		exclude+="|${entry%%|*}"
	done
	files="$(tracked_files | tr '\0' '\n' | grep -Ev -e "${exclude}")"
	for entry in "${FORBIDDEN_STRINGS[@]}"; do
		flag="-F"
		if [ "${entry%%:*}" = "i" ]; then
			flag="-Fi"
		fi
		needle="${entry#*:}"
		hits+="$(cd "${ROOT}" && printf '%s\n' "${files}" | tr '\n' '\0' | xargs -0 grep -InH "${flag}" -e "${needle}" -- 2>/dev/null |
			cut -c1-120 | sed 's/^/ /;s/$/ /')"
	done
	if [ -z "${hits// /}" ]; then
		record PASS "${name}" "none of ${#FORBIDDEN_STRINGS[@]} strings found in $(printf '%s\n' "${files}" | wc -l | tr -d ' ') files"
	else
		record FAIL "${name}" "$(printf '%s' "${hits}" | tr '\n' ';' | cut -c1-700)"
	fi
}

check_gitleaks() {
	local name="gitleaks (full history)" gitdir out
	# The common git dir also works when the checkout is a linked worktree (its .git is a file pointing outside).
	gitdir="$(git -C "${ROOT}" rev-parse --path-format=absolute --git-common-dir)"
	if out="$(docker run --rm -u "$(id -u):$(id -g)" -v "${gitdir}:/repo:ro" "${GITLEAKS_IMAGE}" \
		git --no-banner --redact --log-opts="--all" --exit-code 1 /repo 2>&1)"; then
		record PASS "${name}" "no leaks in $(git -C "${ROOT}" rev-list --all --count) commits of all refs"
	else
		record FAIL "${name}" "$(printf '%s' "${out}" | grep -E 'leaks found|RuleID|File:|Commit:|ERR' | head -n 6 | tr '\n' ' ')"
	fi
}

check_workflow_lint() {
	local out
	if out="$(docker run --rm -v "${ROOT}:/repo:ro" -w /repo "${ACTIONLINT_IMAGE}" -config-file .github/linters/actionlint.yaml 2>&1)"; then
		record PASS "actionlint" ".github/workflows pass actionlint"
	else
		record FAIL "actionlint" "$(printf '%s' "${out}" | head -n 6 | tr '\n' ' ')"
	fi
	# Offline: no GitHub token needed. The policy (.github/linters/zizmor.yaml) demands full commit SHAs for actions.
	if out="$(docker run --rm -v "${ROOT}:/repo:ro" -w /repo "${ZIZMOR_IMAGE}" --offline --config .github/linters/zizmor.yaml .github/workflows 2>&1)"; then
		record PASS "zizmor" ".github/workflows pass zizmor (actions pinned to commit SHAs)"
	else
		record FAIL "zizmor" "$(printf '%s' "${out}" | head -n 8 | tr '\n' ' ')"
	fi
}

# --- prod checks -----------------------------------------------------------------------------------------------------

# Paths in /app that must not be part of the production image (vendor/ and var/ are not listed: they are expected).
IMAGE_DENY='^\./(\.git|\.github|\.claude|tests|docs|demo|node_modules|backup|files)(/|$)|^\./(Makefile|Dockerfile|compose[^/]*\.ya?ml|\.dockerignore|\.gitignore|\.env\.local|\.env\.test|\.env\.demo|bin/release-check\.sh|bin/demo-smoke\.sh)$|\.md$|\.(pem|key|sql|dump)$'
# Values in .env.local.php that look like real credentials.
SECRET_SHAPES='pa-[A-Za-z0-9_-]{20,}|sk-[A-Za-z0-9_-]{20,}|AKIA[0-9A-Z]{16}|AIza[0-9A-Za-z_-]{30,}|gh[pousr]_[A-Za-z0-9]{30,}|-----BEGIN|xox[bap]-|[A-Fa-f0-9]{32,}|[A-Za-z0-9+/_-]{40,}'

check_prod_image() {
	local name="prod image contents" image="${GATE_IMAGES_PREFIX}app-php:prod" files hits env_out problems="" key tools
	if ! make_fresh_clone; then
		record FAIL "${name}" "could not clone ${ROOT}"
		return 1
	fi
	if ! gate_compose build php >"${TMP}/prod-build.log" 2>&1; then
		record FAIL "${name}" "production image build from a fresh clone failed: $(tail -n 3 "${TMP}/prod-build.log" | tr '\n' ' ')"
		return 1
	fi
	if ! files="$(docker run --rm --entrypoint sh "${image}" -c 'cd /app && find . -path ./vendor -prune -o -path ./var -prune -o -print')"; then
		record FAIL "${name}" "could not list /app in ${image}"
		return 1
	fi
	hits="$(printf '%s\n' "${files}" | grep -E -e "${IMAGE_DENY}" | tr '\n' ' ')"
	if ! env_out="$(docker run --rm --entrypoint php "${image}" -r \
		'foreach (require "/app/.env.local.php" as $k => $v) { echo $k, "=", is_scalar($v) ? (string) $v : json_encode($v), "\n"; }' 2>&1)"; then
		record FAIL "${name}" "/app/.env.local.php is missing or unreadable in the image"
		return 1
	fi
	if [ -n "${hits}" ]; then
		problems+="denied paths in /app: ${hits}; "
	fi
	# Dev and build tooling stays out of the production image (the Dockerfile keeps it in the dev and build stages).
	if ! tools="$(docker run --rm --entrypoint sh "${image}" -c 'for t in git composer pg_dump psql mongodump mongorestore; do command -v "$t"; done; true')"; then
		record FAIL "${name}" "could not look for dev tooling in ${image}"
		return 1
	fi
	if [ -n "${tools}" ]; then
		problems+="dev tooling in the image: $(printf '%s' "${tools}" | tr '\n' ' '); "
	fi
	for key in APP_SECRET VOYAGE_API_KEY; do
		if ! printf '%s\n' "${env_out}" | grep -qx "${key}="; then
			problems+="${key} is missing or not empty in .env.local.php; "
		fi
	done
	if printf '%s\n' "${env_out}" | sed 's/^[A-Z0-9_]*=//' | grep -Eq -e "${SECRET_SHAPES}"; then
		problems+="a value in .env.local.php looks like a real key: $(printf '%s\n' "${env_out}" | grep -E -e "=.*(${SECRET_SHAPES})" | cut -d= -f1 | tr '\n' ' '); "
	fi
	if [ -z "${problems}" ]; then
		record PASS "${name}" "$(printf '%s\n' "${files}" | wc -l | tr -d ' ') paths in /app, none denied; no git, composer, pg_dump or mongodump; APP_SECRET and VOYAGE_API_KEY empty, no key-like values"
		return 0
	fi
	record FAIL "${name}" "${problems}"
	return 1
}

# The probe runs inside the php container (curl is installed there), so the host needs nothing but Docker.
# Output: one tab separated line per assertion: PASS|FAIL <TAB> name <TAB> reason.
PROBE_SCRIPT=$(
	cat <<'PROBE'
set -u
B=https://localhost
T="$(mktemp -d)"
emit() { printf '%s\t%s\t%s\n' "$1" "$2" "$3"; }
verdict() { # verdict <name> <0 = ok | 1 = failed> <reason on failure> [reason on success]
	if [ "$2" = "0" ]; then emit PASS "$1" "${4:-ok}"; else emit FAIL "$1" "$3"; fi
}
c() { curl -sk --max-time 40 "$@"; }
has_header() { grep -qi -e "$2" "$1"; }

# the container's main process must not be root (the probe runs as the image's default user; pid 1 is checked as well)
uid="$(id -u)"; pid1_uid="$(awk '/^Uid:/ {print $2}' /proc/1/status)"
verdict "container does not run as root" "$([ "$uid" != 0 ] && [ "$pid1_uid" != 0 ] && echo 0 || echo 1)" "uid ${uid}, pid 1 uid ${pid1_uid}" "uid ${uid}, pid 1 uid ${pid1_uid}"

# /login and its assets
code="$(c -D "$T/h-login" -c "$T/jar" -b "$T/jar" -o "$T/login.html" -w '%{http_code}' "$B/login")"
verdict "login page" "$([ "$code" = 200 ] && echo 0 || echo 1)" "GET /login returned ${code}" "GET /login is 200"
assets="$(grep -Eo '/build/[^"]+\.(css|js)' "$T/login.html" | sort -u)"
bad=""; n=0
for a in $assets; do
	n=$((n + 1))
	r="$(c -D "$T/h-asset-$n" -o "$T/asset.out" -w '%{http_code} %{size_download}' "$B$a")"
	case "$r" in "200 0") bad="$bad $a(empty)" ;; 200\ *) ;; *) bad="$bad $a(${r%% *})" ;; esac
done
kinds="$(printf '%s\n' "$assets" | sed -n 's/.*\.\(css\|js\)$/\1/p' | sort -u | tr '\n' ' ')"
if [ -z "$assets" ]; then bad="no /build asset referenced"; fi
case "$kinds" in *css*js* | *js*css*) ;; *) bad="$bad (need a stylesheet and a script, got: $kinds)" ;; esac
verdict "built assets served" "$([ -z "$bad" ] && echo 0 || echo 1)" "$bad" "$n assets (${kinds}) served non-empty"

# No served script may contain a call that a browser cannot resolve: require.context( or a bare require( means Webpack
# left CommonJS in an ES module (0.2.0: app.js stopped at startup, so Stimulus, Turbo and the card browser were dead)
bad=""; n=0
c "$B/build/entrypoints.json" >"$T/entrypoints.json"
for a in $(grep -Eo '/build/[^"]+\.js' "$T/entrypoints.json" | sort -u); do
	n=$((n + 1))
	c -o "$T/script.out" "$B$a"
	if grep -Eq '(^|[^A-Za-z0-9_$.])require(\.context)?\(' "$T/script.out"; then bad="$bad $a"; fi
done
[ "$n" -gt 0 ] || bad="no script in /build/entrypoints.json"
verdict "built scripts have no unresolved require()" "$([ -z "$bad" ] && echo 0 || echo 1)" "require( or require.context( in:$bad" "$n scripts checked"

# headers on /login and on a static asset
for pair in "login:$T/h-login" "asset:$T/h-asset-1"; do
	what="${pair%%:*}"; f="${pair#*:}"; miss=""
	has_header "$f" '^x-content-type-options: *nosniff' || miss="$miss X-Content-Type-Options"
	has_header "$f" '^referrer-policy:' || miss="$miss Referrer-Policy"
	has_header "$f" "^content-security-policy:.*frame-ancestors 'none'" || miss="$miss CSP-frame-ancestors"
	verdict "security headers on $what" "$([ -z "$miss" ] && echo 0 || echo 1)" "missing:$miss" "nosniff, Referrer-Policy, CSP frame-ancestors 'none'"
done

# Content-Security-Policy of the pages: no inline code, no eval (the asset has the deny-all fallback of Caddy)
csp="$(tr -d '\r' <"$T/h-login" | grep -i '^content-security-policy:')"
csp_ok=1
case "$csp" in *"script-src 'self';"*"object-src 'none'"*) ;; *) csp_ok=0 ;; esac
case "$csp" in *unsafe-*) csp_ok=0 ;; esac
verdict "Content-Security-Policy on /login is strict" "$([ "$csp_ok" = 1 ] && echo 0 || echo 1)" "unexpected policy: ${csp}" "script-src 'self', object-src 'none', no unsafe-*"

# The error page (production has kernel.debug off) carries the policy and needs no inline style
code="$(c -D "$T/h-404" -o "$T/404.html" -w '%{http_code}' "$B/no-such-page")"
bad=""
[ "$code" = 404 ] || bad="status $code instead of 404"
tr -d '\r' <"$T/h-404" | grep -qi "^content-security-policy:.*script-src 'self';" || bad="$bad no strict Content-Security-Policy"
grep -qi '<style\| style=\|<script' "$T/404.html" && bad="$bad inline style or script in the error page"
verdict "error page (404) has the policy and no inline code" "$([ -z "$bad" ] && echo 0 || echo 1)" "$bad" "404 with the policy"

# HSTS: production only, exactly one year, no includeSubDomains, no preload
hsts_ok=1
for f in "$T/h-login" "$T/h-asset-1"; do
	n_hsts="$(tr -d '\r' <"$f" | grep -ci '^strict-transport-security:')"
	tr -d '\r' <"$f" | grep -qix 'strict-transport-security: max-age=31536000' || hsts_ok=0
	[ "$n_hsts" = 1 ] || hsts_ok=0
done
verdict "HSTS header (max-age=31536000 only)" "$([ "$hsts_ok" = 1 ] && echo 0 || echo 1)" "Strict-Transport-Security is missing, duplicated or has other directives on /login or an asset: $(tr -d '\r' <"$T/h-login" | grep -i '^strict-transport-security' | tr '\n' ' ')" "max-age=31536000 on /login and on a static asset"

# routes that must not exist or must require a login
for path in /register /_profiler/; do
	code="$(c -o /dev/null -w '%{http_code}' "$B$path")"
	verdict "GET $path is 404" "$([ "$code" = 404 ] && echo 0 || echo 1)" "returned ${code}" "404"
done
for path in /browse /collection /match; do
	r="$(c -o /dev/null -w '%{http_code} %{redirect_url}' "$B$path")"
	case "$r" in "302 "*/login) ok=0 ;; *) ok=1 ;; esac
	verdict "anonymous GET $path redirects to /login" "$ok" "got: ${r}" "302 to /login"
done
r="$(c -o /dev/null -w '%{http_code} %{redirect_url}' -X POST -F 'image=@/etc/hostname;type=image/jpeg' "$B/api/match")"
case "$r" in "302 "*/login) ok=0 ;; *) ok=1 ;; esac
verdict "anonymous POST /api/match redirects to /login" "$ok" "got: ${r}" "302 to /login, controller not reached"

# log in. The form carries the constant of a stateless CSRF token; like a browser the client sends it with a
# same-origin Origin header (Symfony's SameOriginCsrfTokenManager). No double-submit cookie: the server remembers which
# strategy a session used, and the API calls below send none.
csrf_id="$(sed -n 's/.*name="_csrf_token" value="\([^"]*\)".*/\1/p' "$T/login.html" | head -n 1)"
code="$(c -D "$T/h-post" -b "$T/jar" -c "$T/jar" -H "Origin: $B" -o /dev/null -w '%{http_code}' \
	--data-urlencode "_username=${PROBE_USER}" --data-urlencode "_password=${PROBE_PASS}" --data-urlencode "_csrf_token=${csrf_id}" "$B/login")"
loc="$(sed -n 's/^[Ll]ocation: *//p' "$T/h-post" | tr -d '\r')"
case "$code $loc" in "302 "*/login*) ok=1 ;; 302\ *) ok=0 ;; *) ok=1 ;; esac
verdict "form login with CSRF token" "$ok" "POST /login returned ${code}, Location=${loc}, csrf token id '${csrf_id}'" "302 to ${loc}"
code="$(c -b "$T/jar" -c "$T/jar" -o /dev/null -w '%{http_code}' "$B/match")"
verdict "logged-in GET /match" "$([ "$code" = 200 ] && echo 0 || echo 1)" "returned ${code}" "200"

# The scan page hands out the stateless CSRF token for /api/match; like the page's fetch() the probe sends it in a
# header together with a same-origin Origin. Without it the API answers 403 (JSON), with a GET /logout does nothing.
csrf_api="$(c -b "$T/jar" -c "$T/jar" "$B/match" | sed -n 's/.*data-scan-csrf-token-value="\([^"]*\)".*/\1/p' | head -n 1)"
api_c() { c -b "$T/jar" -H "Origin: $B" -H "X-CSRF-Token: ${csrf_api}" "$@"; }
code="$(c -b "$T/jar" -H "Origin: $B" -o "$T/body" -w '%{http_code}' -F 'other=1' "$B/api/match")"
json=0; head -c 1 "$T/body" | grep -q '{' && json=1
verdict "POST /api/match without CSRF header is 403" "$([ "$code" = 403 ] && [ "$json" = 1 ] && echo 0 || echo 1)" "status ${code}, JSON body: ${json}" "403 JSON"
code="$(c -b "$T/jar" -c "$T/jar" -o /dev/null -w '%{http_code}' "$B/logout")"
code2="$(c -b "$T/jar" -c "$T/jar" -o /dev/null -w '%{http_code}' "$B/match")"
verdict "GET /logout does not log out" "$([ "$code" = 405 ] && [ "$code2" = 200 ] && echo 0 || echo 1)" "GET /logout returned ${code}, /match afterwards ${code2}" "405, session intact"

# session cookie flags (PHPSESSID, on the anonymous /login response and on the login response; the stateless CSRF
# cookie that Symfony clears on login is not a session cookie and has its own flags)
miss=""; seen=0
for f in "$T/h-login" "$T/h-post"; do
	while IFS= read -r line; do
		[ -n "$line" ] || continue
		seen=$((seen + 1))
		for flag in 'secure' 'httponly' 'samesite=lax'; do
			printf '%s' "$line" | grep -qi -e "; *$flag" || miss="$miss ${flag}"
		done
	done <<EOF
$(grep -Ei '^set-cookie: *[^=]*(sess)[^=]*=' "$f" | tr -d '\r')
EOF
done
[ "$seen" -gt 0 ] || miss="no session Set-Cookie header seen"
verdict "session cookie flags" "$([ -z "$miss" ] && echo 0 || echo 1)" "missing:$miss" "Secure, HttpOnly, SameSite=Lax on $seen Set-Cookie headers"

# uploads
printf '<html><body>not an image</body></html>' >"$T/x.html"
printf '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' >"$T/x.svg"
{ printf '\377\330\377\340'; head -c 5500000 /dev/zero; } >"$T/big.jpg"
{ printf '\377\330\377\340'; head -c 7000000 /dev/zero; } >"$T/huge.jpg"
upload() { # upload <name> <file> <mime> <expected status regex> <JSON body required: 1|0>
	code="$(api_c -o "$T/body" -w '%{http_code}' -F "image=@$2;type=$3" "$B/api/match")"
	json=0; head -c 1 "$T/body" | grep -q '{' && json=1
	ok=1
	if printf '%s' "$code" | grep -Eq "$4" && { [ "$5" = 0 ] || [ "$json" = 1 ]; }; then ok=0; fi
	verdict "$1" "$ok" "status ${code}, JSON body: ${json} (wanted status $4, JSON body required: $5)" "status ${code}$([ "$json" = 1 ] && printf ', JSON body')"
}
upload "upload .html rejected" "$T/x.html" text/html '^4[0-9][0-9]$' 1
upload "upload .svg rejected" "$T/x.svg" image/svg+xml '^4[0-9][0-9]$' 1
upload "upload 5.5 MB image rejected" "$T/big.jpg" image/jpeg '^413$' 1
upload "upload 7 MB cut by Caddy" "$T/huge.jpg" image/jpeg '^413$' 0
code="$(api_c -o "$T/body" -w '%{http_code}' -F 'other=1' "$B/api/match")"
json=0; head -c 1 "$T/body" | grep -q '{' && json=1
verdict "upload without file is 400" "$([ "$code" = 400 ] && [ "$json" = 1 ] && echo 0 || echo 1)" "status ${code}, JSON body: ${json}" "400 JSON"
rm -rf "$T"
PROBE
)

check_prod_stack() {
	local name="prod stack" password create_out out status check reason seen=0
	local user="release-check@example.com"
	password="Gate-$(od -An -N12 -tx1 /dev/urandom | tr -d ' \n')-Pw"
	STACK_STARTED=1
	if ! gate_compose up --detach --wait --no-build --wait-timeout 300 >"${TMP}/prod-up.log" 2>&1; then
		record FAIL "${name}" "stack did not become healthy: $(tail -n 3 "${TMP}/prod-up.log" | tr '\n' ' ')"
		gate_compose logs --tail=20 php 2>&1 | sed 's/^/      /'
		return
	fi
	if ! create_out="$(gate_compose exec -T php bin/console app:user:create "${user}" --password="${password}" --no-interaction 2>&1)"; then
		record FAIL "${name}" "app:user:create failed: $(printf '%s' "${create_out}" | tail -n 3 | tr '\n' ' ')"
		return
	fi
	if ! out="$(printf '%s\n' "${PROBE_SCRIPT}" | gate_compose exec -T -e PROBE_USER="${user}" -e PROBE_PASS="${password}" php sh -s 2>&1)"; then
		record FAIL "${name}" "the probe script exited non-zero: $(printf '%s' "${out}" | tail -n 3 | tr '\n' ' ')"
	fi
	while IFS=$'\t' read -r status check reason; do
		case "${status}" in
			PASS | FAIL)
				seen=$((seen + 1))
				record "${status}" "prod: ${check}" "${reason}"
				;;
			'') ;;
			*) printf '      probe: %s\n' "${status}${check:+ ${check}}" ;;
		esac
	done <<<"${out}"
	if [ "${seen}" -eq 0 ]; then
		record FAIL "${name}" "the probe produced no result lines"
	fi
}

# --- demo hook -------------------------------------------------------------------------------------------------------

check_demo() {
	local name="demo smoke test" log="${TMP}/demo.log"
	if [ ! -f "${ROOT}/bin/demo-smoke.sh" ]; then
		record SKIP "${name}" "bin/demo-smoke.sh does not exist yet (the demo feature is not part of this branch)"
		return
	fi
	if ! make_fresh_clone; then
		record FAIL "${name}" "could not clone ${ROOT}"
		return
	fi
	if [ ! -f "${CLONE}/bin/demo-smoke.sh" ]; then
		record FAIL "${name}" "bin/demo-smoke.sh is not in HEAD (commit it, or set RELEASE_CHECK_WORKTREE=1)"
		return
	fi
	# The production check may have left its stack behind: its volumes hold other credentials than the demo uses.
	gate_compose down --volumes --remove-orphans >/dev/null 2>&1
	STACK_STARTED=1
	if (
		cd "${CLONE}" || exit 1
		export COMPOSE_PROJECT_NAME="${GATE_PROJECT}" IMAGES_PREFIX="${GATE_IMAGES_PREFIX}"
		export HTTP_PORT="${GATE_HTTP_PORT}" HTTPS_PORT="${GATE_HTTPS_PORT}" HTTP3_PORT="${GATE_HTTPS_PORT}"
		# The dev stack, which the demo uses, also publishes the database ports.
		export POSTGRES_PORT="${GATE_POSTGRES_PORT}" MONGODB_PORT="${GATE_MONGODB_PORT}"
		export VOYAGE_API_KEY="" GOOGLE_API_KEY="" ANTHROPIC_API_KEY="" OPENAI_API_KEY=""
		make demo && bash bin/demo-smoke.sh "https://localhost:${GATE_HTTPS_PORT}"
	) >"${log}" 2>&1; then
		record PASS "${name}" "make demo with empty API keys and bin/demo-smoke.sh succeeded"
	else
		record FAIL "${name}" "make demo or bin/demo-smoke.sh failed: $(tail -n 3 "${log}" | tr '\n' ' ')"
	fi
}

# --- driver ----------------------------------------------------------------------------------------------------------

run_static() {
	check_composer_audit
	check_bun_audit
	check_tracked_deny_list
	check_forbidden_strings
	check_gitleaks
	check_workflow_lint
}

run_prod() {
	if check_prod_image; then
		check_prod_stack
	else
		record FAIL "prod stack" "not started: the production image check failed"
	fi
}

summary() {
	local entry pass=0 fail=0 skip=0
	for entry in "${RESULTS[@]}"; do
		case "${entry%%|*}" in
			PASS) pass=$((pass + 1)) ;;
			FAIL) fail=$((fail + 1)) ;;
			SKIP) skip=$((skip + 1)) ;;
		esac
	done
	echo
	echo "Summary (mode: ${MODE}): ${pass} passed, ${fail} failed, ${skip} skipped"
	if [ "${fail}" -gt 0 ]; then
		echo "Failed:"
		for entry in "${RESULTS[@]}"; do
			if [ "${entry%%|*}" = "FAIL" ]; then
				entry="${entry#FAIL|}"
				printf '  - %s: %s\n' "${entry%%|*}" "${entry#*|}"
			fi
		done
	fi
}

main() {
	case "${MODE}" in
		static | prod | demo | all) ;;
		-h | --help | help)
			sed -n '2,22p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
			exit 0
			;;
		*)
			echo "Unknown mode '${MODE}'. Use: static | prod | demo | all" >&2
			exit 2
			;;
	esac
	case "${GATE_PROJECT}" in
		tcgs-gate*) ;;
		*)
			echo "RELEASE_CHECK_PROJECT must start with 'tcgs-gate' (the gate runs 'down --volumes' on it)." >&2
			exit 2
			;;
	esac
	if ! command -v docker >/dev/null 2>&1 || ! git -C "${ROOT}" rev-parse HEAD >/dev/null 2>&1; then
		echo "Needs docker and a git checkout with at least one commit." >&2
		exit 2
	fi
	TMP="$(mktemp -d "${TMPDIR:-/tmp}/release-check.XXXXXX")"
	echo "Release gate, mode ${MODE}, repository ${ROOT}"
	if [ "${WORKTREE}" = "1" ]; then
		echo "RELEASE_CHECK_WORKTREE=1: uncommitted and untracked files are included."
	fi

	case "${MODE}" in
		static) run_static ;;
		prod) run_prod ;;
		demo) check_demo ;;
		all)
			run_static
			run_prod
			check_demo
			;;
	esac

	summary
	if [ "${FAILED}" -gt 0 ]; then
		exit 1
	fi
	exit 0
}

main
