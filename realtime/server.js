// Serveur temps réel du Ludo (version déployée).
//
// Rôle : 1) garder une connexion WebSocket ouverte avec chaque navigateur et
// le prévenir dès que sa partie change (PHP appelle POST /notify après chaque
// modification) ; 2) servir d'horloge : toutes les 400 ms, il demande à PHP de
// faire avancer les parties suivies (bots, minuteur), même sans interrogation.
//
// Il ne transporte aucun secret ni état de jeu : le navigateur relit l'état
// complet par l'API PHP habituelle, qui reste seule à décider des règles.

'use strict';

const http = require('node:http');
const { WebSocketServer } = require('ws');

const PORT = Number(process.env.WS_PORT || 8090);
const PHP = process.env.PHP_INTERNAL_URL || 'http://127.0.0.1:8081/api.php';
const SECRET = process.env.LUDO_INTERNAL_SECRET || '';
const MAX_CLIENTS = 500;
const MAX_PER_ROOM = 24;
const TICK_MS = 400;

if (SECRET.length < 32) {
  console.error('[ws] LUDO_INTERNAL_SECRET manquant ou trop court (32 caractères minimum).');
  process.exit(1);
}

/** code de partie -> ensemble de connexions */
const rooms = new Map();
const ticking = new Set();
let clients = 0;

const log = (...a) => console.log(new Date().toISOString(), '[ws]', ...a);

function safeEqual(a, b) {
  if (typeof a !== 'string' || a.length !== b.length) return false;
  let diff = 0;
  for (let i = 0; i < a.length; i++) diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
  return diff === 0;
}

function broadcast(code, version) {
  const room = rooms.get(code);
  if (!room) return;
  const msg = JSON.stringify({ t: 'v', v: version });
  for (const ws of room) if (ws.readyState === 1) ws.send(msg);
}

// --- Interface interne (appelée par PHP, jamais exposée par nginx) -----------------
const server = http.createServer((req, res) => {
  if (req.method === 'GET' && req.url === '/health') {
    res.writeHead(200, { 'Content-Type': 'text/plain' });
    res.end(`ok ${clients} clients, ${rooms.size} parties`);
    return;
  }
  if (req.method === 'POST' && req.url === '/notify') {
    if (!safeEqual(req.headers['x-ludo-internal'], SECRET)) {
      res.writeHead(403).end();
      return;
    }
    let body = '';
    req.on('data', (c) => { body += c; if (body.length > 1024) req.destroy(); });
    req.on('end', () => {
      try {
        const { code, version } = JSON.parse(body);
        if (/^[A-HJ-NP-Z2-9]{5}$/.test(code) && Number.isInteger(version)) broadcast(code, version);
      } catch { /* corps invalide : ignoré */ }
      res.writeHead(204).end();
    });
    return;
  }
  res.writeHead(404).end();
});

// --- WebSocket public : /ws?code=XXXXX&token=... ---------------------------------
const wss = new WebSocketServer({ noServer: true, maxPayload: 256 });

function reject(socket, status, text) {
  socket.write(`HTTP/1.1 ${status} ${text}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n`);
  socket.destroy();
}

server.on('upgrade', async (req, socket, head) => {
  let url;
  try { url = new URL(req.url, 'http://localhost'); } catch { return reject(socket, 400, 'Bad Request'); }
  const code = url.searchParams.get('code') || '';
  const token = url.searchParams.get('token') || '';
  if (url.pathname !== '/ws' || !/^[A-HJ-NP-Z2-9]{5}$/.test(code) || !/^[a-f0-9]{64}$/.test(token)) {
    return reject(socket, 400, 'Bad Request');
  }
  if (clients >= MAX_CLIENTS || (rooms.get(code)?.size || 0) >= MAX_PER_ROOM) {
    return reject(socket, 503, 'Service Unavailable');
  }
  // Le jeton doit donner accès à cette partie : on demande à PHP.
  try {
    const r = await fetch(`${PHP}?action=state&code=${code}&since=0`, { headers: { 'X-Ludo-Token': token } });
    if (r.status !== 200) return reject(socket, 403, 'Forbidden');
  } catch {
    return reject(socket, 502, 'Bad Gateway');
  }
  wss.handleUpgrade(req, socket, head, (ws) => {
    clients++;
    ws.isAlive = true;
    if (!rooms.has(code)) rooms.set(code, new Set());
    rooms.get(code).add(ws);
    ws.on('pong', () => { ws.isAlive = true; });
    ws.on('message', (data) => {
      ws.isAlive = true;
      if (String(data) === 'ping') ws.send('{"t":"pong"}');
    });
    ws.on('close', () => {
      clients--;
      const room = rooms.get(code);
      if (room) {
        room.delete(ws);
        if (room.size === 0) rooms.delete(code);
      }
    });
    ws.send('{"t":"hello"}');
  });
});

// Connexions mortes (réseau coupé sans fermeture propre).
setInterval(() => {
  for (const room of rooms.values()) {
    for (const ws of room) {
      if (!ws.isAlive) { ws.terminate(); continue; }
      ws.isAlive = false;
      ws.ping();
    }
  }
}, 30000);

// Horloge des parties suivies.
setInterval(() => {
  for (const code of rooms.keys()) {
    if (ticking.has(code)) continue;
    ticking.add(code);
    fetch(`${PHP}?action=internal_tick&code=${code}`, { method: 'POST', headers: { 'X-Ludo-Internal': SECRET, 'Content-Type': 'application/json' }, body: '{}' })
      .catch(() => { /* PHP momentanément indisponible */ })
      .finally(() => ticking.delete(code));
  }
}, TICK_MS);

// Ménage des vieilles parties toutes les 10 minutes.
setInterval(() => {
  fetch(`${PHP}?action=internal_cleanup`, { method: 'POST', headers: { 'X-Ludo-Internal': SECRET, 'Content-Type': 'application/json' }, body: '{}' }).catch(() => {});
}, 600000);

server.listen(PORT, '127.0.0.1', () => log(`à l'écoute sur 127.0.0.1:${PORT}, PHP interne : ${PHP}`));
