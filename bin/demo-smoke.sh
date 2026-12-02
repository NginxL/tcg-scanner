#!/usr/bin/env bash
# Smoke test of a running demo (APP_ENV=demo, see "make demo"). Needs bash and curl only.
#
#   bin/demo-smoke.sh https://localhost:14431        from the host
#   docker compose exec -T php bash bin/demo-smoke.sh https://localhost    inside the php container (make demo-smoke)
#
# Logs in as the demo user, matches a sample image and a non-sample image and renders /match and /browse.
set -euo pipefail

base_url="${1:?Usage: $0 <base-url>, for example https://localhost:14431}"
base_url="${base_url%/}"
demo_email="${DEMO_EMAIL:-demo@example.com}"
demo_password="${DEMO_PASSWORD:-demo-password-2026}"
root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
sample_file="${root_dir}/demo/images/emb-001.png"

# Name of the card of an image in demo/cards.json
card_name() {
    sed -n "s/.*\"name\": *\"\([^\"]*\)\".*\"image\": *\"$1\".*/\1/p" "${root_dir}/demo/cards.json"
}
expected_name="$(card_name emb-001.png)"

work_dir="$(mktemp -d)"
trap 'rm -rf "${work_dir}"' EXIT
jar="${work_dir}/cookies.txt"

# The demo certificate is self-signed (Caddy "tls internal").
curl_opts=(--silent --show-error --insecure --max-time 60)

fail() {
    printf 'FAIL: %s\n' "$1" >&2
    exit 1
}

ok() {
    printf 'ok:   %s\n' "$1"
}

[ -n "${expected_name}" ] || fail "cannot read the name of emb-001.png from demo/cards.json"
[ -f "${sample_file}" ] || fail "missing ${sample_file}"

# 1. Login. The form uses Symfony's stateless CSRF protection: the hidden field carries a constant token and the
# request must be same-origin, so the client sends an Origin like a browser does (Sec-Fetch-Site or Origin).
# Do not mix this with the double-submit cookie variant: the server remembers per session which of the two it has
# seen and then demands that one again on later requests, including the API calls below.
curl "${curl_opts[@]}" --dump-header "${work_dir}/login.headers" --output "${work_dir}/login.html" "${base_url}/login"
csrf_name="$(sed -n 's/.*name="_csrf_token" value="\([^"]*\)".*/\1/p' "${work_dir}/login.html" | head -n 1)"
[ -n "${csrf_name}" ] || fail "no _csrf_token field on /login (is this a demo instance?)"
grep -q 'Demo mode: card recognition is simulated' "${work_dir}/login.html" || fail "the demo notice is missing on /login"

login_status="$(curl "${curl_opts[@]}" --output /dev/null --write-out '%{http_code}' \
    --cookie-jar "${jar}" \
    --header "Origin: ${base_url}" \
    --data-urlencode "_username=${demo_email}" \
    --data-urlencode "_password=${demo_password}" \
    --data-urlencode "_csrf_token=${csrf_name}" \
    "${base_url}/login")"
[ "${login_status}" = "302" ] || fail "login returned HTTP ${login_status}, expected 302"
ok "login as ${demo_email}"
# HSTS is for production only: the demo uses Caddy's internal CA and a certificate warning must stay bypassable.
if grep -qi '^strict-transport-security:' "${work_dir}/login.headers"; then
    fail "the demo sends a Strict-Transport-Security header"
fi
ok "no Strict-Transport-Security header outside production"
grep -qi "^content-security-policy:.*script-src 'self';" "${work_dir}/login.headers" || fail "the login page has no strict Content-Security-Policy"
ok "the login page carries the Content-Security-Policy"

# 2. Pages render for the logged-in user and show the demo notice.
for page in /match /browse; do
    page_status="$(curl "${curl_opts[@]}" --cookie "${jar}" --output "${work_dir}/page.html" --write-out '%{http_code}' "${base_url}${page}")"
    [ "${page_status}" = "200" ] || fail "${page} returned HTTP ${page_status}, expected 200"
    grep -q 'Demo mode: card recognition is simulated' "${work_dir}/page.html" || fail "the demo notice is missing on ${page}"
    ok "${page} renders with the demo notice"
done
grep -q 'data-scan-target="sample"' <(curl "${curl_opts[@]}" --cookie "${jar}" "${base_url}/match") || fail "/match shows no sample cards"
ok "/match offers the sample cards"

# 3. A sample image is recognised. The API wants the stateless CSRF token that the scan page embeds, sent as a header
# with a same-origin Origin (what the page's fetch() does); without it the answer is 403.
api_token="$(curl "${curl_opts[@]}" --cookie "${jar}" "${base_url}/match" | sed -n 's/.*data-scan-csrf-token-value="\([^"]*\)".*/\1/p' | head -n 1)"
[ -n "${api_token}" ] || fail "no CSRF token on /match"
no_token_status="$(curl "${curl_opts[@]}" --cookie "${jar}" --header "Origin: ${base_url}" --output /dev/null --write-out '%{http_code}' \
    --form "image=@${sample_file};type=image/png" "${base_url}/api/match")"
[ "${no_token_status}" = "403" ] || fail "POST /api/match without CSRF header returned HTTP ${no_token_status}, expected 403"
ok "POST /api/match without the CSRF header is rejected"
api_headers=(--header "Origin: ${base_url}" --header "X-CSRF-Token: ${api_token}")
curl "${curl_opts[@]}" --cookie "${jar}" "${api_headers[@]}" --form "image=@${sample_file};type=image/png" "${base_url}/api/match" > "${work_dir}/match.json"
grep -q "\"${expected_name}\"" "${work_dir}/match.json" || fail "sample image: expected the card \"${expected_name}\", got: $(cat "${work_dir}/match.json")"
ok "sample image is matched to \"${expected_name}\""
# A clear match: the server says that the scan page may save it on its own.
grep -q '"autoSave":true' "${work_dir}/match.json" || fail "sample image: expected \"autoSave\":true, got: $(cat "${work_dir}/match.json")"
ok "a clear match is marked autoSave"

# Two sample cards that look alike are each other's runner-up and the match is not clear enough to save unasked;
# a poorly scanned card is a single candidate that is not sure either (see "similarTo" and "scanScore" in cards.json).
ambiguous_name="$(card_name emb-004.png)"
ambiguous_other="$(card_name emb-008.png)"
[ -n "${ambiguous_name}" ] && [ -n "${ambiguous_other}" ] || fail "cannot read the names of emb-004.png and emb-008.png from demo/cards.json"
curl "${curl_opts[@]}" --cookie "${jar}" "${api_headers[@]}" --form "image=@${root_dir}/demo/images/emb-004.png;type=image/png" "${base_url}/api/match" > "${work_dir}/ambiguous.json"
grep -q "\"${ambiguous_name}\"" "${work_dir}/ambiguous.json" && grep -q "\"${ambiguous_other}\"" "${work_dir}/ambiguous.json" || fail "look-alike: expected \"${ambiguous_name}\" and \"${ambiguous_other}\", got: $(cat "${work_dir}/ambiguous.json")"
grep -q '"autoSave":false' "${work_dir}/ambiguous.json" || fail "look-alike: expected \"autoSave\":false, got: $(cat "${work_dir}/ambiguous.json")"
ok "look-alike sample cards are both offered and not saved on their own"
unsure_name="$(card_name emb-009.png)"
[ -n "${unsure_name}" ] || fail "cannot read the name of emb-009.png from demo/cards.json"
curl "${curl_opts[@]}" --cookie "${jar}" "${api_headers[@]}" --form "image=@${root_dir}/demo/images/emb-009.png;type=image/png" "${base_url}/api/match" > "${work_dir}/unsure.json"
grep -q "\"${unsure_name}\"" "${work_dir}/unsure.json" && grep -q '"autoSave":false' "${work_dir}/unsure.json" || fail "poor scan: expected \"${unsure_name}\" with \"autoSave\":false, got: $(cat "${work_dir}/unsure.json")"
ok "a poorly scanned sample card is a single candidate that asks"

# 4. Any other image yields no candidates and the demo notice (1x1 PNG).
printf 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==' | base64 -d > "${work_dir}/other.png"
curl "${curl_opts[@]}" --cookie "${jar}" "${api_headers[@]}" --form "image=@${work_dir}/other.png;type=image/png" "${base_url}/api/match" > "${work_dir}/nomatch.json"
grep -q '"candidates":\[\]' "${work_dir}/nomatch.json" || fail "other image: expected no candidates, got: $(cat "${work_dir}/nomatch.json")"
grep -q 'only the sample cards' "${work_dir}/nomatch.json" || fail "other image: the response does not say that only sample cards are recognised"
ok "a non-sample image yields no match"

printf 'Demo smoke test passed.\n'
