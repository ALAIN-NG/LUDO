# Ludo — jeu multijoueur PHP / MySQL

[![Tests et image Docker](https://github.com/ALAIN-NG/LUDO/actions/workflows/ci.yml/badge.svg)](https://github.com/ALAIN-NG/LUDO/actions/workflows/ci.yml)

![Partie en cours : quatre joueurs, les pions jouables du joueur rouge sont mis en évidence](docs/captures/partie.png)

<p align="center">
  <img src="docs/captures/accueil.png" alt="Écran d'accueil : pseudo, avatar et choix du mode de jeu" width="68%">
  &nbsp;
  <img src="docs/captures/mobile.png" alt="Accueil sur téléphone" width="22%">
</p>

Ludo jouable dans le navigateur :

- **en ligne entre amis** : on crée un salon, on partage un code de 5 caractères ;
- **sur un seul écran** : les joueurs se passent l'appareil ;
- **contre des bots** de trois niveaux, ou en démonstration bots contre bots ;
- **en spectateur** : on peut regarder une partie déjà commencée (ou complète) ;
- **avec un compte** (facultatif) : statistiques personnelles et classement entre joueurs.

Le serveur décide de tout (dé, coups légaux, captures, victoire). Le navigateur se contente d'afficher et d'envoyer des intentions (« lancer », « jouer le pion 2 »).

## Installation sous XAMPP

1. Copier le dossier `LUDO` dans `C:\xampp\htdocs\` (ou `/opt/lampp/htdocs/`).
2. Démarrer **Apache** et **MySQL** depuis le panneau XAMPP.
3. Ouvrir <http://localhost/phpmyadmin>, onglet **Importer**, choisir `sql/ludo.sql`. Le script crée la base `ludo_v2` et ses tables. L'ancienne version du jeu (base `ludo`) n'est pas touchée.

   Ce script peut être réimporté à tout moment (après une mise à jour par exemple) : il recrée les tables des parties en cours mais **conserve les comptes et leurs résultats**.
4. Ouvrir <http://localhost/LUDO/>.

Prérequis : PHP 8.1 ou plus récent (XAMPP 8.x convient), MySQL 5.7+ ou MariaDB 10.4+.

Par défaut, la connexion utilise `root` sans mot de passe (configuration XAMPP). Pour changer cela sans modifier `config.php`, créer un fichier `config.local.php` :

```php
<?php
return ['db' => ['user' => 'ludo', 'pass' => 'un-mot-de-passe']];
```

### Jouer à plusieurs sur le même réseau Wi-Fi

Les autres appareils ouvrent `http://<adresse-IP-du-PC>/LUDO/` (l'adresse s'obtient avec `ipconfig` sous Windows). Autoriser Apache dans le pare-feu si Windows le demande.

## Comment jouer

| Action | Souris / tactile | Clavier |
|---|---|---|
| Lancer le dé | bouton « Lancer le dé » ou clic sur le dé | `Espace` ou `Entrée` |
| Déplacer un pion | clic sur un pion qui clignote | `1` à `4` |

Règles appliquées (modifiables par l'hôte dans le salon) :

- un 6 pour sortir un pion ;
- capture en tombant sur un pion adverse, qui retourne à sa maison ;
- cases étoilées et cases de départ protégées ;
- on rejoue après un 6, une capture ou un pion arrivé ; trois 6 d'affilée font perdre le tour ;
- arrivée au nombre exact ;
- temps limité par action (15 s, 30 s, 1 min ou illimité). Après deux dépassements, le joueur est marqué absent et un bot joue pour lui jusqu'à ce qu'il clique sur « Reprendre la main ».

Quand un seul déplacement est possible (ou que tous les choix reviennent au même), le coup est joué tout seul. Cette option se désactive dans la fenêtre « Règles » (bouton `?`).

### Comptes, statistiques et classement

Le compte est facultatif : sans compte, on joue en invité. Avec un compte (bouton 👤), le pseudo est réservé, affiché avec une coche ✔ en jeu, et chaque partie terminée est enregistrée : place, captures, 6 obtenus, abandon éventuel. Le bouton 🏆 affiche le classement. Par défaut, il ne compte que les parties entre au moins deux humains, pour qu'on ne puisse pas gonfler ses victoires contre des bots faciles. Une case permet d'inclure toutes les parties. Quitter une partie en cours compte comme un abandon (dernière place).

### Spectateurs

Rejoindre avec le code une partie déjà commencée, ou complète, fait entrer en spectateur (16 au maximum). Le spectateur voit tout, peut réagir et discuter, mais ne joue pas. Dans le salon, un joueur peut aussi cliquer « Regarder seulement » pour libérer sa place, puis « Prendre » une couleur pour revenir.

### Reconnexion

Un joueur qui ferme son onglet peut revenir : son jeton est gardé dans le navigateur, et rouvrir la page le replace dans sa partie. S'il reste hors ligne plus de 20 secondes, un bot joue ses tours en attendant. S'il clique sur « Quitter », un bot prend définitivement sa place pour que les autres puissent finir.

## Organisation du code

```
LUDO/
├── index.php            page unique (HTML) + en-têtes de sécurité
├── api.php              point d'entrée unique de l'API JSON
├── config.php           configuration (surchargée par config.local.php)
├── src/
│   ├── Engine.php       règles du jeu — code pur, sans base de données
│   ├── Bot.php          intelligence des bots (facile, moyen, difficile)
│   ├── GameService.php  parties, joueurs, spectateurs, droits, verrous, minuteur, bots
│   ├── AccountService.php comptes, sessions, résultats, classement
│   ├── Validate.php     validation de toutes les entrées
│   ├── RateLimiter.php  limitation du nombre de requêtes
│   ├── Db.php           connexion PDO
│   └── GameError.php    erreurs affichables au joueur
├── assets/
│   ├── js/app.js        écrans, interrogation du serveur, file d'animations
│   ├── js/board.js      dessin du plateau (SVG) et animation des pions
│   ├── js/data.js       géométrie du plateau, avatars
│   ├── js/api.js        appels à l'API
│   ├── js/sound.js      sons
│   ├── css/app.css      styles, thèmes « Ndop » et « Jour »
│   └── audio/, img/, fonts/
├── sql/ludo.sql         schéma de la base
├── bin/migrate.php      crée les tables manquantes (version déployée)
├── realtime/server.js   serveur WebSocket (version déployée)
├── docker/, Dockerfile  image de production ; render.yaml : blueprint Render
├── tests/               tests du moteur, des résultats et de l'API
└── docs/                SECURITE.md (audit avant / après), DEPLOIEMENT.md
```

### Comment circule une partie

```
Navigateur                                   Serveur PHP                         MySQL
──────────                                   ───────────                         ─────
POST api.php?action=roll   ──────────────►   vérifie le jeton et le tour
  (en-tête X-Ludo-Token)                     SELECT … FOR UPDATE (verrou)   ──►  games.state (JSON)
                                             Engine::roll(random_int(1,6))
                                             UPDATE games, version + 1      ──►
GET api.php?action=state&since=N  ───────►   si version == N : réponse courte
  (toutes les 0,45 s)                        sinon : état complet + événements
                                             fait jouer le bot ou le minuteur
                                             si c'est leur tour
◄── événements numérotés (roll, move, capture…) rejoués dans l'ordre avec animations
```

- **Un seul état par partie**, en JSON dans `games.state`, modifié seulement sous verrou de ligne. Deux clics simultanés ne peuvent pas jouer deux fois.
- **Numéro de version** : tant que rien ne change, le serveur répond en quelques octets. On passe d'environ 65 requêtes par seconde et par joueur (ancienne version) à 2 ou 3 (mesuré : 847 requêtes pour une partie complète de 5 min 41 s).
- **Événements numérotés** : chaque action produit un événement (`roll`, `move` avec ses captures, `pass`, `finish`…). Le navigateur les rejoue dans l'ordre. Même s'il a raté une réponse, il anime correctement, et s'il a pris trop de retard (onglet en veille), il se recale directement.
- **Pas de tâche planifiée** : les bots et le minuteur avancent lors des interrogations des navigateurs connectés, sous le même verrou.

### Modèle d'un pion

Chaque pion est stocké par sa progression depuis sa case de départ : `-1` dans la maison, `0` à `50` sur le circuit, `51` à `55` dans son couloir, `56` arrivé. La case réelle sur le circuit est `(départ[couleur] + progression) % 52`. Plus aucun pixel n'est stocké en base : le plateau se dessine à n'importe quelle taille.

## Tests

```bash
php tests/EngineTest.php                         # règles + bots + 600 parties simulées (≈ 10 s)
php tests/ResultsTest.php                        # enregistrement des résultats et classement (base requise)
php tests/ApiTest.php http://localhost/LUDO      # API de bout en bout (≈ 30 s, serveur démarré)
```

`ApiTest` déclenche volontairement la limite anti-force-brute des connexions : attendre 5 minutes avant de le relancer (ou vider la table `rate_limits`).

Force des bots (1 500 parties à deux joueurs) : moyen bat facile 86 % du temps ; difficile bat facile 93 % du temps et bat moyen 63 % du temps. Le niveau difficile fait une recherche « expectimax » : pour chaque coup, il envisage les 6 lancers de l'adversaire suivant et sa meilleure réponse, puis évalue la position (valeur de chaque pion pondérée par sa probabilité d'être capturé).

## Mise en ligne

La même base de code tourne de deux façons :

| | XAMPP (local) | Version déployée (Docker) |
|---|---|---|
| Mise à jour des écrans | interrogation toutes les 0,45 s | **WebSocket** : instantané, repli automatique sur l'interrogation |
| Bots et minuteur | avancent quand un navigateur interroge | **horloge serveur** (toutes les 400 ms) |
| Configuration | `config.php` / `config.local.php` | variables d'environnement (`DB_HOST`, `DB_SSL`, `LUDO_REALTIME`…) |
| HTTPS | non | oui (fourni par l'hébergeur) |

Guide pas à pas pour une mise en ligne gratuite (Render + TiDB Cloud) : **[docs/DEPLOIEMENT.md](docs/DEPLOIEMENT.md)**. Pour un serveur à soi : `docker compose up -d --build`.

Fichiers propres au déploiement : `Dockerfile`, `docker/` (nginx, PHP-FPM, supervisord, démarrage), `realtime/` (serveur WebSocket Node), `bin/migrate.php` (création des tables au démarrage), `render.yaml` (blueprint Render), `.github/workflows/ci.yml`. À chaque envoi, l'intégration continue lance les tests, construit l'image et rejoue les tests de l'API contre le conteneur.

## Crédits

- Polices : *Lilita One* et *Atkinson Hyperlegible* (licence SIL Open Font License, fichiers dans `assets/fonts/`).
- Sons et logo : repris de la version d'origine du projet.
- Motif de fond inspiré du tissu *ndop* de l'Ouest-Cameroun.
