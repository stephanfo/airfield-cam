<?php
/**
 * mask.php — éditeur visuel du masque de confidentialité (droit `admin`).
 *
 * Affiche la dernière image ORIGINALE, permet d'y dessiner des polygones
 * (opaques ou floutés), puis les met en service : POST vers cette même page,
 * écrit dans data/mask.json, qui prime sur PRIVACY_MASK (voir lib.php).
 * Un masque vide est refusé : seul config.php peut retirer le masque.
 * Le bloc `const PRIVACY_MASK = [...]` reste proposé, pour une copie dans
 * config.php.
 *
 * Sans le droit `admin` : 404, comme une URL inexistante.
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

$rights = access_require();
if (!$rights['admin']) {
    access_not_found();
}

/**
 * Enregistrement du masque (POST JSON depuis cette page), anti-CSRF compris
 * (voir admin_json_input).
 */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $zones = mask_normalize(admin_json_input());
    if ($zones === null) {
        json_reply(422, ['error' => 'Masque invalide ou vide. Pour retirer le masque, passer par config.php.']);
    }
    if (!mask_save($zones)) {
        json_reply(500, ['error' => "Écriture impossible : le dossier data/ doit être inscriptible par PHP."]);
    }
    json_reply(200, ['ok' => true, 'zones' => count($zones)]);
}

$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

header("Content-Security-Policy: default-src 'none'; img-src 'self'; "
    . "script-src 'unsafe-inline'; style-src 'unsafe-inline'; "
    . "connect-src 'self'; base-uri 'none'; form-action 'none'; "
    . "frame-ancestors 'none'");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store, max-age=0');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Masque — <?= $h(SITE_TITLE) ?></title>
<link rel="icon" type="image/png" sizes="32x32" href="favicon.png">
<style>
  /* Couleurs validées par CONFIG_SPEC (règle 'color'), voir index.php. */
  :root {
    --bleu: <?= $h(THEME_COLOR) ?>;
    --vert: <?= $h(THEME_ACCENT) ?>;
    --bg: #f4f6f9; --surface: #fff; --texte: #1b2230; --faible: #5b6675; --bordure: #e2e7ee;
  }
  @media (prefers-color-scheme: dark) {
    :root { --bg: #0d1117; --surface: #161b22; --texte: #e6edf3; --faible: #9aa7b4; --bordure: #2a313c; }
  }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
         background: var(--bg); color: var(--texte); line-height: 1.45; }
  main { max-width: 1200px; margin: 0 auto; padding: 1rem; }
  h1 { font-size: 1.1rem; margin: 0 0 .25rem; color: var(--bleu); }
  p.intro { margin: 0 0 1rem; color: var(--faible); font-size: .9rem; }
  .bar { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; margin-bottom: .75rem; }
  button, select, a.btn {
    font: inherit; font-size: .9rem; font-weight: 600; border-radius: 8px; cursor: pointer;
    border: 1px solid var(--bordure); background: var(--surface); color: var(--texte);
    padding: 0 .8rem; text-decoration: none; touch-action: manipulation;
    /* Hauteur fixe : un <select> ne mesure pas comme un <button> à padding égal. */
    box-sizing: border-box; height: 2.35rem; display: inline-flex; align-items: center;
  }
  button.primary { background: var(--bleu); color: #fff; border-color: transparent; }
  button:disabled { opacity: .45; cursor: default; }
  button.on { outline: 2px solid var(--vert); }
  .status { font-size: .85rem; color: var(--faible); }
  .choix label { font-size: .9rem; font-weight: 600; }
  .choix input[type=range] { flex: 1 1 12rem; max-width: 28rem; accent-color: var(--vert); }
  .stage { position: relative; background: #000; border-radius: 10px; overflow: hidden;
           user-select: none; -webkit-user-select: none; touch-action: none; }
  .stage img { display: block; width: 100%; height: auto; }
  .stage svg { position: absolute; inset: 0; width: 100%; height: 100%; }
  .stage.drawing { cursor: crosshair; }
  .zone { cursor: move; }
  .zone.sel .edge { stroke: var(--vert); stroke-width: 3; }
  .edge { fill: none; stroke: #fff; stroke-width: 1.5; vector-effect: non-scaling-stroke; }
  .vertex { fill: var(--vert); stroke: #000; stroke-width: 1; vector-effect: non-scaling-stroke; cursor: grab; }
  .draft { fill: rgba(174,205,71,.25); stroke: var(--vert); stroke-width: 2;
           stroke-dasharray: 6 4; vector-effect: non-scaling-stroke; }
  textarea { width: 100%; min-height: 12rem; margin-top: .75rem; font-family: ui-monospace, Menlo, monospace;
             font-size: .8rem; background: var(--surface); color: var(--texte);
             border: 1px solid var(--bordure); border-radius: 8px; padding: .6rem; }
  .help { font-size: .82rem; color: var(--faible); margin: .75rem 0 0; padding-left: 1.1rem; }
  [hidden] { display: none !important; }
</style>
</head>
<body>
<main>
  <h1>Éditeur du masque de confidentialité</h1>
  <p class="intro">Dessinez les zones à masquer sur une image originale (la dernière, ou une image de jour choisie dans « Image »), puis
    <b>Enregistrer</b> : le masque est aussitôt appliqué à toutes les images servies sans le droit
    « original ». <?= MASK_SOURCE === 'data'
        ? 'Masque en service : enregistré depuis cet éditeur.'
        : 'Masque en service : celui de <code>config.php</code>.' ?></p>

  <div class="bar">
    <button class="primary" id="add">Nouvelle zone</button>
    <button id="finish" hidden>Terminer la zone</button>
    <button id="cancel" hidden>Annuler</button>
    <select id="type" disabled aria-label="Type de la zone sélectionnée">
      <option value="opaque">Opaque</option>
      <option value="blur">Floue</option>
    </select>
    <select id="level" hidden aria-label="Niveau de flou de la zone sélectionnée">
      <option value="1">Adoucissement (ne masque pas)</option>
      <option value="2">Flou minimal</option>
      <option value="3">Flou très léger</option>
      <option value="4">Flou léger</option>
      <option value="5">Flou modéré</option>
      <option value="6">Flou normal</option>
      <option value="7">Flou fort</option>
      <option value="8">Flou très fort</option>
    </select>
    <button id="del" disabled>Supprimer la zone</button>
    <button class="primary" id="save" disabled>Enregistrer</button>
    <button id="server" title="Image telle que les adhérents la reçoivent avec le masque ACTUELLEMENT en service">Masque en service</button>
    <a class="btn" href="./">Retour à la webcam</a>
    <span class="status" id="status"></span>
  </div>
  <!-- Image de travail : la dernière par défaut ; un jour de l'archive pour
       tracer le masque de jour quand il fait nuit. Le masque vaut pour toutes. -->
  <div class="bar choix">
    <label for="jour">Image</label>
    <select id="jour"><option value="">Dernière image</option></select>
    <input type="range" id="curseur" min="0" max="0" value="0" hidden aria-label="Heure de l'image">
    <span class="status" id="heure"></span>
  </div>

  <div class="stage" id="stage">
    <img id="photo" src="latest.php?o=1" alt="Dernière image originale">
    <svg id="svg" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
      <defs>
        <!-- Aperçu approximatif des niveaux 1 à 8 (le rendu réel est fait par le serveur). -->
        <filter id="flou1" x="-5%" y="-5%" width="110%" height="110%"><feGaussianBlur stdDeviation="0.12"/></filter>
        <filter id="flou2" x="-5%" y="-5%" width="110%" height="110%"><feGaussianBlur stdDeviation="0.2"/></filter>
        <filter id="flou3" x="-5%" y="-5%" width="110%" height="110%"><feGaussianBlur stdDeviation="0.3"/></filter>
        <filter id="flou4" x="-5%" y="-5%" width="110%" height="110%"><feGaussianBlur stdDeviation="0.5"/></filter>
        <filter id="flou5" x="-5%" y="-5%" width="110%" height="110%"><feGaussianBlur stdDeviation="0.8"/></filter>
        <filter id="flou6" x="-5%" y="-5%" width="110%" height="110%"><feGaussianBlur stdDeviation="1.2"/></filter>
        <filter id="flou7" x="-5%" y="-5%" width="110%" height="110%"><feGaussianBlur stdDeviation="1.8"/></filter>
        <filter id="flou8" x="-5%" y="-5%" width="110%" height="110%"><feGaussianBlur stdDeviation="2.4"/></filter>
      </defs>
      <g id="layer"></g>
    </svg>
  </div>

  <p class="status" id="saved" role="status"></p>

  <details>
    <summary class="status">Bloc pour <code>config.php</code> (copie de secours)</summary>
    <textarea id="out" readonly spellcheck="false" aria-label="Bloc à coller dans config.php"></textarea>
    <div class="bar"><button id="copy">Copier le bloc</button><span class="status" id="copied"></span></div>
  </details>

  <ul class="help">
    <li><b>Nouvelle zone</b> : cliquez les sommets un à un, puis <b>Terminer la zone</b> (ou cliquez le premier sommet, ou Entrée). Échap annule.</li>
    <li>Cliquez une zone pour la sélectionner ; faites glisser la zone ou ses sommets pour l'ajuster. Double-cliquez un bord pour y ajouter un sommet, un sommet pour le retirer (3 au moins).</li>
    <li>Une zone floue a un niveau, de léger à très fort : même léger, le flou rend un visage ou une plaque illisibles. Les niveaux très léger, minimal et adoucissement, pour le décor, ne le garantissent plus : un texte ou un visage proches de la caméra peuvent y redevenir lisibles.</li>
    <li>Le flou affiché ici est indicatif : le rendu réel est fait par le serveur (« Masque en service » après enregistrement).</li>
    <li>Il faut au moins une zone pour enregistrer : retirer complètement le masque se fait dans <code>config.php</code>, en supprimant <code>data/mask.json</code>.</li>
    <li>Après un déplacement de la caméra, purgez <code>snap/</code> et <code>cache/</code> : voir doc/DEPLOIEMENT.md.</li>
  </ul>
</main>
<script>
(() => {
  "use strict";
  const NS = 'http://www.w3.org/2000/svg';
  const BLUR_DEFAULT = <?= MASK_BLUR_DEFAULT ?>;   // niveau de flou par défaut (lib_mask.php)
  // Masque actuellement en service (config.php), point de départ de l'édition.
  let zones = <?= json_encode(MASK_ZONES, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
    .map(z => ({ type: z.type, level: z.level ?? BLUR_DEFAULT, points: z.points.map(p => [Number(p[0]), Number(p[1])]) }));
  // Niveau de flou, envoyé seulement s'il diffère du défaut (comme le serveur l'enregistre).
  const levelOf = (z) => (z.type === 'blur' && z.level !== BLUR_DEFAULT ? z.level : null);

  const stage = document.getElementById('stage');
  const svg = document.getElementById('svg');
  const layer = document.getElementById('layer');
  const photo = document.getElementById('photo');
  const out = document.getElementById('out');
  const typeSel = document.getElementById('type');
  const levelSel = document.getElementById('level');
  const btn = (id) => document.getElementById(id);
  const status = btn('status');

  let sel = -1;          // index de la zone sélectionnée
  let draft = null;      // points de la zone en cours de tracé
  let drag = null;       // { zone, vertex|null, start:[x,y], orig:points }
  let serverView = false;

  const clamp = (v) => Math.min(100, Math.max(0, v));
  const round = (v) => Math.round(v * 10) / 10;

  // Position du pointeur en % de l'image.
  function pos(e) {
    const r = svg.getBoundingClientRect();
    return [clamp((e.clientX - r.left) / r.width * 100), clamp((e.clientY - r.top) / r.height * 100)];
  }

  function el(name, attrs, parent) {
    const n = document.createElementNS(NS, name);
    for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, v);
    if (parent) parent.appendChild(n);
    return n;
  }
  const pts = (points) => points.map(p => p.join(',')).join(' ');

  // Sommet : une ellipse dont les rayons compensent l'étirement du repère
  // (preserveAspectRatio none), pour un rond de 7 px à l'écran.
  function dot(p, attrs, parent) {
    const r = svg.getBoundingClientRect();
    return el('ellipse', Object.assign({ cx: p[0], cy: p[1],
      rx: r.width ? 700 / r.width : 1, ry: r.height ? 700 / r.height : 1, class: 'vertex' }, attrs), parent);
  }

  function render() {
    layer.replaceChildren();
    zones.forEach((z, i) => {
      const g = el('g', { class: 'zone' + (i === sel ? ' sel' : ''), 'data-i': i }, layer);
      if (z.type === 'blur') {
        // Aperçu du flou : l'image elle-même, floutée et découpée au polygone.
        const clip = el('clipPath', { id: 'clip' + i }, g);
        el('polygon', { points: pts(z.points) }, clip);
        el('image', { href: photo.currentSrc || photo.src, x: 0, y: 0, width: 100, height: 100,
                      preserveAspectRatio: 'none', filter: `url(#flou${z.level})`, 'clip-path': `url(#clip${i})` }, g);
        el('polygon', { points: pts(z.points), fill: 'transparent' }, g);
      } else {
        el('polygon', { points: pts(z.points), fill: 'rgb(32,32,32)' }, g);
      }
      el('polygon', { points: pts(z.points), class: 'edge' }, g);
      if (i === sel) {
        z.points.forEach((p, k) => dot(p, { 'data-v': k }, g));
      }
    });
    if (draft) {
      if (draft.length > 1) el('polyline', { points: pts(draft), class: 'draft' }, layer);
      draft.forEach((p, k) => dot(p, { 'data-d': k }, layer));
    }
    typeSel.disabled = sel < 0;
    btn('del').disabled = sel < 0;
    if (sel >= 0) typeSel.value = zones[sel].type;
    levelSel.hidden = sel < 0 || zones[sel].type !== 'blur';
    if (!levelSel.hidden) levelSel.value = String(zones[sel].level);
    btn('add').hidden = !!draft;
    btn('finish').hidden = !draft;
    btn('cancel').hidden = !draft;
    btn('finish').disabled = !draft || draft.length < 3;
    stage.classList.toggle('drawing', !!draft);
    output();
  }

  function output() {
    const fmt = (v) => String(round(v));
    const lines = zones.map(z => `    ['type' => '${z.type}', `
      + (levelOf(z) !== null ? `'level' => ${levelOf(z)}, ` : '') + `'points' => [`
      + z.points.map(p => `[${fmt(p[0])}, ${fmt(p[1])}]`).join(', ') + ']],');
    out.value = '// Généré par mask.php — à coller dans config.php à la place de la constante existante.\n'
      + (zones.length ? 'const PRIVACY_MASK = [\n' + lines.join('\n') + '\n];\n' : 'const PRIVACY_MASK = [];\n');
    status.textContent = zones.length + (zones.length > 1 ? ' zones' : ' zone');
    const dirty = snapshot() !== savedState;
    btn('save').disabled = saving || !!draft || !zones.length || !dirty;
    btn('save').title = !zones.length ? 'Au moins une zone : retirer le masque se fait dans config.php' : '';
    // Un message d'échec reste affiché jusqu'au prochain essai.
    const PENDING = 'Modifications non enregistrées.';
    if (dirty && !saving && !savedMsg.textContent.startsWith('Échec')) savedMsg.textContent = PENDING;
    else if (!dirty && savedMsg.textContent === PENDING) savedMsg.textContent = '';
  }

  // ---- Enregistrement ----
  const savedMsg = btn('saved');
  const snapshot = () => JSON.stringify(zones.map(z => Object.assign({ type: z.type },
    levelOf(z) !== null ? { level: levelOf(z) } : {},
    { points: z.points.map(p => [round(p[0]), round(p[1])]) })));
  let savedState = snapshot();
  let saving = false;
  async function save() {
    const body = snapshot();
    saving = true;
    savedMsg.textContent = 'Enregistrement…';
    render();
    try {
      // location.href garde un éventuel ?t= : la page peut être ouverte sans cookie.
      const r = await fetch(location.href, { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' }, body });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) throw new Error(j.error || ('Erreur ' + r.status));
      savedState = body;
      savedMsg.textContent = 'Masque enregistré et en service ✓';
      if (serverView) showPhoto();
    } catch (e) {
      savedMsg.textContent = 'Échec : ' + e.message;
    } finally {
      saving = false;
      render();
    }
  }
  window.addEventListener('beforeunload', (e) => { if (snapshot() !== savedState) e.preventDefault(); });

  function finishDraft() {
    if (draft && draft.length >= 3) {
      zones.push({ type: 'opaque', level: BLUR_DEFAULT, points: draft });
      sel = zones.length - 1;
    }
    draft = null;
    render();
  }

  // ---- Pointeur ----
  let lastDown = null;   // { t, x, y } du dernier appui, pour le double-clic
  svg.addEventListener('pointerdown', (e) => {
    if (serverView) return;
    const p = pos(e);
    if (!draft) {
      const dbl = lastDown && e.timeStamp - lastDown.t < 400
        && Math.hypot(e.clientX - lastDown.x, e.clientY - lastDown.y) < 6;
      lastDown = dbl ? null : { t: e.timeStamp, x: e.clientX, y: e.clientY };
      if (dbl && editVertex(e)) return;
    }
    if (draft) {
      // Un point déjà posé se déplace ; un clic sans mouvement sur le
      // premier (3 points ou plus) ferme la zone, au relâchement.
      const d = e.target.closest('[data-d]');
      if (d) {
        drag = { draft: Number(d.dataset.d), moved: false, start: p };
        svg.setPointerCapture(e.pointerId);
        return;
      }
      draft.push(p);
      render();
      return;
    }
    const v = e.target.closest('[data-v]');
    const g = e.target.closest('.zone');
    if (g) {
      sel = Number(g.dataset.i);
      drag = { zone: sel, vertex: v ? Number(v.dataset.v) : null, start: p,
               orig: zones[sel].points.map(q => q.slice()) };
      svg.setPointerCapture(e.pointerId);
    } else {
      sel = -1;
    }
    render();
  });
  svg.addEventListener('pointermove', (e) => {
    if (!drag) return;
    const p = pos(e);
    if (drag.draft !== undefined) {
      // Seuil (en % de l'image) : un tremblement reste un clic.
      if (!drag.moved && Math.hypot(p[0] - drag.start[0], p[1] - drag.start[1]) < 0.6) return;
      drag.moved = true;
      draft[drag.draft] = p;
      render();
      return;
    }
    const z = zones[drag.zone];
    if (drag.vertex !== null) {
      z.points[drag.vertex] = p;
    } else {
      // Déplacement de la zone entière, sans sortir de l'image.
      let dx = p[0] - drag.start[0], dy = p[1] - drag.start[1];
      for (const q of drag.orig) {
        dx = Math.min(100 - q[0], Math.max(-q[0], dx));
        dy = Math.min(100 - q[1], Math.max(-q[1], dy));
      }
      z.points = drag.orig.map(q => [q[0] + dx, q[1] + dy]);
    }
    render();
  });
  // Double-clic : sur un sommet, le retire (3 au moins) ; sur un bord, y
  // insère un sommet. Distances en pixels écran (le repère est étiré).
  // Détecté au pointerdown : render() remplace la cible entre l'appui et le
  // relâchement, si bien que le navigateur n'émet ni click ni dblclick.
  // Renvoie true si le double-clic a agi.
  function editVertex(e) {
    const r = svg.getBoundingClientRect();
    const px = (q) => [q[0] / 100 * r.width, q[1] / 100 * r.height];
    const m = [e.clientX - r.left, e.clientY - r.top];
    const order = sel >= 0 ? [sel, ...zones.keys()].filter((v, i, a) => a.indexOf(v) === i) : [...zones.keys()];
    for (const i of order) {
      const P = zones[i].points;
      const S = P.map(px);
      const k = S.findIndex(s => Math.hypot(s[0] - m[0], s[1] - m[1]) <= 10);
      if (k >= 0) {
        if (P.length > 3) P.splice(k, 1);
        sel = i; drag = null; render();
        return true;
      }
      let best = null;
      S.forEach((a, j) => {
        const b = S[(j + 1) % S.length];
        const dx = b[0] - a[0], dy = b[1] - a[1], L = dx * dx + dy * dy;
        const t = L ? Math.max(0, Math.min(1, ((m[0] - a[0]) * dx + (m[1] - a[1]) * dy) / L)) : 0;
        const d = Math.hypot(a[0] + t * dx - m[0], a[1] + t * dy - m[1]);
        if (d <= 12 && (!best || d < best.d)) best = { d, j };
      });
      if (best) {
        P.splice(best.j + 1, 0, pos(e));
        sel = i; drag = null; render();
        return true;
      }
    }
    return false;
  }
  const endDrag = () => { drag = null; };
  svg.addEventListener('pointerup', () => {
    const closing = drag && drag.draft === 0 && !drag.moved && draft && draft.length >= 3;
    endDrag();
    if (closing) finishDraft();
  });
  svg.addEventListener('pointercancel', endDrag);

  // ---- Boutons ----
  btn('add').addEventListener('click', () => { if (serverView) toggleServer(); sel = -1; draft = []; render(); });
  btn('finish').addEventListener('click', finishDraft);
  btn('cancel').addEventListener('click', () => { draft = null; render(); });
  btn('del').addEventListener('click', () => { if (sel >= 0) { zones.splice(sel, 1); sel = -1; render(); } });
  typeSel.addEventListener('change', () => { if (sel >= 0) { zones[sel].type = typeSel.value; render(); } });
  levelSel.addEventListener('change', () => { if (sel >= 0) { zones[sel].level = Number(levelSel.value); render(); } });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && draft) { draft = null; render(); }
    else if (e.key === 'Enter' && draft) { finishDraft(); }
    else if ((e.key === 'Delete' || e.key === 'Backspace') && sel >= 0 && !draft
             && document.activeElement === document.body) { zones.splice(sel, 1); sel = -1; render(); }
  });

  function toggleServer() {
    serverView = !serverView;
    btn('server').classList.toggle('on', serverView);
    showPhoto();
    // Pas `layer.hidden` : la propriété n'existe que sur les éléments HTML ;
    // sur un <g> SVG elle ne masque rien.
    layer.style.display = serverView ? 'none' : '';
  }
  btn('server').addEventListener('click', toggleServer);
  btn('save').addEventListener('click', save);

  const copied = btn('copied');
  btn('copy').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(out.value); copied.textContent = 'Copié ✓'; }
    catch (e) { out.select(); copied.textContent = 'Sélectionné : copiez avec Ctrl/Cmd+C'; }
    setTimeout(() => { copied.textContent = ''; }, 2000);
  });

  // --- Image de travail. `chosen` : URL relative venue d'images.php (déjà
  // contrôlée côté serveur : droit temporel, admin pour l'original), ou null
  // pour la dernière image. « Masque en service » montre la même image masquée.
  let chosen = null;
  let dayImgs = [];
  const jourSel = btn('jour'), curseur = btn('curseur'), heure = btn('heure');
  // Jeton repris de ?t= : la page peut être ouverte sans cookie.
  const tok = new URLSearchParams(location.search).get('t');
  const withTok = (u) => (tok ? u + '&t=' + encodeURIComponent(tok) : u);
  function showPhoto() {
    const o = serverView ? '0' : '1';
    photo.src = withTok(chosen ? chosen + '&o=' + o : 'latest.php?o=' + o + '&_=' + Date.now());
  }
  const listUrl = (q) => 'images.php?' + new URLSearchParams(tok ? { ...q, t: tok } : q);
  const fmtDay = (d) => new Date(d + 'T12:00').toLocaleDateString('fr-FR',
    { weekday: 'short', day: 'numeric', month: 'short' });
  function pick() {
    const i = dayImgs[Number(curseur.value)];
    if (!i) return;
    chosen = i.url;
    heure.textContent = i.time.slice(0, 5);
    showPhoto();
  }
  async function loadDay() {
    const v = jourSel.value;
    dayImgs = [];
    curseur.hidden = true;
    heure.textContent = '';
    if (v === '') { chosen = null; showPhoto(); return; }
    heure.textContent = 'Chargement…';
    try {
      const r = await fetch(listUrl(v === 'fenetre' ? {} : { date: v, from: '00:00', to: '23:59' }),
        { credentials: 'same-origin' });
      if (!r.ok) throw new Error('Erreur ' + r.status);
      dayImgs = (await r.json()).images || [];
    } catch (e) { heure.textContent = 'Échec : ' + e.message; return; }
    if (jourSel.value !== v) return;           // un autre choix entre-temps
    if (!dayImgs.length) { heure.textContent = 'Aucune image ce jour-là'; return; }
    // Par défaut, l'image la plus proche de midi : c'est le jour qu'on cherche.
    let best = 0;
    dayImgs.forEach((i, k) => {
      const d = (t) => Math.abs(new Date(t * 1000).getHours() * 60 + new Date(t * 1000).getMinutes() - 720);
      if (d(i.ts) < d(dayImgs[best].ts)) best = k;
    });
    curseur.max = String(dayImgs.length - 1);
    curseur.value = String(best);
    curseur.hidden = dayImgs.length < 2;
    pick();
  }
  if (tok) showPhoto();   // le src du HTML ne porte pas le jeton
  jourSel.addEventListener('change', loadDay);
  curseur.addEventListener('input', pick);
  // Jours de l'archive (droit history) ; sans lui, la fenêtre récente seule.
  fetch(listUrl({}), { credentials: 'same-origin' }).then(r => r.ok ? r.json() : null).then(j => {
    if (!j) return;
    const days = Array.isArray(j.days) ? j.days.slice().reverse() : null;
    const opts = days ? days.map(d => [d, fmtDay(d)]) : [['fenetre', 'Fenêtre récente']];
    for (const [v, t] of opts) jourSel.append(new Option(t, v));
  }).catch(() => {});

  photo.addEventListener('load', render);
  window.addEventListener('resize', render);
  render();
})();
</script>
</body>
</html>
