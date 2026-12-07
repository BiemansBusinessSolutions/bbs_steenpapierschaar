#!/usr/bin/env bash
# Checks the site before it can go live. Runs in GitHub Actions on every pull request and push,
# and locally from the repository root:  bash scripts/check.sh   (PHP=<path to php> to pick one)
set -uo pipefail
cd "$(dirname "$0")/.."
fail=0
problem() { echo "FAIL: $*"; fail=1; }
php=${PHP:-php}

# 1. Every local file the page or the stylesheet points at exists.
while read -r ref; do
  path=${ref#/}
  [ -e "$path" ] || problem "missing file: $ref"
done < <(
  grep -ohE '(src|href)="/[^"#:]*"' src/page.php | sed -E 's/^(src|href)="//; s/"$//; s/\?.*//' | grep -v '^/$'
  grep -ohE "url\('[^')]+'\)" assets/css/*.css | grep -v "data:" | sed -E "s/^url\('//; s/'\)$//; s#^\.\./#assets/#"
)

# 2. Every English text has a Dutch counterpart: in the page, and in the texts JavaScript writes.
for attr in data-lang data-lang-inline; do
  en=$(grep -o "$attr=\"en\"" src/page.php | wc -l)
  nl=$(grep -o "$attr=\"nl\"" src/page.php | wc -l)
  [ "$en" = "$nl" ] || problem "src/page.php has $en $attr=\"en\" but $nl $attr=\"nl\""
done
# The page writes its blocks through two helpers that always emit both languages.
grep -q "data-lang-inline=\"en\"" src/page.php && grep -q "data-lang-inline=\"nl\"" src/page.php || problem "language helpers missing in src/page.php"
if command -v node >/dev/null; then
  node -e '
    const s = require("fs").readFileSync("assets/js/text.js", "utf8");
    const T = new Function(s + "; return RPS_TEXT;")();
    const en = Object.keys(T.en).sort().join(), nl = Object.keys(T.nl).sort().join();
    if (en !== nl) { console.log("FAIL: assets/js/text.js: English and Dutch keys differ"); process.exit(1); }
  ' || fail=1
else
  echo "(node not installed: skipped the text key check; GitHub Actions runs it)"
fi

# 3. Nothing from third parties: no Google Fonts, no external scripts or stylesheets.
grep -nE 'fonts\.(googleapis|gstatic)\.com' src/*.php assets/css/*.css assets/js/*.js && problem "Google Fonts reference found"
grep -nE '<(script|link)[^>]+(src|href)="https?://' src/page.php && problem "external script or stylesheet in src/page.php"

# 4. The shell scripts and every PHP file parse; the tests pass.
for s in scripts/*.sh; do bash -n "$s" || problem "syntax error in $s"; done
if command -v "$php" >/dev/null; then
  for p in ./*.php src/*.php tests/*.php; do "$php" -l "$p" >/dev/null || problem "syntax error in $p"; done
  "$php" tests/run.php || problem "tests failed"
else
  echo "(php not installed: skipped the PHP checks; GitHub Actions runs them)"
fi

[ "$fail" = 0 ] && echo "All checks passed."
exit "$fail"
