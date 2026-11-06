<?php
/**
 * images.php — liste JSON des images + cleanup paresseux.
 *
 * Source du timelapse, de l'historique et du refresh de l'image courante.
 * Pas de cron : ce script fait aussi le ménage de la rétention (throttlé),
 * avant même le contrôle d'accès. Voir doc/TECHNIQUE.md §3, §4.
 *
 *   images.php                                  fenêtre timelapse courante
 *   images.php?date=AAAA-MM-JJ&from=HH:MM&to=HH:MM
 *                                               plage d'un jour (droit history)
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

$now = time();

// Dernière image disponible : sert d'ancre au cleanup ET à la fenêtre.
$last = latest_image();

// Ménage AVANT le contrôle d'accès : voir cleanup_throttled().
cleanup_throttled($now, $last);

$rights = access_require();

cors_headers();

/** Réponse d'erreur JSON (requête mal formée). */
$fail = static function (int $code, string $msg): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
};

// Ancre commune : dernière image, jamais au-delà de l'heure courante
// (voir anchor_ts — c'est ce qui protège l'archive d'une horloge caméra
// en avance).
$anchor = anchor_ts($last, $now);

$range = null;
$sampled = null;   // nombre d'images de la plage, si elle a été échantillonnée
if (isset($_GET['date']) || isset($_GET['from']) || isset($_GET['to'])) {
    if (!$rights['history']) {
        $fail(403, 'Historique non autorisé pour ce jeton.');
    }
    $date = $_GET['date'] ?? '';
    $from = $_GET['from'] ?? '00:00';
    $to   = $_GET['to'] ?? '23:59';
    if (!is_string($date) || !is_string($from) || !is_string($to)
        || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d) !== 1
        || !checkdate((int)$d[2], (int)$d[3], (int)$d[1])
        || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $from, $f) !== 1
        || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $to, $t) !== 1) {
        $fail(400, 'Paramètres attendus : date=AAAA-MM-JJ, from=HH:MM, to=HH:MM.');
    }
    $start = mktime((int)$f[1], (int)$f[2], 0, (int)$d[2], (int)$d[3], (int)$d[1]);
    $end   = mktime((int)$t[1], (int)$t[2], 59, (int)$d[2], (int)$d[3], (int)$d[1]);
    if ($start === false || $end === false || $end < $start) {
        $fail(400, "L'heure de fin doit suivre l'heure de début.");
    }
    $range = [$start, $end];
}

if ($range === null) {
    // --- Fenêtre ancrée sur la dernière image (pas sur l'heure courante),
    //     pour que le timelapse reste rejouable même si la caméra s'est
    //     arrêtée. Fenêtre bornée par la rétention (EFFECTIVE_WINDOW_SECONDS).
    $imgs = list_window(EFFECTIVE_WINDOW_SECONDS, $anchor);
    // Borne le nombre renvoyé (garde les plus récentes).
    if (count($imgs) > MAX_IMAGES) {
        $imgs = array_slice($imgs, -MAX_IMAGES);
    }
} else {
    [$start, $end] = $range;
    $imgs = list_window($end - $start, $end);
    // Plage longue : échantillonnage régulier plutôt que troncature — une
    // journée entière se rejoue en accéléré, du début à la fin.
    $n = count($imgs);
    if ($n > MAX_IMAGES) {
        $sampled = $n;
        $picked = [$imgs[$n - 1]];
        if (MAX_IMAGES > 1) {
            $picked = [];
            for ($i = 0; $i < MAX_IMAGES; $i++) {
                $picked[] = $imgs[(int)round($i * ($n - 1) / (MAX_IMAGES - 1))];
            }
        }
        $imgs = $picked;
    }
}

$out = array_map(static function (array $i): array {
    return [
        'url'  => image_url($i['path']),
        'ts'   => $i['ts'],
        'time' => date('H:i:s', $i['ts']),
    ];
}, $imgs);

$payload = [
    'now'     => $now,                  // heure serveur (pour calcul fraîcheur)
    'last_ts' => $last['ts'] ?? null,   // epoch de la dernière image
    'count'   => count($out),
    'images'  => $out,
];
if ($rights['history']) {
    // Jours disponibles, pour le sélecteur de l'historique. Absent sans le
    // droit : la réponse ne laisse pas deviner que l'archive existe.
    $payload['days'] = list_days();
    if ($range !== null) {
        $payload['sampled'] = $sampled;
    }
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
echo json_encode($payload, JSON_UNESCAPED_SLASHES);
