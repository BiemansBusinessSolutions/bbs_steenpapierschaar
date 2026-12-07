#!/usr/bin/env bash
# Ask the site to deploy main, and report the outcome. Used by the Deploy workflow; can also be run
# by hand. The secret comes from the environment, never from the command line:
#
#   DEPLOY_SECRET=... bash scripts/request-deploy.sh https://rockpaperscissors.biemansbusiness.solutions/deploy-hook
#
# With EXPECTED_REVISION set, the deploy only counts as done when the site reports that revision live.
# Exit 0 when the server reports the deploy done, 1 otherwise.
set -euo pipefail

hook=${1:?Usage: DEPLOY_SECRET=... bash scripts/request-deploy.sh <hook url>}
secret=${DEPLOY_SECRET:?DEPLOY_SECRET is not set}

body=$(printf '{"action":"deploy","time":%s}' "$(date +%s)")
signature=$(printf '%s' "$body" | openssl dgst -sha256 -hmac "$secret" -hex | sed 's/^.* //')
answer=$(curl -sS --max-time 150 -w '\n%{http_code}' -H 'Content-Type: application/json' \
         -H "X-Deploy-Signature: sha256=$signature" --data "$body" "$hook") || answer=$'\n000'
code=${answer##*$'\n'}
reply=${answer%$'\n'*}
if [[ "$reply" == *challenge-platform* || "$reply" == *"Just a moment"* ]]; then
  echo "Cloudflare answered with a bot challenge (HTTP $code); the request never reached the site." >&2
  echo "Let POST /deploy-hook through Cloudflare in the firewall." >&2
  exit 1
fi
# The value of a flat JSON field: field <name>
field() { printf '%s' "$reply" | sed -n "s/.*\"$1\":\(\"[^\"]*\"\|[^,}]*\).*/\1/p" | tr -d '"'; }

if [ "$code" != 200 ] || [ "$(field ok)" != true ]; then
  echo "The deploy hook answered HTTP $code; the site was not updated. $(field error)" >&2
  exit 1
fi
live=$(field live)
if [ -n "${EXPECTED_REVISION:-}" ] && [ "$live" != "$EXPECTED_REVISION" ]; then
  echo "The site reports $live live, but $EXPECTED_REVISION was expected." >&2
  exit 1
fi
echo "live: ${live:0:7} $(field subject)"
