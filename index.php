<?php
/**
 * index.php — page de consultation de la webcam.
 *
 * Vue Live (dernière image, auto-refresh, download, URL stable pour applis),
 * mode Timelapse (rejeu de la dernière heure, lecture/pause, vitesse,
 * navigation pas-à-pas, slider) et, pour un jeton `history`, mode Historique
 * (même lecteur, sur une plage choisie sur la frise de disponibilité ou par
 * dates, éventuellement sur plusieurs jours).
 *
 * Accès : voir lib_access.php. En mode token, sans jeton valide, 404.
 * Le jeton reçu en `?t=` est déposé en cookie puis retiré de la barre
 * d'adresse (history.replaceState) : la page est servie directement, sans
 * redirection, pour que l'aperçu de lien (Open Graph) des messageries
 * fonctionne aussi sur un lien à jeton.
 *
 * Endpoints associés : latest.php (image stable), images.php (liste JSON).
 * Textes et réglages : config.php. Voir doc/PRD.md et doc/TECHNIQUE.md.
 *
 * Copyright (C) 2026 Stephanfo
 *
 * Ce programme est un logiciel libre : vous pouvez le redistribuer et/ou le
 * modifier selon les termes de la GNU Affero General Public License version 3,
 * telle que publiée par la Free Software Foundation. Distribué sans aucune
 * garantie — voir le fichier LICENSE.
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';

// Ménage de la rétention AVANT le contrôle d'accès : voir cleanup_throttled().
cleanup_throttled(time());

// « Oublier ce lien » : efface le cookie de cet appareil. Pas de jeton requis
// (il n'y a rien à protéger dans un effacement) ; réponse neutre.
if (isset($_GET['oublier'])) {
    access_headers();
    access_clear_cookie();
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo "Lien oublié sur cet appareil. Pour revenir, rouvrir le lien reçu.\n";
    exit;
}

$rights = access_require();
if ($rights['via'] === 'param' && $rights['token'] !== null) {
    access_set_cookie($rights['token']);
}
// Droits exposés à l'interface. Rien de sensible : ils ne font qu'afficher
// des contrôles, chaque endpoint revérifie le jeton.
$canOriginal = MASK_ZONES !== [] && ($rights['unmasked'] || $rights['admin']);
$ui = [
    'history'  => $rights['history'],
    'original' => $canOriginal,
    'admin'    => $rights['admin'],
    // Le jeton n'est rendu qu'à son porteur, pour l'URL stable latest.jpg.
    'token'    => $rights['token'],
    'forget'   => $rights['name'] !== null,
];

// Repères de visibilité et cadrage de la manche à air (data/reperes.json,
// éditeur reperes.php) : affichage seulement, dessinés par-dessus l'image
// déjà masquée. Triés du plus proche au plus lointain pour la légende.
$reperes = reperes_load();
usort($reperes['points'], static fn(array $a, array $b): int => $a['km'] <=> $b['km']);
$hasReperes = $reperes['points'] !== [] || $reperes['manche'] !== null;

/** Échappement HTML des valeurs de config injectées dans la page. */
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

// Libellé de la fenêtre timelapse (ex. « 45 s », « 30 min », « 1 h 30 min »).
// Dérivé de la fenêtre EFFECTIVE : si la rétention est plus courte que
// WINDOW_SECONDS, on annonce ce qu'on peut réellement rejouer.
//
// La branche « secondes » n'est pas théorique : WINDOW_SECONDS est libre, et
// toute valeur sous 60 affichait « 0 min » — dans l'onglet comme dans le
// message d'état vide.
$windowLabel = (static function (int $s): string {
    if ($s < 60) {
        return $s . ' s';
    }
    $min = intdiv($s, 60);
    if ($min < 60) {
        return $min . ' min';
    }
    $heures = intdiv($min, 60);
    $reste  = $min % 60;
    return $reste === 0 ? $heures . ' h' : $heures . ' h ' . $reste . ' min';
})(EFFECTIVE_WINDOW_SECONDS);

/**
 * Teintes dérivées de THEME_COLOR / THEME_ACCENT.
 *
 * Les couleurs de base venaient de la config, mais tout ce qui en dérivait
 * restait en dur : le survol repassait au bleu d'origine, et le thème sombre
 * écrasait purement THEME_COLOR — une instance aux couleurs personnalisées
 * n'en voyait donc aucune trace chez les visiteurs en mode sombre.
 *
 * Calculées en PHP plutôt qu'avec `color-mix()` en CSS : la valeur est déjà
 * validée comme littéral hexadécimal (CONFIG_SPEC), le calcul est trivial, et
 * le résultat ne demande ni `@supports` ni repli en dur — un repli en dur
 * étant précisément le bug corrigé ici.
 *
 * Un éventuel canal alpha de la config n'est pas repris dans les dérivées :
 * survol et voile ont leur propre opacité.
 *
 * @param float $keep   Part de la couleur conservée (0.8 = 80 %).
 * @param int   $toward Cible du mélange : 0 pour assombrir, 255 pour éclaircir.
 */
$rgb = static function (string $hex): array {
    $x = ltrim($hex, '#');
    if (strlen($x) === 3 || strlen($x) === 4) {
        $x = (string)preg_replace('/(.)/', '$1$1', $x);
    }
    return [hexdec(substr($x, 0, 2)), hexdec(substr($x, 2, 2)), hexdec(substr($x, 4, 2))];
};
$shade = static function (string $hex, float $keep, int $toward) use ($rgb): string {
    $m = static fn(int $c): int => (int)round($keep * $c + (1 - $keep) * $toward);
    [$r, $g, $b] = $rgb($hex);
    return sprintf('#%02x%02x%02x', $m($r), $m($g), $m($b));
};
/** Voile translucide de la couleur (fonds de survol discrets). */
$tint = static function (string $hex, float $alpha) use ($rgb): string {
    [$r, $g, $b] = $rgb($hex);
    return sprintf('rgba(%d, %d, %d, %s)', $r, $g, $b, rtrim(rtrim(number_format($alpha, 3, '.', ''), '0'), '.'));
};

// Open Graph : les crawlers ne résolvent pas le relatif, d'où SITE_BASE_URL.
// SITE_OG_IMAGE accepte les deux formes — chemin relatif à SITE_BASE_URL, ou
// URL absolue (image hébergée sur un CDN). Préfixer une absolue donnerait
// https://site.exemple/https://cdn.exemple/preview.jpg, et l'aperçu de lien
// n'afficherait aucune image.
// $ogBase normalise aussi le slash final que og:url omettait quand
// SITE_BASE_URL était configurée sans (og:image, lui, le corrigeait déjà :
// les deux balises annonçaient alors des URLs incohérentes).
// Variante éclaircie de THEME_COLOR pour le thème sombre : calculée une fois
// ici, le bloc @media s'en sert trois fois.
$bleuSombre = $shade(THEME_COLOR, .7, 255);

$ogBase  = rtrim(SITE_BASE_URL, '/') . '/';
$ogImage = preg_match('~^(?:https?:)?//~i', SITE_OG_IMAGE) === 1
    ? SITE_OG_IMAGE
    : $ogBase . ltrim(SITE_OG_IMAGE, '/');

// En-têtes de sécurité. CSP : tout vient de la page elle-même (JS/CSS inline,
// images et fetch même origine) — aucune ressource externe autorisée.
header("Content-Security-Policy: default-src 'none'; img-src 'self'; "
    . "script-src 'unsafe-inline'; style-src 'unsafe-inline'; "
    . "connect-src 'self'; base-uri 'none'; form-action 'none'; "
    . "frame-ancestors 'self'");
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
// La page embarque le jeton de son porteur (URL stable latest.jpg) : jamais
// en cache, ni chez un proxy ni dans le navigateur. Explicite plutôt que
// confié au .htaccess (en `setifempty`, et absent sous `php -S`).
header('Cache-Control: no-store, max-age=0');
if (ACCESS_MODE !== 'token') {
    // En mode token, access_headers() a posé `no-referrer`.
    header('Referrer-Policy: strict-origin-when-cross-origin');
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $h(SITE_TITLE) ?></title>
<meta name="description" content="<?= $h(SITE_DESCRIPTION) ?>">
<meta name="theme-color" content="<?= $h(THEME_COLOR) ?>">
<link rel="icon" type="image/png" sizes="32x32" href="favicon.png">
<link rel="apple-touch-icon" href="apple-touch-icon.png">
<?php if (SITE_BASE_URL !== ''): ?>
<!-- Aperçu de lien (WhatsApp, iMessage, réseaux sociaux). Les crawlers OG ne
     résolvent pas les chemins relatifs : URLs absolues obligatoires, d'où
     SITE_BASE_URL en config. -->
<meta property="og:type" content="website">
<meta property="og:title" content="<?= $h(SITE_TITLE) ?>">
<meta property="og:description" content="<?= $h(SITE_OG_DESCRIPTION) ?>">
<meta property="og:url" content="<?= $h($ogBase) ?>">
<meta property="og:image" content="<?= $h($ogImage) ?>">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<?php endif; ?>
<style>
  /* THEME_COLOR / THEME_ACCENT : la garantie vient de la validation de
     config (CONFIG_SPEC, règle 'color' dans lib.php), pas de $h() —
     <style> est un élément à texte brut, l'échappement HTML n'y neutralise
     aucune syntaxe CSS. */
  :root {
    --bleu: <?= $h(THEME_COLOR) ?>;
    --bleu-fonce: <?= $shade(THEME_COLOR, .8, 0) ?>;
    --bleu-voile: <?= $tint(THEME_COLOR, .08) ?>;
    --vert: <?= $h(THEME_ACCENT) ?>;
    --vert-fonce: <?= $shade(THEME_ACCENT, .8, 0) ?>;

    /* Thème clair par défaut */
    --bg: #f4f6f9;
    --surface: #ffffff;
    --texte: #1b2230;
    --texte-faible: #5b6675;
    --bordure: #e2e7ee;
    --ombre: 0 1px 3px rgba(16, 28, 52, .12), 0 8px 24px rgba(16, 28, 52, .06);
  }
  @media (prefers-color-scheme: dark) {
    :root {
      /* Éclairci pour rester lisible sur fond sombre, mais dérivé de
         THEME_COLOR : la valeur en dur qui était ici privait de toute couleur
         personnalisée les visiteurs en mode sombre. Le facteur 0.7 reproduit
         le contraste de l'ancienne valeur (5.0 sur --surface, AA).
         Les trois teintes sont redéfinies explicitement — --bleu-fonce et
         --bleu-voile portent des littéraux, pas des var(--bleu), donc rien
         ne suit tout seul. */
      --bleu: <?= $bleuSombre ?>;
      --bleu-fonce: <?= $shade($bleuSombre, .8, 0) ?>;
      --bleu-voile: <?= $tint($bleuSombre, .12) ?>;
      --bg: #0d1117;
      --surface: #161b22;
      --texte: #e6edf3;
      --texte-faible: #9aa7b4;
      --bordure: #2a313c;
      --ombre: 0 1px 3px rgba(0, 0, 0, .4), 0 8px 24px rgba(0, 0, 0, .3);
    }
  }

  * { box-sizing: border-box; }
  html, body { margin: 0; }
  /* L'attribut hidden doit gagner même sur les éléments display:flex
     (la règle UA est écrasée par tout display auteur sinon). */
  [hidden] { display: none !important; }

  /* Icônes SVG inline : monochromes (currentColor), rendu identique
     iOS/desktop — remplace les émojis aux glyphes disparates. */
  .ico { width: 1.1em; height: 1.1em; flex: none; display: block; }
  /* Les contrôles de formulaire n'héritent pas de la police par défaut
     (Arial, interligne « normal ») : un <button class="btn"> serait alors
     moins haut qu'un <a class="btn">. Chaque règle ne fixe que la taille. */
  button, input, select, textarea { font: inherit; }
  button, .btn, .tab, .ctrl, .speed {
    touch-action: manipulation;
    -webkit-tap-highlight-color: transparent;
  }
  body {
    font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    background: var(--bg);
    color: var(--texte);
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
  }

  header {
    display: flex;
    align-items: center;
    gap: .75rem;
    padding: .75rem 1rem;
    /* Safe areas hors media query : viewport-fit=cover s'applique aussi
       en paysage (>640px), l'encoche ne doit jamais manger le contenu. */
    padding-left: max(1rem, env(safe-area-inset-left));
    padding-right: max(1rem, env(safe-area-inset-right));
    background: var(--surface);
    border-bottom: 1px solid var(--bordure);
  }
  header img.logo { height: 44px; width: auto; }
  header h1 {
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--bleu);
    margin: 0;
  }

  main {
    max-width: 1100px;
    margin: 0 auto;
    padding: 1rem;
  }

  .viewer {
    background: var(--surface);
    border: 1px solid var(--bordure);
    border-radius: 12px;
    box-shadow: var(--ombre);
    overflow: hidden;
  }
  .frame {
    position: relative;
    background: #000;
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 200px;
    /* Défilement vertical et zoom natifs gardés ; le glissé horizontal est
       capté pour passer d'une image à l'autre (lecteur). */
    touch-action: pan-y pinch-zoom;
  }
  .frame img {
    display: block;
    width: 100%;
    height: auto;
    max-height: 78vh;
    object-fit: contain;
  }
  .frame .msg {
    position: absolute;
    inset: 0;
    display: none;
    align-items: center;
    justify-content: center;
    color: #fff;
    background: rgba(0,0,0,.6);
    padding: 1rem;
    text-align: center;
    font-size: .95rem;
  }
  .frame.error .msg { display: flex; }

  /* Plein écran : bouton en surimpression, image à toute la hauteur.
     Règles séparées : un sélecteur préfixé inconnu invaliderait toute la liste. */
  .fs {
    position: absolute;
    top: .5rem;
    right: .5rem;
    width: 40px;
    height: 40px;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 0;
    border-radius: 8px;
    background: rgba(0,0,0,.45);
    color: #fff;
    cursor: pointer;
    opacity: .75;
  }
  .fs:hover, .fs:focus-visible { opacity: 1; }
  .fs .ico { width: 24px; height: 24px; }
  .fs .ico-exit { display: none; }
  .frame.is-fs .fs .ico-enter { display: none; }
  .frame.is-fs .fs .ico-exit { display: block; }
  .frame:fullscreen img { max-height: 100vh; height: 100%; }
  .frame:-webkit-full-screen img { max-height: 100vh; height: 100%; }

  /* Repères de visibilité : calque calé sur la partie visible de l'image
     (object-fit: contain peut laisser des bandes), positions en %. */
  .reperes { position: absolute; pointer-events: none; }
  .frame.error .reperes, .frame.error .ws, body.sans-reperes .reperes, body.sans-reperes .ws { display: none; }
  .rp { position: absolute; transform: translate(-50%, -50%); width: 12px; height: 12px;
        border-radius: 50%; background: var(--vert); border: 2px solid #000; box-shadow: 0 0 0 1px #fff; }
  .rp > span { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); white-space: nowrap;
             color: #fff; font-size: .78rem; font-weight: 600; line-height: 1.2;
             text-shadow: 0 0 3px #000, 0 0 3px #000, 0 1px 2px #000;
             background: rgba(0,0,0,.35); padding: 1px 5px; border-radius: 4px; }
  .rp.gauche > span { left: auto; right: 14px; }
  .reperes.etroit .rp .nom { display: none; }
  .rp.flash { animation: flash 1s ease-in-out 3; }
  @keyframes flash { 50% { box-shadow: 0 0 0 8px rgba(255,255,255,.7); } }
  /* Largeur (% de l'image) et coin choisis dans l'éditeur des repères. En haut, la
     vignette passe sous les boutons Repères et Plein écran. */
  .ws { position: absolute; left: .5rem; bottom: .5rem; width: 30%; margin: 0;
        border: 2px solid rgba(255,255,255,.85); border-radius: 8px; overflow: hidden;
        background: #000; pointer-events: none; box-shadow: 0 2px 8px rgba(0,0,0,.5); }
  .ws-bas-droite, .ws-haut-droite { left: auto; right: .5rem; }
  .ws-haut-gauche, .ws-haut-droite { bottom: auto; top: calc(1rem + 40px); }
  .ws canvas { display: block; width: 100%; height: auto; }
  .ws figcaption { position: absolute; left: 0; right: 0; bottom: 0; padding: 2px 6px;
                   font-size: .72rem; font-weight: 600; color: #fff; background: rgba(0,0,0,.55); }
  .rp-toggle { position: absolute; top: .5rem; left: .5rem; display: flex; align-items: center; gap: .35rem;
               height: 40px; padding: 0 .7rem; border: 0; border-radius: 8px; background: rgba(0,0,0,.45);
               color: #fff; font: inherit; font-size: .85rem; font-weight: 600; cursor: pointer; opacity: .85; }
  .rp-toggle:hover, .rp-toggle:focus-visible { opacity: 1; }
  .rp-toggle[aria-pressed="false"] { opacity: .6; }
  .rp-toggle .ico { width: 18px; height: 18px; }
  .legende { padding: .6rem .9rem; border-top: 1px solid var(--bordure); font-size: .88rem; }
  .legende h2 { font-size: .88rem; margin: 0 0 .35rem; }
  .legende ol { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: .35rem; }
  .legende button { font: inherit; font-size: .85rem; border: 1px solid var(--bordure); border-radius: 999px;
                    background: var(--surface); color: var(--texte); padding: .15rem .65rem; cursor: pointer; }
  .legende button b { font-variant-numeric: tabular-nums; }
  .legende p { margin: .4rem 0 0; font-size: .78rem; color: var(--texte-faible); }

  .meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: .5rem 1rem;
    padding: .6rem .9rem;
    border-top: 1px solid var(--bordure);
    font-size: .9rem;
    color: var(--texte-faible);
  }
  .meta .stamp { color: var(--texte); font-weight: 600; }
  .meta .dot {
    width: .55rem; height: .55rem; border-radius: 50%;
    background: var(--vert);
    box-shadow: 0 0 0 0 rgba(174,205,71,.6);
    animation: pulse 2s infinite;
  }
  @keyframes pulse {
    0% { box-shadow: 0 0 0 0 rgba(174,205,71,.5); }
    70% { box-shadow: 0 0 0 .5rem rgba(174,205,71,0); }
    100% { box-shadow: 0 0 0 0 rgba(174,205,71,0); }
  }

  .actions {
    display: flex;
    flex-wrap: wrap;
    gap: .5rem;
    margin-top: 1rem;
  }
  .btn {
    appearance: none;
    border: 1px solid transparent;
    border-radius: 9px;
    padding: .6rem 1rem;
    font-size: .95rem;
    font-weight: 600;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: .45rem;
    color: #fff;
    background: var(--bleu);
    transition: background .15s, transform .05s;
  }
  .btn:hover { background: var(--bleu-fonce); }
  .btn:active { transform: translateY(1px); }
  .btn.secondary {
    background: transparent;
    color: var(--bleu);
    border-color: var(--bordure);
  }
  .btn.secondary:hover { background: var(--bleu-voile); }
  .btn.accent { background: var(--vert); color: #1b2230; }
  .btn.accent:hover { background: var(--vert-fonce); }

  .api {
    margin-top: 1.25rem;
    padding: .85rem 1rem;
    background: var(--surface);
    border: 1px solid var(--bordure);
    border-radius: 10px;
    font-size: .85rem;
    color: var(--texte-faible);
  }
  .api .api-label { display: block; margin-bottom: .35rem; }
  .api-status { margin-left: .4rem; font-weight: 600; }
  .api-status.err { color: #d9534f; }
  .api-row { display: flex; align-items: center; gap: .5rem; }
  .api code {
    flex: 1;
    min-width: 0;
    background: var(--bleu-voile);
    color: var(--bleu);
    padding: .3rem .45rem;
    border-radius: 6px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    /* URL longue : ellipse sur une ligne. user-select: all → un tap
       sélectionne l'URL entière (copie manuelle si bouton caché). */
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    -webkit-user-select: all;
    user-select: all;
  }
  /* Bouton copier « fantôme » : icône grise sans bordure, discret. */
  .api button {
    flex: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 2rem;
    height: 2rem;
    border: none;
    border-radius: 6px;
    background: transparent;
    color: var(--texte-faible);
    cursor: pointer;
  }
  .api button:hover { background: var(--bleu-voile); color: var(--bleu); }
  .api button .ico { width: 1em; height: 1em; }
  #copy.ok { color: var(--vert-fonce); }
  /* Bascule copier → coche pendant le feedback (classe .ok posée par le JS). */
  #copy .ico-check { display: none; }
  #copy.ok .ico-copy { display: none; }
  #copy.ok .ico-check { display: block; }

  footer {
    text-align: center;
    padding: 1.5rem 1rem;
    padding-bottom: calc(1.5rem + env(safe-area-inset-bottom));
    color: var(--texte-faible);
    font-size: .8rem;
  }

  /* --- Onglets Live / Timelapse --- */
  .tabs {
    display: inline-flex;
    gap: .25rem;
    padding: .25rem;
    margin-bottom: 1rem;
    background: var(--surface);
    border: 1px solid var(--bordure);
    border-radius: 10px;
  }
  .tab {
    appearance: none;
    border: none;
    background: transparent;
    color: var(--texte-faible);
    font-size: .95rem;
    font-weight: 600;
    padding: .45rem .9rem;
    border-radius: 7px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: .4rem;
  }
  .tab.active { background: var(--bleu); color: #fff; }
  .tabdot {
    width: .55rem; height: .55rem; border-radius: 50%;
    background: var(--vert);
    flex: none;
  }

  /* Sélection du mode affiché. Le lecteur sert au timelapse et à
     l'historique ; le sélecteur de plage, à l'historique seul. */
  body[data-mode="live"] .only-player { display: none; }
  body:not([data-mode="live"]) .only-live { display: none; }
  body:not([data-mode="history"]) .only-history { display: none; }

  /* --- Sélecteur de l'historique --- */
  /* Une seule hauteur pour toute la ligne : champs, Afficher et présélections
     alignés sur la même ligne de base que les champs (sous leur libellé). */
  .range { --h-ligne: 2.75rem; display: flex; flex-wrap: wrap; align-items: end; gap: .6rem; }
  .range label { display: flex; flex-direction: column; gap: .2rem; font-size: .8rem; color: var(--texte-faible); }
  .range input {
    font: inherit; font-size: .95rem; color: var(--texte);
    background: var(--surface); border: 1px solid var(--bordure);
    border-radius: 8px; padding: 0 .5rem; height: var(--h-ligne); box-sizing: border-box;
  }
  .range .btn { height: var(--h-ligne); box-sizing: border-box; padding-block: 0; }
  .range .presets .speed { height: var(--h-ligne); padding: 0 .75rem; }
  .range .note { flex: 1 1 100%; font-size: .8rem; color: var(--texte-faible); }
  .range .presets { display: inline-flex; gap: .25rem; }

  /* --- Frise de disponibilité (historique) ---
     Barres = nombre d'images par tranche ; tranche vide = trou (hachuré).
     La plage sélectionnée est un voile bleu, l'image affichée un trait. */
  .frise-tete { display: flex; flex-wrap: wrap; gap: .3rem 1rem; justify-content: space-between;
                font-size: .8rem; color: var(--texte-faible); margin-bottom: .4rem; }
  .frise-survol { font-variant-numeric: tabular-nums; }
  .frise {
    position: relative; height: 56px; cursor: crosshair; touch-action: none; user-select: none;
    border: 1px solid var(--bordure); border-radius: 6px; overflow: hidden;
    background: repeating-linear-gradient(135deg, transparent 0 5px, var(--bordure) 5px 6px);
  }
  .frise svg { position: absolute; inset: 0; width: 100%; height: 100%; display: block; }
  .frise .plein { fill: var(--surface); }
  .frise .barre { fill: var(--bleu); opacity: .55; }
  .frise-sel { position: absolute; top: 0; bottom: 0; background: var(--bleu); opacity: .22;
               border-left: 2px solid var(--bleu); border-right: 2px solid var(--bleu); pointer-events: none; }
  .frise-curseur { position: absolute; top: 0; bottom: 0; width: 2px; margin-left: -1px;
                   background: var(--vert); pointer-events: none; }
  .frise-axe { position: relative; height: 1.9rem; overflow: hidden; font-size: .7rem; color: var(--texte-faible);
               font-variant-numeric: tabular-nums; margin-bottom: .6rem; }
  .frise-axe span { position: absolute; top: 0; white-space: nowrap; line-height: 1;
                    border-left: 1px solid var(--bordure); padding: .2rem 0 0 .2rem; }
  .frise-axe span.jour { font-weight: 700; color: var(--texte); top: .85rem; }

  /* --- Outils (masque, éditeur, oubli du lien) --- */
  .tools { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: 1rem; }
  /* Mode discret : pour un jeton admin, la page s'ouvre comme celle d'un
     adhérent ; le lien « Admin » du pied de page révèle ces contrôles. */
  body:not(.admin-open) .admin-only { display: none !important; }
  .admin-link { background: none; border: 0; padding: 0; margin-left: .6rem;
                font: inherit; color: inherit; opacity: .6; cursor: pointer; }
  .admin-link:hover, .admin-link:focus-visible { opacity: 1; text-decoration: underline; }
  .tools .btn { font-size: .85rem; padding: .45rem .8rem; }
  .tools .btn.on { background: var(--bleu-voile); }
  .api .api-warn { display: block; margin-top: .35rem; font-size: .8rem; }

  /* --- Contrôles timelapse --- */
  .controls {
    margin-top: 1rem;
    background: var(--surface);
    border: 1px solid var(--bordure);
    border-radius: 12px;
    box-shadow: var(--ombre);
    padding: .9rem 1rem;
  }
  .controls .row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: .5rem;
  }
  .controls .row + .row { margin-top: .75rem; }
  .timeline {
    flex: 1 1 220px;
    min-width: 180px;
    accent-color: var(--bleu);
  }
  .ctrl {
    appearance: none;
    border: 1px solid var(--bordure);
    background: var(--surface);
    color: var(--texte);
    font-size: 1rem;
    font-weight: 600;
    min-width: 2.6rem;
    height: 2.6rem;
    padding: 0 .7rem;
    border-radius: 9px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }
  .ctrl .ico { width: 1.2em; height: 1.2em; }
  .ctrl:hover { background: var(--bleu-voile); }
  .ctrl.play { background: var(--bleu); color: #fff; border-color: transparent; min-width: 3.2rem; }
  .ctrl.play:hover { background: var(--bleu-fonce); }
  /* Bouton play/pause : l'icône affichée suit l'état .playing posé par le JS. */
  #tl-play .ico-pause { display: none; }
  #tl-play.playing .ico-play { display: none; }
  #tl-play.playing .ico-pause { display: block; }
  .speeds { display: inline-flex; gap: .25rem; }
  .speed {
    appearance: none;
    border: 1px solid var(--bordure);
    background: var(--surface);
    color: var(--texte-faible);
    font-size: .85rem;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: .3rem;
    height: 2rem;
    padding: 0 .55rem;
    border-radius: 7px;
    cursor: pointer;
  }
  .speed.active { background: var(--vert); color: #1b2230; border-color: transparent; }
  .pos {
    font-variant-numeric: tabular-nums;
    color: var(--texte-faible);
    font-size: .85rem;
    margin-left: auto;
  }
  .spacer { flex: 1; }
  .lbl { color: var(--texte-faible); font-size: .85rem; }

  /* --- Bandeau d'avertissement (image périmée / cam HS) --- */
  .warn {
    display: none;
    align-items: center;
    gap: .6rem;
    margin-top: .75rem;
    padding: .7rem .9rem;
    border-radius: 10px;
    background: #fff4e5;
    border: 1px solid #f0b357;
    color: #8a5300;
    font-size: .9rem;
    font-weight: 600;
  }
  .warn.show { display: flex; }
  .warn .ico { width: 1.2em; height: 1.2em; }
  @media (prefers-color-scheme: dark) {
    .warn {
      background: rgba(240, 179, 87, .12);
      border-color: #a9772b;
      color: #f0b357;
    }
  }

  /* --- Mobile : layout bord à bord, contrôles en grille, cibles 44px+ --- */
  @media (max-width: 640px) {
    header img.logo { height: 32px; }
    header h1 {
      font-size: .95rem;
      min-width: 0; /* enfant flex : autorise le rétrécissement → ellipsis */
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    main { padding: 0 0 1rem; }

    .tabs {
      display: flex;
      width: 100%;
      margin-bottom: .75rem;
      border-radius: 0;
      border-left: none;
      border-right: none;
    }
    .tab { flex: 1; min-height: 44px; }

    .tools { padding: 0 1rem; }
    .viewer, .controls, .warn, .api {
      border-radius: 0;
      border-left: none;
      border-right: none;
    }
    .frame img { max-height: 70vh; }
    .meta { padding: .6rem 1rem; }
    .warn { padding: .7rem 1rem; }
    .api { padding: .85rem 1rem; }

    .actions {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: .6rem;
      padding: 0 1rem;
    }
    .actions .btn { justify-content: center; min-height: 44px; }

    .controls { padding: 1rem; }

    /* Transport centré ; le slider et le compteur passent chacun
       sur leur propre ligne, pleine largeur. */
    .row.transport { justify-content: center; gap: .75rem; }
    .row.transport .ctrl { min-width: 48px; height: 48px; }
    .row.transport .ctrl.play { min-width: 64px; }
    .row.transport .timeline { flex: 1 1 100%; order: 4; min-width: 0; }
    .row.transport .pos { flex: 1 1 100%; text-align: center; margin-left: 0; order: 5; }

    /* Vitesses : grille 4 colonnes égales ; Boucle et « Revenir au
       direct » pleine largeur en dessous. */
    .row.opts { display: grid; grid-template-columns: repeat(4, 1fr); gap: .5rem; }
    .row.opts .lbl, .row.opts .spacer { display: none; }
    .row.opts .speeds { display: contents; }
    .row.opts .speed { width: 100%; height: auto; min-height: 44px; padding: .4rem; }
    #tl-loop { grid-column: 1 / -1; }
    .row.opts .btn { grid-column: 1 / -1; justify-content: center; min-height: 44px; }

    /* Slider : pouce agrandi pour le tactile. */
    .timeline { -webkit-appearance: none; appearance: none; height: 28px; background: transparent; }
    .timeline::-webkit-slider-runnable-track { height: 6px; border-radius: 3px; background: var(--bordure); }
    .timeline::-webkit-slider-thumb {
      -webkit-appearance: none;
      width: 24px; height: 24px; margin-top: -9px;
      border-radius: 50%; background: var(--bleu); border: none;
    }
    .timeline::-moz-range-track { height: 6px; border-radius: 3px; background: var(--bordure); }
    .timeline::-moz-range-thumb { width: 24px; height: 24px; border-radius: 50%; background: var(--bleu); border: none; }

    .api button { width: 44px; height: 44px; }

    /* Libellé court : « Télécharger l'image » wrappe en demi-largeur. */
    .actions .btn .long { display: none; }
  }
</style>
</head>
<body data-mode="live">

<header>
  <img class="logo" src="logo.png" alt="<?= $h(SITE_LOGO_ALT) ?>">
  <h1><?= $h(SITE_HEADING) ?></h1>
</header>

<main>
  <div class="tabs" role="tablist">
    <button class="tab active" id="tab-live" role="tab"><span class="tabdot" aria-hidden="true"></span>Live</button>
    <button class="tab" id="tab-timelapse" role="tab"><svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>Timelapse (<?= $h($windowLabel) ?>)</button>
<?php if ($ui['history']): ?>
    <button class="tab<?= $ui['admin'] ? ' admin-only' : '' ?>" id="tab-history" role="tab"><svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M13 3a9 9 0 0 0-9 9H1l4 4 4-4H6a7 7 0 1 1 2.05 4.95l-1.42 1.42A9 9 0 1 0 13 3zm-1 5v5l4.25 2.52.77-1.28-3.52-2.09V8z"/></svg>Historique</button>
<?php endif; ?>
  </div>

  <div class="viewer">
    <div class="frame" id="frame">
      <img id="photo" src="latest.php" alt="Image de la webcam">
      <div class="msg" id="msg">Image indisponible pour le moment…</div>
<?php if ($reperes['points'] !== []): ?>
      <div class="reperes" id="reperes" aria-hidden="true"></div>
<?php endif; ?>
<?php if ($reperes['manche'] !== null): ?>
      <figure class="ws ws-<?= $reperes['manche']['coin'] ?>" id="ws" style="width: <?= (int)$reperes['manche']['taille'] ?>%" hidden><canvas id="ws-canvas" width="2" height="2"></canvas><figcaption>Manche à air</figcaption></figure>
<?php endif; ?>
<?php if ($hasReperes): ?>
      <button class="rp-toggle" id="rp-toggle" type="button" aria-pressed="true" title="Afficher ou cacher les repères de visibilité et la manche à air (R)">
        <svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a7 7 0 0 0-7 7c0 5.25 7 13 7 13s7-7.75 7-13a7 7 0 0 0-7-7zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5z"/></svg>Repères
      </button>
<?php endif; ?>
      <button class="fs" id="fs" type="button" hidden title="Plein écran (F)" aria-label="Plein écran">
        <svg class="ico ico-enter" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 14H5v5h5v-2H7v-3zm-2-4h2V7h3V5H5v5zm12 7h-3v2h5v-5h-2v3zM14 5v2h3v3h2V5h-5z"/></svg>
        <svg class="ico ico-exit" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M5 16h3v3h2v-5H5v2zm3-8H5v2h5V5H8v3zm6 11h2v-3h3v-2h-5v5zm2-11V5h-2v5h5V8h-3z"/></svg>
      </button>
    </div>
    <div class="meta">
      <span class="dot only-live" id="livedot" title="Mise à jour automatique"></span>
      <span class="stamp" id="stamp">—</span>
      <span class="only-live" id="ago"></span>
      <span class="only-player pos" id="pos"></span>
    </div>
<?php if ($reperes['points'] !== []): ?>
    <div class="legende">
      <h2>Repères de visibilité</h2>
      <ol id="legende">
<?php foreach ($reperes['points'] as $i => $p): ?>
        <li><button type="button" data-i="<?= $i ?>"><?= $h($p['nom']) ?> <b><?= $h(str_replace('.', ',', (string)$p['km'])) ?> km</b></button></li>
<?php endforeach; ?>
      </ol>
      <p>Le repère le plus lointain que vous distinguez donne une idée de la visibilité horizontale.
        Aide à l'appréciation, pas une observation météo officielle.</p>
    </div>
<?php endif; ?>
  </div>

  <!-- Avertissement : la dernière image dépasse WARN_STALE_S secondes -->
  <div class="warn" id="warn">
    <svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z"/></svg>
    <span id="warn-text"></span>
  </div>

  <!-- Actions mode Live -->
  <div class="actions only-live">
    <button class="btn" id="refresh"><svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.65 6.35A7.96 7.96 0 0 0 12 4a8 8 0 1 0 7.73 10h-2.08A6 6 0 1 1 12 6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35z"/></svg>Rafraîchir</button>
    <a class="btn accent" id="download" href="latest.php" download><svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M5 20h14v-2H5v2zM19 9h-4V3H9v6H5l7 7 7-7z"/></svg>Télécharger<span class="long">&nbsp;l'image</span></a>
  </div>

<?php if ($ui['history']): ?>
  <!-- Sélecteur mode Historique : frise de disponibilité + plage libre,
       éventuellement sur plusieurs jours -->
  <div class="controls only-history">
    <div class="frise-tete">
      <span class="frise-resume" id="frise-resume">Chargement de la disponibilité…</span>
      <span class="frise-survol" id="frise-survol" aria-live="polite"></span>
    </div>
    <div class="frise" id="frise" role="img" aria-label="Disponibilité des images"
         title="Glisser pour choisir une plage ; cliquer dans la plage chargée pour y sauter">
      <svg id="frise-barres" preserveAspectRatio="none" aria-hidden="true"></svg>
      <div class="frise-sel" id="frise-sel" hidden></div>
      <div class="frise-curseur" id="frise-curseur" hidden></div>
    </div>
    <div class="frise-axe" id="frise-axe" aria-hidden="true"></div>
    <form class="range" id="hist-form">
      <label>Début<input type="datetime-local" id="hist-start" step="60" required></label>
      <label>Fin<input type="datetime-local" id="hist-end" step="60" required></label>
      <button class="btn" type="submit">Afficher</button>
      <span class="presets" id="hist-presets">
        <button class="speed" type="button" data-s="3600">1 h</button>
        <button class="speed" type="button" data-s="21600">6 h</button>
        <button class="speed" type="button" data-s="86400">24 h</button>
        <button class="speed" type="button" data-s="0">Tout</button>
      </span>
      <span class="note" id="hist-note"></span>
    </form>
  </div>
<?php endif; ?>

  <!-- Contrôles du lecteur (Timelapse et Historique) -->
  <div class="controls only-player">
    <div class="row transport">
      <button class="ctrl" id="tl-prev" title="Image précédente (←)" aria-label="Image précédente"><svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6 6h2v12H6zM18 6v12l-9-6z"/></svg></button>
      <button class="ctrl play" id="tl-play" title="Lecture / Pause (Espace)" aria-label="Lecture / Pause">
        <svg class="ico ico-play" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
        <svg class="ico ico-pause" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6 5h4v14H6zM14 5h4v14h-4z"/></svg>
      </button>
      <button class="ctrl" id="tl-next" title="Image suivante (→)" aria-label="Image suivante"><svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M16 6h2v12h-2zM6 6v12l9-6z"/></svg></button>
      <input class="timeline" id="tl-slider" type="range" min="0" max="0" value="0" step="1">
      <span class="pos" id="tl-counter">0 / 0</span>
    </div>
    <div class="row opts">
      <span class="lbl">Vitesse</span>
      <span class="speeds" id="tl-speeds">
        <button class="speed" data-x="1">×1</button>
        <button class="speed active" data-x="2">×2</button>
        <button class="speed" data-x="4">×4</button>
        <button class="speed" data-x="8">×8</button>
      </span>
      <button class="speed" id="tl-loop" title="À la fin : rejouer en boucle au lieu de revenir au direct"><svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M7 7h10v3l4-4-4-4v3H5v6h2V7zm10 10H7v-3l-4 4 4 4v-3h12v-6h-2v4z"/></svg>Boucle</button>
      <span class="spacer"></span>
      <a class="btn secondary" id="tl-download" href="#" download title="Télécharger l'image affichée"><svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M5 20h14v-2H5v2zM19 9h-4V3H9v6H5l7 7 7-7z"/></svg>Image</a>
      <button class="btn secondary" id="tl-live" title="Revenir au direct (L)"><svg class="ico" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>Revenir au direct</button>
    </div>
  </div>

  <div class="api only-live<?= $ui['admin'] ? ' admin-only' : '' ?>">
    <span class="api-label">URL stable de la dernière image (pour applis)
      <span class="api-status" id="copy-status" aria-live="polite"></span></span>
<?php if ($ui['token'] !== null): ?>
    <span class="api-warn">Elle contient votre jeton d'accès : ne la publiez pas (site public, réseau social).</span>
<?php endif; ?>
    <div class="api-row">
      <code id="apiurl">latest.php</code>
      <button id="copy" type="button" title="Copier l'URL" aria-label="Copier l'URL">
        <svg class="ico ico-copy" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M16 1H4a2 2 0 0 0-2 2v14h2V3h12V1zm3 4H8a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2zm0 16H8V7h11v14z"/></svg>
        <svg class="ico ico-check" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z"/></svg>
      </button>
    </div>
  </div>

<?php if ($ui['original'] || $ui['admin'] || $ui['forget']): ?>
  <div class="tools">
<?php if ($ui['original']): ?>
    <button class="btn secondary<?= $ui['admin'] ? ' admin-only' : '' ?>" id="mask-toggle" type="button" aria-pressed="false"></button>
<?php endif; ?>
<?php if ($ui['admin']): ?>
    <a class="btn secondary admin-only" href="mask.php">Éditeur de masque</a>
    <a class="btn secondary admin-only" href="reperes.php">Éditeur de repères</a>
<?php endif; ?>
<?php if ($ui['forget']): ?>
    <a class="btn secondary" href="?oublier=1" title="Efface l'accès mémorisé sur cet appareil">Oublier ce lien</a>
<?php endif; ?>
  </div>
<?php endif; ?>
</main>

<footer><?= $h(SITE_FOOTER) ?><?php if ($ui['admin']): ?><button class="admin-link" id="admin-link" type="button" aria-expanded="false">Admin</button><?php endif; ?></footer>

<script>
(() => {
  "use strict";

  // Réglages injectés depuis config.php (voir config.example.php).
  const REFRESH_MS    = <?= json_encode(REFRESH_MS) ?>;   // cadence de l'image live
  const LIST_MS       = <?= json_encode(LIST_MS) ?>;   // cadence de la liste (timelapse)
  const BASE_FPS      = <?= json_encode(BASE_FPS) ?>;       // images/s à ×1 (×2/×4/×8 multiplient)
  const WARN_STALE_S  = <?= json_encode(WARN_STALE_S) ?>;     // seuil d'alerte image périmée
  const WINDOW_LABEL  = <?= json_encode($windowLabel) ?>; // libellé de la fenêtre timelapse
  const SITE_TZ       = <?= json_encode(SITE_TIMEZONE) ?>;   // fuseau des plages de l'historique
  // Droits du jeton (affichage seulement : chaque endpoint revérifie).
  // JSON_HEX_* : rien dans ces valeurs ne peut fermer le <script>.
  const UI = <?= json_encode($ui, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  // Repères de visibilité (triés par distance) et cadrage de la manche à air.
  const REPERES = <?= json_encode(['points' => $reperes['points'], 'manche' => $reperes['manche']],
      JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PRESERVE_ZERO_FRACTION) ?>;

  // Le jeton a été déposé en cookie : on le retire de la barre d'adresse (et
  // de l'historique du navigateur), pour qu'il ne finisse ni dans une capture
  // d'écran ni dans un lien recopié.
  {
    const u = new URL(location.href);
    if (u.searchParams.has('t')) {
      u.searchParams.delete('t');
      history.replaceState(null, '', u.pathname + (u.search || '') + u.hash);
    }
  }

  const body   = document.body;
  const photo  = document.getElementById('photo');
  const frame  = document.getElementById('frame');
  const stamp  = document.getElementById('stamp');
  const agoEl  = document.getElementById('ago');
  const apiurl = document.getElementById('apiurl');

  // URL « jolie » affichée aux applis tierces : latest.jpg, réécrite vers
  // latest.php par .htaccess en prod (Apache). En interne la page appelle
  // toujours latest.php, qui marche partout — y compris en dev sans Apache.
  const absLatestUrl = new URL('latest.jpg', location.href);
  absLatestUrl.search = '';
  absLatestUrl.hash = '';
  if (UI.token) absLatestUrl.searchParams.set('t', UI.token);
  const absLatest = absLatestUrl.href;
  apiurl.textContent = absLatest;

  let lastTs = null;          // epoch de la dernière image connue
  let images = [];            // liste timelapse [{url, ts, time}], ancien → récent
  let serverSkew = 0;         // (serveur now) - (local now), pour estimer l'heure serveur

  const warnEl  = document.getElementById('warn');
  const warnTxt = document.getElementById('warn-text');

  // Heure serveur estimée (epoch s), robuste à une horloge client décalée.
  const serverNow = () => Math.floor(Date.now() / 1000) + serverSkew;

  // --- Préférences timelapse persistées (localStorage) ---
  // localStorage peut être indisponible (navigation privée stricte) : tout
  // accès passe par loadPref/savePref qui dégradent en silence.
  const SPEEDS = [1, 2, 4, 8];
  function loadPref(key) {
    try { return localStorage.getItem(key); } catch (e) { return null; }
  }
  function savePref(key, val) {
    try { localStorage.setItem(key, val); } catch (e) { /* stockage indisponible */ }
  }

  // --- Timelapse state ---
  let idx = 0;                // index courant dans images[]
  let playing = false;
  let speed = 2;              // défaut ×2 ; valeur stockée validée contre SPEEDS
  let loop = false;           // fin de séquence : boucle (true) ou retour Live
  let playTimer = null;
  let emptyLabel = 'Aucune image sur les dernières ' + WINDOW_LABEL;

  // --- Masque : original ou version masquée (jetons unmasked/admin) ---
  // Par défaut la vue masquée, comme un adhérent, à chaque ouverture : le
  // choix n'est PAS mémorisé, pour que la page ne trahisse pas des droits
  // élevés à qui regarde l'écran. `o` est toujours explicite dans l'URL, pour
  // qu'une même URL ne désigne jamais deux contenus différents dans le cache
  // du navigateur.
  let showMasked = true;
  const oParam = () => UI.original ? (showMasked ? '&o=0' : '&o=1') : '';
  const latestSrc = () => 'latest.php?_=' + Date.now() + oParam();
  const frameSrc = (im) => im.url + oParam();
  const fileName = (ts) => {
    const p = tzParts(ts);
    return 'webcam_' + p.date.replaceAll('-', '') + '_' + p.hms.replaceAll(':', '')
      + (UI.original && !showMasked ? '' : '_masque') + '.jpg';
  };

  // Date et heure d'un epoch dans le fuseau du site (celui du serveur), pas
  // celui du navigateur : les plages de l'historique s'expriment dans ce
  // fuseau.
  const tzFmt = new Intl.DateTimeFormat('en-GB', {
    timeZone: SITE_TZ, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'
  });
  function tzParts(ts) {
    const o = {};
    for (const p of tzFmt.formatToParts(new Date(ts * 1000))) o[p.type] = p.value;
    return { date: `${o.year}-${o.month}-${o.day}`, hm: `${o.hour}:${o.minute}`,
             hms: `${o.hour}:${o.minute}:${o.second}` };
  }

  function fmt(ts) {
    return new Date(ts * 1000).toLocaleString('fr-FR', {
      day: '2-digit', month: '2-digit', year: 'numeric',
      hour: '2-digit', minute: '2-digit', second: '2-digit'
    });
  }
  const mode = () => body.dataset.mode;

  // ---- Récupération de la liste (partagée live + timelapse) ----
  let days = [];              // jours disponibles (droit history)
  let lastData = null;        // dernière réponse JSON (pour l'historique)
  async function fetchList(query = '') {
    try {
      const r = await fetch('images.php' + query, { cache: 'no-store' });
      const data = await r.json();
      if (!r.ok) throw new Error(data.error || String(r.status));
      lastData = data;
      if (Array.isArray(data.days)) days = data.days;
      if (data.dispo) { dispo = data.dispo; renderFrise(); }
      images = data.images || [];
      if (typeof data.now === 'number') {
        serverSkew = data.now - Math.floor(Date.now() / 1000);
      }
      // last_ts reflète la dernière image même si la liste est tronquée.
      lastTs = data.last_ts ?? (images.length ? images[images.length - 1].ts : null);
      updateWarn();
      return true;
    } catch (e) {
      return false;
    }
  }

  // Bandeau d'alerte si la dernière image est trop vieille (cam HS ?).
  // Visible en live et en timelapse, qui rafraîchissent last_ts. Pas en
  // historique : rien n'y repolle, last_ts s'y fige et l'alerte serait fausse.
  function updateWarn() {
    if (lastTs === null || mode() === 'history') { warnEl.classList.remove('show'); return; }
    const age = serverNow() - lastTs;
    if (age > WARN_STALE_S) {
      const mn = Math.floor(age / 60);
      warnTxt.textContent =
        `Dernière image il y a ${mn} min (${fmt(lastTs)}) — `
        + `la caméra ne répond peut-être plus.`;
      warnEl.classList.add('show');
    } else {
      warnEl.classList.remove('show');
    }
  }

  // =================== MODE LIVE ===================
  const dlLive = document.getElementById('download');
  const dlFrame = document.getElementById('tl-download');
  async function refreshLive() {
    // Même URL pour l'affichage et le téléchargement : un second cache-buster
    // ferait télécharger une image plus récente que celle à l'écran.
    const src = latestSrc();
    photo.src = src;
    dlLive.href = src;
    await fetchList();
    if (lastTs !== null) {
      stamp.textContent = fmt(lastTs);
      dlLive.download = fileName(lastTs);
    }
  }

  function tickAgo() {
    updateWarn(); // réévalue la fraîcheur chaque seconde, dans les deux modes
    if (mode() !== 'live' || lastTs === null) { agoEl.textContent = ''; return; }
    const s = Math.max(0, serverNow() - lastTs);
    agoEl.textContent = s < 60 ? `· il y a ${s}s` : `· il y a ${Math.floor(s/60)} min`;
  }

  // =================== MODE TIMELAPSE ===================
  function showFrame(i) {
    if (!images.length) {
      stamp.textContent = emptyLabel;
      dlFrame.hidden = true;
      document.getElementById('pos').textContent = '';
      document.getElementById('tl-counter').textContent = '0 / 0';
      if (UI.history) drawCursor();
      return;
    }
    idx = Math.max(0, Math.min(i, images.length - 1));
    const im = images[idx];
    photo.src = frameSrc(im);
    dlFrame.hidden = false;
    dlFrame.href = frameSrc(im);
    dlFrame.download = fileName(im.ts);
    stamp.textContent = fmt(im.ts);
    posText();
    document.getElementById('tl-counter').textContent = `${idx + 1} / ${images.length}`;
    const slider = document.getElementById('tl-slider');
    slider.max = String(images.length - 1);
    slider.value = String(idx);
    if (UI.history) drawCursor();
  }

  // --- Préchargement : la lecture n'avance que sur des images prêtes ---
  // Changer photo.src annule le chargement en cours : si le serveur masque
  // moins vite que la cadence, chaque image serait abandonnée avant d'arriver
  // et l'écran se figerait. On charge donc quelques images d'avance en
  // parallèle (objets Image hors DOM) et un tic du minuteur dont l'image
  // suivante n'est pas prête ne fait rien : la lecture ralentit au lieu de
  // sauter. Une image en erreur compte comme prête (l'écran le signale).
  const PRELOAD_AHEAD = 4;
  const PRELOAD_KEEP  = 48;   // entrées gardées (le cache HTTP fait le reste)
  const preloads = new Map(); // url -> { img, done }
  function want(url) {
    let e = preloads.get(url);
    if (!e) {
      const img = new Image();
      e = { img, done: false };
      img.onload = img.onerror = () => { e.done = true; };
      img.src = url;
      preloads.set(url, e);
      if (preloads.size > PRELOAD_KEEP) preloads.delete(preloads.keys().next().value);
    }
    return e;
  }
  function preloadFrom(i) {
    for (let k = 0; k < PRELOAD_AHEAD && images.length; k++) {
      let j = i + k;
      if (j >= images.length) { if (!loop) break; j %= images.length; }
      want(frameSrc(images[j]));
    }
  }
  function posText(waiting = false) {
    document.getElementById('pos').textContent = images.length
      ? `image ${idx + 1}/${images.length}` + (waiting ? ' · chargement…' : '') : '';
  }

  function setPlaying(on) {
    playing = on;
    document.getElementById('tl-play').classList.toggle('playing', on);
    if (playTimer) { clearInterval(playTimer); playTimer = null; }
    posText();
    if (on) {
      preloadFrom(idx + 1);
      // Plancher 30 ms (~33 img/s) : laisse passer ×8 (BASE_FPS 4 → 32 img/s)
      // sans le brider, tout en bornant la charge navigateur.
      const period = Math.max(30, 1000 / (BASE_FPS * speed));
      playTimer = setInterval(stepAuto, period);
    }
  }

  // Avance auto ; à la fin → boucle si activée, sinon bascule en mode Live
  // (en historique : simple arrêt, la plage choisie reste à l'écran).
  function stepAuto() {
    let next = idx + 1;
    if (next >= images.length) {
      if (!(loop && images.length > 1)) {
        setPlaying(false);
        if (mode() !== 'history') enterLive();
        return;
      }
      next = 0;
    }
    const ready = want(frameSrc(images[next])).done;
    preloadFrom(next);
    if (!ready) { posText(true); return; }   // on attend l'image, sans sauter
    showFrame(next);
  }

  function setSpeed(x) {
    speed = x;
    document.querySelectorAll('#tl-speeds .speed').forEach(b =>
      b.classList.toggle('active', Number(b.dataset.x) === x));
    savePref('tl-speed', String(x));
    if (playing) setPlaying(true); // recalcule la période
  }

  function setLoop(on) {
    loop = on;
    document.getElementById('tl-loop').classList.toggle('active', on);
    savePref('tl-loop', on ? '1' : '0');
  }

  // ---- Bascule de mode ----
  function setMode(m) {
    setPlaying(false);
    body.dataset.mode = m;
    for (const [id, on] of [['tab-live', m === 'live'], ['tab-timelapse', m === 'timelapse'],
                            ['tab-history', m === 'history']]) {
      const el = document.getElementById(id);
      if (el) el.classList.toggle('active', on);
    }
  }

  async function enterLive() {
    setMode('live');
    await refreshLive();
  }

  async function enterTimelapse() {
    setMode('timelapse');
    emptyLabel = 'Aucune image sur les dernières ' + WINDOW_LABEL;
    const ok = await fetchList();
    showFrame(0);
    if (ok && images.length > 1) setPlaying(true);
  }

  // =================== MODE HISTORIQUE ===================
  // Frise de disponibilité (images.php?dispo=1) + plage libre start/end,
  // éventuellement sur plusieurs jours. Toutes les heures s'expriment dans
  // le fuseau du site (tzParts / tzEpoch), comme côté serveur.
  const histStart = document.getElementById('hist-start');
  const histEnd   = document.getElementById('hist-end');
  const histNote  = document.getElementById('hist-note');
  const friseEl   = document.getElementById('frise');
  const friseSvg  = document.getElementById('frise-barres');
  const friseSel  = document.getElementById('frise-sel');
  const friseCur  = document.getElementById('frise-curseur');
  const friseAxe  = document.getElementById('frise-axe');
  const friseRes  = document.getElementById('frise-resume');
  const friseHov  = document.getElementById('frise-survol');
  let dispo = null;           // {start, bucket, counts[], total, first_ts, last_ts}
  let selRange = null;        // [début, fin] (epoch) de la plage chargée

  // Epoch d'une date-heure locale du site « AAAA-MM-JJTHH:MM » (inverse de
  // tzParts) : on part de la lecture UTC et on corrige du décalage observé,
  // deux passes suffisent même autour d'un changement d'heure.
  const utcOf = (date, hms) => {
    const [y, mo, d] = date.split('-').map(Number);
    const [h, mi, se = 0] = hms.split(':').map(Number);
    return Date.UTC(y, mo - 1, d, h, mi, se) / 1000;
  };
  function tzEpoch(v) {
    const m = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})$/.exec(v || '');
    if (!m) return null;
    const want = utcOf(m[1], m[2]);
    let ts = want;
    for (let k = 0; k < 2; k++) {
      const p = tzParts(ts);
      ts += want - utcOf(p.date, p.hms);
    }
    return ts;
  }
  const tzLocal = (ts) => { const p = tzParts(ts); return p.date + 'T' + p.hm; };
  const dayLabel = (date) => date.slice(8, 10) + '/' + date.slice(5, 7);
  function durLabel(s) {
    s = Math.max(0, Math.round(s / 60)) * 60;
    const d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), mn = Math.floor(s % 3600 / 60);
    const out = [];
    if (d) out.push(d + ' j');
    if (h) out.push(h + ' h');
    if (mn && !d) out.push(mn + ' min');
    return out.length ? out.join(' ') : 'moins d’1 min';
  }

  // Étendue de la frise et conversions position ↔ temps.
  const friseT0 = () => dispo.start;
  const friseT1 = () => dispo.start + dispo.counts.length * dispo.bucket;
  const pct = (ts) => Math.max(0, Math.min(100, (ts - friseT0()) / (friseT1() - friseT0()) * 100));
  function tAt(clientX) {
    const r = friseEl.getBoundingClientRect();
    const f = Math.max(0, Math.min(1, (clientX - r.left) / r.width));
    return Math.round(friseT0() + f * (friseT1() - friseT0()));
  }
  const hasDispo = () => dispo && dispo.counts.length > 0;

  function renderFrise() {
    if (!hasDispo()) {
      friseSvg.innerHTML = '';
      friseAxe.innerHTML = '';
      friseRes.textContent = 'Aucune image conservée.';
      drawSel(); drawCursor();
      return;
    }
    const c = dispo.counts, n = c.length, max = Math.max(...c);
    // Trou = tranche vide plus longue que 3 intervalles habituels entre
    // images (sinon une caméra lente ferait des « trous » à chaque tranche).
    const step = dispo.total > 1 ? (dispo.last_ts - dispo.first_ts) / (dispo.total - 1) : 0;
    let parts = '', gaps = 0, longest = 0, run = 0;
    for (let i = 0; i <= n; i++) {
      if (i < n && c[i] === 0) { run++; continue; }
      if (run && run * dispo.bucket > 3 * step) { gaps++; longest = Math.max(longest, run); }
      run = 0;
      if (i === n) break;
      const h = Math.max(8, c[i] / max * 100);
      parts += `<rect class="plein" x="${i}" y="0" width="1" height="100"/>`
             + `<rect class="barre" x="${i}" y="${100 - h}" width="1" height="${h}"/>`;
    }
    friseSvg.setAttribute('viewBox', `0 0 ${n} 100`);
    friseSvg.innerHTML = parts;
    friseRes.textContent = `${dispo.total} images, du ${fmt(dispo.first_ts)} au ${fmt(dispo.last_ts)}`
      + ` · tranches de ${durLabel(dispo.bucket)} · `
      + (gaps ? `${gaps} trou${gaps > 1 ? 's' : ''} (le plus long : ${durLabel(longest * dispo.bucket)})`
              : 'aucun trou');
    friseEl.setAttribute('aria-label', 'Disponibilité des images : ' + friseRes.textContent);
    renderAxe();
    drawSel(); drawCursor();
  }

  // Graduations : heures locales espacées selon la largeur, et un repère
  // par jour (à minuit). Au-delà de quelques jours, jours seuls.
  function renderAxe() {
    const t0 = friseT0(), t1 = friseT1(), span = t1 - t0;
    const maxTicks = Math.max(2, Math.floor(friseEl.clientWidth / 70));
    const hourSteps = [1, 2, 3, 6, 12];
    const hs = hourSteps.find(k => span / (k * 3600) <= maxTicks);
    const dayEvery = Math.max(1, Math.ceil(span / 86400 / maxTicks));
    let html = '', dayIdx = 0, lastDay = null;
    // Première heure pleine locale à partir de t0.
    let t = tzEpoch(tzParts(t0).date + 'T' + tzParts(t0).hm.slice(0, 2) + ':00');
    if (t < t0) t += 3600;
    const first = tzParts(t0).date;
    html += `<span class="jour" style="left:0%">${dayLabel(first)}</span>`;
    lastDay = first;
    for (; t < t1; t += 3600) {
      const p = tzParts(t), h = Number(p.hm.slice(0, 2)), x = pct(t);
      if (x > 96) break;
      if (p.date !== lastDay) {
        lastDay = p.date;
        if (dayIdx++ % dayEvery === 0 && x > 6) html += `<span class="jour" style="left:${x}%">${dayLabel(p.date)}</span>`;
      }
      if (hs && h % hs === 0) html += `<span style="left:${x}%">${h}h</span>`;
    }
    friseAxe.innerHTML = html;
  }

  function drawSel() {
    if (!hasDispo() || !selRange) { friseSel.hidden = true; return; }
    const a = pct(selRange[0]), b = pct(selRange[1]);
    friseSel.hidden = false;
    friseSel.style.left = a + '%';
    friseSel.style.width = Math.max(.3, b - a) + '%';
  }
  function drawCursor() {
    if (!hasDispo() || mode() !== 'history' || !images.length) { friseCur.hidden = true; return; }
    friseCur.hidden = false;
    friseCur.style.left = pct(images[idx].ts) + '%';
  }

  function hoverInfo(ts) {
    if (!hasDispo()) return '';
    const i = Math.min(dispo.counts.length - 1, Math.floor((ts - dispo.start) / dispo.bucket));
    const a = dispo.start + i * dispo.bucket, b = a + dispo.bucket;
    const pa = tzParts(a), pb = tzParts(b), k = dispo.counts[i];
    return `${dayLabel(pa.date)} ${pa.hm} → ${pb.date === pa.date ? '' : dayLabel(pb.date) + ' '}${pb.hm} · `
      + (k ? `${k} image${k > 1 ? 's' : ''}` : 'aucune image');
  }

  // Plage → champs (à la minute ; la fin inclut sa minute entière, :59).
  function setFields(a, b) {
    histStart.value = tzLocal(a);
    histEnd.value = tzLocal(b);
  }

  // Index de l'image la plus proche de ts dans images[] (trié).
  function nearest(ts) {
    let lo = 0, hi = images.length - 1;
    while (lo < hi) {
      const mid = (lo + hi) >> 1;
      if (images[mid].ts < ts) lo = mid + 1; else hi = mid;
    }
    if (lo > 0 && ts - images[lo - 1].ts < images[lo].ts - ts) lo--;
    return lo;
  }

  // Glisser = nouvelle plage ; clic dans la plage chargée = saut dans la
  // lecture ; clic ailleurs = une heure centrée sur le clic.
  if (UI.history) {
    let drag = null;
    friseEl.addEventListener('pointerdown', (e) => {
      if (!hasDispo() || e.button > 0) return;
      friseEl.setPointerCapture(e.pointerId);
      drag = { x0: e.clientX, t0: tAt(e.clientX), moved: false };
    });
    friseEl.addEventListener('pointermove', (e) => {
      if (!hasDispo()) return;
      const t = tAt(e.clientX);
      friseHov.textContent = hoverInfo(t);
      if (!drag) return;
      if (Math.abs(e.clientX - drag.x0) > 4) drag.moved = true;
      if (drag.moved) {
        selRange = [Math.min(drag.t0, t), Math.max(drag.t0, t)];
        setFields(selRange[0], selRange[1]);
        drawSel();
      }
    });
    friseEl.addEventListener('pointerleave', () => { if (!drag) friseHov.textContent = ''; });
    friseEl.addEventListener('pointercancel', () => { drag = null; });
    friseEl.addEventListener('pointerup', (e) => {
      if (!drag) return;
      const d = drag; drag = null;
      const t = tAt(e.clientX);
      if (d.moved) { setPlaying(false); loadHistory(); return; }
      if (selRange && images.length && t >= selRange[0] && t <= selRange[1]) {
        showFrame(nearest(t));
        return;
      }
      const a = Math.max(friseT0(), Math.min(t - 1800, friseT1() - 3600));
      setFields(a, a + 3540);
      setPlaying(false);
      loadHistory();
    });
    window.addEventListener('resize', () => { if (mode() === 'history' && hasDispo()) renderAxe(); });

    // Raccourcis : les N dernières heures de l'archive, ou tout.
    document.querySelectorAll('#hist-presets .speed').forEach(b => b.addEventListener('click', () => {
      if (!hasDispo()) return;
      const s = Number(b.dataset.s), end = dispo.last_ts;
      setFields(s ? Math.max(dispo.first_ts, end - s + 60) : dispo.first_ts, end);
      setPlaying(false);
      loadHistory();
    }));
  }

  async function enterHistory() {
    setMode('history');
    emptyLabel = 'Aucune image sur cette plage';
    images = [];
    showFrame(0);
    // Premier passage : plage par défaut, la dernière heure de l'archive.
    if (!histStart.value) {
      await fetchList('?dispo=1');
      if (hasDispo()) {
        const end = dispo.last_ts;
        setFields(Math.max(dispo.first_ts, end - 3540), end);
      }
    }
    if (histStart.value) await loadHistory();
  }

  async function loadHistory() {
    const a = tzEpoch(histStart.value), b = tzEpoch(histEnd.value);
    if (a === null || b === null || b < a) {
      histNote.textContent = 'La fin doit suivre le début.';
      return;
    }
    selRange = [a, b + 59];
    drawSel();
    // La frise est relue à chaque plage : elle suit les images arrivées
    // depuis l'ouverture de l'onglet.
    const q = new URLSearchParams({ start: histStart.value, end: histEnd.value, dispo: '1' });
    histNote.textContent = 'Chargement…';
    const ok = await fetchList('?' + q.toString());
    const sur = ` (${durLabel(b + 60 - a)})`;
    if (!ok) {
      images = [];
      histNote.textContent = 'Plage invalide (la fin doit suivre le début).';
    } else if (lastData && lastData.sampled) {
      histNote.textContent = `${images.length} images réparties sur les ${lastData.sampled} de la plage${sur}.`;
    } else {
      histNote.textContent = images.length ? `${images.length} images${sur}.` : `Aucune image sur cette plage${sur}.`;
    }
    emptyLabel = 'Aucune image sur cette plage';
    showFrame(0);
    if (images.length > 1) setPlaying(true);
  }

  if (UI.history) {
    document.getElementById('tab-history').addEventListener('click', enterHistory);
    document.getElementById('hist-form').addEventListener('submit', (e) => {
      e.preventDefault();
      setPlaying(false);
      loadHistory();
    });
  }

  // =================== MASQUE / ORIGINAL ===================
  const maskBtn = document.getElementById('mask-toggle');
  function renderMaskBtn() {
    if (!maskBtn) return;
    maskBtn.textContent = showMasked ? 'Vue adhérents (masquée)' : 'Vue originale (sans masque)';
    maskBtn.setAttribute('aria-pressed', String(showMasked));
    maskBtn.classList.toggle('on', showMasked);
  }
  if (maskBtn) {
    maskBtn.addEventListener('click', () => {
      showMasked = !showMasked;
      renderMaskBtn();
      if (mode() === 'live') refreshLive(); else showFrame(idx);
    });
    renderMaskBtn();
  }

  // =================== MODE DISCRET (ADMIN) ===================
  // Les contrôles admin sont cachés à l'ouverture ; le lien « Admin » du pied
  // de page les révèle. Les refermer rend l'aspect adhérent : vue masquée,
  // retour au direct si on était dans l'historique. Rien n'est mémorisé.
  const adminLink = document.getElementById('admin-link');
  function setAdminOpen(open) {
    document.body.classList.toggle('admin-open', open);
    adminLink.setAttribute('aria-expanded', String(open));
    adminLink.textContent = open ? 'Masquer l\u2019admin' : 'Admin';
    if (open) return;
    if (mode() === 'history') enterLive();
    if (UI.original && !showMasked) {
      showMasked = true;
      renderMaskBtn();
      if (mode() === 'live') refreshLive(); else showFrame(idx);
    }
  }
  if (adminLink) {
    adminLink.addEventListener('click', () =>
      setAdminOpen(!document.body.classList.contains('admin-open')));
  }

  // Rattrapage timelapse : recharge la liste périodiquement. Si on est à la
  // fin, on suit les nouvelles images ; sinon on garde la position.
  async function refreshTimelapseList() {
    const atEnd = idx >= images.length - 1;
    const prevLen = images.length;
    await fetchList();
    if (atEnd && images.length > prevLen) showFrame(images.length - 1);
    else showFrame(idx); // ré-applique bornes/slider si la liste a bougé
  }

  // ---- Câblage ----
  photo.addEventListener('load',  () => frame.classList.remove('error'));

  // ---- Repères de visibilité et vignette de la manche à air ----
  const rpLayer = document.getElementById('reperes');
  const wsBox = document.getElementById('ws');
  const rpToggle = document.getElementById('rp-toggle');
  const kmLabel = (km) => String(km).replace('.', ',') + ' km';
  if (rpLayer) {
    REPERES.points.forEach((p, i) => {
      const d = document.createElement('div');
      d.className = 'rp' + (p.x > 70 ? ' gauche' : '');
      d.style.left = p.x + '%';
      d.style.top = p.y + '%';
      d.dataset.i = i;
      const lab = document.createElement('span');
      const nom = Object.assign(document.createElement('span'), { className: 'nom', textContent: p.nom + ' ' });
      // Libellé dans un seul span positionné : le nom s'efface sur petit écran, la distance reste.
      lab.append(nom, document.createTextNode(kmLabel(p.km)));
      d.append(lab);
      rpLayer.append(d);
    });
  }
  // Le calque suit la partie réellement peinte de l'image (object-fit: contain).
  function placeReperes() {
    if (!rpLayer || !photo.naturalWidth) return;
    const f = frame.getBoundingClientRect(), r = photo.getBoundingClientRect();
    const s = Math.min(r.width / photo.naturalWidth, r.height / photo.naturalHeight);
    const w = photo.naturalWidth * s, hh = photo.naturalHeight * s;
    Object.assign(rpLayer.style, { left: (r.left - f.left + (r.width - w) / 2) + 'px',
      top: (r.top - f.top + (r.height - hh) / 2) + 'px', width: w + 'px', height: hh + 'px' });
    rpLayer.classList.toggle('etroit', w < 560);
  }
  // Vignette : découpe de l'image déjà chargée, sans requête de plus.
  function drawWindsock() {
    if (!wsBox || !photo.naturalWidth || frame.classList.contains('error')) return;
    const m = REPERES.manche, c = document.getElementById('ws-canvas');
    const sw = m.w / 100 * photo.naturalWidth, sh = m.h / 100 * photo.naturalHeight;
    c.width = Math.max(1, Math.round(Math.min(1000, sw * 4)));
    c.height = Math.max(1, Math.round(c.width * sh / sw));
    c.getContext('2d').drawImage(photo, m.x / 100 * photo.naturalWidth, m.y / 100 * photo.naturalHeight,
      sw, sh, 0, 0, c.width, c.height);
    wsBox.hidden = false;
  }
  function setReperes(on) {
    body.classList.toggle('sans-reperes', !on);
    if (rpToggle) rpToggle.setAttribute('aria-pressed', String(on));
    savePref('reperes', on ? '1' : '0');
  }
  if (rpToggle) {
    setReperes(loadPref('reperes') !== '0');   // affichés par défaut
    rpToggle.addEventListener('click', () => setReperes(body.classList.contains('sans-reperes')));
    photo.addEventListener('load', () => { placeReperes(); drawWindsock(); });
    window.addEventListener('resize', placeReperes);
    document.addEventListener('fullscreenchange', () => requestAnimationFrame(placeReperes));
    document.addEventListener('webkitfullscreenchange', () => requestAnimationFrame(placeReperes));
    if (photo.complete) { placeReperes(); drawWindsock(); }
  }
  // Légende : un clic fait clignoter le repère sur l'image.
  document.getElementById('legende')?.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-i]');
    if (!b || !rpLayer) return;
    setReperes(true);
    const d = rpLayer.querySelector(`.rp[data-i="${b.dataset.i}"]`);
    d.classList.remove('flash');
    void d.offsetWidth;   // relance l'animation
    d.classList.add('flash');
  });
  photo.addEventListener('error', () => frame.classList.add('error'));

  document.getElementById('tab-live').addEventListener('click', enterLive);
  document.getElementById('tab-timelapse').addEventListener('click', enterTimelapse);

  document.getElementById('refresh').addEventListener('click', refreshLive);

  document.getElementById('tl-play').addEventListener('click', () => setPlaying(!playing));
  document.getElementById('tl-prev').addEventListener('click', () => { setPlaying(false); showFrame(idx - 1); });
  document.getElementById('tl-next').addEventListener('click', () => { setPlaying(false); showFrame(idx + 1); });
  document.getElementById('tl-live').addEventListener('click', enterLive);
  document.getElementById('tl-slider').addEventListener('input', (e) => {
    setPlaying(false);
    showFrame(Number(e.target.value));
  });
  document.getElementById('tl-speeds').addEventListener('click', (e) => {
    const b = e.target.closest('.speed');
    if (b) setSpeed(Number(b.dataset.x));
  });
  document.getElementById('tl-loop').addEventListener('click', () => setLoop(!loop));

  // ---- Plein écran (sur le cadre image) ----
  // Bouton caché si l'API manque (Safari iPhone n'a pas le plein écran
  // d'élément) : mieux vaut pas de bouton qu'un bouton mort.
  const fsBtn = document.getElementById('fs');
  const fsElement = () => document.fullscreenElement || document.webkitFullscreenElement || null;
  const fsEnabled = document.fullscreenEnabled || document.webkitFullscreenEnabled;
  function toggleFullscreen() {
    if (!fsEnabled) return;
    if (fsElement()) {
      (document.exitFullscreen || document.webkitExitFullscreen).call(document);
    } else {
      const req = frame.requestFullscreen || frame.webkitRequestFullscreen;
      // Promesse sous Chrome/Firefox, undefined sous l'ancien WebKit.
      const p = req.call(frame);
      if (p && p.catch) p.catch(() => {});
    }
  }
  function onFsChange() {
    const on = fsElement() === frame;
    frame.classList.toggle('is-fs', on);
    fsBtn.title = on ? 'Quitter le plein écran (F)' : 'Plein écran (F)';
    fsBtn.setAttribute('aria-label', on ? 'Quitter le plein écran' : 'Plein écran');
  }
  if (fsEnabled) {
    fsBtn.hidden = false;
    fsBtn.addEventListener('click', toggleFullscreen);
    document.addEventListener('fullscreenchange', onFsChange);
    document.addEventListener('webkitfullscreenchange', onFsChange);
  }

  // ---- Raccourcis clavier ----
  // Espace : lecture/pause, ←/→ : image précédente/suivante (lecteur),
  // L : retour au direct, F : plein écran. Ignorés dans un champ de saisie
  // (formulaire Historique, slider qui gère déjà ses flèches) et avec un
  // modificateur, pour ne pas voler les raccourcis du navigateur.
  const inPlayer = () => mode() === 'timelapse' || mode() === 'history';
  function stepBy(d) {
    if (!inPlayer() || !images.length) return;
    setPlaying(false);
    showFrame(idx + d);
  }
  document.addEventListener('keydown', (e) => {
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    const t = e.target;
    if (t && (t.isContentEditable || /^(INPUT|SELECT|TEXTAREA)$/.test(t.tagName))) return;
    switch (e.key) {
      case ' ':
        // Même sur un bouton focalisé : sinon Espace recliquerait le dernier
        // bouton touché (vitesse, boucle…) au lieu de mettre en pause.
        if (!inPlayer()) return;
        e.preventDefault();
        if (images.length > 1) setPlaying(!playing);
        break;
      case 'ArrowLeft':  if (inPlayer()) { e.preventDefault(); stepBy(-1); } break;
      case 'ArrowRight': if (inPlayer()) { e.preventDefault(); stepBy(1); } break;
      case 'l': case 'L': if (mode() !== 'live') enterLive(); break;
      case 'f': case 'F': toggleFullscreen(); break;
      case 'r': case 'R': if (rpToggle) rpToggle.click(); break;
    }
  });
  // Un bouton s'active sur keyup (Espace) : on l'empêche aussi, sinon le
  // bouton focalisé serait recliqué en plus de la pause.
  document.addEventListener('keyup', (e) => {
    if (e.key === ' ' && inPlayer() && e.target && /^(BUTTON|A)$/.test(e.target.tagName)) {
      e.preventDefault();
    }
  });

  // ---- Glisser au doigt sur l'image (lecteur) ----
  // Vers la gauche : image suivante ; vers la droite : précédente. Un geste
  // surtout vertical reste un défilement de page (touch-action: pan-y).
  let swipe = null;
  frame.addEventListener('touchstart', (e) => {
    swipe = (e.touches.length === 1 && inPlayer())
      ? { x: e.touches[0].clientX, y: e.touches[0].clientY } : null;
  }, { passive: true });
  frame.addEventListener('touchmove', (e) => {
    if (e.touches.length > 1) swipe = null; // pincement : pas un glissé
  }, { passive: true });
  frame.addEventListener('touchend', (e) => {
    if (!swipe) return;
    const p = e.changedTouches[0];
    const dx = p.clientX - swipe.x, dy = p.clientY - swipe.y;
    swipe = null;
    if (Math.abs(dx) >= 40 && Math.abs(dx) > 1.5 * Math.abs(dy)) stepBy(dx < 0 ? 1 : -1);
  }, { passive: true });

  // API clipboard absente hors contexte sécurisé (HTTP) et sur vieux
  // navigateurs : on cache le bouton plutôt que de le laisser mort.
  // L'URL reste copiable à la main (user-select: all sur le <code>).
  const copyBtn    = document.getElementById('copy');
  const copyStatus = document.getElementById('copy-status');
  if (!navigator.clipboard || !navigator.clipboard.writeText) {
    copyBtn.hidden = true;
  }
  let copyTimer = null;
  copyBtn.addEventListener('click', async () => {
    let ok = true;
    try { await navigator.clipboard.writeText(absLatest); }
    catch (e) { ok = false; }
    copyBtn.classList.toggle('ok', ok);
    copyStatus.textContent = ok ? 'Copié ✓' : 'Échec de la copie';
    copyStatus.classList.toggle('err', !ok);
    if (copyTimer) clearTimeout(copyTimer);
    copyTimer = setTimeout(() => {
      copyBtn.classList.remove('ok');
      copyStatus.textContent = '';
    }, 1500);
  });

  // ---- Démarrage ----
  // Restaure les préférences timelapse de la visite précédente (valeurs
  // validées : vitesse contre SPEEDS, boucle ramenée à un booléen).
  const storedSpeed = Number(loadPref('tl-speed'));
  if (SPEEDS.includes(storedSpeed)) speed = storedSpeed;
  setSpeed(speed);
  setLoop(loadPref('tl-loop') === '1');

  // Deep-link optionnel : ?mode=timelapse (ou history) ouvre directement ce mode.
  const startMode = new URLSearchParams(location.search).get('mode');
  if (startMode === 'timelapse') {
    enterTimelapse();
  } else if (startMode === 'history' && UI.history) {
    if (adminLink) setAdminOpen(true);
    enterHistory();
  } else {
    refreshLive();
  }
  // Deux cadences distinctes, comme annoncé en config : REFRESH_MS pilote
  // l'image live (rechargée avec son horodatage, les deux vont ensemble),
  // LIST_MS le rattrapage de la liste du timelapse. Chaque timer ne fait rien
  // dans l'autre mode — inutile de solliciter le serveur pour une vue cachée.
  // Onglet caché (mobile en veille, onglet oublié) : aucune requête. Au
  // retour, mise à jour immédiate plutôt qu'au prochain tick.
  setInterval(() => { if (!document.hidden && mode() === 'live') refreshLive(); }, REFRESH_MS);
  setInterval(() => { if (!document.hidden && mode() === 'timelapse') refreshTimelapseList(); }, LIST_MS);
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) return;
    if (mode() === 'live') refreshLive();
    else if (mode() === 'timelapse') refreshTimelapseList();
  });
  setInterval(tickAgo, 1000);
})();
</script>
</body>
</html>
