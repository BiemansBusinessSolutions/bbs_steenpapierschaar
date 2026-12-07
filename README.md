# rockpaperscissors.biemansbusiness.solutions

Rock paper scissors for groups, by Biemans Business Solutions. Create a battleground, share the link
or QR code, and everyone picks a hand. No accounts, no tracking; nothing is kept once the
battleground closes.

Plain PHP 8.5 and MariaDB. No framework, no Composer, no build step.

## This repository is public

Treat every line, comments and commit messages included, as readable by the world. No passwords,
keys, tokens, server names, account names or internal notes. Settings and secrets live only in
`rps.env`, one folder above the site folder on the server. `*.env` is ignored by git.

## Rules of the game

- Rock beats scissors, scissors beat paper, paper beats rock.
- The round is revealed when everyone has picked. If exactly two different hands are on the table,
  everyone holding the stronger one wins the round. One kind or all three is a tie.
- The master can set the wins needed (or leave it endless). If several players reach it in the same
  round, only they play bonus rounds until one is left.

## Local development

```bash
php tests/run.php          # the tests
bash scripts/check.sh      # everything GitHub checks
APP_ENV=dev DB_DSN=sqlite:data/dev.sqlite STREAM_CAP=0 php -S localhost:8080 dev-router.php
```

Create the `data/` folder first. `APP_ENV=dev` drops the `Secure` flag from the cookie so it works
over plain HTTP. `STREAM_CAP=0` uses polling, because PHP's built-in server handles one request at a
time. Use two browsers (or a private window) to be two people.

## Settings (`rps.env`)

```sh
DB_HOST=
DB_NAME=
DB_USER=
DB_PASSWORD=
STREAM_CAP=10        # how many browsers may wait for changes at once; the rest poll every 2 s
DEPLOY_SECRET=       # at least 32 characters; shared with the GitHub Actions secret
```

## Licences

Fonts: SIL Open Font License (`assets/fonts/OFL-*.txt`). The QR code generator follows Project
Nayuki's (MIT).
