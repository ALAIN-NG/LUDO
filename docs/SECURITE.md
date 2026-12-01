# Audit de sécurité — avant / après

Ce document compare la version d'origine du jeu (juin 2024) et la version refondue. Pour chaque problème : où il se trouvait, comment l'exploiter, ce qui a été corrigé.

## 1. Synthèse

| # | Problème (version d'origine) | Gravité | Correction |
|---|---|---|---|
| 1 | Injections SQL dans 5 scripts | Critique | PDO, requêtes préparées partout, `ATTR_EMULATE_PREPARES = false` |
| 2 | Le navigateur décide du dé, des positions et du score | Critique | Toute la logique est sur le serveur (`Engine.php`), dé tiré avec `random_int` |
| 3 | Identité = `?id=1` dans l'URL | Élevée | Jeton aléatoire de 256 bits ; seule son empreinte SHA-256 est en base |
| 4 | Aucune vérification du tour côté serveur | Élevée | Chaque action vérifie le jeton, la couleur et l'étape du tour |
| 5 | N'importe qui peut réinitialiser la partie | Élevée | Plus d'action publique de réinitialisation ; seul l'hôte relance, uniquement en fin de partie |
| 6 | Conditions de course (clics ou requêtes simultanés) | Moyenne | Transactions + `SELECT … FOR UPDATE` sur la partie |
| 7 | Déni de service involontaire (~65 req/s par joueur) | Moyenne | Version d'état + réponses courtes (2 à 3 req/s), limitation de débit |
| 8 | Identifiants `root` copiés dans 13 fichiers | Moyenne | Un seul `config.php`, surcharge locale hors dépôt (`config.local.php`) |
| 9 | Messages d'erreur MySQL renvoyés au navigateur | Faible | Message générique, détail seulement dans le journal serveur |
| 10 | Pas d'en-têtes de sécurité, listing de dossiers | Faible | CSP stricte, `nosniff`, `X-Frame-Options`, `Options -Indexes`, dossiers internes interdits |

## 2. Détail

### 2.1 Injections SQL

Dans la version d'origine, les valeurs envoyées par le navigateur étaient collées directement dans les requêtes :

```php
// update_pawn_position.php (ancien)
$sql = "UPDATE pawn ... SET position='$newPosition' ... WHERE player.color='$currcolor' ...";
```

Même schéma dans `update_change.php`, `update_dice_value.php`, `update_score.php` et `update_color_state.php` (paramètre `etat`). Un simple `curl` permettait de modifier ou détruire la base :

```
POST update_score.php   color=red' OR '1'='1
```

**Correction.** Toutes les requêtes passent par PDO avec des paramètres liés (`?`). Les entrées sont en plus validées par liste blanche avant d'atteindre la base (`Validate.php` : couleur parmi 4 valeurs, code au format `[A-HJ-NP-Z2-9]{5}`, pion entre 0 et 3, etc.). Test : `tests/ApiTest.php`, « injection SQL dans le code rejetée ».

### 2.2 Logique côté client (triche triviale)

Le dé était tiré par `Math.random()` dans le navigateur, puis la valeur, les positions en pixels et le score étaient envoyés tels quels au serveur, qui les enregistrait sans contrôle. Il suffisait de :

```
POST update_score.php  color=red     (×4 → victoire immédiate)
POST update_dice_value.php  dice_value=6
```

**Correction.** Le navigateur n'envoie plus que des intentions : `roll` (sans valeur) et `move` (numéro du pion). Le serveur tire le dé (`random_int`, générateur cryptographique), calcule les coups légaux, applique captures, bonus et victoire. Les actions `update_score` et équivalentes n'existent plus (réponse 404).

### 2.3 Usurpation d'identité

La couleur du joueur était déduite de `Ludo.php?id=N`. Remplacer `id=1` par `id=2` permettait de jouer à la place d'un autre.

**Correction.** À la création ou à l'arrivée dans une partie, le serveur génère un jeton (`random_bytes(32)`, 64 caractères hexadécimaux). Le navigateur le garde dans `localStorage` et l'envoie dans l'en-tête `X-Ludo-Token`. En base, seule l'empreinte SHA-256 est stockée, et la comparaison utilise `hash_equals` (temps constant). Un jeton ne donne accès qu'à sa propre partie et à ses propres pions.

### 2.4 CSRF

L'API n'utilise aucun cookie. Une page malveillante ne peut donc pas agir à la place d'un joueur : le navigateur n'envoie le jeton que si notre propre code l'ajoute. De plus, les requêtes `POST` doivent être en `application/json` (sinon 415). Cela impose une requête de pré-vérification CORS pour tout envoi depuis un autre site, et le serveur n'autorise aucune origine extérieure.

### 2.5 Concurrence

Deux requêtes simultanées pouvaient avant jouer deux fois ou choisir la même couleur (`check.php`). Désormais, chaque modification se fait dans une transaction qui verrouille la ligne de la partie (`SELECT … FOR UPDATE`). La contrainte d'unicité `(game_id, color)` sert de seconde protection.

### 2.6 Disponibilité

Chaque client lançait 5 boucles (50 à 200 ms) plus une requête par pas d'animation. Chaque requête ouvrait une nouvelle connexion MySQL : environ 260 requêtes par seconde à 4 joueurs. Maintenant, une seule requête d'état est envoyée toutes les 0,45 s. Elle porte le dernier numéro de version connu, et le serveur répond en quelques octets si rien n'a changé.

Les actions sont aussi limitées par jeton ou par IP (`RateLimiter.php`, réglable dans `config.php`) :

| Action | Limite |
|---|---|
| Création de partie | 10 / minute / IP |
| Rejoindre | 20 / minute / IP |
| Actions de jeu | 120 / minute / jeton |
| Discussion | 6 / 10 s / jeton |

### 2.7 XSS

Pseudos et messages sont validés côté serveur (lettres, chiffres et ponctuation simple pour les pseudos ; caractères de contrôle retirés et 120 caractères au maximum pour les messages). Côté client, ils sont toujours affichés avec `textContent`, jamais avec `innerHTML`. La politique CSP (`script-src 'self'`, sans `unsafe-inline`) bloque en plus tout script injecté.

### 2.8 En-têtes et fichiers

- `index.php` envoie une CSP stricte, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer` et `Permissions-Policy`.
- `api.php` envoie `Cache-Control: no-store` et une CSP `default-src 'none'`.
- `.htaccess` désactive le listing de dossiers et interdit `src/`, `sql/`, `tests/`, `docs/`, `config*.php` et les fichiers `.sql` / `.md`.
- Polices, sons et images sont servis localement : aucune ressource tierce.

### 2.9 Comptes joueurs

Les comptes ont été ajoutés après l'audit initial, avec ces protections :

- **Mots de passe** hachés avec `password_hash()` (bcrypt, coût 10), vérifiés avec `password_verify()`, rehachés automatiquement si l'algorithme par défaut de PHP évolue. Longueur imposée : 8 à 72 octets (au-delà, bcrypt tronque), et différent du pseudo.
- **Pas d'énumération des comptes** : même message (« Pseudo ou mot de passe incorrect ») et même temps de réponse pour un pseudo inconnu, grâce à une vérification contre une empreinte factice.
- **Anti force brute** : 10 tentatives de connexion ou d'inscription par IP et 8 par pseudo, toutes les 5 minutes (testé dans `tests/ApiTest.php`).
- **Sessions** : jeton aléatoire de 256 bits, dont seule l'empreinte SHA-256 est en base, valable 30 jours et supprimé à la déconnexion. Il est envoyé dans l'en-tête `X-Ludo-Account`, donc sans cookie et sans risque CSRF.
- **Usurpation en jeu** : quand on est connecté, le serveur impose le pseudo du compte et le marque d'une coche ✔. Un invité qui prendrait le même pseudo n'aurait pas la coche. Un même compte ne peut pas occuper deux places dans une partie.
- **Classement non truqué** : les résultats sont calculés et enregistrés par le serveur, une seule fois par partie. Les parties contre des bots sont exclues du classement par défaut, et quitter en cours de partie compte comme un abandon.

### 2.10 Version déployée

- **HTTPS** fourni par l'hébergeur, avec l'en-tête `Strict-Transport-Security` ajouté par nginx.
- **Base distante en TLS** avec vérification du certificat (`DB_SSL=1`). Les identifiants sont passés par variables d'environnement, jamais dans le dépôt.
- **IP réelle derrière le proxy** : nginx retient la **dernière** adresse de `X-Forwarded-For`, celle qu'ajoute le proxy de la plateforme. Un client qui forge cet en-tête ne peut donc pas contourner la limitation de débit.
- **Actions internes** (`internal_tick`, `internal_cleanup`) : refusées par le serveur public, servies uniquement sur `127.0.0.1:8081` à l'intérieur du conteneur, et protégées par un secret partagé de 256 bits (comparaison en temps constant).
- **WebSocket** : connexion acceptée seulement si le jeton de joueur donne accès à la partie (vérifié auprès de PHP). Messages limités à 256 octets, 500 connexions au plus, 24 par partie. Le serveur ne transmet que des numéros de version, jamais l'état du jeu.
- **Surface réduite** : nginx ne sert que `/`, `index.php`, `api.php`, `/assets/` et `/ws`. Tout le reste (code, schéma, outils, documentation) renvoie 404, ce que l'intégration continue vérifie sur le conteneur construit.

## 3. Limites connues

- Sous XAMPP (réseau local), le transport est en HTTP : le jeton circule en clair sur le Wi-Fi. La version déployée est en HTTPS.
- Le jeton est dans `localStorage` : une faille XSS le rendrait lisible (d'où l'importance de la CSP). Un cookie `HttpOnly; Secure; SameSite=Strict` est une option en production.
- Comptes sans e-mail : pas de récupération de mot de passe oublié (l'administrateur peut supprimer un compte dans phpMyAdmin).
- Les invités n'ont pas de compte : un jeton de partie perdu (navigation privée fermée) fait perdre la place, qu'un bot reprend.
