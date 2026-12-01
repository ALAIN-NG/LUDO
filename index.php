<?php
declare(strict_types=1);

$config = require __DIR__ . '/src/bootstrap.php';
$realtime = !empty($config['realtime']['enabled']) && ($config['realtime']['secret'] ?? '') !== '';

// WebSocket sur le même hôte (certains navigateurs n'incluent pas ws:/wss: dans 'self').
$host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
$wsSrc = $realtime && $host !== '' ? " wss://$host ws://$host" : '';

// En-têtes de sécurité envoyés par PHP : fonctionnent même sans mod_headers.
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
    . "media-src 'self'; font-src 'self'; connect-src 'self'$wsSrc; object-src 'none'; base-uri 'none'; "
    . "frame-ancestors 'none'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

/** URL d'un fichier statique avec sa date de modification (évite les vieux caches). */
function asset(string $path): string
{
    $v = @filemtime(__DIR__ . '/' . $path) ?: 0;
    return htmlspecialchars("$path?v=$v", ENT_QUOTES);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Ludo</title>
  <meta name="ludo-realtime" content="<?= $realtime ? '1' : '0' ?>">
  <meta name="description" content="Jeu de Ludo multijoueur : en ligne entre amis, sur le même écran ou contre des bots.">
  <link rel="icon" href="<?= asset('assets/img/favicon.png') ?>">
  <link rel="stylesheet" href="<?= asset('assets/css/app.css') ?>">
  <script type="module" src="<?= asset('assets/js/app.js') ?>"></script>
</head>
<body>
  <a class="skip" href="#main">Aller au contenu</a>

  <header class="topbar">
    <button type="button" class="brand" id="brand" aria-label="Accueil">Ludo</button>
    <div class="topbar-actions">
      <span class="code-chip" id="topbar-code" hidden></span>
      <button type="button" class="icon-btn" id="btn-board" aria-label="Classement" title="Classement">🏆</button>
      <button type="button" class="icon-btn account-btn" id="btn-account" aria-label="Mon compte" title="Compte">👤</button>
      <button type="button" class="icon-btn" id="btn-help" aria-label="Règles du jeu" title="Règles">?</button>
      <button type="button" class="icon-btn" id="btn-sound" aria-label="Couper le son" title="Son">🔊</button>
      <button type="button" class="icon-btn" id="btn-theme" aria-label="Changer de thème" title="Thème">☀️</button>
    </div>
  </header>

  <main id="main">
    <!-- Accueil -->
    <section class="screen" id="screen-home" hidden>
      <div class="home">
        <div class="home-hero">
          <img src="<?= asset('assets/img/logo.png') ?>" alt="Ludo" class="home-logo" width="520" height="488">
          <p class="tagline">Lance le dé, sors tes pions, ramène-les tous au centre avant les autres.</p>
        </div>

        <form class="home-panel" id="profile-form" autocomplete="off">
          <label class="field">
            <span>Ton pseudo</span>
            <input type="text" id="name" maxlength="16" required placeholder="ex. Alain">
          </label>
          <p class="account-line" id="account-line"></p>
          <fieldset class="avatars" id="avatar-picker">
            <legend>Ton avatar</legend>
          </fieldset>

          <div class="home-actions">
            <button type="button" class="btn primary" id="btn-create">Créer une partie en ligne</button>
            <div class="join-row">
              <input type="text" id="join-code" maxlength="5" placeholder="Code" aria-label="Code de la partie" autocapitalize="characters">
              <button type="button" class="btn" id="btn-join">Rejoindre</button>
            </div>
            <button type="button" class="btn ghost" id="btn-local">Jouer sur cet écran ou contre des bots</button>
          </div>
          <p class="form-error" id="home-error" role="alert"></p>
        </form>
      </div>
    </section>

    <!-- Préparation d'une partie locale -->
    <section class="screen" id="screen-local" hidden>
      <div class="setup">
        <h1>Partie sur cet écran</h1>
        <p class="lead">Choisis qui joue chaque couleur. Les joueurs se passent l'appareil à tour de rôle.</p>
        <div class="seat-list" id="local-seats"></div>
        <details class="rules-box">
          <summary>Règles de la partie</summary>
          <div id="local-settings"></div>
        </details>
        <p class="form-error" id="local-error" role="alert"></p>
        <div class="row-actions">
          <button type="button" class="btn ghost" id="local-back">Retour</button>
          <button type="button" class="btn primary" id="local-start">Lancer la partie</button>
        </div>
      </div>
    </section>

    <!-- Salon en ligne -->
    <section class="screen" id="screen-lobby" hidden>
      <div class="lobby">
        <div class="lobby-main">
          <h1>Salon</h1>
          <div class="invite">
            <p>Code de la partie</p>
            <div class="invite-code" id="lobby-code"></div>
            <button type="button" class="btn small" id="btn-copy">Copier le lien d'invitation</button>
          </div>
          <div class="seat-list" id="lobby-seats"></div>
          <p class="watchers" id="lobby-watchers" hidden></p>
          <details class="rules-box" open>
            <summary>Règles de la partie</summary>
            <div id="lobby-settings"></div>
          </details>
          <p class="lead" id="lobby-hint"></p>
          <div class="row-actions">
            <button type="button" class="btn ghost" id="lobby-leave">Quitter</button>
            <button type="button" class="btn primary" id="lobby-start">Lancer la partie</button>
          </div>
        </div>
        <aside class="feed" id="lobby-feed"></aside>
      </div>
    </section>

    <!-- Partie -->
    <section class="screen" id="screen-game" hidden>
      <div class="game">
        <div class="slot slot-red" data-slot="red"></div>
        <div class="slot slot-yellow" data-slot="yellow"></div>
        <div class="board" id="board"></div>
        <div class="slot slot-green" data-slot="green"></div>
        <div class="slot slot-blue" data-slot="blue"></div>
        <aside class="feed" id="game-feed"></aside>
      </div>
    </section>
  </main>

  <!-- Modèle du fil d'activité / discussion (réutilisé dans le salon et la partie) -->
  <template id="tpl-feed">
    <p class="spectator-banner" hidden>👁 Tu regardes cette partie en spectateur.</p>
    <div class="away-banner" hidden>
      <p>Tu as été marqué absent : un bot joue à ta place.</p>
      <button type="button" class="btn small primary" data-act="back">Reprendre la main</button>
    </div>
    <h2 class="feed-title">Partie</h2>
    <p class="watchers" hidden></p>
    <ol class="log" aria-live="polite"></ol>
    <div class="chat">
      <div class="emoji-bar"></div>
      <form class="chat-form">
        <input type="text" maxlength="120" placeholder="Écrire un message" aria-label="Message">
        <button type="submit" class="btn small">Envoyer</button>
      </form>
    </div>
    <div class="feed-actions">
      <button type="button" class="btn small ghost" data-act="leave">Quitter la partie</button>
    </div>
  </template>

  <dialog id="dlg-help" aria-labelledby="help-title">
    <h2 id="help-title">Règles du Ludo</h2>
    <ul class="rules">
      <li>Chaque joueur a 4 pions dans sa maison. Le but : les amener tous au centre en premier.</li>
      <li>Il faut un <strong>6</strong> pour sortir un pion sur sa case de départ.</li>
      <li>Les pions avancent dans le sens des aiguilles d'une montre, puis entrent dans le couloir de leur couleur.</li>
      <li>Tomber sur un pion adverse le <strong>capture</strong> : il retourne dans sa maison.</li>
      <li>Les cases étoilées et les cases de départ sont protégées : personne n'y est capturé.</li>
      <li>On rejoue après un 6, une capture ou un pion arrivé au centre. Trois 6 d'affilée font perdre le tour.</li>
      <li>Pour arriver au centre, il faut le nombre exact.</li>
      <li>S'il n'y a aucun coup possible, le tour passe automatiquement.</li>
    </ul>
    <h3>Raccourcis</h3>
    <ul class="rules">
      <li><kbd>Espace</kbd> ou <kbd>Entrée</kbd> : lancer le dé</li>
      <li><kbd>1</kbd> à <kbd>4</kbd> : déplacer le pion correspondant</li>
    </ul>
    <label class="check"><input type="checkbox" id="opt-automove"> Jouer automatiquement quand un seul pion peut bouger</label>
    <form method="dialog"><button class="btn primary">Compris</button></form>
  </dialog>

  <dialog id="dlg-end" aria-labelledby="end-title">
    <h2 id="end-title">Partie terminée</h2>
    <ol class="podium" id="end-podium"></ol>
    <table class="stats" id="end-stats"></table>
    <div class="row-actions">
      <button type="button" class="btn ghost" id="end-home">Accueil</button>
      <button type="button" class="btn ghost" id="end-board">Voir le plateau</button>
      <button type="button" class="btn primary" id="end-rematch">Rejouer</button>
    </div>
  </dialog>

  <dialog id="dlg-account" aria-labelledby="account-title">
    <h2 id="account-title">Compte</h2>
    <div id="account-guest">
      <p class="lead">Un compte garde tes statistiques d'une partie à l'autre et te fait apparaître dans le classement. Sans compte, tu joues en invité.</p>
      <div class="tabs" role="tablist">
        <button type="button" role="tab" class="tab" id="tab-login" aria-selected="true">Se connecter</button>
        <button type="button" role="tab" class="tab" id="tab-register" aria-selected="false">Créer un compte</button>
      </div>
      <form id="account-form" class="account-form" autocomplete="on">
        <label class="field"><span>Pseudo</span><input type="text" id="acc-name" maxlength="16" required autocomplete="username"></label>
        <label class="field"><span>Mot de passe</span><input type="password" id="acc-pass" minlength="8" maxlength="72" required autocomplete="current-password"></label>
        <p class="hint" id="acc-hint"></p>
        <p class="form-error" id="acc-error" role="alert"></p>
        <div class="row-actions">
          <button type="button" class="btn ghost" data-close>Fermer</button>
          <button type="submit" class="btn primary" id="acc-submit">Se connecter</button>
        </div>
      </form>
    </div>
    <div id="account-profile" hidden>
      <div class="profile-head"><span class="seat-avatar" id="prof-avatar"></span><span class="prof-name" id="prof-name"></span></div>
      <div class="stat-grid" id="prof-stats"></div>
      <h3>Dernières parties</h3>
      <ol class="recent" id="prof-recent"></ol>
      <div class="row-actions">
        <button type="button" class="btn ghost" id="acc-logout">Se déconnecter</button>
        <button type="button" class="btn primary" data-close>Fermer</button>
      </div>
    </div>
  </dialog>

  <dialog id="dlg-board" aria-labelledby="board-title">
    <h2 id="board-title">Classement</h2>
    <label class="check"><input type="checkbox" id="board-all"> Compter aussi les parties contre les bots</label>
    <table class="stats leaderboard" id="board-table"></table>
    <p class="hint" id="board-empty" hidden>Personne n'est encore classé. Crée un compte et termine une partie pour apparaître ici.</p>
    <form method="dialog"><button class="btn primary">Fermer</button></form>
  </dialog>

  <dialog id="dlg-confirm" aria-labelledby="confirm-title">
    <h2 id="confirm-title">Quitter la partie ?</h2>
    <p id="confirm-text"></p>
    <div class="row-actions">
      <button type="button" class="btn ghost" id="confirm-no">Rester</button>
      <button type="button" class="btn primary" id="confirm-yes">Quitter</button>
    </div>
  </dialog>

  <div class="toasts" id="toasts" aria-live="assertive"></div>
</body>
</html>
