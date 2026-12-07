# Rock paper scissors

Rock paper scissors for two or more people, each on their own phone or computer. Play it at
**[rockpaperscissors.biemansbusiness.solutions](https://rockpaperscissors.biemansbusiness.solutions)**.

No account, no app to install, no tracking. This repository holds the complete source code of the
website, in English and Dutch.

## How to play

1. **Create a battleground.** Type a name, pick a colour. You are now its master.
2. **Invite others.** Share the link, or let them scan the QR code. Up to 16 players fit.
3. **Pick a hand.** Rock, paper or scissors. A thumbs up shows who has chosen, not what they chose.
4. **Watch the fight.** Once everyone has chosen, all hands are shown at once. Rock slams scissors,
   scissors cut paper, paper covers rock.
5. **Pick again** to start the next round. A counter shows each player's wins; the crown goes to
   whoever leads.

## Who wins a round

| On the table | Result |
| --- | --- |
| Anna: rock, Ben: scissors | Anna wins |
| Anna: paper, Ben: rock, Chris: rock | Anna wins |
| Anna: scissors, Ben: scissors, Chris: paper | Anna and Ben both win |
| Anna: rock, Ben: paper, Chris: scissors | Tie: all three hands are there |
| Anna: rock, Ben: rock, Chris: rock | Tie: all the same |

## Playing to a number of wins

The master can choose how many wins decide the game, or leave it endless.

For example, with **3 wins needed**, two players have a best of five. If Anna and Ben both reach 3
wins in the same round, only those two play bonus rounds until one of them beats the other.

## What happens to your data

A battleground keeps the players' names, colours, hands and scores while it is open. All of it is
deleted when the master leaves, and at the latest after 12 hours. Your browser keeps your last name,
colour, language and theme for next time, and a cookie so that a reload keeps your place.

## What is in this repository

| Folder or file | What it holds |
| --- | --- |
| `index.php` | The entry point of the website |
| `src/` | The server: game rules, battlegrounds, live updates |
| `assets/js/` | The page in the browser: the 3D hands and their animations, the QR code |
| `assets/css/`, `assets/fonts/` | The looks |
| `assets/models/` | The 3D model of the hand |
| `tests/` | Automated tests of the game rules |
| `scripts/`, `deploy-hook.php`, `.github/` | Checking and publishing the website |

It is written in plain PHP and JavaScript, without a framework or a build step.

## Try it on your own computer

You need PHP 8.5 with the SQLite and mbstring extensions.

```bash
mkdir -p data
APP_ENV=dev DB_DSN=sqlite:data/dev.sqlite STREAM_CAP=0 php -S localhost:8080 dev-router.php
```

Open <http://localhost:8080> in two different browsers to play against yourself. Run the tests with
`php tests/run.php`.

## Credits

- 3D hand model: [WebXR input profiles](https://github.com/immersive-web/webxr-input-profiles),
  MIT licence (`assets/models/LICENSE-hand.txt`)
- Fonts: Inter and Bricolage Grotesque, SIL Open Font License (`assets/fonts/`)
- QR code generator: follows [Project Nayuki](https://www.nayuki.io/page/qr-code-generator-library),
  MIT licence

Made by [Biemans Business Solutions](https://biemansbusiness.solutions).
