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

cors_headers();

$img = latest_image();

if ($img === null || !is_file($img['path'])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo "Aucune image disponible.";
    exit;
}

$original = access_wants_original($rights);

// Version masquée : la dernière image peut être un upload FTP en cours
// (fichier tronqué), que le masque refuse — échec fermé. Plutôt qu'un 503
// toutes les 30 s dans la vue Live, on se rabat sur les précédentes du même
// jour. Jamais sur l'original. Chaque candidate repasse le garde-fou de
// confinement (snap_confined) : l'image servie, pas seulement la dernière.
$candidates = $original ? [$img] : array_slice(array_reverse(list_day_dir(dirname($img['path']))), 0, 3);
$served = null;
$masked = null;
foreach ($candidates as $cand) {
    if (!snap_confined($cand['path'])) {
        continue;
    }
    if ($original) {
        $served = $cand;
        break;
    }
    $masked = masked_image($cand);
    if ($masked !== null) {
        $served = $cand;
        break;
    }
}
if ($served === null) {
    if ($original || !snap_confined($img['path'])) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Accès refusé.";
        exit;
    }
    // Aucune candidate ne se masque : serve_image() refait l'essai sur la
    // dernière et répond 503 (échec fermé), jamais l'original.
    $served = $img;
}

// Anti-cache : l'image courante doit toujours être fraîche.
header('Pragma: no-cache');
header('Expires: 0');
serve_image($served, $original, 'no-store, no-cache, must-revalidate, max-age=0', $masked);
