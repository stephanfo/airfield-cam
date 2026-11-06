<?php
/**
 * latest.php — streame la dernière image webcam disponible.
 *
 * URL stable pour applis tierces : renvoie toujours la dernière image JPEG.
 * Exposable en latest.jpg via réécriture Apache.
 *
 * Mêmes règles qu'image.php : accès par jeton (`?t=` ou cookie), masque sauf
 * droit `unmasked`/`admin` (`o=0|1` pour choisir), échec fermé.
 * Voir doc/TECHNIQUE.md §3.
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

// --- CORS : même liste blanche que images.php. Inutile pour une balise <img>
//     (jamais soumise au CORS), indispensable dès qu'une appli tierce lit
//     l'image par fetch()/XHR. En mode token, le jeton doit être dans l'URL :
//     le CORS n'ouvre rien à lui seul (pas de credentials intersites).
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, CORS_ALLOWED_ORIGINS, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
}

$img = latest_image();

if ($img === null || !is_file($img['path'])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Aucune image disponible.";
    exit;
}

// Garde-fou : le fichier servi doit être sous la racine des snapshots.
// Slash final pour éviter qu'un dossier frère préfixé (/a/snapXXX) passe.
$root = realpath(snap_root());
$real = realpath($img['path']);
if ($root === false || $real === false
    || !str_starts_with($real, rtrim($root, '/') . '/')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Accès refusé.";
    exit;
}

$original = access_wants_original($rights);

// Version masquée : la dernière image peut être un upload FTP en cours
// (fichier tronqué), que le masque refuse — échec fermé. Plutôt qu'un 503
// toutes les 30 s dans la vue Live, on se rabat sur les précédentes du même
// jour. Jamais sur l'original.
$masked = null;
if (!$original) {
    $candidates = array_reverse(list_day_dir(dirname($img['path'])));
    foreach (array_slice($candidates, 0, 3) as $cand) {
        $masked = masked_image($cand);
        if ($masked !== null) {
            $img = $cand;
            break;
        }
    }
}

// Anti-cache : l'image courante doit toujours être fraîche.
header('Pragma: no-cache');
header('Expires: 0');
serve_image($img, $original, 'no-store, no-cache, must-revalidate, max-age=0', $masked);
