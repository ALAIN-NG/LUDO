// Accès à l'API PHP. Le jeton de joueur part dans un en-tête dédié (pas de cookie).

const SESSION_KEY = 'ludo.session';

export const session = {
  get() {
    try { return JSON.parse(localStorage.getItem(SESSION_KEY)) || null; } catch { return null; }
  },
  set(code, token) {
    try { localStorage.setItem(SESSION_KEY, JSON.stringify({ code, token })); } catch { /* stockage indisponible */ }
  },
  clear() {
    try { localStorage.removeItem(SESSION_KEY); } catch { /* idem */ }
  },
};

const ACCOUNT_KEY = 'ludo.account';

/** Compte connecté (facultatif) : { token, name, avatar }. */
export const account = {
  get() {
    try { return JSON.parse(localStorage.getItem(ACCOUNT_KEY)) || null; } catch { return null; }
  },
  set(token, acc) {
    try { localStorage.setItem(ACCOUNT_KEY, JSON.stringify({ token, name: acc.name, avatar: acc.avatar })); } catch { /* ignoré */ }
  },
  update(fields) {
    const a = account.get();
    if (a) account.set(a.token, { ...a, ...fields });
  },
  clear() {
    try { localStorage.removeItem(ACCOUNT_KEY); } catch { /* ignoré */ }
  },
};

export class ApiError extends Error {
  constructor(message, status) { super(message); this.status = status; }
}

async function call(url, options) {
  let res;
  try {
    res = await fetch(url, options);
  } catch {
    throw new ApiError('Serveur injoignable. Vérifiez votre connexion.', 0);
  }
  let data;
  try { data = await res.json(); } catch { throw new ApiError(`Réponse inattendue du serveur (${res.status}).`, res.status); }
  if (!data.ok) throw new ApiError(data.error || 'Erreur inconnue.', res.status);
  return data;
}

export function post(action, body = {}, token = null) {
  const headers = { 'Content-Type': 'application/json' };
  if (token) headers['X-Ludo-Token'] = token;
  const acc = account.get();
  if (acc?.token) headers['X-Ludo-Account'] = acc.token;
  return call(`api.php?action=${encodeURIComponent(action)}`, { method: 'POST', headers, body: JSON.stringify(body) });
}

export function getState(code, token, since) {
  const q = new URLSearchParams({ action: 'state', code, since: String(since) });
  return call(`api.php?${q}`, { headers: { 'X-Ludo-Token': token }, cache: 'no-store' });
}

export function getJson(action, params = {}) {
  const q = new URLSearchParams({ action, ...params });
  const headers = {};
  const acc = account.get();
  if (acc?.token) headers['X-Ludo-Account'] = acc.token;
  return call(`api.php?${q}`, { headers, cache: 'no-store' });
}
