// Données partagées : avatars, couleurs et géométrie du plateau (grille 15 × 15).

export const AVATARS = {
  lion: '🦁', tiger: '🐯', fox: '🦊', panda: '🐼', frog: '🐸', owl: '🦉',
  octopus: '🐙', unicorn: '🦄', elephant: '🐘', eagle: '🦅', dragon: '🐉', penguin: '🐧',
  koala: '🐨', monkey: '🐵', turtle: '🐢', alien: '👽', robot: '🤖', crown: '👑',
  fire: '🔥', star: '⭐', rocket: '🚀', ball: '⚽', guitar: '🎸', cactus: '🌵',
};
export const HUMAN_AVATARS = Object.keys(AVATARS).filter((k) => k !== 'robot');

export const EMOJIS = ['👍', '😂', '😮', '😡', '😭', '🔥', '👏', '🎲'];

export const COLORS = ['red', 'yellow', 'blue', 'green'];
export const COLOR_NAMES = { red: 'Rouge', yellow: 'Jaune', blue: 'Bleu', green: 'Vert' };
export const LEVEL_NAMES = { easy: 'facile', medium: 'moyen', hard: 'difficile' };

export const START = { red: 0, yellow: 13, blue: 26, green: 39 };
export const SAFE = [0, 8, 13, 21, 26, 34, 39, 47];
export const FINISH = 56;

// Les 52 cases du circuit, dans le sens horaire, à partir du départ rouge. [colonne, ligne]
export const TRACK = [
  [1, 6], [2, 6], [3, 6], [4, 6], [5, 6],
  [6, 5], [6, 4], [6, 3], [6, 2], [6, 1], [6, 0],
  [7, 0], [8, 0],
  [8, 1], [8, 2], [8, 3], [8, 4], [8, 5],
  [9, 6], [10, 6], [11, 6], [12, 6], [13, 6], [14, 6],
  [14, 7], [14, 8],
  [13, 8], [12, 8], [11, 8], [10, 8], [9, 8],
  [8, 9], [8, 10], [8, 11], [8, 12], [8, 13], [8, 14],
  [7, 14], [6, 14],
  [6, 13], [6, 12], [6, 11], [6, 10], [6, 9],
  [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8],
  [0, 7], [0, 6],
];

// Couloirs d'arrivée (progressions 51 à 55).
export const HOME = {
  red: [[1, 7], [2, 7], [3, 7], [4, 7], [5, 7]],
  yellow: [[7, 1], [7, 2], [7, 3], [7, 4], [7, 5]],
  blue: [[13, 7], [12, 7], [11, 7], [10, 7], [9, 7]],
  green: [[7, 13], [7, 12], [7, 11], [7, 10], [7, 9]],
};

// Coin supérieur gauche de chaque maison (6 × 6 cases).
export const YARD = { red: [0, 0], yellow: [9, 0], blue: [9, 9], green: [0, 9] };

// Point d'arrivée de chaque couleur dans le triangle central (centre de case, en unités de grille).
export const GOAL = { red: [6.45, 7.5], yellow: [7.5, 6.45], blue: [8.55, 7.5], green: [7.5, 8.55] };

export const absCell = (color, progress) => (START[color] + progress) % 52;

/** Centre (en unités de grille) d'un pion. */
export function pawnPoint(color, progress, index) {
  if (progress === -1) {
    const [x, y] = YARD[color];
    const spots = [[2, 2], [4, 2], [2, 4], [4, 4]];
    return [x + spots[index][0], y + spots[index][1]];
  }
  if (progress === FINISH) {
    const [x, y] = GOAL[color];
    const o = [[-0.28, -0.28], [0.28, -0.28], [-0.28, 0.28], [0.28, 0.28]][index];
    return [x + o[0] * 0.8, y + o[1] * 0.8];
  }
  const [c, r] = progress <= 50 ? TRACK[absCell(color, progress)] : HOME[color][progress - 51];
  return [c + 0.5, r + 0.5];
}
