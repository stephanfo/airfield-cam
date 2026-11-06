<?php
/**
 * mask.php — éditeur visuel du masque de confidentialité (droit `admin`).
 *
 * Affiche la dernière image ORIGINALE, permet d'y dessiner des polygones
 * (opaques ou floutés), et génère le bloc `const PRIVACY_MASK = [...]` à
 * coller dans config.php. N'écrit RIEN sur le serveur : la configuration
 * reste un fichier que l'on relit avant de le déployer.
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
    padding: .45rem .8rem; text-decoration: none; touch-action: manipulation;
  }
  button.primary { background: var(--bleu); color: #fff; border-color: transparent; }
  button:disabled { opacity: .45; cursor: default; }
  button.on { outline: 2px solid var(--vert); }
  .status { font-size: .85rem; color: var(--faible); }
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
  <p class="intro">Dessinez les zones à masquer sur la dernière image originale, puis copiez le bloc
    généré dans <code>config.php</code>. Rien n'est enregistré sur le serveur.</p>

  <div class="bar">
    <button class="primary" id="add">Nouvelle zone</button>
    <button id="finish" hidden>Terminer la zone</button>
    <button id="cancel" hidden>Annuler</button>
    <select id="type" disabled aria-label="Type de la zone sélectionnée">
      <option value="opaque">Opaque</option>
      <option value="blur">Floue</option>
    </select>
    <button id="del" disabled>Supprimer la zone</button>
    <button id="server" title="Image telle que les adhérents la reçoivent avec le masque ACTUELLEMENT en service">Masque en service</button>
    <a class="btn" href="./">Retour à la webcam</a>
    <span class="status" id="status"></span>
  </div>

  <div class="stage" id="stage">
    <img id="photo" src="latest.php?o=1" alt="Dernière image originale">
    <svg id="svg" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
      <defs>
        <filter id="flou" x="-5%" y="-5%" width="110%" height="110%"><feGaussianBlur stdDeviation="1.2"/></filter>
      </defs>
      <g id="layer"></g>
    </svg>
  </div>

  <textarea id="out" readonly spellcheck="false" aria-label="Bloc à coller dans config.php"></textarea>
  <div class="bar"><button id="copy">Copier le bloc</button><span class="status" id="copied"></span></div>

  <ul class="help">
    <li><b>Nouvelle zone</b> : cliquez les sommets un à un, puis <b>Terminer la zone</b> (ou cliquez le premier sommet, ou Entrée). Échap annule.</li>
    <li>Cliquez une zone pour la sélectionner ; faites glisser la zone ou ses sommets pour l'ajuster.</li>
    <li>Le flou affiché ici est indicatif : le rendu réel est fait par le serveur (« Masque en service » après déploiement).</li>
    <li>Après un déplacement de la caméra, purgez <code>snap/</code> et <code>cache/</code> : voir doc/DEPLOIEMENT.md.</li>
  </ul>
</main>
<script>
(() => {
  "use strict";
  const NS = 'http://www.w3.org/2000/svg';
  // Masque actuellement en service (config.php), point de départ de l'édition.
  let zones = <?= json_encode(PRIVACY_MASK, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
    .map(z => ({ type: z.type, points: z.points.map(p => [Number(p[0]), Number(p[1])]) }));

  const stage = document.getElementById('stage');
  const svg = document.getElementById('svg');
  const layer = document.getElementById('layer');
  const photo = document.getElementById('photo');
  const out = document.getElementById('out');
  const typeSel = document.getElementById('type');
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
                      preserveAspectRatio: 'none', filter: 'url(#flou)', 'clip-path': `url(#clip${i})` }, g);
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
      draft.forEach((p, k) => dot(p, { 'data-first': k === 0 ? '1' : '0' }, layer));
    }
    typeSel.disabled = sel < 0;
    btn('del').disabled = sel < 0;
    if (sel >= 0) typeSel.value = zones[sel].type;
    btn('add').hidden = !!draft;
    btn('finish').hidden = !draft;
    btn('cancel').hidden = !draft;
    btn('finish').disabled = !draft || draft.length < 3;
    stage.classList.toggle('drawing', !!draft);
    output();
  }

  function output() {
    const fmt = (v) => String(round(v));
    const lines = zones.map(z => `    ['type' => '${z.type}', 'points' => [`
      + z.points.map(p => `[${fmt(p[0])}, ${fmt(p[1])}]`).join(', ') + ']],');
    out.value = '// Généré par mask.php — à coller dans config.php à la place de la constante existante.\n'
      + (zones.length ? 'const PRIVACY_MASK = [\n' + lines.join('\n') + '\n];\n' : 'const PRIVACY_MASK = [];\n');
    status.textContent = zones.length + (zones.length > 1 ? ' zones' : ' zone');
  }

  function finishDraft() {
    if (draft && draft.length >= 3) {
      zones.push({ type: 'opaque', points: draft });
      sel = zones.length - 1;
    }
    draft = null;
    render();
  }

  // ---- Pointeur ----
  svg.addEventListener('pointerdown', (e) => {
    if (serverView) return;
    const p = pos(e);
    if (draft) {
      if (e.target.dataset && e.target.dataset.first === '1' && draft.length >= 3) { finishDraft(); return; }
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
  const endDrag = () => { drag = null; };
  svg.addEventListener('pointerup', endDrag);
  svg.addEventListener('pointercancel', endDrag);

  // ---- Boutons ----
  btn('add').addEventListener('click', () => { if (serverView) toggleServer(); sel = -1; draft = []; render(); });
  btn('finish').addEventListener('click', finishDraft);
  btn('cancel').addEventListener('click', () => { draft = null; render(); });
  btn('del').addEventListener('click', () => { if (sel >= 0) { zones.splice(sel, 1); sel = -1; render(); } });
  typeSel.addEventListener('change', () => { if (sel >= 0) { zones[sel].type = typeSel.value; render(); } });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && draft) { draft = null; render(); }
    else if (e.key === 'Enter' && draft) { finishDraft(); }
    else if ((e.key === 'Delete' || e.key === 'Backspace') && sel >= 0 && !draft
             && document.activeElement === document.body) { zones.splice(sel, 1); sel = -1; render(); }
  });

  function toggleServer() {
    serverView = !serverView;
    btn('server').classList.toggle('on', serverView);
    photo.src = (serverView ? 'latest.php?o=0' : 'latest.php?o=1') + '&_=' + Date.now();
    // Pas `layer.hidden` : la propriété n'existe que sur les éléments HTML ;
    // sur un <g> SVG elle ne masque rien.
    layer.style.display = serverView ? 'none' : '';
  }
  btn('server').addEventListener('click', toggleServer);

  const copied = btn('copied');
  btn('copy').addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(out.value); copied.textContent = 'Copié ✓'; }
    catch (e) { out.select(); copied.textContent = 'Sélectionné : copiez avec Ctrl/Cmd+C'; }
    setTimeout(() => { copied.textContent = ''; }, 2000);
  });

  photo.addEventListener('load', render);
  window.addEventListener('resize', render);
  render();
})();
</script>
</body>
</html>
