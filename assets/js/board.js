// Plateau : dessin SVG (grille 15 × 15) + calque de pions HTML animés.

import { COLORS, COLOR_NAMES, TRACK, HOME, YARD, SAFE, START, FINISH, absCell, pawnPoint } from './data.js';
import { sound } from './sound.js';

const N = 15;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const reduced = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

function star(cx, cy, r) {
  const pts = [];
  for (let i = 0; i < 10; i++) {
    const a = -Math.PI / 2 + (i * Math.PI) / 5;
    const rr = i % 2 ? r * 0.45 : r;
    pts.push(`${(cx + rr * Math.cos(a)).toFixed(3)},${(cy + rr * Math.sin(a)).toFixed(3)}`);
  }
  return `<polygon class="star" points="${pts.join(' ')}"/>`;
}

function boardSvg() {
  let s = `<svg viewBox="0 0 ${N} ${N}" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">`;
  s += `<rect class="board-bg" x="0" y="0" width="${N}" height="${N}" rx="0.35"/>`;

  // Maisons.
  for (const c of COLORS) {
    const [x, y] = YARD[c];
    s += `<rect class="yard fill-${c}" data-yard="${c}" x="${x}" y="${y}" width="6" height="6" rx="0.3"/>`;
    s += `<rect class="yard-inner" x="${x + 0.9}" y="${y + 0.9}" width="4.2" height="4.2" rx="0.5"/>`;
    for (const [dx, dy] of [[2, 2], [4, 2], [2, 4], [4, 4]]) {
      s += `<circle class="spot stroke-${c}" cx="${x + dx}" cy="${y + dy}" r="0.6"/>`;
    }
  }

  // Circuit.
  TRACK.forEach(([cx, cy], i) => {
    const startOf = COLORS.find((c) => START[c] === i);
    s += `<rect class="cell${startOf ? ` fill-${startOf}` : ''}" x="${cx}" y="${cy}" width="1" height="1"/>`;
    if (SAFE.includes(i)) s += star(cx + 0.5, cy + 0.5, 0.36);
  });
  // Couloirs d'arrivée.
  for (const c of COLORS) {
    for (const [cx, cy] of HOME[c]) s += `<rect class="cell fill-${c}" x="${cx}" y="${cy}" width="1" height="1"/>`;
  }
  // Flèches d'entrée dans les couloirs.
  const arrows = { red: [0.5, 7.5, 0], yellow: [7.5, 0.5, 90], blue: [14.5, 7.5, 180], green: [7.5, 14.5, 270] };
  for (const c of COLORS) {
    const [x, y, rot] = arrows[c];
    s += `<path class="arrow fill-${c}" transform="translate(${x} ${y}) rotate(${rot})" d="M-0.28,-0.22 L0.22,0 L-0.28,0.22 Z"/>`;
  }
  // Centre.
  s += `<polygon class="fill-red" points="6,6 6,9 7.5,7.5"/>`;
  s += `<polygon class="fill-yellow" points="6,6 9,6 7.5,7.5"/>`;
  s += `<polygon class="fill-blue" points="9,6 9,9 7.5,7.5"/>`;
  s += `<polygon class="fill-green" points="6,9 9,9 7.5,7.5"/>`;
  s += `<rect class="center-frame" x="6" y="6" width="3" height="3"/>`;
  s += '</svg>';
  return s;
}

export class Board {
  constructor(root, onPawnClick) {
    this.root = root;
    this.onPawnClick = onPawnClick;
    this.pawns = {};
    this.seats = [];
    this.els = {};
    root.innerHTML = `${boardSvg()}<div class="pawn-layer"></div>`;
    const layer = root.querySelector('.pawn-layer');
    for (const c of COLORS) {
      this.els[c] = [0, 1, 2, 3].map((i) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = `pawn pawn-${c}`;
        b.dataset.color = c;
        b.dataset.index = String(i);
        b.setAttribute('aria-label', `Pion ${COLOR_NAMES[c].toLowerCase()} ${i + 1}`);
        b.tabIndex = -1;
        b.hidden = true;
        b.addEventListener('click', () => {
          if (b.classList.contains('legal')) this.onPawnClick(c, i);
        });
        layer.appendChild(b);
        return b;
      });
    }
  }

  setSeats(seats) {
    this.seats = seats;
    for (const c of COLORS) this.els[c].forEach((b) => { b.hidden = !seats.includes(c); });
    this.root.querySelectorAll('[data-yard]').forEach((r) => r.classList.toggle('empty', !seats.includes(r.dataset.yard)));
  }

  setPawns(pawns) {
    this.pawns = JSON.parse(JSON.stringify(pawns));
    this.layout();
  }

  setActive(color) {
    this.root.querySelectorAll('[data-yard]').forEach((r) => r.classList.toggle('active', r.dataset.yard === color));
  }

  /** Met en évidence les pions jouables ; `clickable` = c'est à moi de jouer. */
  setLegal(color, legal, clickable) {
    for (const c of COLORS) {
      this.els[c].forEach((b, i) => {
        const on = c === color && legal.includes(i);
        b.classList.toggle('legal', on && clickable);
        b.classList.toggle('hint', on && !clickable);
        b.tabIndex = on && clickable ? 0 : -1;
      });
    }
  }

  layout() {
    const groups = new Map();
    for (const c of this.seats) {
      (this.pawns[c] || []).forEach((p, i) => {
        let key;
        if (p === -1 || p === FINISH) key = `${c}:${p}:${i}`;
        else if (p <= 50) key = `t${absCell(c, p)}`;
        else key = `h${c}${p}`;
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push([c, i, p]);
      });
    }
    for (const list of groups.values()) {
      const n = list.length;
      list.forEach(([c, i, p], k) => {
        let [x, y] = pawnPoint(c, p, i);
        let scale = p === FINISH ? 0.55 : 1;
        if (n > 1) {
          const a = (k / n) * Math.PI * 2 - Math.PI * 0.75;
          x += Math.cos(a) * 0.22;
          y += Math.sin(a) * 0.22;
          scale = 0.7;
        }
        const b = this.els[c][i];
        b.style.left = `${(x / N) * 100}%`;
        b.style.top = `${(y / N) * 100}%`;
        b.style.setProperty('--s', String(scale));
        b.classList.toggle('arrived', p === FINISH);
      });
    }
  }

  /** Anime un déplacement case par case, puis les captures. */
  async animateMove(ev) {
    const { color, pawn, from, to, captured } = ev;
    const stepMs = reduced() ? 30 : 270;
    const path = from === -1 ? [0] : Array.from({ length: to - from }, (_, k) => from + k + 1);
    const el = this.els[color][pawn];
    el.classList.add('moving');
    for (const p of path) {
      this.pawns[color][pawn] = p;
      this.layout();
      sound.play('step');
      await sleep(stepMs);
    }
    el.classList.remove('moving');
    if (captured && captured.length) {
      sound.play('capture');
      for (const v of captured) {
        const ve = this.els[v.color][v.pawn];
        ve.classList.add('flying');
        this.pawns[v.color][v.pawn] = -1;
      }
      this.layout();
      await sleep(reduced() ? 50 : 550);
      for (const v of captured) this.els[v.color][v.pawn].classList.remove('flying');
    }
    if (to === FINISH) sound.play('finish');
  }
}
