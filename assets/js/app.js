// Contrôleur principal : écrans, interrogation du serveur, file d'événements animés.

import { AVATARS, HUMAN_AVATARS, EMOJIS, COLORS, COLOR_NAMES, LEVEL_NAMES, FINISH } from './data.js';
import { post, getState, getJson, session, account, ApiError } from './api.js';
import { Board } from './board.js';
import { sound } from './sound.js';

const $ = (sel, root = document) => root.querySelector(sel);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const DEFAULT_SETTINGS = { bonusSix: true, bonusCapture: true, bonusFinish: true, tripleSix: true, safeCells: true, turnTimeout: 30 };

function el(tag, props = {}, ...children) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (k === 'class') n.className = v;
    else if (k === 'text') n.textContent = v;
    else if (k.startsWith('on')) n.addEventListener(k.slice(2), v);
    else if (k === 'dataset') Object.assign(n.dataset, v);
    else if (v === true) n.setAttribute(k, '');
    else if (v !== false && v != null) n.setAttribute(k, v);
  }
  for (const c of children.flat()) if (c != null) n.append(c);
  return n;
}

// ---------------------------------------------------------------------------
//  État de l'application
// ---------------------------------------------------------------------------

const app = {
  code: null,
  token: null,
  version: 0,
  data: null,          // dernier état complet reçu
  lastSeq: null,       // dernier événement joué à l'écran
  queue: [],
  animating: false,
  busy: false,
  board: null,
  cards: {},
  view: { turn: null, dice: null, diceColor: null },
  pollTimer: null,
  pollFails: 0,
  clockOffset: 0,
  endShown: false,
  autoMoveFor: null,
  feeds: {},
  screen: null,
  ws: null,
  wsOpen: false,
  wsRetry: 0,
  wsTimer: null,
};

// ---------------------------------------------------------------------------
//  Temps réel (version déployée) : le serveur prévient dès qu'une partie change.
// ---------------------------------------------------------------------------

const REALTIME = document.querySelector('meta[name="ludo-realtime"]')?.content === '1';

function wsClose() {
  clearTimeout(app.wsTimer);
  if (app.ws) {
    app.ws.onclose = null;
    try { app.ws.close(); } catch { /* déjà fermé */ }
  }
  app.ws = null;
  app.wsOpen = false;
}

function wsConnect() {
  if (!REALTIME || !app.code) return;
  wsClose();
  const code = app.code;
  const proto = location.protocol === 'https:' ? 'wss' : 'ws';
  const base = location.pathname.replace(/[^/]*$/, '');
  let ws;
  try {
    ws = new WebSocket(`${proto}://${location.host}${base}ws?code=${code}&token=${app.token}`);
  } catch { return; }
  app.ws = ws;
  let pinger = null;
  ws.onopen = () => {
    app.wsOpen = true;
    app.wsRetry = 0;
    pinger = setInterval(() => { if (ws.readyState === 1) ws.send('ping'); }, 20000);
  };
  ws.onmessage = (ev) => {
    let m;
    try { m = JSON.parse(ev.data); } catch { return; }
    if (m.t === 'v' && (m.v === 0 || m.v > app.version)) poll();
  };
  ws.onclose = () => {
    clearInterval(pinger);
    app.wsOpen = false;
    app.ws = null;
    if (app.code !== code) return;
    poll(); // on repasse en interrogation rapide en attendant
    const delay = Math.min(15000, 1000 * 2 ** app.wsRetry++);
    app.wsTimer = setTimeout(() => { if (app.code === code) wsConnect(); }, delay);
  };
}

const prefs = {
  get autoMove() { return localStorage.getItem('ludo.automove') !== '0'; },
  set autoMove(v) { try { localStorage.setItem('ludo.automove', v ? '1' : '0'); } catch { /* ignoré */ } },
};

function loadProfile() {
  try {
    const p = JSON.parse(localStorage.getItem('ludo.profile')) || {};
    return { name: p.name || '', avatar: AVATARS[p.avatar] ? p.avatar : HUMAN_AVATARS[Math.floor(Math.random() * HUMAN_AVATARS.length)] };
  } catch { return { name: '', avatar: 'lion' }; }
}
function saveProfile(p) { try { localStorage.setItem('ludo.profile', JSON.stringify(p)); } catch { /* ignoré */ } }
let profile = loadProfile();

// ---------------------------------------------------------------------------
//  Outils d'interface
// ---------------------------------------------------------------------------

function show(id) {
  app.screen = id;
  document.querySelectorAll('.screen').forEach((s) => { s.hidden = s.id !== id; });
  document.body.dataset.screen = id;
  $('#topbar-code').hidden = !(app.code && (id === 'screen-lobby' || id === 'screen-game') && app.data?.mode === 'online');
}

function toast(msg, kind = 'error') {
  const t = el('div', { class: `toast ${kind}`, role: kind === 'error' ? 'alert' : 'status', text: msg });
  $('#toasts').append(t);
  setTimeout(() => t.classList.add('out'), 3200);
  setTimeout(() => t.remove(), 3700);
}

function validName(v) {
  v = v.trim().replace(/\s+/g, ' ');
  if (!v) return [null, 'Choisis un pseudo.'];
  if (v.length > 16) return [null, 'Le pseudo fait 16 caractères au maximum.'];
  if (!/^[\p{L}\p{N} _.'-]+$/u.test(v)) return [null, "Le pseudo ne peut contenir que des lettres, chiffres, espaces et _ . ' -"];
  return [v, null];
}

/** Nom + coche « compte vérifié ». */
function nameNodes(p) {
  const nodes = [document.createTextNode(p.name)];
  if (p.verified) nodes.push(el('span', { class: 'verified', title: 'Compte vérifié', 'aria-label': 'compte vérifié', text: ' ✔' }));
  return nodes;
}

function playerOf(color) { return app.data?.players.find((p) => p.color === color) || null; }
function nameOf(color) { return playerOf(color)?.name || COLOR_NAMES[color] || '?'; }
function isHost() { return app.data && app.data.meIds.includes(app.data.hostId); }
function placeText(n) { return n === 1 ? '1er' : `${n}e`; }

function settingsForm(container, settings, editable, onChange) {
  container.replaceChildren();
  const toggles = [
    ['bonusSix', 'Rejouer après un 6'],
    ['bonusCapture', 'Rejouer après une capture'],
    ['bonusFinish', 'Rejouer quand un pion arrive au centre'],
    ['tripleSix', 'Trois 6 d\'affilée font perdre le tour'],
    ['safeCells', 'Cases étoilées et de départ protégées'],
  ];
  const wrap = el('div', { class: 'settings' });
  for (const [k, label] of toggles) {
    const input = el('input', { type: 'checkbox', disabled: !editable });
    input.checked = !!settings[k];
    input.addEventListener('change', () => onChange({ ...settings, [k]: input.checked }));
    wrap.append(el('label', { class: 'check' }, input, ` ${label}`));
  }
  const sel = el('select', { disabled: !editable, 'aria-label': 'Temps par action' });
  for (const [v, t] of [[0, 'illimité'], [15, '15 secondes'], [30, '30 secondes'], [60, '1 minute']]) {
    const o = el('option', { value: String(v), text: t });
    if (settings.turnTimeout === v) o.selected = true;
    sel.append(o);
  }
  sel.addEventListener('change', () => onChange({ ...settings, turnTimeout: Number(sel.value) }));
  wrap.append(el('label', { class: 'field inline' }, el('span', { text: 'Temps pour jouer' }), sel));
  container.append(wrap);
}

function avatarSelect(value, onChange) {
  const sel = el('select', { class: 'avatar-select', 'aria-label': 'Avatar' });
  for (const k of HUMAN_AVATARS) {
    const o = el('option', { value: k, text: AVATARS[k] });
    if (k === value) o.selected = true;
    sel.append(o);
  }
  sel.addEventListener('change', () => onChange(sel.value));
  return sel;
}

// ---------------------------------------------------------------------------
//  Accueil
// ---------------------------------------------------------------------------

function renderAccountLine() {
  const acc = account.get();
  const line = $('#account-line');
  line.replaceChildren();
  const nameInput = $('#name');
  if (acc) {
    nameInput.value = acc.name;
    nameInput.disabled = true;
    line.append('Connecté : ', el('strong', { text: acc.name }), el('span', { class: 'verified', text: ' ✔' }),
      '. Tes parties comptent dans le classement. ',
      el('button', { type: 'button', class: 'link', text: 'Mon compte', onclick: openAccount }));
  } else {
    nameInput.disabled = false;
    nameInput.value = profile.name;
    line.append('Tu joues en invité. ',
      el('button', { type: 'button', class: 'link', text: 'Se connecter', onclick: openAccount }),
      ' pour garder tes statistiques.');
  }
  $('#btn-account').textContent = acc ? AVATARS[acc.avatar] || '👤' : '👤';
  $('#btn-account').classList.toggle('logged', !!acc);
}

function renderHome(prefillCode = '') {
  renderAccountLine();
  const picker = $('#avatar-picker');
  picker.querySelectorAll('label').forEach((l) => l.remove());
  for (const k of HUMAN_AVATARS) {
    const input = el('input', { type: 'radio', name: 'avatar', value: k, 'aria-label': k });
    input.checked = k === profile.avatar;
    input.addEventListener('change', () => {
      profile.avatar = k;
      saveProfile(profile);
      if (account.get()) {
        account.update({ avatar: k });
        post('account_avatar', { avatar: k }).catch(() => { /* sans gravité */ });
        renderAccountLine();
      }
    });
    picker.append(el('label', { class: 'avatar-opt' }, input, el('span', { text: AVATARS[k] })));
  }
  if (prefillCode) $('#join-code').value = prefillCode;
  $('#home-error').textContent = '';
  show('screen-home');
}

function readProfile() {
  const acc = account.get();
  if (acc) return { name: acc.name, avatar: profile.avatar };
  const [name, err] = validName($('#name').value);
  if (err) { $('#home-error').textContent = err; $('#name').focus(); return null; }
  profile.name = name;
  saveProfile(profile);
  return profile;
}

async function guarded(btn, fn) {
  if (btn.disabled) return;
  btn.disabled = true;
  try { await fn(); } catch (e) { return e; } finally { btn.disabled = false; }
  return null;
}

$('#btn-create').addEventListener('click', async (ev) => {
  const p = readProfile(); if (!p) return;
  const err = await guarded(ev.currentTarget, async () => {
    const r = await post('create_online', { name: p.name, avatar: p.avatar, settings: DEFAULT_SETTINGS });
    enterGame(r.code, r.token);
  });
  if (err) $('#home-error').textContent = err.message;
});

async function joinFromForm() {
  const p = readProfile(); if (!p) return;
  const code = $('#join-code').value.trim().toUpperCase();
  if (!/^[A-HJ-NP-Z2-9]{5}$/.test(code)) { $('#home-error').textContent = 'Le code fait 5 caractères (lettres et chiffres).'; return; }
  const err = await guarded($('#btn-join'), async () => {
    const r = await post('join', { code, name: p.name, avatar: p.avatar });
    enterGame(r.code, r.token);
    if (r.spectator) toast('La partie a déjà commencé ou est complète : tu la regardes en spectateur.', 'info');
  });
  if (err) $('#home-error').textContent = err.message;
}
$('#btn-join').addEventListener('click', joinFromForm);
$('#join-code').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); joinFromForm(); } });
$('#profile-form').addEventListener('submit', (e) => e.preventDefault());
$('#btn-local').addEventListener('click', () => { readProfileSoft(); renderLocalSetup(); });
function readProfileSoft() {
  if (account.get()) return;
  const [n] = validName($('#name').value);
  if (n) { profile.name = n; saveProfile(profile); }
}

// ---------------------------------------------------------------------------
//  Partie locale
// ---------------------------------------------------------------------------

const local = {
  seats: null,
  settings: { ...DEFAULT_SETTINGS, turnTimeout: 0 },
};

function renderLocalSetup() {
  local.seats ??= {
    red: { type: 'human', level: 'medium', name: profile.name || 'Joueur 1', avatar: profile.avatar },
    yellow: { type: 'bot', level: 'medium', name: 'Joueur 2', avatar: HUMAN_AVATARS[(HUMAN_AVATARS.indexOf(profile.avatar) + 1) % HUMAN_AVATARS.length] },
    blue: { type: 'none', level: 'medium', name: 'Joueur 3', avatar: 'panda' },
    green: { type: 'bot', level: 'medium', name: 'Joueur 4', avatar: 'frog' },
  };
  const list = $('#local-seats');
  list.replaceChildren();
  const acc = account.get();
  const firstHuman = COLORS.find((c) => local.seats[c].type === 'human');
  for (const c of COLORS) {
    const seat = local.seats[c];
    const typeSel = el('select', { 'aria-label': `Joueur ${COLOR_NAMES[c]}` });
    for (const [v, t] of [['none', 'Personne'], ['human', 'Joueur'], ['bot', 'Bot']]) {
      const o = el('option', { value: v, text: t });
      if (seat.type === v) o.selected = true;
      typeSel.append(o);
    }
    typeSel.addEventListener('change', () => { seat.type = typeSel.value; seat.level ??= 'medium'; renderLocalSetup(); });
    const detail = el('div', { class: 'seat-detail' });
    if (seat.type === 'human') {
      const linked = acc && c === firstHuman;
      const name = el('input', { type: 'text', maxlength: '16', value: linked ? acc.name : seat.name, 'aria-label': 'Pseudo', disabled: !!linked, title: linked ? 'Ton compte : cette partie comptera dans tes statistiques' : null });
      name.addEventListener('input', () => { seat.name = name.value; });
      detail.append(avatarSelect(seat.avatar, (v) => { seat.avatar = v; }), name);
      if (linked) detail.append(el('span', { class: 'verified', title: 'Ton compte', text: '✔' }));
    } else if (seat.type === 'bot') {
      const lvl = el('select', { 'aria-label': 'Niveau du bot' });
      for (const [v, t] of Object.entries(LEVEL_NAMES)) {
        const o = el('option', { value: v, text: `Niveau ${t}` });
        if (seat.level === v) o.selected = true;
        lvl.append(o);
      }
      lvl.addEventListener('change', () => { seat.level = lvl.value; });
      detail.append(el('span', { class: 'bot-face', text: AVATARS.robot }), lvl);
    } else {
      detail.append(el('span', { class: 'muted', text: 'Couleur non utilisée' }));
    }
    list.append(el('div', { class: `seat seat-${c}${seat.type === 'none' ? ' off' : ''}` },
      el('span', { class: 'swatch', text: COLOR_NAMES[c] }), typeSel, detail));
  }
  settingsForm($('#local-settings'), local.settings, true, (s) => { local.settings = s; renderLocalSetup(); });
  $('#local-error').textContent = '';
  show('screen-local');
}

$('#local-back').addEventListener('click', () => renderHome());
$('#local-start').addEventListener('click', async (ev) => {
  const seats = {};
  for (const c of COLORS) {
    const s = local.seats[c];
    if (s.type === 'human') {
      const [n, err] = validName(account.get() && c === COLORS.find((x) => local.seats[x].type === 'human') ? account.get().name : s.name);
      if (err) { $('#local-error').textContent = `${COLOR_NAMES[c]} : ${err}`; return; }
      seats[c] = { type: 'human', name: n, avatar: s.avatar };
    } else if (s.type === 'bot') {
      seats[c] = { type: 'bot', level: s.level };
    }
  }
  if (Object.keys(seats).length < 2) { $('#local-error').textContent = 'Il faut au moins 2 joueurs (les bots comptent).'; return; }
  const err = await guarded(ev.currentTarget, async () => {
    const r = await post('create_local', { seats, settings: local.settings });
    enterGame(r.code, r.token);
  });
  if (err) $('#local-error').textContent = err.message;
});

// ---------------------------------------------------------------------------
//  Connexion à une partie + interrogation périodique
// ---------------------------------------------------------------------------

function enterGame(code, token) {
  stopPolling();
  Object.assign(app, { code, token, version: 0, data: null, lastSeq: null, queue: [], animating: false, endShown: false, pollFails: 0 });
  session.set(code, token);
  history.replaceState(null, '', `?code=${code}`);
  $('#topbar-code').textContent = code;
  poll();
  wsConnect();
}

function stopPolling() {
  clearTimeout(app.pollTimer);
  app.pollTimer = null;
  wsClose();
}

function pollDelay() {
  const st = app.data?.status;
  let ms = st === 'playing' ? 450 : st === 'lobby' ? 1200 : 2000;
  // Avec le temps réel, l'interrogation ne sert plus que de filet de sécurité et de signe de présence.
  if (app.wsOpen) ms = 8000;
  if (document.hidden) ms *= 4;
  return ms;
}

async function poll() {
  clearTimeout(app.pollTimer);
  const code = app.code;
  if (!code) return;
  try {
    const d = await getState(code, app.token, app.version);
    if (code !== app.code) return;
    app.pollFails = 0;
    app.clockOffset = d.serverNow - Date.now() / 1000;
    if (d.changed) handleFull(d);
    else updatePresence(d.presence);
  } catch (e) {
    if (code !== app.code) return;
    if (e instanceof ApiError && [401, 403, 404].includes(e.status)) {
      exitToHome(e.message);
      return;
    }
    app.pollFails++;
    if (app.pollFails === 3) toast('Connexion au serveur perdue, nouvelle tentative…');
  }
  if (app.code === code) app.pollTimer = setTimeout(poll, app.pollFails ? Math.min(5000, 800 * app.pollFails) : pollDelay());
}
document.addEventListener('visibilitychange', () => { if (!document.hidden && app.code) poll(); });

function exitToHome(message) {
  stopPolling();
  session.clear();
  app.code = null;
  app.data = null;
  $('#dlg-end').open && $('#dlg-end').close();
  history.replaceState(null, '', location.pathname);
  renderHome();
  if (message) toast(message);
}

async function act(action, body = {}) {
  if (app.busy) return;
  app.busy = true;
  renderControls();
  try {
    await post(action, { code: app.code, ...body }, app.token);
  } catch (e) {
    toast(e.message);
  } finally {
    app.busy = false;
  }
  await poll();
}

function updatePresence(presence) {
  if (!app.data || !presence) return;
  for (const { id, online } of presence) {
    const p = app.data.players.find((x) => x.id === id);
    if (p) p.online = online;
  }
  if (app.data.status === 'lobby') renderLobby();
  else renderCards();
}

function handleFull(d) {
  const prev = app.data;
  app.data = d;
  app.version = d.version;
  $('#topbar-code').textContent = d.code;

  if (d.status === 'lobby') {
    if (app.screen !== 'screen-lobby') {
      app.feeds.lobby = setupFeed($('#lobby-feed'), 'Salon');
      app.lastSeq = null;
      show('screen-lobby');
    }
    consumeEvents(d, false);
    renderLobby();
    return;
  }
  if (app.screen !== 'screen-game') {
    setupGame(d, prev?.status === 'lobby');
  }
  consumeEvents(d, true);
}

// ---------------------------------------------------------------------------
//  Événements : journal + animations dans l'ordre
// ---------------------------------------------------------------------------

function currentFeed() { return app.screen === 'screen-lobby' ? app.feeds.lobby : app.feeds.game; }

function consumeEvents(d, animate) {
  const events = d.state.events || [];
  const feed = currentFeed();
  if (app.lastSeq === null) {
    for (const e of events.slice(-40)) logEvent(feed, e);
    app.lastSeq = events.length ? events[events.length - 1].seq : 0;
    if (animate) syncBoard();
    return;
  }
  const fresh = events.filter((e) => e.seq > app.lastSeq);
  if (!fresh.length) {
    if (animate && !app.animating) syncBoard();
    return;
  }
  if (!animate || fresh[0].seq > app.lastSeq + 1) {
    // Trop d'événements manqués (onglet en veille…) : on se recale sans animation.
    for (const e of fresh) logEvent(feed, e);
    app.lastSeq = fresh[fresh.length - 1].seq;
    app.queue = [];
    if (animate && !app.animating) syncBoard();
    return;
  }
  app.queue.push(...fresh);
  app.lastSeq = fresh[fresh.length - 1].seq;
  if (!app.animating) runQueue();
}

async function runQueue() {
  app.animating = true;
  renderControls();
  while (app.queue.length) {
    const e = app.queue.shift();
    logEvent(app.feeds.game, e);
    try { await playEvent(e); } catch (err) { console.error(err); }
  }
  app.animating = false;
  syncBoard();
}

async function playEvent(e) {
  const fast = app.queue.length > 6; // rattrapage rapide si beaucoup de retard
  switch (e.type) {
    case 'start': {
      const seats = app.data.state.seats;
      app.board.setSeats(seats);
      app.board.setPawns(Object.fromEntries(seats.map((c) => [c, [-1, -1, -1, -1]])));
      app.endShown = false;
      if ($('#dlg-end').open) $('#dlg-end').close();
      app.view = { turn: e.color, dice: null, diceColor: null };
      renderCards();
      break;
    }
    case 'turn':
      app.view = { turn: e.color, dice: null, diceColor: null };
      app.board.setActive(e.color);
      app.board.setLegal(null, [], false);
      renderCards();
      if (!fast) await sleep(120);
      break;
    case 'roll':
      app.view.turn = e.color;
      sound.play('roll');
      await rollDie(e.color, e.value, fast ? 120 : 650);
      app.view.dice = e.value;
      app.view.diceColor = e.color;
      break;
    case 'move':
      app.board.setLegal(null, [], false);
      if (fast) { applyMoveInstant(e); } else { await app.board.animateMove(e); }
      renderCards();
      break;
    case 'pass':
      flashCard(e.color, e.reason === 'triple6' ? 'Trois 6 : tour perdu' : 'Aucun coup possible');
      if (!fast) await sleep(550);
      break;
    case 'bonus':
      if (e.reason !== 'six') flashCard(e.color, 'Rejoue !');
      break;
    case 'finish':
      flashCard(e.color, `Termine ${placeText(e.place)} !`);
      if (!fast) await sleep(400);
      break;
    case 'chat':
    case 'emoji':
      bubble(e.color, e.type === 'emoji' ? e.emoji : e.text, e.type === 'emoji');
      break;
    default:
      break;
  }
}

function applyMoveInstant(e) {
  app.board.pawns[e.color][e.pawn] = e.to;
  for (const v of e.captured || []) app.board.pawns[v.color][v.pawn] = -1;
  app.board.layout();
}

function describe(e) {
  const n = e.color ? nameOf(e.color) : '';
  switch (e.type) {
    case 'join': return e.spectator ? `${e.name} regarde la partie.` : `${e.name}${e.bot ? ' (bot)' : ''} a rejoint la partie.`;
    case 'leave':
      if (e.spectator) return `${e.name} ne regarde plus la partie.`;
      return app.data?.status === 'lobby' ? `${e.name} est parti.` : `${e.name} a quitté la partie, un bot prend sa place.`;
    case 'kick': return `${e.name} a été retiré du salon.`;
    case 'host': return `${e.name} est maintenant l'hôte.`;
    case 'start': return `La partie commence. ${n} joue en premier.`;
    case 'roll': return `${n} fait ${e.value}.`;
    case 'move': {
      let t = e.from === -1 ? `${n} sort un pion.` : e.to === FINISH ? `${n} amène un pion au centre.` : null;
      const caps = (e.captured || []).map((v) => `${n} capture un pion de ${nameOf(v.color)} !`);
      return [t, ...caps].filter(Boolean).join(' ') || null;
    }
    case 'pass': return e.reason === 'triple6' ? `${n} fait trois 6 et perd son tour.` : `${n} ne peut pas jouer.`;
    case 'bonus': return e.reason === 'six' ? null : `${n} rejoue.`;
    case 'finish': return `${n} termine ${placeText(e.place)} !`;
    case 'end': return 'Partie terminée.';
    case 'timeout': return `${n} a dépassé le temps : coup joué automatiquement.`;
    case 'away': return `${n} est absent, un bot joue pour lui.`;
    case 'back': return `${n} reprend la main.`;
    case 'chat': return null;
    case 'emoji': return null;
    default: return null;
  }
}

function logEvent(feed, e) {
  if (!feed) return;
  let li;
  if (e.type === 'chat' || e.type === 'emoji') {
    li = el('li', { class: `msg chat c-${e.color || 'none'}` },
      el('strong', { text: `${e.name} ` }), el('span', { text: e.type === 'emoji' ? e.emoji : e.text }));
  } else {
    const t = describe(e);
    if (!t) return;
    li = el('li', { class: `msg c-${e.color || 'none'}${e.type === 'move' && e.captured?.length ? ' capture' : ''}`, text: t });
  }
  feed.log.append(li);
  while (feed.log.children.length > 80) feed.log.firstChild.remove();
  feed.log.scrollTop = feed.log.scrollHeight;
}

// ---------------------------------------------------------------------------
//  Fil d'activité et discussion
// ---------------------------------------------------------------------------

function setupFeed(container, title) {
  container.replaceChildren($('#tpl-feed').content.cloneNode(true));
  $('.feed-title', container).textContent = title;
  const feed = { root: container, log: $('.log', container), away: $('.away-banner', container), spectator: $('.spectator-banner', container), watchers: $('.watchers', container) };
  const online = app.data?.mode === 'online';
  $('.chat', container).hidden = !online;
  const bar = $('.emoji-bar', container);
  for (const em of EMOJIS) {
    bar.append(el('button', { type: 'button', class: 'emoji-btn', text: em, 'aria-label': `Réagir ${em}`, onclick: () => post('chat', { code: app.code, emoji: em }, app.token).then(poll).catch((e) => toast(e.message)) }));
  }
  $('.chat-form', container).addEventListener('submit', (ev) => {
    ev.preventDefault();
    const input = $('input', ev.currentTarget);
    const text = input.value.trim();
    if (!text) return;
    input.value = '';
    post('chat', { code: app.code, text }, app.token).then(poll).catch((e) => toast(e.message));
  });
  $('[data-act="leave"]', container).addEventListener('click', confirmLeave);
  $('[data-act="back"]', container).addEventListener('click', () => act('back'));
  $('.feed-actions', container).hidden = title === 'Salon';
  return feed;
}

// ---------------------------------------------------------------------------
//  Salon
// ---------------------------------------------------------------------------

function renderLobby() {
  const d = app.data;
  if (!d || d.status !== 'lobby') return;
  const host = isHost();
  $('#lobby-code').textContent = d.code;
  const me = d.players.find((p) => p.isMe);
  const list = $('#lobby-seats');
  list.replaceChildren();
  for (const c of COLORS) {
    const p = playerOf(c);
    const row = el('div', { class: `seat seat-${c}${p ? '' : ' off'}` }, el('span', { class: 'swatch', text: COLOR_NAMES[c] }));
    if (p) {
      const tags = [];
      if (p.id === d.hostId) tags.push('hôte');
      if (p.isMe) tags.push('toi');
      if (p.isBot) tags.push(`bot ${LEVEL_NAMES[p.level] || ''}`.trim());
      if (!p.online) tags.push('hors ligne');
      row.append(el('div', { class: 'seat-detail' },
        el('span', { class: 'seat-avatar', text: AVATARS[p.avatar] || '❔' }),
        el('span', { class: 'seat-name' }, nameNodes(p)),
        el('span', { class: 'tags', text: tags.join(', ') })));
      if (p.isMe) {
        row.append(el('button', { type: 'button', class: 'btn small ghost', text: 'Regarder seulement', onclick: () => act('spectate') }));
      }
      if (host && !p.isMe) {
        row.append(el('button', { type: 'button', class: 'btn small ghost', text: 'Retirer', onclick: () => act('remove', { playerId: p.id }) }));
      }
    } else {
      const detail = el('div', { class: 'seat-detail' }, el('span', { class: 'muted', text: 'Place libre' }));
      row.append(detail);
      if (me) row.append(el('button', { type: 'button', class: 'btn small', text: 'Prendre', onclick: () => act('color', { color: c }) }));
      if (host) {
        const lvl = el('select', { 'aria-label': 'Niveau du bot' });
        for (const [v, t] of Object.entries(LEVEL_NAMES)) lvl.append(el('option', { value: v, text: `Bot ${t}`, selected: v === 'medium' }));
        row.append(lvl, el('button', { type: 'button', class: 'btn small', text: 'Ajouter', onclick: () => act('add_bot', { color: c, level: lvl.value }) }));
      }
    }
    list.append(row);
  }
  const watchers = d.players.filter((p) => p.spectator);
  const wl = $('#lobby-watchers');
  wl.hidden = !watchers.length;
  wl.replaceChildren(`👁 Spectateurs (${watchers.length}) : `, ...watchers.flatMap((p, i) => [i ? ', ' : '', ...nameNodes(p), p.isMe ? ' (toi)' : '']));
  const rulesBox = $('#lobby-settings');
  if (!rulesBox.contains(document.activeElement)) {
    settingsForm(rulesBox, d.settings, host, (s) => act('settings', { settings: s }));
  }
  const count = d.players.filter((p) => !p.spectator).length;
  const startBtn = $('#lobby-start');
  startBtn.hidden = !host;
  startBtn.disabled = count < 2 || app.busy;
  const hostName = d.players.find((p) => p.id === d.hostId)?.name || "l'hôte";
  $('#lobby-hint').textContent = host
    ? (count < 2 ? 'Invite un ami avec le code, ou ajoute un bot : il faut au moins 2 joueurs.' : 'Tout le monde est prêt ? Lance la partie.')
    : `En attente du lancement par ${hostName}.`;
}

$('#lobby-start').addEventListener('click', () => act('start'));
$('#lobby-leave').addEventListener('click', confirmLeave);
$('#btn-copy').addEventListener('click', async () => {
  const url = `${location.origin}${location.pathname}?code=${app.code}`;
  try { await navigator.clipboard.writeText(url); toast('Lien copié.', 'info'); } catch { toast(`Lien : ${url}`, 'info'); }
});

// ---------------------------------------------------------------------------
//  Partie : cartes des joueurs, dé, commandes
// ---------------------------------------------------------------------------

function setupGame(d, fromLobby) {
  app.feeds.game = setupFeed($('#game-feed'), d.mode === 'local' ? 'Partie sur cet écran' : `Partie ${d.code}`);
  app.board = new Board($('#board'), (color, i) => onPawn(color, i));
  app.board.setSeats(d.state.seats);
  app.cards = {};
  for (const c of COLORS) app.cards[c] = buildCard(c);
  if (fromLobby && app.lastSeq !== null) {
    // Les événements « start » et suivants vont rejouer la partie depuis le début.
    app.board.setPawns(Object.fromEntries(d.state.seats.map((c) => [c, [-1, -1, -1, -1]])));
  } else {
    app.lastSeq = null; // premier affichage : on se cale directement sur l'état serveur
  }
  show('screen-game');
}

function buildCard(color) {
  const slot = $(`[data-slot="${color}"]`);
  slot.replaceChildren();
  const avatar = el('div', { class: 'avatar' });
  const name = el('div', { class: 'p-name' });
  const tags = el('div', { class: 'p-tags' });
  const dots = el('div', { class: 'p-dots', 'aria-hidden': 'true' }, [0, 1, 2, 3].map(() => el('span')));
  const die = el('button', { type: 'button', class: 'die', 'aria-label': 'Lancer le dé', 'data-v': '0' }, Array.from({ length: 9 }, () => el('i')));
  const rollBtn = el('button', { type: 'button', class: 'btn primary roll-btn', text: 'Lancer le dé' });
  const note = el('div', { class: 'p-note', 'aria-live': 'polite' });
  const timer = el('div', { class: 'p-timer', 'aria-hidden': 'true' }, el('span'));
  const bubbleEl = el('div', { class: 'bubble', 'aria-live': 'polite' });
  const card = el('div', { class: `card card-${color}` },
    el('div', { class: 'p-head' }, avatar, el('div', { class: 'p-who' }, name, tags)),
    dots, el('div', { class: 'p-play' }, die, rollBtn), note, timer, bubbleEl);
  die.addEventListener('click', () => { if (canRoll()) act('roll'); });
  rollBtn.addEventListener('click', () => { if (canRoll()) act('roll'); });
  slot.append(card);
  return { card, avatar, name, tags, dots, die, rollBtn, note, timer, bubble: bubbleEl, flashT: 0, bubbleT: 0 };
}

function myTurn() {
  const d = app.data;
  if (!d || d.status !== 'playing') return false;
  const p = playerOf(d.state.turn);
  return !!(p && p.isMe && !d.state.away?.[d.state.turn]);
}
function canRoll() { return !app.animating && !app.busy && myTurn() && app.data.state.step === 'roll'; }

function renderCards() {
  const d = app.data;
  if (!d || !app.cards.red) return;
  const s = d.state;
  const turn = app.view.turn ?? s.turn;
  for (const c of COLORS) {
    const ui = app.cards[c];
    const p = playerOf(c);
    const inGame = s.seats.includes(c) && p;
    ui.card.parentElement.classList.toggle('vacant', !inGame);
    if (!inGame) { ui.card.hidden = true; continue; }
    ui.card.hidden = false;
    ui.avatar.textContent = AVATARS[p.avatar] || '❔';
    ui.name.replaceChildren(...nameNodes(p));
    const tags = [];
    if (p.isMe && d.mode === 'online') tags.push('toi');
    if (p.isBot) tags.push(`bot ${LEVEL_NAMES[p.level] || ''}`.trim());
    if (s.away?.[c] && !p.isBot) tags.push('absent');
    else if (!p.online) tags.push('hors ligne');
    const place = (s.ranking || []).indexOf(c);
    if (place >= 0) tags.push(placeText(place + 1));
    ui.tags.textContent = tags.join(', ');
    const pawns = app.board?.pawns[c] || s.pawns[c] || [];
    const home = pawns.filter((x) => x === FINISH).length;
    [...ui.dots.children].forEach((dot, i) => dot.classList.toggle('on', i < home));
    ui.dots.setAttribute('title', `${home} pion(s) arrivé(s) sur 4`);
    const active = d.status === 'playing' && c === turn;
    ui.card.classList.toggle('active', active);
    ui.card.classList.toggle('done', place >= 0);
    const showDie = active || (app.view.diceColor === c && app.view.dice);
    ui.die.hidden = !showDie;
    if (showDie && !ui.die.classList.contains('rolling')) {
      ui.die.dataset.v = String(app.view.diceColor === c && app.view.dice ? app.view.dice : 0);
    }
  }
  renderControls();
}

function renderControls() {
  const d = app.data;
  if (!d || !app.cards.red || app.screen !== 'screen-game') return;
  const s = d.state;
  const mine = myTurn();
  const ready = !app.animating && !app.busy;
  for (const c of COLORS) {
    const ui = app.cards[c];
    const isTurn = c === s.turn && d.status === 'playing';
    const rollable = isTurn && ready && mine && s.step === 'roll';
    ui.rollBtn.hidden = !rollable;
    ui.die.disabled = !rollable;
    ui.die.classList.toggle('ready', rollable);
    ui.card.classList.toggle('mine', isTurn && mine);
  }
  const legal = d.status === 'playing' && s.step === 'move' && !app.animating ? s.legal : [];
  app.board.setLegal(s.turn, legal, ready && mine);

  // Spectateurs.
  if (app.feeds.game) {
    const mine = d.players.filter((p) => p.isMe);
    app.feeds.game.spectator.hidden = !(mine.length && mine.every((p) => p.spectator));
    const n = d.players.filter((p) => p.spectator).length;
    app.feeds.game.watchers.hidden = !n;
    app.feeds.game.watchers.textContent = `👁 ${n} spectateur${n > 1 ? 's' : ''}`;
  }

  // Bannière « absent ».
  const awayMine = d.status === 'playing' && d.players.some((p) => p.isMe && s.away?.[p.color]);
  if (app.feeds.game) app.feeds.game.away.hidden = !awayMine;

  // Indication à l'écran pour le joueur local dont c'est le tour.
  if (ready && mine && d.mode === 'local') {
    const p = playerOf(s.turn);
    const n = app.cards[s.turn].note;
    if (!n.dataset.flash) n.textContent = s.step === 'roll' ? `À toi, ${p.name}` : 'Choisis un pion';
  } else if (ready && mine) {
    const n = app.cards[s.turn].note;
    if (!n.dataset.flash) n.textContent = s.step === 'roll' ? 'À toi de jouer' : 'Choisis un pion';
  }
  for (const c of COLORS) {
    const n = app.cards[c].note;
    if (!n.dataset.flash && !(ready && mine && c === s.turn)) n.textContent = '';
  }

  // Coup automatique quand le choix est sans importance.
  if (ready && mine && s.step === 'move' && prefs.autoMove && legal.length) {
    const spots = new Set(legal.map((i) => s.pawns[s.turn][i]));
    if (spots.size === 1 && app.autoMoveFor !== d.version) {
      const pawn = legal[0];
      const v = d.version;
      app.autoMoveFor = v;
      setTimeout(() => { if (app.data?.version === v && !app.busy && !app.animating) act('move', { pawn }); }, 450);
    }
  }
}

function onPawn(color, i) {
  const s = app.data?.state;
  if (!s || !myTurn() || app.animating || app.busy || s.step !== 'move' || color !== s.turn || !s.legal.includes(i)) return;
  act('move', { pawn: i });
}

async function rollDie(color, value, ms) {
  const ui = app.cards[color];
  if (!ui) return;
  ui.die.hidden = false;
  ui.die.classList.add('rolling');
  const end = performance.now() + ms;
  while (performance.now() < end) {
    ui.die.dataset.v = String(1 + Math.floor(Math.random() * 6));
    await sleep(70);
  }
  ui.die.classList.remove('rolling');
  ui.die.dataset.v = String(value);
}

function flashCard(color, text) {
  const ui = app.cards[color];
  if (!ui) return;
  ui.note.textContent = text;
  ui.note.dataset.flash = '1';
  clearTimeout(ui.flashT);
  ui.flashT = setTimeout(() => { delete ui.note.dataset.flash; ui.note.textContent = ''; renderControls(); }, 1800);
}

function bubble(color, text, big) {
  const ui = app.cards[color];
  if (!ui) return;
  ui.bubble.textContent = text;
  ui.bubble.classList.toggle('big', !!big);
  ui.bubble.classList.add('show');
  clearTimeout(ui.bubbleT);
  ui.bubbleT = setTimeout(() => ui.bubble.classList.remove('show'), 3500);
}

/** Recale l'affichage sur l'état serveur une fois les animations terminées. */
function syncBoard() {
  const d = app.data;
  if (!d || !app.board || d.status === 'lobby') return;
  app.board.setSeats(d.state.seats);
  app.board.setPawns(d.state.pawns);
  app.board.setActive(d.status === 'playing' ? d.state.turn : null);
  const s = d.state;
  app.view = { turn: s.turn, dice: s.dice, diceColor: s.dice ? s.turn : null };
  if (s.step === 'roll' && !app.queue.length) {
    // Bonus : on garde la dernière valeur visible jusqu'au prochain lancer.
    app.view.dice = s.dice;
  }
  renderCards();
  if (d.status === 'finished' && !app.endShown) {
    app.endShown = true;
    setTimeout(showEnd, 700);
  }
}

// Minuteur de tour.
function tickTimer() {
  requestAnimationFrame(tickTimer);
  const d = app.data;
  if (!d || app.screen !== 'screen-game' || !app.cards.red) return;
  const s = d.state;
  const limit = s.settings?.turnTimeout || 0;
  for (const c of COLORS) {
    const ui = app.cards[c];
    const p = playerOf(c);
    const on = limit > 0 && d.status === 'playing' && c === s.turn && p && !p.isBot && !s.away?.[c] && p.online && !app.animating;
    ui.timer.hidden = !on;
    if (!on) continue;
    const now = Date.now() / 1000 + app.clockOffset;
    const left = Math.max(0, s.stepAt + limit - now);
    const bar = ui.timer.firstChild;
    bar.style.transform = `scaleX(${Math.min(1, left / limit)})`;
    ui.timer.classList.toggle('low', left < 8);
  }
}
requestAnimationFrame(tickTimer);

// Clavier.
document.addEventListener('keydown', (e) => {
  if (app.screen !== 'screen-game' || e.target.closest('input, select, textarea, dialog[open]')) return;
  if ((e.key === ' ' || e.key === 'Enter') && canRoll()) {
    if (e.target.closest('button') && e.key === 'Enter') return;
    e.preventDefault();
    act('roll');
  } else if (/^[1-4]$/.test(e.key)) {
    const s = app.data?.state;
    if (s) onPawn(s.turn, Number(e.key) - 1);
  }
});

// ---------------------------------------------------------------------------
//  Fin de partie, départ
// ---------------------------------------------------------------------------

function showEnd() {
  const d = app.data;
  if (!d || d.status !== 'finished') return;
  const s = d.state;
  const podium = $('#end-podium');
  podium.replaceChildren();
  s.ranking.forEach((c, i) => {
    const p = playerOf(c);
    podium.append(el('li', { class: `place place-${i + 1} c-${c}` },
      el('span', { class: 'rank', text: placeText(i + 1) }),
      el('span', { class: 'seat-avatar', text: AVATARS[p?.avatar] || '❔' }),
      el('span', { class: 'seat-name', text: p?.name || COLOR_NAMES[c] })));
  });
  const table = $('#end-stats');
  table.replaceChildren();
  const head = el('tr', {}, el('th', { scope: 'col', text: 'Joueur' }), ['Lancers', '6 obtenus', 'Captures', 'Pions perdus', 'Cases parcourues'].map((t) => el('th', { scope: 'col', text: t })));
  table.append(el('thead', {}, head));
  const body = el('tbody');
  for (const c of s.ranking) {
    const st = s.stats[c];
    body.append(el('tr', {}, el('th', { scope: 'row', class: `c-${c}`, text: nameOf(c) }),
      [st.rolls, st.sixes, st.captures, st.captured, st.steps].map((v) => el('td', { text: String(v) }))));
  }
  table.append(body);
  const minutes = Math.max(1, Math.round(((s.finishedAt || 0) - (s.startedAt || 0)) / 60));
  table.append(el('caption', { text: `Durée : ${minutes} min` }));
  const host = isHost();
  const rematch = $('#end-rematch');
  rematch.disabled = !host;
  rematch.textContent = host ? 'Rejouer' : "L'hôte peut relancer";
  $('#dlg-end').showModal();
  if (s.ranking[0] && playerOf(s.ranking[0])?.isMe) sound.play('finish');
}

$('#end-rematch').addEventListener('click', () => { $('#dlg-end').close(); act('rematch'); });
$('#end-board').addEventListener('click', () => $('#dlg-end').close());
$('#end-home').addEventListener('click', async () => {
  $('#dlg-end').close();
  await leaveNow();
});

function confirmLeave() {
  const d = app.data;
  const spectator = d && d.players.filter((p) => p.isMe).every((p) => p.spectator);
  const text = spectator ? 'Tu vas arrêter de regarder cette partie.' : !d || d.status === 'lobby'
    ? 'Tu vas quitter le salon.'
    : d.status === 'playing'
      ? (d.mode === 'local' ? 'La partie en cours sera perdue.' : 'Un bot prendra ta place pour que les autres puissent finir.')
      : 'Tu vas revenir à l\'accueil.';
  $('#confirm-text').textContent = text;
  $('#dlg-confirm').showModal();
}
$('#confirm-no').addEventListener('click', () => $('#dlg-confirm').close());
$('#confirm-yes').addEventListener('click', async () => { $('#dlg-confirm').close(); await leaveNow(); });

async function leaveNow() {
  const { code, token } = app;
  stopPolling();
  app.code = null;
  try { if (code) await post('leave', { code }, token); } catch { /* déjà parti */ }
  exitToHome();
}

// ---------------------------------------------------------------------------
//  Barre du haut : aide, son, thème
// ---------------------------------------------------------------------------

function applyTheme(t) {
  document.documentElement.dataset.theme = t;
  try { localStorage.setItem('ludo.theme', t); } catch { /* ignoré */ }
}
applyTheme(localStorage.getItem('ludo.theme') || 'ndop');
$('#btn-theme').addEventListener('click', () => applyTheme(document.documentElement.dataset.theme === 'ndop' ? 'jour' : 'ndop'));

function renderThemeBtn() {
  const day = document.documentElement.dataset.theme === 'jour';
  $('#btn-theme').textContent = day ? '🌙' : '☀️';
  $('#btn-theme').setAttribute('aria-label', day ? 'Passer au thème sombre' : 'Passer au thème clair');
}
renderThemeBtn();
$('#btn-theme').addEventListener('click', renderThemeBtn);

function renderSound() {
  $('#btn-sound').textContent = sound.muted ? '🔇' : '🔊';
  $('#btn-sound').setAttribute('aria-label', sound.muted ? 'Activer le son' : 'Couper le son');
}
renderSound();
$('#btn-sound').addEventListener('click', () => { sound.toggle(); renderSound(); });

$('#btn-help').addEventListener('click', () => { $('#opt-automove').checked = prefs.autoMove; $('#dlg-help').showModal(); });
$('#opt-automove').addEventListener('change', (e) => { prefs.autoMove = e.target.checked; });
$('#brand').addEventListener('click', () => { if (app.code) confirmLeave(); else renderHome(); });

// ---------------------------------------------------------------------------
//  Compte et classement
// ---------------------------------------------------------------------------

let accMode = 'login';

function setAccMode(mode) {
  accMode = mode;
  $('#tab-login').setAttribute('aria-selected', String(mode === 'login'));
  $('#tab-register').setAttribute('aria-selected', String(mode === 'register'));
  $('#acc-submit').textContent = mode === 'login' ? 'Se connecter' : 'Créer mon compte';
  $('#acc-pass').autocomplete = mode === 'login' ? 'current-password' : 'new-password';
  $('#acc-hint').textContent = mode === 'register' ? 'Au moins 8 caractères. Ton avatar actuel sera celui du compte.' : '';
  $('#acc-error').textContent = '';
}
$('#tab-login').addEventListener('click', () => setAccMode('login'));
$('#tab-register').addEventListener('click', () => setAccMode('register'));
document.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => b.closest('dialog').close()));

async function openAccount() {
  const dlg = $('#dlg-account');
  const acc = account.get();
  $('#account-guest').hidden = !!acc;
  $('#account-profile').hidden = !acc;
  if (!acc) {
    setAccMode('login');
    $('#acc-name').value = $('#name').value.trim();
    $('#acc-pass').value = '';
    dlg.showModal();
    return;
  }
  $('#prof-avatar').textContent = AVATARS[acc.avatar] || '👤';
  $('#prof-name').textContent = acc.name;
  $('#prof-stats').replaceChildren(el('p', { class: 'hint', text: 'Chargement…' }));
  $('#prof-recent').replaceChildren();
  dlg.showModal();
  try {
    const r = await getJson('me');
    const a = r.all;
    const rk = r.ranked;
    const pct = (w, g) => (g ? `${Math.round((100 * w) / g)} %` : '—');
    const tiles = [
      [a.games, 'parties jouées'],
      [a.wins, 'victoires'],
      [pct(a.wins, a.games), 'de victoires'],
      [a.avgPlace ?? '—', 'place moyenne'],
      [a.captures, 'pions capturés'],
      [`${rk.wins} / ${rk.games}`, 'victoires entre humains'],
    ];
    $('#prof-stats').replaceChildren(...tiles.map(([v, l]) => el('div', { class: 'stat' }, el('strong', { text: String(v) }), el('span', { text: l }))));
    if (!r.recent.length) {
      $('#prof-recent').append(el('li', { class: 'hint', text: 'Aucune partie terminée pour l\'instant.' }));
    }
    for (const g of r.recent) {
      const when = new Date(g.at * 1000).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
      const what = g.abandoned ? 'abandon' : `${placeText(g.place)} sur ${g.players}`;
      const kind = g.humans >= 2 ? 'entre humains' : 'contre des bots';
      $('#prof-recent').append(el('li', { class: g.place === 1 && !g.abandoned ? 'win' : '' },
        el('strong', { text: what }), ` · ${kind} · ${g.captures} capture(s) · ${when}`));
    }
  } catch (e) {
    if (e.status === 401) {
      account.clear();
      dlg.close();
      renderAccountLine();
      toast('Ta session a expiré : reconnecte-toi.');
      return;
    }
    $('#prof-stats').replaceChildren(el('p', { class: 'form-error', text: e.message }));
  }
}

$('#account-form').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const name = $('#acc-name').value.trim();
  const password = $('#acc-pass').value;
  const [n, err] = validName(name);
  if (err) { $('#acc-error').textContent = err; return; }
  if (accMode === 'register' && password.length < 8) { $('#acc-error').textContent = 'Le mot de passe doit faire au moins 8 caractères.'; return; }
  const btn = $('#acc-submit');
  btn.disabled = true;
  try {
    const r = await post(accMode, { name: n, password, avatar: profile.avatar });
    account.set(r.token, r.account);
    profile.name = r.account.name;
    profile.avatar = r.account.avatar;
    saveProfile(profile);
    $('#acc-pass').value = '';
    if (app.screen === 'screen-home') renderHome();
    else renderAccountLine();
    toast(accMode === 'login' ? `Bienvenue, ${r.account.name} !` : 'Compte créé.', 'info');
    openAccount();
  } catch (e) {
    $('#acc-error').textContent = e.message;
  } finally {
    btn.disabled = false;
  }
});

$('#acc-logout').addEventListener('click', async () => {
  try { await post('logout'); } catch { /* déjà déconnecté */ }
  account.clear();
  $('#dlg-account').close();
  if (app.screen === 'screen-home') renderHome();
  else renderAccountLine();
  toast('Tu es déconnecté.', 'info');
});

async function openBoard() {
  const dlg = $('#dlg-board');
  if (!dlg.open) dlg.showModal();
  const table = $('#board-table');
  table.replaceChildren();
  try {
    const r = await getJson('leaderboard', { scope: $('#board-all').checked ? 'all' : 'ranked' });
    $('#board-empty').hidden = r.rows.length > 0;
    table.hidden = !r.rows.length;
    if (!r.rows.length) return;
    const me = account.get()?.name;
    table.append(el('thead', {}, el('tr', {}, ['', 'Joueur', 'Victoires', 'Parties', '% victoires', 'Place moy.', 'Captures'].map((t) => el('th', { scope: 'col', text: t })))));
    const body = el('tbody');
    r.rows.forEach((row, i) => {
      body.append(el('tr', { class: row.name === me ? 'me' : '' },
        el('td', { class: 'rank', text: String(i + 1) }),
        el('th', { scope: 'row' }, el('span', { class: 'lb-avatar', text: AVATARS[row.avatar] || '❔' }), ` ${row.name}`),
        ...[row.wins, row.games, `${Math.round((100 * row.wins) / row.games)} %`, row.avgPlace.toFixed(2), row.captures].map((v) => el('td', { text: String(v) }))));
    });
    table.append(body);
  } catch (e) {
    $('#board-empty').hidden = false;
    $('#board-empty').textContent = e.message;
  }
}
$('#btn-board').addEventListener('click', openBoard);
$('#board-all').addEventListener('change', openBoard);
$('#btn-account').addEventListener('click', openAccount);

// ---------------------------------------------------------------------------
//  Démarrage
// ---------------------------------------------------------------------------

renderAccountLine();

(function boot() {
  const params = new URLSearchParams(location.search);
  const code = (params.get('code') || '').toUpperCase();
  const saved = session.get();
  if (saved && (!code || saved.code === code)) {
    enterGame(saved.code, saved.token);
    show('screen-home'); // remplacé dès la première réponse
    $('#screen-home').hidden = true;
    return;
  }
  renderHome(/^[A-HJ-NP-Z2-9]{5}$/.test(code) ? code : '');
  if (code) $('#name').value ? $('#btn-join').focus() : $('#name').focus();
})();
