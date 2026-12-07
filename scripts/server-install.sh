#!/bin/sh
# Run once on the server, after the deploy key works, from a temporary clone:
#
#   git clone -q github-bbs-rps:BiemansBusinessSolutions/bbs_steenpapierschaar.git ~/rps-install #     && sh ~/rps-install/scripts/server-install.sh; rm -rf ~/rps-install
#
# 1. Turns the site folder into a git checkout of main. Files uploaded there by hand (and .htaccess)
#    are moved to <site folder>.before-git-<date>/ first; the hosting's own dotfiles stay put.
# 2. Creates rps.env next to the site folder with a fresh DEPLOY_SECRET (if there is
#    none yet), and prints the two values GitHub needs.
#
# Running it again is safe: an existing checkout is left alone and the secret is kept. To replace
# the secret (for instance after a leak), pass --new-secret and update it in GitHub too.

new_secret=0
if [ "${1:-}" = --new-secret ]; then new_secret=1; shift; fi
site=${1:-$HOME/sites/rockpaperscissors.biemansbusiness.solutions}
remote=github-bbs-rps:BiemansBusinessSolutions/bbs_steenpapierschaar.git
hook=https://rockpaperscissors.biemansbusiness.solutions/deploy-hook

[ -d "$site" ] || { echo "No folder $site. Create the site in your hosting panel, or pass its folder as the first argument."; exit 1; }
cd "$site" || exit 1
# Files Apache must be able to read. A strict account default (umask 077) makes them
# owner-only and the site answers 403. The secret further down is written with umask 077 again.
umask 022

echo "== Site folder: $site"
if [ -d .git ] && git rev-parse -q --verify HEAD >/dev/null; then
  echo "git is already set up here, at $(git log -1 --format='%h %s')"
else
  backup="$site.before-git-$(date +%Y%m%d-%H%M%S)"
  mkdir "$backup" || exit 1
  for f in * .htaccess; do
    [ -e "$f" ] || continue
    mv "$f" "$backup/" || { echo "Could not move $f to $backup"; exit 1; }
  done
  echo "old files moved to $backup"
  # Clone rather than init: a clone takes over the repository's hash format (SHA-1 or SHA-256).
  # .git left by an install that failed halfway has no commit and is replaced.
  tmp="$site.clone-$$"
  rm -rf .git
  if git clone -q --no-checkout "$remote" "$tmp" && mv "$tmp/.git" .git && rmdir "$tmp" && git checkout -q -f -B main origin/main; then
    echo "site checked out: $(git log -1 --format='%h %s')"
  else
    echo "The checkout failed. The old files are in $backup; move them back with:"
    echo "  rm -rf '$site/.git' && mv '$backup'/* '$site'/"
    exit 1
  fi
fi

echo "== Deploy secret"
env="$(dirname "$site")/rps.env"
umask 077
if [ $new_secret = 0 ] && grep -q '^DEPLOY_SECRET=.\{32,\}' "$env" 2>/dev/null; then
  echo "kept the existing secret in $env (pass --new-secret to replace it)"
else
  secret=$(openssl rand -hex 32 2>/dev/null || head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')
  { grep -v '^DEPLOY_SECRET=' "$env" 2>/dev/null; printf 'DEPLOY_SECRET=%s\n' "$secret"; } > "$env.new" && mv "$env.new" "$env"
  chmod 600 "$env"
  echo "new secret written to $env"
fi

echo
echo "Done on the server. Now, in GitHub: Settings > Environments > production (create it if"
echo "needed), or Settings > Secrets and variables > Actions:"
echo
echo "  secret    DEPLOY_SECRET = $(sed -n 's/^DEPLOY_SECRET=//p' "$env")"
echo "  variable  DEPLOY_HOOK   = $hook"
echo
echo "Then enable proc_open and set_time_limit for this site's PHP and run the Deploy workflow once by hand"
echo "(Actions > Deploy > Run workflow)."
