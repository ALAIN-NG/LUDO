// Effets sonores, avec coupure du son mémorisée.

const FILES = {
  roll: 'assets/audio/roll.mp3',
  step: 'assets/audio/step.wav',
  capture: 'assets/audio/capture.wav',
  finish: 'assets/audio/finish.wav',
};
const VOLUME = { roll: 0.8, step: 0.15, capture: 0.7, finish: 0.7 };
const cache = {};
let muted = localStorage.getItem('ludo.muted') === '1';

export const sound = {
  get muted() { return muted; },
  toggle() {
    muted = !muted;
    try { localStorage.setItem('ludo.muted', muted ? '1' : '0'); } catch { /* ignoré */ }
    return muted;
  },
  play(name) {
    if (muted || !FILES[name]) return;
    cache[name] ??= new Audio(FILES[name]);
    const a = cache[name].cloneNode();
    a.volume = VOLUME[name];
    a.play().catch(() => { /* lecture bloquée avant toute interaction : sans gravité */ });
  },
};
