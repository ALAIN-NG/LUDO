# Mise en ligne gratuite : Render + TiDB Cloud

Ce guide met le jeu en ligne gratuitement, en HTTPS, avec le temps réel par WebSocket.

| Rôle | Service | Offre gratuite |
|---|---|---|
| Application (conteneur Docker) | [Render](https://render.com) | 512 Mo de RAM ; s'endort après 15 min sans visite, se réveille en ~1 min |
| Base de données (compatible MySQL) | [TiDB Cloud Starter](https://tidbcloud.com) | 5 Go, sans carte bancaire |

Comptez 15 minutes. Il faut un compte GitHub avec le dépôt `LUDO` (déjà fait).

## 1. Créer la base de données (TiDB Cloud)

1. Créer un compte sur <https://tidbcloud.com> (connexion possible avec GitHub).
2. **Create Cluster** → **Starter** (gratuit). Région : **Frankfurt (eu-central-1)**, la plus proche de Render Frankfurt. Nom : `ludo`.
3. Une fois le cluster prêt, cliquer **Connect** :
   - *Connect With* : **General** ;
   - cliquer **Generate Password** et **noter le mot de passe** (il ne sera plus affiché) ;
   - relever **HOST** (du type `gateway01.eu-central-1.prod.aws.tidbcloud.com`), **PORT** (`4000`) et **USERNAME** (du type `xxxxxxxx.root`).

Inutile de créer les tables : le conteneur les crée lui-même au démarrage, ainsi que la base `ludo`.

## 2. Déployer l'application (Render)

1. Créer un compte sur <https://render.com> avec **GitHub**, et autoriser l'accès au dépôt `LUDO`.
2. **New** → **Blueprint** → choisir le dépôt `ALAIN-NG/LUDO`. Render lit le fichier `render.yaml`.
3. Render demande les variables marquées « à remplir » :

   | Variable | Valeur |
   |---|---|
   | `DB_HOST` | le HOST TiDB |
   | `DB_USER` | le USERNAME TiDB (avec le préfixe `xxxxxxxx.`) |
   | `DB_PASS` | le mot de passe TiDB |

   Les autres sont déjà réglées : `DB_PORT=4000`, `DB_NAME=ludo`, `DB_SSL=1` (connexion chiffrée obligatoire chez TiDB), `LUDO_REALTIME=1`, et `LUDO_INTERNAL_SECRET`, qui est générée automatiquement.
4. **Apply**. La première construction prend 3 à 5 minutes. Dans **Logs**, on doit voir :

   ```
   [migrate] schéma à jour (account_sessions, accounts, game_results, games, players, rate_limits)
   [ws] à l'écoute sur 127.0.0.1:8090 …
   ```

5. Le jeu est en ligne à l'adresse affichée en haut, du type `https://ludo-xxxx.onrender.com`.

Chaque envoi sur la branche `main` de GitHub redéploie automatiquement (`autoDeploy: true`). GitHub Actions lance d'abord les tests et construit l'image (onglet **Actions** du dépôt).

## 3. Vérifier

- `https://ludo-xxxx.onrender.com/healthz` répond `ok`.
- Créer une partie en ligne depuis un ordinateur, la rejoindre depuis un téléphone : les actions apparaissent instantanément chez l'autre joueur.
- `https://ludo-xxxx.onrender.com/config.php` doit renvoyer **404** (fichiers internes non exposés).

## Ce qu'il faut savoir sur l'offre gratuite

- **Mise en veille** : sans visite pendant 15 minutes, Render arrête le conteneur. Le visiteur suivant attend environ une minute (Render affiche une page de chargement). Pendant une partie, les messages WebSocket du navigateur gardent le service éveillé.
- **Parties en cours** : elles sont en base, donc elles survivent à un redémarrage. Les navigateurs se reconnectent tout seuls.
- **Comptes et classement** : stockés chez TiDB, ils sont conservés.
- **Limites TiDB** : 5 Go et 50 millions d'« unités de requête » par mois, très largement suffisant pour ce jeu.
- Pour supprimer la mise en veille : offre Render payante, ou un VPS avec `docker compose` (voir plus bas).

## Plus tard : un nom de domaine

Render → service `ludo` → **Settings** → **Custom Domains** → ajouter par exemple `ludo.mondomaine.com`, puis créer chez le registraire l'enregistrement DNS (CNAME) indiqué. Le certificat HTTPS est automatique.

## Variante : n'importe quel serveur avec Docker

```bash
git clone https://github.com/ALAIN-NG/LUDO.git && cd LUDO
docker compose up -d --build        # application + MariaDB
# puis http://adresse-du-serveur:8080 (mettre un proxy HTTPS devant, ex. Caddy)
```

## Comment c'est construit

Un seul conteneur, trois processus surveillés par `supervisord` :

```
                 Internet (HTTPS, terminé par Render)
                              │
                       nginx :$PORT ──────────────┐
          /, /api.php, /assets │                  │ /ws (WebSocket)
                              ▼                  ▼
                       PHP-FPM :9000 ◄──── Node « realtime » :8090
                         │    │      tick toutes   ▲
                         │    │      les 400 ms    │ POST /notify (après chaque
                         │    └────────────────────┘ modification, secret partagé)
                         ▼
                TiDB Cloud (MySQL, TLS)
```

- **PHP reste seul juge des règles.** Le serveur Node ne connaît que des numéros de version : il dit au navigateur « la partie a changé », et le navigateur relit l'état par l'API.
- **Horloge** : Node appelle `internal_tick` pour chaque partie suivie, ce qui fait jouer bots et minuteur même sans interrogation. Ces actions internes ne sont accessibles que depuis le conteneur (port interne `127.0.0.1:8081`, plus un secret partagé). Le serveur public les refuse.
- **Repli** : si le WebSocket tombe, le navigateur repasse en interrogation toutes les 0,45 s, puis revient au temps réel dès que possible.
- **Mesures** (essai local) : un message arrive chez l'autre joueur en 0,05 s au lieu de 0,45 s en moyenne. Deux joueurs inactifs font 3 requêtes en 16 s au lieu d'environ 70.
