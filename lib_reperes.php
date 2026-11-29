<?php
/**
 * lib_reperes.php — repères de visibilité et cadrage de la manche à air.
 *
 * Données d'affichage seulement : des points nommés, avec leur distance, posés
 * sur l'image (en % de sa largeur et de sa hauteur), et un rectangle qui
 * cadre la manche à air pour la vignette agrandie. Ils sont dessinés par le
 * navigateur PAR-DESSUS l'image déjà masquée par le serveur : rien ici ne
 * touche au masque ni ne donne accès à un pixel de plus.
 *
 * Enregistrés par l'éditeur (reperes.php, droit `admin`) dans
 * data/reperes.json. Un fichier absent ou invalide donne « aucun repère » :
 * pas d'échec fermé ici, puisqu'il n'y a rien à protéger.
 *
 * Copyright (C) 2026 Stephanfo — AGPL-3.0, voir LICENSE.
 */
declare(strict_types=1);

/** Limites : un usage réel en est loin. */
const REPERES_MAX = 30;
const REPERE_NOM_MAX = 60;
const REPERE_KM_MAX = 300;
/** Vignette de la manche à air : largeur en % de l'image, et coin. */
const REPERES_WS_TAILLES = [20, 30, 40, 50];
const REPERES_WS_TAILLE  = 30;
const REPERES_WS_COINS   = ['bas-gauche', 'bas-droite', 'haut-gauche', 'haut-droite'];
const REPERES_WS_COIN    = 'bas-gauche';

function reperes_store_path(): string
{
    return __DIR__ . '/data/reperes.json';
}

/** Un nombre JSON (int ou float), dans [min, max]. */
function reperes_num(mixed $v, float $min, float $max): ?float
{
    if (!(is_int($v) || is_float($v)) || !is_finite((float)$v)) {
        return null;
    }
    $v = (float)$v;
    return $v >= $min && $v <= $max ? $v : null;
}

/**
 * Valide et normalise les repères reçus de l'éditeur : structure
 * reconstruite (aucune clé étrangère ne passe), coordonnées au dixième de %,
 * distances au dixième de km, noms sans caractère de contrôle. Une liste vide
 * et une manche absente sont permises : retirer un repère ne cache rien.
 *
 * @return array{points:list<array{nom:string,km:float,x:float,y:float}>,manche:?array{x:float,y:float,w:float,h:float,taille:int,coin:string}}|null
 */
function reperes_normalize(mixed $input): ?array
{
    if (!is_array($input) || !is_array($input['points'] ?? null)
        || !array_key_exists('manche', $input)) {
        return null;
    }
    $list = $input['points'];
    if (count($list) > REPERES_MAX || ($list !== [] && array_keys($list) !== range(0, count($list) - 1))) {
        return null;
    }
    $points = [];
    foreach ($list as $p) {
        if (!is_array($p) || !is_string($p['nom'] ?? null)) {
            return null;
        }
        $nom = trim($p['nom']);
        // Sans mbstring : preg en mode /u échoue (false) sur un UTF-8 invalide.
        if ($nom === '' || preg_match('/\p{C}/u', $nom) !== 0
            || preg_match_all('/./su', $nom) > REPERE_NOM_MAX) {
            return null;
        }
        $km = reperes_num($p['km'] ?? null, 0.1, REPERE_KM_MAX);
        $x = reperes_num($p['x'] ?? null, 0, 100);
        $y = reperes_num($p['y'] ?? null, 0, 100);
        if ($km === null || $x === null || $y === null) {
            return null;
        }
        $points[] = ['nom' => $nom, 'km' => round($km, 1), 'x' => round($x, 1), 'y' => round($y, 1)];
    }
    $manche = null;
    if ($input['manche'] !== null) {
        $m = $input['manche'];
        if (!is_array($m)) {
            return null;
        }
        $x = reperes_num($m['x'] ?? null, 0, 99);
        $y = reperes_num($m['y'] ?? null, 0, 99);
        $w = reperes_num($m['w'] ?? null, 1, 100);
        $h = reperes_num($m['h'] ?? null, 1, 100);
        if ($x === null || $y === null || $w === null || $h === null
            || $x + $w > 100.05 || $y + $h > 100.05) {
            return null;
        }
        // Taille et coin de la vignette : facultatifs (défauts), listes fermées.
        $taille = $m['taille'] ?? REPERES_WS_TAILLE;
        $coin = $m['coin'] ?? REPERES_WS_COIN;
        if (!in_array($taille, REPERES_WS_TAILLES, true) || !in_array($coin, REPERES_WS_COINS, true)) {
            return null;
        }
        $manche = ['x' => round($x, 1), 'y' => round($y, 1), 'w' => round($w, 1), 'h' => round($h, 1),
                   'taille' => $taille, 'coin' => $coin];
    }
    return ['points' => $points, 'manche' => $manche];
}

/**
 * Repères en service. `erreur` vrai si data/reperes.json existe mais ne se
 * lit pas : la page n'affiche alors aucun repère, l'éditeur le signale.
 *
 * @return array{points:list<array{nom:string,km:float,x:float,y:float}>,manche:?array,erreur:bool}
 */
function reperes_load(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $empty = ['points' => [], 'manche' => null, 'erreur' => false];
    $path = reperes_store_path();
    if (!file_exists($path)) {
        return $cache = $empty;
    }
    $raw = @file_get_contents($path);
    $data = is_string($raw) && strlen($raw) <= 65536 ? reperes_normalize(json_decode($raw, true)) : null;
    if ($data === null) {
        return $cache = ['erreur' => true] + $empty;
    }
    return $cache = $data + ['erreur' => false];
}

/** @param array{points:array,manche:?array} $reperes Déjà normalisé. */
function reperes_save(array $reperes): bool
{
    return json_save_atomic(reperes_store_path(), $reperes, 'reperes');
}
