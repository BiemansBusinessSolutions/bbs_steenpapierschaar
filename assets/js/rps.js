// Rock paper scissors: theme, language, and the battleground. The server sends the whole state; this
// file draws it. Transport: long polling (a request that waits for the next change) when the server
// has room for one, otherwise polling every 2 s (retrying the wait every minute). Hidden tabs only
// ping, every 20 s.
(function () {
  'use strict';

  const COLORS = ['red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple', 'pink']; // as src/config.php
  const POLL_MS = 2000;
  const STREAM_RETRY_MS = 60000;
  const PING_MS = 20000;
  const LOCK_MS = 4300; // a revealed round stays on the table this long (the server asks for 3 s)
  const root = document.documentElement;
  const $ = (sel) => document.querySelector(sel);
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  const store = {
    get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set(k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } },
  };

  /* ── Language ─────────────────────────────────────────────── */
  let lang = 'en';
  const t = (key, vars) => {
    let s = (RPS_TEXT[lang] && RPS_TEXT[lang][key]) || RPS_TEXT.en[key] || key;
    // A function replacer: a name may contain $& and the like.
    if (vars) for (const k in vars) s = s.replace('{' + k + '}', () => String(vars[k]));
    return s;
  };

  function applyLang(next) {
    lang = next;
    store.set('bbs-lang', lang);
    document.querySelectorAll('[data-lang]').forEach((el) => el.classList.toggle('lang-active', el.dataset.lang === lang));
    document.querySelectorAll('[data-lang-inline]').forEach((el) => el.classList.toggle('lang-active', el.dataset.langInline === lang));
    document.querySelectorAll('.nav__lang').forEach((g) => { g.dataset.active = lang; });
    document.querySelectorAll('.nav__lang button').forEach((b) => {
      const on = b.dataset.langBtn === lang;
      b.classList.toggle('active', on);
      b.setAttribute('aria-pressed', String(on));
    });
    document.querySelectorAll('.swatch input').forEach((i) => {
      i.setAttribute('aria-label', t('color_' + i.value));
      i.parentElement.title = t('color_' + i.value);
    });
    const url = new URL(location.href);
    if (lang === 'nl') url.searchParams.set('lang', 'nl'); else url.searchParams.delete('lang');
    history.replaceState(null, '', url);
    root.lang = lang;
    $('#copy-link').dataset.done = t('copied');
    $('#qr').title = t('qrHint');
    if (noticeKey) showNotice(noticeKey);
    if (state) render();
  }

  function initLang() {
    const p = new URLSearchParams(location.search).get('lang');
    const initial = p === 'nl' || p === 'en' ? p : (store.get('bbs-lang') === 'nl' ? 'nl' : 'en');
    document.querySelectorAll('.nav__lang button').forEach((b) => b.addEventListener('click', () => applyLang(b.dataset.langBtn)));
    applyLang(initial);
  }

  /* ── Theme ────────────────────────────────────────────────── */
  function initTheme() {
    const btn = $('.nav__theme');
    btn.addEventListener('click', () => {
      const next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
      const apply = () => { root.setAttribute('data-theme', next); store.set('bbs-theme', next); };
      if (!document.startViewTransition || reduceMotion) { apply(); return; }
      const r = btn.getBoundingClientRect();
      const x = r.left + r.width / 2, y = r.top + r.height / 2;
      const radius = Math.hypot(Math.max(x, innerWidth - x), Math.max(y, innerHeight - y));
      document.startViewTransition(apply).ready.then(() => {
        root.animate(
          { clipPath: [`circle(0px at ${x}px ${y}px)`, `circle(${radius}px at ${x}px ${y}px)`] },
          { duration: 650, easing: 'cubic-bezier(0.65, 0, 0.35, 1)', pseudoElement: '::view-transition-new(root)' }
        );
      }).catch(() => {});
    });
  }

  /* ── Small helpers ────────────────────────────────────────── */
  const normalizeKey = (s) => {
    const k = String(s || '').toLowerCase().replace(/[\s-]+/g, '');
    return /^[23456789abcdefghjkmnpqrstuvwxyz]{8}$/.test(k) ? k : null;
  };
  const formatKey = (k) => k.slice(0, 4) + '-' + k.slice(4);
  const roomLink = (key) => location.origin + '/?room=' + formatKey(key);

  /** Shows that a button is working and blocks repeats until $work is done. */
  async function busy(btn, work) {
    if (btn.classList.contains('btn--busy')) return undefined;
    btn.classList.add('btn--busy');
    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');
    try {
      return await work();
    } finally {
      btn.classList.remove('btn--busy');
      btn.disabled = false;
      btn.removeAttribute('aria-busy');
    }
  }

  async function post(path, body, keepalive) {
    try {
      const res = await fetch(path, {
        method: 'POST',
        headers: { 'x-rps': '1', 'content-type': 'application/json' },
        body: JSON.stringify(body),
        credentials: 'same-origin',
        keepalive: !!keepalive,
      });
      let json = null;
      if (res.status !== 204) { try { json = await res.json(); } catch (e) { /* empty */ } }
      return { status: res.status, json };
    } catch (e) {
      return { status: 0, json: { error: 'network' } };
    }
  }

  /* ── Screens ──────────────────────────────────────────────── */
  let noticeKey = null;
  function showNotice(key) {
    noticeKey = key;
    const el = $('#notice');
    el.textContent = key ? t(key) : '';
    el.hidden = !key;
  }

  function show(id) {
    ['open', 'join', 'room'].forEach((s) => { $('#' + s).hidden = s !== id; });
    document.body.classList.toggle('in-room', id === 'room'); // the battleground fills the screen
    if (id === 'room') window.scrollTo(0, 0); // not wherever the join form was scrolled to
    if (id === 'open' || id === 'join') {
      const input = $('#' + id + '-name');
      if (!input.value) input.value = store.get('bbs-rps-name') || '';
      const form = $('#' + id + '-form');
      if (!form.querySelector('input[name=color]:checked')) {
        const color = store.get('bbs-rps-color');
        const pick = COLORS.includes(color) ? color : COLORS[Math.floor(Math.random() * COLORS.length)];
        form.querySelector('input[value=' + pick + ']').checked = true;
      }
      if (matchMedia('(pointer: fine)').matches) input.focus();
    }
  }

  function setRoomInUrl(key) {
    const url = new URL(location.href);
    if (key) url.searchParams.set('room', formatKey(key)); else url.searchParams.delete('room');
    history.replaceState(null, '', url);
    document.querySelectorAll('[data-room-key]').forEach((el) => { el.textContent = key ? formatKey(key) : ''; });
    drawQr(key);
  }

  /* ── QR code: small in the bar, larger in a dialog ────────── */
  let qrFor = null;
  function drawQr(key) {
    if (key === qrFor) return;
    qrFor = key;
    const small = $('#qr'), big = $('#qr-big');
    small.querySelector('svg')?.remove();
    big.replaceChildren();
    if (!key || typeof RPS_QR === 'undefined') return;
    small.append(RPS_QR.svg(roomLink(key)));
    big.append(RPS_QR.svg(roomLink(key)));
  }

  function initQr() {
    const dialog = $('#qr-dialog');
    $('#qr').addEventListener('click', () => { if (!dialog.open) dialog.showModal(); });
    // Any click closes it: on the code, beside it (the backdrop), or the button.
    dialog.addEventListener('click', () => dialog.close());
  }

  /* ── State and transport ──────────────────────────────────── */
  let room = null;        // the battleground key this page is about
  let state = null;       // the last state from the server
  let inRoom = false;     // a member right now (decides the pagehide leave)
  let mode = 'stream';    // 'stream' (waiting requests) or 'poll'
  let waiting = null;     // the AbortController of the request now waiting, if any
  let pollTimer = null, retryTimer = null, pingTimer = null, lockTimer = null;
  let locked = false;     // a fresh reveal: no new picks yet
  let suspense = false;   // the fists are still pumping: no result on screen yet
  let suspenseTimer = null;
  let sending = null;     // the pick on its way to the server: {choice}
  let targetBusy = false;

  function stopTransport() {
    if (waiting) { waiting.abort(); waiting = null; }
    clearInterval(pollTimer); pollTimer = null;
    clearTimeout(retryTimer); retryTimer = null;
    clearInterval(pingTimer); pingTimer = null;
  }

  function connect() {
    stopTransport();
    if (!room) return;
    if (document.hidden && inRoom) { pingTimer = setInterval(ping, PING_MS); return; }
    if (mode === 'stream') openStream(); else startPoll();
  }

  function switchToPolling() {
    mode = 'poll';
    connect();
  }

  // Asks for the next change and waits for the answer, again and again, until stopTransport().
  // 204 means nothing changed for a while: ask again. A network error waits 2 s and retries; an
  // error answer or {"poll": true} switches to polling.
  async function openStream() {
    const ctl = new AbortController();
    waiting = ctl;
    while (waiting === ctl) {
      const since = state ? state.version : 0;
      let res, json = null;
      try {
        res = await fetch('/events?room=' + encodeURIComponent(room) + '&since=' + since, { credentials: 'same-origin', signal: ctl.signal });
        if (res.status === 200) json = await res.json();
      } catch (e) {
        if (waiting !== ctl) return;
        await new Promise((r) => setTimeout(r, POLL_MS));
        continue;
      }
      if (waiting !== ctl) return;
      if (res.status === 404) { roomGone(); return; }
      if (res.status === 401) { notMember(); return; }
      if (res.status === 200 && json && json.poll) { switchToPolling(); return; } // no place, or another tab took it
      if (res.status === 200 && json) {
        receive(json);
        // An answer that did not move the page on would be asked for again at once: pause.
        if (!state || state.version !== json.version) await new Promise((r) => setTimeout(r, POLL_MS));
      } else if (res.status !== 204) { switchToPolling(); return; }
    }
  }

  function startPoll() {
    pollOnce();
    pollTimer = setInterval(() => pollOnce(), POLL_MS);
    retryTimer = setTimeout(() => { mode = 'stream'; connect(); }, STREAM_RETRY_MS);
  }

  /** Fetches the state; $all asks for it even when the version is the one shown. */
  async function pollOnce(all) {
    const since = state && !all ? state.version : 0;
    let res;
    try {
      res = await fetch('/state?room=' + encodeURIComponent(room) + '&since=' + since, { credentials: 'same-origin' });
    } catch (e) { return; } // offline for a moment: the next poll tries again
    if (res.status === 200) receive(await res.json());
    else if (res.status === 404) roomGone();
    else if (res.status === 401) notMember();
  }

  async function ping() {
    handleRefusal(await post('/api/ping', { room }));
  }

  function receive(next) {
    // Ignore answers that arrive after leaving, for another battleground, or older than what is shown.
    if (!room || next.room !== room || (state && inRoom && next.version < state.version)) return;
    const prev = inRoom ? state : null;
    const fresh = next.revealed && !(prev && prev.revealed && prev.round === next.round);
    state = next;
    if (!inRoom) { inRoom = true; showNotice(null); show('room'); announce(); }
    if (fresh) {
      locked = true;
      clearTimeout(lockTimer);
      lockTimer = setTimeout(() => { locked = false; if (state) render(); }, LOCK_MS);
    } else if (!next.revealed) {
      locked = false;
      clearTimeout(lockTimer);
      clearFight();
    }
    const showFight = fresh && prev && !reduceMotion && !document.hidden;
    if (showFight || !next.revealed) {
      suspense = !!showFight;
      clearTimeout(suspenseTimer);
      if (suspense) suspenseTimer = setTimeout(() => { suspense = false; if (state) render(); }, PUMP_MS);
    }
    render();
    if (showFight) fight();
  }

  function resetRoom() {
    clearFight();
    clearTimeout(lockTimer);
    clearTimeout(suspenseTimer);
    state = null; room = null; sending = null; locked = false; suspense = false;
    $('#seats').replaceChildren();
    $('#qr-dialog').close();
  }

  function roomGone() {
    const wasIn = inRoom;
    stopTransport();
    inRoom = false;
    resetRoom();
    setRoomInUrl(null);
    showNotice(wasIn ? 'closedMaster' : 'closedUnknown');
    show('open');
  }

  function notMember() {
    stopTransport();
    inRoom = false; state = null;
    showNotice(null);
    show('join');
  }

  /** Reacts to a refused request; returns true when it was refused. */
  function handleRefusal(r) {
    if (r.status === 404) { roomGone(); return true; }
    if (r.status === 401) { notMember(); return true; }
    return r.status >= 400 || r.status === 0;
  }

  /* ── Drawing the battleground ─────────────────────────────── */
  const names = (members) => members.map((m) => m.name).join(', ');
  const poseOf = (s, m) => (s.revealed ? (m.pick || 'neutral') : (m.chosen ? 'ready' : 'neutral'));

  function render() {
    const s = state;
    const master = s.members.find((m) => m.isMaster);
    const me = s.members.find((m) => m.id === s.you.id);
    $('#master-name').textContent = master ? master.name : '';
    $('#away').hidden = !s.masterAway;

    $('#settings').hidden = !s.you.isMaster;
    $('#target').disabled = targetBusy;
    if (!targetBusy) $('#target').value = String(s.target);

    const finalists = s.members.filter((m) => m.finalist);
    $('#goal').textContent = s.bonus ? t('bonusRound', { round: s.round, names: names(finalists) })
      : s.target ? t('goal', { round: s.round, target: s.target, best: 2 * s.target - 1 })
      : t('endless', { round: s.round });

    renderSeats(s);
    renderVerdict(s, finalists);
    renderDeck(s, me);
  }

  // Seats are updated in place, never rebuilt, so a hand animates only when it really changes.
  // They sit on a circle, equally spread, with your own hand at the bottom.
  function renderSeats(s) {
    const seats = $('#seats');
    const n = s.members.length;
    $('#arena').dataset.size = n <= 4 ? 's' : n <= 8 ? 'm' : n <= 12 ? 'l' : 'xl';
    const mine = Math.max(0, s.members.findIndex((m) => m.id === s.you.id));
    const old = new Map([...seats.children].map((li) => [li.dataset.id, li]));
    for (let i = 0; i < n; i++) {
      const m = s.members[(mine + i) % n];
      let li = old.get(String(m.id));
      if (li) old.delete(String(m.id));
      else { li = newSeat(m.id); seats.append(li); }
      // Two players face each other left and right: that leaves the middle free for the verdict.
      const angle = (i / n) * 2 * Math.PI - (n === 2 ? Math.PI / 2 : 0);
      // The stylesheet turns these into a place that always fits the arena, whatever its shape.
      li.style.setProperty('--x', Math.sin(angle).toFixed(3));
      li.style.setProperty('--y', Math.cos(angle).toFixed(3));
      updateSeat(li, m, s);
    }
    old.forEach((li) => li.remove());
  }

  function newSeat(id) {
    const li = document.createElement('li');
    li.dataset.id = String(id);
    const hand = document.createElement('div');
    hand.className = 'seat__hand';
    const art = document.createElement('div');
    art.className = 'seat__art';
    art.append(RPS_HANDS.create('neutral'));
    const wins = document.createElement('span');
    wins.className = 'seat__wins';
    hand.append(art, RPS_HANDS.crown(), wins);
    const name = document.createElement('span');
    name.className = 'seat__name';
    const tag = document.createElement('span');
    tag.className = 'seat__tag';
    li.append(hand, name, tag);
    return li;
  }

  function updateSeat(li, m, s) {
    const [hand, name, tag] = li.children;
    // By class, not by position: the fight may have added half a hand.
    const art = hand.querySelector('.seat__art'), crown = hand.querySelector('.crown'), wins = hand.querySelector('.seat__wins');
    const pose = poseOf(s, m);
    const result = !suspense && s.revealed && s.winning && m.pick ? (m.pick === s.winning ? ' seat--win' : ' seat--lose') : '';
    li.className = 'seat c-' + m.color + result + (m.id === s.you.id ? ' seat--you' : '')
      + (s.bonus && !m.finalist ? ' seat--out' : '') + (!suspense && s.champion === m.id ? ' seat--champion' : '');
    art.dataset.pose = pose;
    RPS_HANDS.set(art.firstChild, pose);
    if (!suspense) {
      crown.classList.toggle('crown--on', m.crown);
      wins.textContent = String(m.wins);
      wins.title = m.wins + ' ' + t('wins');
    }
    if (name.textContent !== m.name) { name.textContent = m.name; name.title = m.name; }
    const tags = [];
    if (m.isMaster) tags.push(t('master'));
    if (m.id === s.you.id) tags.push(t('you'));
    tag.textContent = tags.join(' · ');
    li.setAttribute('aria-label', [m.name, t(pose), m.wins + ' ' + t('wins')].join(', '));
  }

  function renderVerdict(s, finalists) {
    const lines = [];
    const champion = s.members.find((m) => m.id === s.champion);
    if (s.revealed) {
      if (!s.winning) lines.push(t('tie'));
      else {
        const winners = s.members.filter((m) => m.pick === s.winning);
        lines.push(t('beat_' + s.winning));
        if (winners.length) lines.push(t(winners.length > 1 ? 'winners' : 'winner', { names: names(winners) }));
      }
    }
    if (champion) lines.push(champion.id === s.you.id ? t('youChampion') : t('champion', { names: champion.name }));
    else if (s.revealed) {
      if (s.bonus) lines.push(t('bonus', { names: names(finalists) }));
      if (!locked) lines.push(t('pickAgain'));
    } else if (s.members.length < 2) lines.push(t('alone'));
    else {
      const playing = s.bonus ? finalists : s.members;
      lines.push(t('waiting', { n: playing.filter((m) => m.chosen).length, total: playing.length }));
    }
    const text = suspense ? '' : lines.join('\n');
    if ($('#verdict').textContent !== text) $('#verdict').textContent = text;
    $('#verdict').classList.toggle('verdict__text--champion', !!champion);
    $('#new-game').hidden = suspense || !(champion && s.you.isMaster);
  }

  function renderDeck(s, me) {
    const out = s.bonus && me && !me.finalist;
    const current = sending ? sending.choice : (s.revealed ? null : s.you.pick);
    document.querySelectorAll('.pick').forEach((b) => {
      b.className = 'pick' + (me ? ' c-' + me.color : '');
      b.setAttribute('aria-pressed', String(b.dataset.choice === current));
      b.disabled = locked || !!s.champion || out;
      RPS_HANDS.set(b.querySelector('canvas'), b.dataset.choice); // repaints in your colour
    });
    $('#hand-label').dataset.note = out && !s.champion ? t('watching') : '';
  }

  /* ── The fight: winners attack losers ─────────────────────── */
  // Finger movements as [pose, milliseconds, pause before] (poses in hands.js).
  const PUMP = [['pumpUp', 200], ['pumpDown', 170], ['pumpUp', 200], ['pumpDown', 170]];
  const PUMP_MS = 1100; // the pumps and the unfolding into the chosen hand
  const FLEX = {
    rock: [['pumpUp', 160], ['pumpDown', 140]],
    paper: [['stretch', 220], ['wrap', 260]],
    scissors: [['snipOpen', 130], ['snipShut', 110], ['snipOpen', 110], ['snipShut', 110]],
  };
  const ATTACK = {
    rock: [['windUp', 450], ['windUp', 200], ['slam', 150], ['slam', 350]],
    paper: [['stretch', 600], ['wrap', 420, 120], ['wrap', 250]],
    scissors: [['snipOpen', 350], ['snipOpen', 280], ['snipShut', 120], ['snipOpen', 120], ['snipShut', 120], ['snipOpen', 120], ['snipShut', 160]],
  };
  // How the hit hand reacts, by what hit it.
  const HURT = {
    rock: [['buckle', 130], ['buckle', 650]],                                              // scissors slammed
    paper: [['squeeze', 220], ['shiver', 110], ['squeeze', 110], ['shiver', 110], ['squeeze', 250]], // rock covered
    scissors: [['flail', 130], ['limp', 320], ['limp', 400]],                              // paper cut
  };
  const SHRUG = [['shrugL', 240], ['shrugR', 280], ['shrugL', 240]];
  const FLIGHT_MS = 1400;
  const fightAnimations = [];

  function clearFight() {
    fightAnimations.splice(0).forEach((a) => a.cancel());
    document.querySelectorAll('.ghost').forEach((el) => el.remove());
  }

  function fight() {
    clearFight();
    const s = state;
    const seat = (m) => $('#seats').querySelector('[data-id="' + m.id + '"]');
    const picked = s.members.filter((m) => m.pick);
    const winners = s.winning ? picked.filter((m) => m.pick === s.winning) : [];
    const losers = s.winning ? picked.filter((m) => m.pick !== s.winning) : [];
    const hitAt = new Map(); // loser -> when it is hit
    // Every winner attacks and every loser is hit at least once.
    if (winners.length && losers.length) {
      for (let i = 0; i < Math.max(winners.length, losers.length); i++) {
        const loser = losers[i % losers.length];
        const delay = PUMP_MS + 100 + i * 120;
        if (!hitAt.has(loser)) hitAt.set(loser, delay + FLIGHT_MS * 0.7);
        attack(seat(winners[i % winners.length]), seat(loser), s.winning, delay);
      }
    }
    // Everyone pumps their fist and unfolds their choice; then ties shrug and losers take the hit.
    picked.forEach((m) => {
      let steps = [...PUMP, [m.pick, 350]];
      if (!s.winning) steps = steps.concat(SHRUG);
      if (hitAt.has(m)) {
        const [first, ...rest] = HURT[s.winning];
        steps.push([first[0], first[1], hitAt.get(m) - PUMP_MS], ...rest);
      }
      RPS_HANDS.act(seat(m).querySelector('canvas'), steps);
    });
  }

  /** A copy of the winning hand flies to its target, working its fingers on the way. */
  function attack(from, to, weapon, delay) {
    const ghost = document.createElement('div');
    ghost.className = 'ghost ' + [...from.classList].find((c) => c.startsWith('c-'));
    ghost.style.width = from.offsetWidth + 'px';
    const hand = RPS_HANDS.create(weapon);
    ghost.append(hand);
    $('#arena').append(ghost);
    const [first, ...rest] = ATTACK[weapon];
    RPS_HANDS.act(hand, [[first[0], first[1], delay], ...rest]);

    // Scissors point at what they cut.
    const aim = weapon === 'scissors' ? Math.atan2(to.offsetLeft - from.offsetLeft, from.offsetTop - to.offsetTop) * 180 / Math.PI : 0;
    const at = (seatEl, offset, lift, size, opacity) => ({
      left: seatEl.offsetLeft + 'px', top: seatEl.offsetTop + 'px', offset, opacity,
      transform: `translate(-50%, ${-60 + lift}%) rotate(${aim}deg) scale(${size})`,
    });
    const path = {
      rock: [at(from, 0, 0, 1, 0), at(from, 0.08, 0, 1, 1), at(to, 0.5, -75, 1.4, 1), at(to, 0.6, -85, 1.45, 1), at(to, 0.7, 0, 1.2, 1)],
      paper: [at(from, 0, 0, 1, 0), at(from, 0.08, 0, 1, 1), at(to, 0.5, -40, 1.5, 1), at(to, 0.7, 0, 1.45, 1)],
      scissors: [at(from, 0, 0, 1, 0), at(from, 0.08, 0, 1, 1), at(to, 0.5, 0, 1.2, 1), at(to, 0.7, 0, 1.2, 1)],
    }[weapon];
    path.push(at(to, 0.9, 0, 1.15, 1), at(to, 1, 0, 1, 0));
    const flight = ghost.animate(path, { duration: FLIGHT_MS, delay, easing: 'ease-in-out', fill: 'both' });
    fightAnimations.push(flight);
    flight.onfinish = () => ghost.remove();
  }

  /* ── Picking and the master's actions ─────────────────────── */
  async function pick(choice) {
    if (!state || locked || sending || state.champion) return;
    const round = state.revealed ? state.round + 1 : state.round;
    // The same hand again takes it back.
    const next = !state.revealed && state.you.pick === choice ? null : choice;
    sending = { choice: next };
    render();
    const r = await post('/api/pick', { room, round, choice: next });
    if (!room) { sending = null; return; }
    if (!handleRefusal(r)) {
      // Keep what was picked until the server's update arrives.
      if (state && !state.revealed && state.round === round) state.you.pick = next;
      sending = null;
      if (mode === 'poll') pollOnce(); else if (state) render();
      return;
    }
    sending = null;
    if (room && state) { render(); pollOnce(true); }
  }

  async function newGame(target) {
    targetBusy = true;
    render();
    const r = await post('/api/game', { room, target });
    targetBusy = false;
    handleRefusal(r);
    if (state) render();
    if (room && mode === 'poll') pollOnce();
  }

  /* ── Forms ────────────────────────────────────────────────── */
  function initForms() {
    const submit = (form, path, extra) => busy(form.querySelector('button[type=submit]'), async () => {
      const err = form.querySelector('.entry__error');
      err.textContent = '';
      const name = form.querySelector('input[name=name]').value;
      const color = form.querySelector('input[name=color]:checked')?.value || '';
      const r = await post(path, Object.assign({ name, color }, extra));
      if (r.status === 200) {
        store.set('bbs-rps-name', name.trim());
        store.set('bbs-rps-color', color);
        room = r.json.room;
        setRoomInUrl(room);
        mode = 'stream';
        connect();
        return;
      }
      const code = (r.json && r.json.error) || 'network';
      if (code === 'room') { roomGone(); showNotice('closedUnknown'); return; }
      err.textContent = t('err_' + code);
    });
    $('#open-form').addEventListener('submit', (e) => {
      e.preventDefault();
      showNotice(null);
      submit(e.target, '/api/open', {});
    });
    $('#join-form').addEventListener('submit', (e) => {
      e.preventDefault();
      submit(e.target, '/api/join', { room });
    });

    document.querySelectorAll('.pick').forEach((b) => {
      const hand = RPS_HANDS.create(b.dataset.choice);
      b.prepend(hand);
      const flex = () => RPS_HANDS.act(hand, FLEX[b.dataset.choice]);
      b.addEventListener('pointerenter', (e) => { if (e.pointerType === 'mouse' && !b.disabled) flex(); });
      b.addEventListener('click', () => { flex(); pick(b.dataset.choice); });
    });
    $('#target').addEventListener('change', (e) => newGame(Number(e.target.value)));
    $('#new-game').addEventListener('click', () => newGame(state.target));
    $('#leave').addEventListener('click', (e) => busy(e.currentTarget, async () => {
      const key = room;
      inRoom = false;
      stopTransport();
      await post('/api/leave', { room: key, closing: false });
      resetRoom();
      setRoomInUrl(null);
      showNotice(null);
      show('open');
    }));
    let copyTimer = null;
    $('#copy-link').addEventListener('click', async (e) => {
      const btn = e.currentTarget;
      let ok = true;
      try { await navigator.clipboard.writeText(roomLink(room)); } catch (err) { ok = false; }
      btn.dataset.done = ok ? t('copied') : t('copyFailed');
      btn.classList.add('btn--done');
      clearTimeout(copyTimer);
      copyTimer = setTimeout(() => { btn.classList.remove('btn--done'); btn.dataset.done = t('copied'); }, 1800);
    });
  }

  /* ── Page lifecycle ───────────────────────────────────────── */
  // Other tabs of this browser on the same battleground share the membership: closing one of them
  // must not end it. Tabs say hello on a BroadcastChannel and answer each other.
  const tabId = Math.random().toString(36).slice(2);
  const otherTabs = new Map(); // tab id -> room key
  let channel = null;
  try { channel = new BroadcastChannel('bbs-rps'); } catch (e) { /* old browser: no sharing */ }
  if (channel) {
    channel.onmessage = (e) => {
      const m = e.data || {};
      if (m.tab === tabId) return;
      if (m.type === 'bye') { otherTabs.delete(m.tab); return; }
      const known = otherTabs.get(m.tab) === m.room;
      if (m.room) otherTabs.set(m.tab, m.room); else otherTabs.delete(m.tab);
      if (m.type === 'hello' && !known) channel.postMessage({ type: 'hello', tab: tabId, room: inRoom ? room : null });
    };
  }
  const announce = () => { if (channel) channel.postMessage({ type: 'hello', tab: tabId, room: inRoom ? room : null }); };
  const otherTabInRoom = () => [...otherTabs.values()].includes(room);

  function initLifecycle() {
    document.addEventListener('visibilitychange', () => { if (room) connect(); });
    // Closing the tab: mark as leaving; a reload comes back within seconds and clears the mark.
    window.addEventListener('pagehide', (e) => {
      if (inRoom && room && !e.persisted && !otherTabInRoom()) post('/api/leave', { room, closing: true }, true);
      if (channel) channel.postMessage({ type: 'bye', tab: tabId });
    });
    window.addEventListener('pageshow', (e) => { if (e.persisted && room) connect(); });
  }

  initTheme();
  initForms();
  initLang();
  initQr();
  initLifecycle();
  const asked = new URLSearchParams(location.search).get('room');
  if (asked === null) { show('open'); return; }
  room = normalizeKey(asked);
  if (!room) { setRoomInUrl(null); showNotice('closedUnknown'); show('open'); return; }
  setRoomInUrl(room);
  showNotice('connecting');
  connect();
})();
