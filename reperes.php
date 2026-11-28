<?php
/**
 * reperes.php — éditeur des repères de visibilité et du cadrage de la manche
 * à air (droit `admin`).
 *
 * Affiche la dernière image (ou une image choisie de l'archive) telle que la reçoivent les adhérents (masquée),
 * permet d'y poser des points nommés avec leur distance et d'encadrer la
 * manche à air, puis les enregistre : POST JSON vers cette même page, écrit
 * data/reperes.json (voir lib_reperes.php). Affichage seulement : le masque
 * n'est pas concerné.
 *
 * Sans le droit `admin` : 404, comme une URL inexistante.
 *
 * Copyright (C) 2026 Stephanfo — AGPL-3.0, voir LICENSE.
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$rights = access_require();
if (!$rights['admin']) {
    access_not_found();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $reperes = reperes_normalize(admin_json_input());
    if ($reperes === null) {
        json_reply(422, ['error' => 'Repères invalides : un nom (' . REPERE_NOM_MAX . ' caractères au plus) et une distance'
            . ' entre 0,1 et ' . REPERE_KM_MAX . ' km pour chacun, ' . REPERES_MAX . ' repères au plus.']);
    }
    if (!reperes_save($reperes)) {
        json_reply(500, ['error' => "Écriture impossible : le dossier data/ doit être inscriptible par PHP."]);
    }
    json_reply(200, ['ok' => true, 'points' => count($reperes['points'])]);
}

$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$js = static fn(mixed $v): string => json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$current = reperes_load();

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
<title>Repères — <?= $h(SITE_TITLE) ?></title>
<link rel="icon" type="image/png" sizes="32x32" href="favicon.png">
<style>
  /* Thème commun (variables clair/sombre, en-tête, boutons) : lib.php. */
<?= theme_css() ?>
  :root { --alerte: #b54708; }
  @media (prefers-color-scheme: dark) { :root { --alerte: #f5a35c; } }

  /* --- Éditeurs (même bloc dans mask.php) --- */
  main { max-width: 1200px; margin: 0 auto; padding: 1rem; }
  .titre { font-size: 1.1rem; margin: 0 0 .25rem; color: var(--texte); }
  p.intro { margin: 0 0 1rem; color: var(--texte-faible); font-size: .9rem; }
  .outils { padding: .75rem; margin-bottom: 1rem; }
  .bar { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
  .bar + .bar { margin-top: .6rem; padding-top: .6rem; border-top: 1px solid var(--bordure); }
  select {
    font-size: .9rem; border-radius: 9px; border: 1px solid var(--bordure);
    background: var(--surface); color: var(--texte); padding: 0 .6rem;
  }
  /* Hauteur fixe : un <select> ne mesure pas comme un <button> à padding égal. */
  .bar .btn, .bar select { height: 2.35rem; padding-block: 0; font-size: .9rem; }
  .btn.on { outline: 2px solid var(--vert); outline-offset: 1px; }
  .status { font-size: .85rem; color: var(--texte-faible); }
  .choix label { font-size: .9rem; font-weight: 600; }
  .choix input[type=range] { flex: 1 1 12rem; max-width: 28rem; accent-color: var(--vert); }
  .help { font-size: .82rem; color: var(--texte-faible); margin: 1rem 0 0; padding-left: 1.1rem; }
  .stage { position: relative; background: #000; border-radius: 12px; overflow: hidden;
           box-shadow: var(--ombre); border: 1px solid var(--bordure);
           user-select: none; -webkit-user-select: none; touch-action: none; }
  .stage img { display: block; width: 100%; height: auto; }
  .stage svg { position: absolute; inset: 0; width: 100%; height: 100%; }

  /* --- Propre aux repères --- */
  h2 { font-size: .95rem; margin: 0 0 .5rem; }
  input:not([type=range]) {
    font-size: .9rem; border-radius: 9px; border: 1px solid var(--bordure);
    background: var(--bg); color: var(--texte); padding: .4rem .6rem;
  }
  .warn { color: var(--alerte); font-size: .85rem; }
  .stage.placing { cursor: crosshair; }
  .pt { cursor: grab; }
  .pt circle { fill: var(--vert); stroke: #000; stroke-width: 1.5; }
  .pt.sel circle { fill: #fff; stroke: var(--vert); stroke-width: 3; }
  .pt text { fill: #fff; font: 600 13px system-ui, sans-serif; paint-order: stroke;
             stroke: rgba(0,0,0,.8); stroke-width: 3px; pointer-events: none; }
  .ws-place { fill: rgba(0,0,0,.35); stroke: #ffd54a; stroke-width: 2; stroke-dasharray: 3 3; pointer-events: none; }
  .ws-place-t { fill: #ffd54a; font-size: 12px; font-weight: 600; pointer-events: none; }
  .ws-opts { display: flex; gap: .6rem; flex-wrap: wrap; margin-top: .5rem; }
  .ws-opts label { display: flex; flex-direction: column; gap: .2rem; font-size: .85rem; color: var(--texte-faible); }
  .ws-opts select { height: 2.35rem; }
  .ws { fill: rgba(255,255,255,.12); stroke: #fff; stroke-width: 2; stroke-dasharray: 6 4; cursor: move; }
  .layout { display: grid; grid-template-columns: 1fr; gap: 1rem; align-items: start; }
  @media (min-width: 900px) { .layout { grid-template-columns: 1fr 280px; } }
  .panneau { padding: .75rem; }
  .panneau .status { margin: .5rem 0 0; }
  .liste { padding: .75rem .9rem; margin-top: 1rem; }
  table { width: 100%; border-collapse: collapse; font-size: .9rem; }
  td, th { padding: .3rem .25rem; text-align: left; vertical-align: middle; }
  th { color: var(--texte-faible); font-weight: 600; font-size: .8rem; }
  tr.sel td { background: var(--bleu-voile); }
  td input.nom { width: 100%; min-width: 10rem; }
  td input.km { width: 6rem; }
  td .warn { display: block; }
  td .btn { font-size: .85rem; padding: .35rem .7rem; }
  .vignette { background: #000; border-radius: 9px; overflow: hidden; }
  .vignette canvas { display: block; width: 100%; height: auto; }
</style>
</head>
<body>
<?= theme_header() ?>
<main>
  <h2 class="titre">Repères de visibilité</h2>
  <p class="intro">Posez sur l'image des points remarquables (clocher, château d'eau, village,
    colline) avec leur distance depuis la caméra : les adhérents les voient sur la webcam et
    jugent la visibilité selon le plus lointain qu'ils distinguent. Encadrez aussi la manche à
    air : elle s'affiche agrandie à côté de l'image.</p>
<?php if ($current['erreur']): ?>
  <p class="warn"><b>data/reperes.json est illisible ou invalide</b> : aucun repère n'est affiché
    sur la webcam. Enregistrer depuis cette page le remplace.</p>
<?php endif; ?>

  <div class="card outils">
  <div class="bar">
    <button class="btn" id="add">Ajouter un repère</button>
    <button class="btn secondary" id="frame-ws">Encadrer la manche à air</button>
    <button class="btn secondary" id="del-ws" disabled>Retirer la manche à air</button>
    <button class="btn accent" id="save" disabled>Enregistrer</button>
    <a class="btn secondary" href="./">Retour à la webcam</a>
    <span class="status" id="status"></span>
  </div>
  <!-- Image de travail : la dernière par défaut ; une image de jour de
       l'archive quand il fait nuit. Les repères valent pour toutes. -->
  <div class="bar choix">
    <label for="jour">Image</label>
    <select id="jour"><option value="">Dernière image</option></select>
    <input type="range" id="curseur" min="0" max="0" value="0" hidden aria-label="Heure de l'image">
    <span class="status" id="heure"></span>
  </div>
  </div>

  <div class="layout">
    <div>
      <div class="stage" id="stage">
        <img id="photo" src="latest.php?o=0" alt="Dernière image, telle que la voient les adhérents">
        <svg id="svg" aria-hidden="true"><g id="layer"></g></svg>
      </div>
      <p class="status" id="saved" role="status"></p>
    </div>
    <div class="card panneau">
      <div class="vignette" id="vignette" hidden><canvas id="ws-canvas" width="280" height="200"></canvas></div>
      <p class="status" id="ws-status"></p>
      <div class="ws-opts" id="ws-opts" hidden>
        <label>Taille sur la webcam
          <select id="ws-taille">
            <option value="20">Petite (20 % de la largeur)</option>
            <option value="30">Moyenne (30 %)</option>
            <option value="40">Grande (40 %)</option>
            <option value="50">Très grande (50 %)</option>
          </select></label>
        <label>Coin
          <select id="ws-coin">
            <option value="bas-gauche">En bas à gauche</option>
            <option value="bas-droite">En bas à droite</option>
            <option value="haut-gauche">En haut à gauche</option>
            <option value="haut-droite">En haut à droite</option>
          </select></label>
      </div>
    </div>
  </div>

  <section class="card liste">
  <h2>Repères</h2>
  <table>
    <thead><tr><th>Nom</th><th>Distance</th><th></th></tr></thead>
    <tbody id="rows"></tbody>
  </table>
  <p class="status" id="empty">Aucun repère : cliquez « Ajouter un repère », puis sur l'image.</p>
  </section>

  <ul class="help">
    <li><b>Ajouter un repère</b>, puis cliquez sur l'image à son emplacement ; saisissez son nom et sa distance en km.
      Faites glisser un point pour l'ajuster.</li>
    <li>Mesurez les distances depuis la caméra, sur une carte (Géoportail, outil « Mesurer une distance ») : la
      valeur affichée aux pilotes est celle que vous saisissez.</li>
    <li>Choisissez des repères bien répartis en distance (proche, moyen, lointain) et dans plusieurs directions.</li>
    <li><b>Encadrer la manche à air</b> : tracez un rectangle autour d'elle, assez large pour qu'elle y reste
      visible quand elle bouge. Faites glisser le cadre pour le déplacer. Choisissez ensuite la taille de la
      vignette et son coin : le cadre jaune pointillé montre la place qu'elle occupera sur la webcam.</li>
    <li>Un repère placé dans une zone masquée ne se voit pas sur la webcam : la page le signale.</li>
    <li>Après un déplacement de la caméra, les repères se décalent : revenez ici les replacer.</li>
  </ul>
</main>
<script>
(() => {
  "use strict";
  const NS = 'http://www.w3.org/2000/svg';
  const MAX = <?= $js(REPERES_MAX) ?>, NOM_MAX = <?= $js(REPERE_NOM_MAX) ?>, KM_MAX = <?= $js(REPERE_KM_MAX) ?>;
  // Zones du masque en service, pour signaler un repère qui y tomberait.
  const MASK = <?= $js(MASK_ZONES) ?>.map(z => z.points.map(p => [Number(p[0]), Number(p[1])]));
  const initial = <?= $js(['points' => $current['points'], 'manche' => $current['manche']]) ?>;

  let points = initial.points.map(p => ({ nom: p.nom, km: String(p.km).replace('.', ','), x: p.x, y: p.y }));
  let manche = initial.manche;
  // Taille et coin de la vignette : gardés même si on retrace le cadre.
  let wsTaille = manche?.taille ?? <?= $js(REPERES_WS_TAILLE) ?>;
  let wsCoin = manche?.coin ?? <?= $js(REPERES_WS_COIN) ?>;
  let sel = -1;
  let mode = null;   // 'add' | 'ws' | null
  let drag = null;

  const $ = (id) => document.getElementById(id);
  const stage = $('stage'), svg = $('svg'), layer = $('layer'), photo = $('photo'), rows = $('rows');
  const clamp = (v) => Math.min(100, Math.max(0, v));
  const round = (v) => Math.round(v * 10) / 10;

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
  // Point dans un polygone (lancer de rayon), coordonnées en %.
  function inPoly(x, y, poly) {
    let inside = false;
    for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
      const [xi, yi] = poly[i], [xj, yj] = poly[j];
      if ((yi > y) !== (yj > y) && x < (xj - xi) * (y - yi) / (yj - yi) + xi) inside = !inside;
    }
    return inside;
  }
  const masked = (x, y) => MASK.some(poly => inPoly(x, y, poly));

  // Distance saisie : nombre décimal (virgule ou point), dans les bornes du serveur.
  const kmOf = (s) => {
    const v = Number(String(s).trim().replace(',', '.'));
    return String(s).trim() !== '' && Number.isFinite(v) && v >= 0.1 && v <= KM_MAX ? round(v) : null;
  };
  const problems = (p) => {
    const out = [];
    if (!p.nom.trim()) out.push('nom manquant');
    else if ([...p.nom.trim()].length > NOM_MAX) out.push(`nom trop long (${NOM_MAX} caractères au plus)`);
    if (kmOf(p.km) === null) out.push(`distance entre 0,1 et ${KM_MAX} km`);
    return out;
  };

  // ---- Rendu de l'image ----
  function render() {
    const r = svg.getBoundingClientRect();
    if (!r.width) return;
    // Repère en pixels : textes et ronds gardent leur taille quelle que soit l'image.
    svg.setAttribute('viewBox', `0 0 ${r.width} ${r.height}`);
    const X = (v) => v / 100 * r.width, Y = (v) => v / 100 * r.height;
    layer.replaceChildren();
    if (manche) {
      el('rect', { x: X(manche.x), y: Y(manche.y), width: X(manche.w), height: Y(manche.h),
                   class: 'ws', 'data-ws': '1' }, layer);
      // Place de la vignette sur la webcam (même calcul que index.php : largeur
      // en % de l'image, hauteur au rapport du cadre, marges des boutons).
      const nw = photo.naturalWidth || 16, nh = photo.naturalHeight || 9;
      const vw = X(wsTaille), vh = vw * (manche.h * nh) / (manche.w * nw || 1);
      const m = 8, top = 16 + 40;
      const vx = wsCoin.endsWith('gauche') ? m : r.width - m - vw;
      const vy = wsCoin.startsWith('haut') ? top : r.height - m - vh;
      el('rect', { x: vx, y: vy, width: vw, height: vh, class: 'ws-place' }, layer);
      el('text', { x: vx + 6, y: vy + 15, class: 'ws-place-t' }, layer).textContent = 'Vignette';
    }
    points.forEach((p, i) => {
      const g = el('g', { class: 'pt' + (i === sel ? ' sel' : ''), 'data-i': i }, layer);
      el('circle', { cx: X(p.x), cy: Y(p.y), r: 7 }, g);
      const km = kmOf(p.km);
      const label = (p.nom.trim() || '?') + (km !== null ? ` — ${String(km).replace('.', ',')} km` : '');
      const right = p.x < 70;
      const t = el('text', { x: X(p.x) + (right ? 11 : -11), y: Y(p.y) + 4, 'text-anchor': right ? 'start' : 'end' }, g);
      t.textContent = label;
    });
    stage.classList.toggle('placing', mode !== null);
    $('add').classList.toggle('on', mode === 'add');
    $('frame-ws').classList.toggle('on', mode === 'ws');
    $('add').disabled = points.length >= MAX;
    $('del-ws').disabled = !manche;
    $('ws-opts').hidden = !manche;
    $('ws-taille').value = String(wsTaille);
    $('ws-coin').value = wsCoin;
    drawVignette();
    state();
  }

  // ---- Liste ----
  function renderRows() {
    rows.replaceChildren();
    points.forEach((p, i) => {
      const tr = document.createElement('tr');
      tr.className = i === sel ? 'sel' : '';
      tr.dataset.i = i;
      const tdNom = document.createElement('td');
      const nom = Object.assign(document.createElement('input'),
        { className: 'nom', value: p.nom, placeholder: 'Clocher de …', maxLength: NOM_MAX });
      nom.setAttribute('aria-label', 'Nom du repère');
      nom.addEventListener('input', () => { p.nom = nom.value; render(); warnRow(tr, p); });
      nom.addEventListener('focus', () => select(i, false));
      const warn = Object.assign(document.createElement('span'), { className: 'warn' });
      tdNom.append(nom, warn);
      const tdKm = document.createElement('td');
      const km = Object.assign(document.createElement('input'),
        { className: 'km', value: p.km, inputMode: 'decimal', placeholder: 'km' });
      km.setAttribute('aria-label', 'Distance en km');
      km.addEventListener('input', () => { p.km = km.value; render(); warnRow(tr, p); });
      km.addEventListener('focus', () => select(i, false));
      tdKm.append(km, document.createTextNode(' km'));
      const tdDel = document.createElement('td');
      const del = Object.assign(document.createElement('button'), { textContent: 'Supprimer', type: 'button', className: 'btn secondary' });
      del.addEventListener('click', () => { points.splice(i, 1); sel = -1; renderRows(); render(); });
      tdDel.append(del);
      tr.append(tdNom, tdKm, tdDel);
      rows.append(tr);
      warnRow(tr, p);
    });
    $('empty').hidden = points.length > 0;
  }
  function warnRow(tr, p) {
    const w = problems(p);
    if (masked(p.x, p.y)) w.push('dans une zone masquée : invisible sur la webcam');
    tr.querySelector('.warn').textContent = w.join(' · ');
  }
  function select(i, focus) {
    sel = i;
    rows.querySelectorAll('tr').forEach((tr) => tr.classList.toggle('sel', Number(tr.dataset.i) === i));
    if (focus && i >= 0) rows.querySelector(`tr[data-i="${i}"] input.nom`)?.focus();
    render();
  }

  // ---- Vignette de la manche à air (découpe de l'image déjà chargée) ----
  function drawVignette() {
    const box = $('vignette'), c = $('ws-canvas');
    box.hidden = !manche || !photo.naturalWidth;
    $('ws-status').textContent = manche
      ? 'Aperçu de la vignette « Manche à air » affichée sur la webcam.'
        + (masked(manche.x + manche.w / 2, manche.y + manche.h / 2) ? ' Attention : son centre est dans une zone masquée.' : '')
      : 'Pas de manche à air encadrée.';
    if (box.hidden) return;
    const sx = manche.x / 100 * photo.naturalWidth, sy = manche.y / 100 * photo.naturalHeight;
    const sw = manche.w / 100 * photo.naturalWidth, sh = manche.h / 100 * photo.naturalHeight;
    c.width = 560;
    c.height = Math.max(1, Math.round(560 * sh / sw));
    c.getContext('2d').drawImage(photo, sx, sy, sw, sh, 0, 0, c.width, c.height);
  }

  // ---- Enregistrement ----
  const savedMsg = $('saved');
  const payload = () => ({
    points: points.map(p => ({ nom: p.nom.trim(), km: kmOf(p.km), x: round(p.x), y: round(p.y) })),
    manche: manche && { x: round(manche.x), y: round(manche.y), w: round(manche.w), h: round(manche.h),
                        taille: wsTaille, coin: wsCoin },
  });
  let savedState = JSON.stringify(payload());
  let saving = false;
  const PENDING = 'Modifications non enregistrées.';
  function state() {
    const invalid = points.some(p => problems(p).length);
    const dirty = JSON.stringify(payload()) !== savedState;
    $('save').disabled = saving || invalid || !dirty;
    $('save').title = invalid ? 'Chaque repère doit avoir un nom et une distance' : '';
    $('status').textContent = points.length + (points.length > 1 ? ' repères' : ' repère')
      + (mode === 'add' ? ' · cliquez sur l’image pour placer le repère'
        : mode === 'ws' ? ' · tracez un rectangle autour de la manche à air' : '');
    if (dirty && !saving && !savedMsg.textContent.startsWith('Échec')) savedMsg.textContent = PENDING;
    else if (!dirty && savedMsg.textContent === PENDING) savedMsg.textContent = '';
  }
  async function save() {
    const body = JSON.stringify(payload());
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
      savedMsg.textContent = 'Repères enregistrés et affichés sur la webcam ✓';
    } catch (e) {
      savedMsg.textContent = 'Échec : ' + e.message;
    } finally {
      saving = false;
      render();
    }
  }
  window.addEventListener('beforeunload', (e) => { if (JSON.stringify(payload()) !== savedState) e.preventDefault(); });

  // ---- Pointeur ----
  svg.addEventListener('pointerdown', (e) => {
    const p = pos(e);
    if (mode === 'add') {
      points.push({ nom: '', km: '', x: p[0], y: p[1] });
      mode = null;
      renderRows();
      select(points.length - 1, true);
      return;
    }
    if (mode === 'ws') {
      drag = { kind: 'new', start: p, prev: manche };
      manche = { x: p[0], y: p[1], w: 0, h: 0 };
      svg.setPointerCapture(e.pointerId);
      return;
    }
    const g = e.target.closest('.pt');
    if (g) {
      select(Number(g.dataset.i), false);
      drag = { kind: 'pt', i: sel };
      svg.setPointerCapture(e.pointerId);
    } else if (e.target.dataset && e.target.dataset.ws && manche) {
      drag = { kind: 'ws', start: p, orig: Object.assign({}, manche) };
      svg.setPointerCapture(e.pointerId);
    } else {
      select(-1, false);
    }
  });
  svg.addEventListener('pointermove', (e) => {
    if (!drag) return;
    const p = pos(e);
    if (drag.kind === 'pt') {
      points[drag.i].x = p[0];
      points[drag.i].y = p[1];
    } else if (drag.kind === 'new') {
      const [x0, y0] = drag.start;
      manche = { x: Math.min(x0, p[0]), y: Math.min(y0, p[1]), w: Math.abs(p[0] - x0), h: Math.abs(p[1] - y0) };
    } else {
      const o = drag.orig;
      manche = Object.assign({}, o, {
        x: Math.min(100 - o.w, Math.max(0, o.x + p[0] - drag.start[0])),
        y: Math.min(100 - o.h, Math.max(0, o.y + p[1] - drag.start[1])),
      });
    }
    render();
  });
  const endDrag = () => {
    if (!drag) return;
    if (drag.kind === 'new') {
      mode = null;
      // Un clic sans tracé (ou un cadre minuscule) ne crée rien : 1 % de côté au moins.
      if (manche.w < 1 || manche.h < 1) manche = drag.prev ?? null;
    }
    if (drag.kind === 'pt') renderRows();
    drag = null;
    render();
  };
  svg.addEventListener('pointerup', endDrag);
  svg.addEventListener('pointercancel', endDrag);

  // ---- Boutons ----
  $('add').addEventListener('click', () => { mode = mode === 'add' ? null : 'add'; render(); });
  $('frame-ws').addEventListener('click', () => { mode = mode === 'ws' ? null : 'ws'; render(); });
  $('ws-taille').addEventListener('change', (e) => { wsTaille = Number(e.target.value); render(); });
  $('ws-coin').addEventListener('change', (e) => { wsCoin = e.target.value; render(); });
  $('del-ws').addEventListener('click', () => { manche = null; render(); });
  $('save').addEventListener('click', save);
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && mode) { mode = null; render(); } });

  // --- Image de travail (comme l'éditeur de masque). `chosen` : URL relative
  // venue d'images.php, ou null pour la dernière image. Toujours masquée :
  // les repères se posent sur ce que voient les adhérents.
  let chosen = null;
  let dayImgs = [];
  const jourSel = $('jour'), curseur = $('curseur'), heure = $('heure');
  // Jeton repris de ?t= : la page peut être ouverte sans cookie.
  const tok = new URLSearchParams(location.search).get('t');
  const withTok = (u) => (tok ? u + '&t=' + encodeURIComponent(tok) : u);
  function showPhoto() {
    photo.src = withTok(chosen ? chosen + '&o=0' : 'latest.php?o=0&_=' + Date.now());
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
    const ecart = (t) => { const d = new Date(t * 1000); return Math.abs(d.getHours() * 60 + d.getMinutes() - 720); };
    let best = 0;
    dayImgs.forEach((i, k) => { if (ecart(i.ts) < ecart(dayImgs[best].ts)) best = k; });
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
  renderRows();
  render();
})();
</script>
</body>
</html>
