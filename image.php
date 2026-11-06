<?php
/**
 * image.php — sert UNE image de snap/, après contrôle d'accès.
 *
 *     image.php?f=AAAA/MM/JJ/<nom>.jpg[&o=0|1][&v=<empreinte>][&t=<jeton>]
 *
 * Le dossier snap/ n'est plus servi directement par Apache : les noms de
 * fichiers sont horodatés, donc devinables, et Apache ne sait ni vérifier un
 * jeton ni appliquer le masque. Toute image passe par ici :
 *
 *   1. accès (jeton ou mode public), sinon 404 générique ;
 *   2. `f` validé et confiné à snap/ (resolve_snap_rel) ;
 *   3. droit temporel : hors fenêtre timelapse, seulement avec `history` ;
 *   4. original (droit `unmasked`/`admin`) ou version masquée — échec fermé.
 *
 * `v` (empreinte du masque) ne sert qu'à changer l'URL quand le masque
 * change ; il n'est pas lu.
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

$f = $_GET['f'] ?? null;
$img = is_string($f) ? resolve_snap_rel($f) : null;
if ($img === null) {
    access_not_found();
}

$anchor = anchor_ts(latest_image());
if (!access_can_see_ts($rights, $img['ts'], $anchor)) {
    // Même réponse qu'une image inexistante : pas de quoi sonder l'archive.
    access_not_found();
}

$original = access_wants_original($rights);

// Nom horodaté = contenu immuable : cache long dans le navigateur. `private`
// dès qu'un jeton est en jeu — un cache partagé ne doit pas resservir à un
// anonyme ce qu'un jeton a obtenu.
$cache = $rights['name'] === null
    ? 'public, max-age=86400, immutable'
    : 'private, max-age=86400, immutable';
// Sans `o`, la réponse dépend des droits, donc du cookie.
header('Vary: Cookie');

serve_image($img, $original, $cache);
