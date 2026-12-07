<?php
declare(strict_types=1);

/*
 * The one page. Three sections; rps.js shows the right one: #open (no battleground yet), #join (a
 * link, not yet in it), #room. Every text exists in English and Dutch (data-lang blocks and
 * data-lang-inline spans); texts written by JavaScript live in assets/js/text.js.
 */

function render_page(): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    $nl = ($_GET['lang'] ?? '') === 'nl';
    $noindex = isset($_GET['room']) ? "\n  <meta name=\"robots\" content=\"noindex\" />" : '';

    // Both languages of a text; the active one depends on ?lang (rps.js takes over from there).
    $t = fn(string $en, string $nl_) => '<span data-lang-inline="en"' . ($nl ? '' : ' class="lang-active"') . ">$en</span>"
        . '<span data-lang-inline="nl"' . ($nl ? ' class="lang-active"' : '') . ">$nl_</span>";
    $b = fn(string $tag, string $en, string $nl_, string $attrs = '') =>
        "<$tag$attrs data-lang=\"en\"" . ($nl ? '' : ' class="lang-active"') . ">$en</$tag>"
        . "<$tag$attrs data-lang=\"nl\"" . ($nl ? ' class="lang-active"' : '') . ">$nl_</$tag>";
    $htmlLang = $nl ? 'nl' : 'en';
    // Raise the ?v= on the assets below when they change, so browsers and proxies drop their copy.

    // Name and colour, asked when creating and when joining.
    $entry = function (string $id, string $button) use ($t): string {
        $colors = '';
        foreach (COLORS as $c) {
            $colors .= "<label class=\"swatch c-$c\"><input type=\"radio\" name=\"color\" value=\"$c\" /><span></span></label>";
        }
        return <<<HTML
<form class="entry" id="$id-form" novalidate>
        <label for="$id-name">{$t('Your name', 'Jouw naam')}</label>
        <input id="$id-name" name="name" type="text" maxlength="10" autocomplete="nickname" required />
        <fieldset class="swatches">
          <legend>{$t('Your colour', 'Jouw kleur')}</legend>
          $colors
        </fieldset>
        <button class="btn btn--primary entry__submit" type="submit"><span>$button</span></button>
        <p class="entry__error" role="alert"></p>
      </form>
HTML;
    };
    $openForm = $entry('open', $t('Create battleground', 'Maak strijdveld'));
    $joinForm = $entry('join', $t('Join', 'Meedoen'));

    $targets = '';
    for ($i = 1; $i <= MAX_TARGET; $i++) $targets .= "<option value=\"$i\">$i</option>";

    echo <<<HTML
<!doctype html>
<html lang="$htmlLang">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <meta name="theme-color" content="#10291F" />
  <meta name="description" content="Free online rock paper scissors for groups. Create a battleground, share the link, fight it out. No accounts, no tracking; nothing is kept once the battleground closes." />{$noindex}
  <title>Rock paper scissors · Biemans Business Solutions</title>
  <link rel="icon" type="image/svg+xml" href="/favicon.svg" />
  <script src="/assets/js/theme.js?v=3"></script>
  <link rel="preload" href="/assets/fonts/bricolage-grotesque-latin.woff2" as="font" type="font/woff2" crossorigin />
  <link rel="stylesheet" href="/assets/css/rps.css?v=3" />
  <script src="/assets/js/text.js?v=3" defer></script>
  <script src="/assets/js/qr.js?v=3" defer></script>
  <script src="/assets/js/hands.js?v=3" defer></script>
  <script src="/assets/js/rps.js?v=3" defer></script>
</head>
<body>
  <header class="nav">
    <a class="nav__logo" href="https://biemansbusiness.solutions/" target="_blank" rel="noopener" aria-label="Biemans Business Solutions">BBS<span>.</span></a>
    <span class="nav__product">{$t('Rock paper scissors', 'Steen papier schaar')}</span>
    <div class="nav__tools">
      <div class="nav__lang" role="group" aria-label="Language" data-active="$htmlLang">
        <button type="button" data-lang-btn="en">EN</button>
        <button type="button" data-lang-btn="nl">NL</button>
      </div>
      <button type="button" class="nav__theme" aria-label="Toggle dark mode">
        <span class="icon-moon"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M13.5 10.2A6 6 0 0 1 5.8 2.5a6 6 0 1 0 7.7 7.7z"/></svg></span>
        <span class="icon-sun"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><circle cx="8" cy="8" r="3"/><path d="M8 1v1.5M8 13.5V15M1 8h1.5M13.5 8H15M3.05 3.05l1.06 1.06M11.9 11.9l1.05 1.05M3.05 12.95l1.06-1.06M11.9 4.1l1.05-1.05"/></svg></span>
      </button>
    </div>
  </header>

  <main class="main">
    <p class="notice" id="notice" role="status" hidden></p>

    <section class="panel intro" id="open" hidden>
      <p class="eyebrow">{$t('Rock paper scissors', 'Steen papier schaar')}</p>
      {$b('h1', 'Settle it <em>by hand.</em>', 'Beslis het <em>met de hand.</em>')}
      {$b('p', 'Create a battleground, share the link, and everyone picks rock, paper or scissors. Nobody sees a hand until all of them are chosen.', 'Maak een strijdveld, deel de link en iedereen kiest steen, papier of schaar. Niemand ziet een hand tot ze allemaal gekozen zijn.', ' class="lede"')}
      $openForm
      <ul class="facts">
        <li>{$t('No accounts', 'Geen accounts')}</li>
        <li>{$t('No tracking', 'Geen tracking')}</li>
        <li>{$t('Nothing kept once the battleground closes', 'Niets bewaard als het strijdveld sluit')}</li>
      </ul>
    </section>

    <section class="panel intro" id="join" hidden>
      <p class="eyebrow">{$t('Battleground', 'Strijdveld')} <span class="key" data-room-key></span></p>
      {$b('h1', 'Join the <em>fight.</em>', 'Doe <em>mee.</em>')}
      $joinForm
    </section>

    <section class="room" id="room" hidden>
      <div class="room__bar">
        <div class="room__id">
          <button type="button" class="qr" id="qr">
            <span class="sr-only">{$t('Show the QR code to join, larger', 'Toon de QR-code om mee te doen, groter')}</span>
          </button>
          <span class="room__label">{$t('Battleground', 'Strijdveld')}</span>
          <span class="key" data-room-key></span>
          <button type="button" class="btn btn--ghost btn--small btn--swap" id="copy-link"><span>{$t('Copy link', 'Kopieer link')}</span></button>
        </div>
        <div class="room__who">
          <span class="room__label">{$t('Master', 'Meester')}</span>
          <span id="master-name"></span>
          <button type="button" class="btn btn--ghost btn--small" id="leave"><span>{$t('Leave', 'Verlaten')}</span></button>
        </div>
      </div>

      <div class="settings" id="settings" hidden>
        <label class="settings__label" for="target">{$t('Wins needed', 'Nodig om te winnen')}</label>
        <select class="select" id="target">
          <option value="0">∞</option>
          $targets
        </select>
        <span class="settings__hint">{$t('Changing this starts a new game.', 'Aanpassen start een nieuw spel.')}</span>
      </div>

      <p class="away" id="away" hidden>{$t('The battleground master is away.', 'De meester van het strijdveld is even weg.')}</p>

      <div class="table">
        <p class="goal" id="goal"></p>
        <div class="arena" id="arena">
          <ul class="seats" id="seats"></ul>
          <div class="verdict">
            <p class="verdict__text" id="verdict" role="status"></p>
            <button type="button" class="btn btn--primary" id="new-game" hidden><span>{$t('New game', 'Nieuw spel')}</span></button>
          </div>
        </div>
      </div>

      <div class="hand" role="group" aria-labelledby="hand-label">
        <p class="hand__label" id="hand-label">{$t('Your hand', 'Jouw hand')}</p>
        <div class="deck" id="deck">
          <button type="button" class="pick" data-choice="rock"><span class="pick__name">{$t('Rock', 'Steen')}</span></button>
          <button type="button" class="pick" data-choice="paper"><span class="pick__name">{$t('Paper', 'Papier')}</span></button>
          <button type="button" class="pick" data-choice="scissors"><span class="pick__name">{$t('Scissors', 'Schaar')}</span></button>
        </div>
      </div>
    </section>

    <dialog class="qr-dialog" id="qr-dialog" aria-labelledby="qr-title">
      <p class="qr-dialog__title" id="qr-title">{$t('Scan to join', 'Scan om mee te doen')}</p>
      <div class="qr-dialog__code" id="qr-big"></div>
      <p class="key" data-room-key></p>
      <button type="button" class="btn btn--ghost btn--small" id="qr-close"><span>{$t('Close', 'Sluiten')}</span></button>
    </dialog>
  </main>

  <footer class="footer">
    <span>&copy; 2026 Biemans Business Solutions</span>
    <span>{$t('No accounts, no tracking. Nothing is kept once a battleground closes.', 'Geen accounts, geen tracking. Niets wordt bewaard als een strijdveld sluit.')}</span>
    <a href="https://biemansbusiness.solutions/privacy" target="_blank" rel="noopener">{$t('Privacy', 'Privacy')}</a>
  </footer>
</body>
</html>
HTML;
}
