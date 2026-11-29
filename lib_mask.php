<?php
/**
 * Webcam — masque de confidentialité et service des images.
 *
 * Inclus par lib.php ; pas un point d'entrée.
 *
 * Le masque (MASK_ZONES, voir lib.php) est appliqué côté serveur — jamais dans le
 * navigateur, qui recevrait sinon l'original. Chaque image est masquée une
 * seule fois, à sa première demande (pas de cron), puis gardée dans
 * `cache/<empreinte du masque>/AAAA/MM/JJ/<nom>.jpg`.
 *
 * Règle d'or : ÉCHEC FERMÉ. Si le masque ne peut pas être appliqué (GD
 * absent, JPEG illisible ou tronqué, mémoire), on répond 503 — jamais
 * l'original à la place.
 *
 * Copyright (C) 2026 Stephanfo
 *
 * Ce programme est un logiciel libre : vous pouvez le redistribuer et/ou le
 * modifier selon les termes de la GNU Affero General Public License version 3,
 * telle que publiée par la Free Software Foundation. Distribué sans aucune
 * garantie — voir le fichier LICENSE.
 */

declare(strict_types=1);

/**
 * Version de l'algorithme de rendu. L'incrémenter quand le rendu change (flou
 * plus fort, autre couleur) : l'empreinte change, le cache est régénéré.
 * 2 : niveaux de flou renumérotés de 1 à 8 (un 'level' enregistré change de
 * sens).
 */
const MASK_ALGO_VERSION = 2;

/** Aplat des zones opaques. */
const MASK_OPAQUE_RGB = [32, 32, 32];

/**
 * Niveau de flou (clé 'level' d'une zone floue), de 1 (le plus léger) à 8
 * (le plus fort) → [N, M, passes] : l'image est ramenée à 1/N de sa taille,
 * ré-agrandie à 1/M, floutée `passes` fois, puis remise à taille réelle.
 *
 * - 4 à 8 (léger à très fort) masquent : visages et plaques y restent
 *   illisibles. Le niveau 6 (défaut) est le flou d'origine, d'où une
 *   empreinte inchangée pour les masques sans 'level'.
 * - 1 à 3 (adoucissement, minimal, très léger), pour le décor, allègent aussi
 *   l'étage intermédiaire (1/4, moins de passes) : à 1/8 et 6 passes,
 *   réduire N seul ne changeait presque rien. Ils ne masquent plus vraiment :
 *   un grand texte ou un visage proches de la caméra peuvent redevenir
 *   lisibles, dès le niveau 2 et nettement au niveau 1.
 */
const MASK_BLUR_LEVELS = [
    1 => [8, 4, 1], 2 => [12, 4, 2], 3 => [16, 4, 3],
    4 => [24, 8, 6], 5 => [40, 8, 6], 6 => [64, 8, 6], 7 => [96, 8, 6], 8 => [128, 8, 6],
];
const MASK_BLUR_DEFAULT = 6;

/** Qualité JPEG des images masquées (dans l'empreinte : la changer refait le cache). */
const MASK_JPEG_QUALITY = 90;

/**
 * Âge minimal (s) d'un original avant que sa version masquée soit mise en
 * cache. Un upload FTP en cours donne un fichier tronqué que GD décode quand
 * même (bas d'image gris) : on le masque et on le sert, mais on ne fige pas
 * ce rendu raté en cache.
 */
const MASK_CACHE_MIN_AGE = 10;

/** Racine du cache des images masquées : `cache/` à côté de l'app. */
function cache_root(): string
{
    return __DIR__ . '/cache';
}

/**
 * Empreinte du masque courant (12 hex). Elle nomme le dossier de cache et
 * figure dans les URLs : changer le masque change les deux.
 */
function mask_version(): string
{
    static $v = null;
    return $v ??= substr(hash('sha256', MASK_ALGO_VERSION . '|' . MASK_JPEG_QUALITY . '|' . json_encode(MASK_ZONES)), 0, 12);
}

/**
 * Applique le masque à un JPEG et renvoie le JPEG masqué, ou null en cas
 * d'échec (l'appelant répond 503, jamais l'original).
 *
 * Coût mesuré : ~100 ms pour du 1080p avec une zone floue et une opaque. Le
 * flou n'est pas un flou gaussien plein cadre (des secondes en GD) : l'image
 * est réduite très fort, adoucie, puis ré-agrandie — un flou large pour le
 * prix de quelques redimensionnements. Le résultat est collé dans chaque
 * polygone par le remplissage « tuilé » natif de GD (IMG_COLOR_TILED avec une
 * tuile de la taille de l'image), sans boucle pixel par pixel en PHP.
 *
 * Le ré-encodage supprime au passage les métadonnées EXIF de l'original —
 * dont la vignette embarquée, qui serait sinon une copie NON masquée.
 */
function mask_render(string $srcPath): ?string
{
    // Un JPEG tronqué ou corrompu ne lève qu'un avertissement : on le traite
    // comme un échec.
    $warned = false;
    set_error_handler(static function () use (&$warned): bool {
        $warned = true;
        return true;
    });
    try {
        $img = imagecreatefromjpeg($srcPath);
        if ($img === false || $warned) {
            return null;
        }
        $w = imagesx($img);
        $h = imagesy($img);

        $px = static function (array $points) use ($w, $h): array {
            $flat = [];
            foreach ($points as [$x, $y]) {
                $flat[] = (int)round($x / 100 * $w);
                $flat[] = (int)round($y / 100 * $h);
            }
            return $flat;
        };

        $blurred = [];  // une copie floutée par niveau utilisé
        foreach (MASK_ZONES as $zone) {
            if ($zone['type'] === 'blur') {
                $level = $zone['level'] ?? MASK_BLUR_DEFAULT;
                $blurred[$level] ??= mask_blurred_copy($img, $w, $h, $level);
                if ($blurred[$level] === null) {
                    return null;
                }
                imagesettile($img, $blurred[$level]);
                $ok = imagefilledpolygon($img, $px($zone['points']), IMG_COLOR_TILED);
            } else {
                [$r, $g, $b] = MASK_OPAQUE_RGB;
                $ok = imagefilledpolygon($img, $px($zone['points']), imagecolorallocate($img, $r, $g, $b));
            }
            if ($ok === false) {
                return null;
            }
        }

        ob_start();
        $ok = imagejpeg($img, null, MASK_JPEG_QUALITY);
        $bytes = (string)ob_get_clean();
        return ($ok && $bytes !== '' && !$warned) ? $bytes : null;
    } catch (Throwable $e) {
        return null;
    } finally {
        restore_error_handler();
    }
}

/**
 * Copie floutée de l'image entière, à la même taille (pour servir de tuile
 * alignée sur l'origine), au niveau demandé (MASK_BLUR_LEVELS).
 *
 * Deux étages : réduction à 1/N (le détail disparaît ; N = 64 au niveau 6), passage à 1/M
 * (1/8 au niveau 6) et flou gaussien (les blocs disparaissent), puis retour à la taille
 * d'origine.
 * Un seul étage laisse une pixellisation visible.
 *
 * @param GdImage $img
 * @return GdImage|null
 */
function mask_blurred_copy($img, int $w, int $h, int $level = MASK_BLUR_DEFAULT)
{
    [$div, $midDiv, $passes] = MASK_BLUR_LEVELS[$level] ?? MASK_BLUR_LEVELS[MASK_BLUR_DEFAULT];
    $sw = max(4, intdiv($w, $div));
    $sh = max(4, intdiv($h, $div));
    $mw = max($sw, intdiv($w, $midDiv));
    $mh = max($sh, intdiv($h, $midDiv));

    $small = imagecreatetruecolor($sw, $sh);
    $mid   = imagecreatetruecolor($mw, $mh);
    $full  = imagecreatetruecolor($w, $h);
    if ($small === false || $mid === false || $full === false) {
        return null;
    }
    imagecopyresampled($small, $img, 0, 0, 0, 0, $sw, $sh, $w, $h);
    imagecopyresampled($mid, $small, 0, 0, 0, 0, $mw, $mh, $sw, $sh);
    for ($i = 0; $i < $passes; $i++) {
        imagefilter($mid, IMG_FILTER_GAUSSIAN_BLUR);
    }
    imagecopyresampled($full, $mid, 0, 0, 0, 0, $w, $h, $mw, $mh);
    return $full;
}

/**
 * Version masquée d'une image : chemin du fichier en cache, ou contenu JPEG
 * si le cache n'a pas pu (ou pas dû) être écrit. null si le masque n'a pas pu
 * être appliqué.
 *
 * Le cache est une optimisation, jamais une condition de correction : un
 * dossier `cache/` non inscriptible fait masquer à chaque requête (plus de
 * CPU), pas servir l'original.
 *
 * @param array{path:string,name:string,ts:int} $img
 * @return array{file:string}|array{bytes:string}|null
 */
function masked_image(array $img): ?array
{
    $cached = mask_cache_path($img);
    if (is_file($cached) && filesize($cached) > 0) {
        return ['file' => $cached];
    }

    $bytes = mask_render($img['path']);
    if ($bytes === null) {
        return null;
    }

    $mtime = @filemtime($img['path']);
    if ($mtime !== false && time() - $mtime >= MASK_CACHE_MIN_AGE) {
        $dir = dirname($cached);
        if (is_dir($dir) || @mkdir($dir, 0755, true)) {
            // Écriture atomique : un lecteur concurrent voit l'ancien état ou
            // le fichier complet, jamais un JPEG à moitié écrit.
            $tmp = $dir . '/.' . $img['name'] . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $bytes) === strlen($bytes)) {
                if (!@rename($tmp, $cached)) {
                    @unlink($tmp);
                }
            } else {
                @unlink($tmp);
            }
        }
    }
    return ['bytes' => $bytes];
}

/** Emplacement en cache de la version masquée d'une image. */
function mask_cache_path(array $img): string
{
    return cache_root() . '/' . mask_version() . '/' . snap_rel($img['path']);
}

/** Budget (s) du préchauffage du cache, après la réponse de images.php. */
const MASK_WARM_SECONDS = 5;

/**
 * Préchauffe le cache : masque, dans le budget de temps, les images de la
 * liste qui n'ont pas encore de version masquée. Renvoie le nombre rendu.
 *
 * Sans cron, c'est images.php qui l'appelle une fois sa réponse envoyée
 * (fastcgi_finish_request) : le visiteur ne l'attend pas, et le timelapse
 * trouve ses images prêtes au lieu de les faire masquer à la cadence de la
 * lecture. Pure optimisation : rien ici n'est une condition de correction.
 *
 *   - du plus récent au plus ancien : en régime établi, seules les images
 *     arrivées depuis le dernier passage manquent ; et sur un cache vide (masque
 *     changé), un timelapse lancé depuis le début ne refait pas le même travail ;
 *   - un seul passage à la fois (verrou non bloquant) : tous les visiteurs
 *     pollent images.php, un seul processus PHP est occupé ;
 *   - images trop jeunes ignorées (MASK_CACHE_MIN_AGE : upload possiblement
 *     en cours, elles ne seraient pas mises en cache) ;
 *   - arrêt au premier rendu qui échoue ou qui n'aboutit pas en cache (dossier
 *     non inscriptible) : insister brûlerait le budget à chaque appel pour rien.
 *
 * @param list<array{path:string,name:string,ts:int}> $imgs
 */
function mask_warm(array $imgs, float $budget = MASK_WARM_SECONDS): int
{
    if (MASK_ZONES === []) {
        return 0;
    }
    $now = time();
    $todo = [];
    foreach (array_reverse($imgs) as $img) {
        $mt = @filemtime($img['path']);
        if ($mt !== false && $now - $mt >= MASK_CACHE_MIN_AGE && !is_file(mask_cache_path($img))) {
            $todo[] = $img;
        }
    }
    if ($todo === []) {
        return 0;
    }
    $root = cache_root();
    if (!is_dir($root) && !@mkdir($root, 0755, true)) {
        return 0;
    }
    $lock = @fopen($root . '/.warm.lock', 'c');
    if ($lock === false) {
        return 0;
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return 0;
    }
    $t0 = microtime(true);
    $n = 0;
    foreach ($todo as $img) {
        if (microtime(true) - $t0 >= $budget) {
            break;
        }
        if (is_file(mask_cache_path($img))) {
            continue;   // servie entre-temps par image.php
        }
        if (masked_image($img) === null || !is_file(mask_cache_path($img))) {
            break;
        }
        $n++;
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $n;
}

/**
 * Sert une image de snap/, masquée ou non, et termine le script.
 *
 * @param array{path:string,name:string,ts:int} $img
 * @param bool   $original     true : l'original ; false : la version masquée.
 * @param string $cacheControl Valeur de l'en-tête Cache-Control.
 * @param array{file:string}|array{bytes:string}|null $masked Version masquée
 *        déjà calculée par l'appelant (évite de la recalculer).
 */
function serve_image(array $img, bool $original, string $cacheControl, ?array $masked = null): void
{
    $file = null;
    $bytes = null;
    if ($original) {
        $file = $img['path'];
    } else {
        $m = $masked ?? masked_image($img);
        if ($m === null) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store, max-age=0');
            header('Retry-After: 30');
            echo "Image momentanément indisponible.\n";
            exit;
        }
        $file = $m['file'] ?? null;
        $bytes = $m['bytes'] ?? null;
    }

    header('Content-Type: image/jpeg');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: ' . $cacheControl);
    // CAM_PREFIX est interpolé sans échappement : c'est la validation de
    // config (règle 'prefix') qui exclut guillemet, point-virgule et CR/LF.
    header('Content-Disposition: inline; filename="'
        . CAM_PREFIX . '_' . date('Ymd_His', $img['ts']) . ($original ? '' : '_masque') . '.jpg"');
    if ($file !== null) {
        header('Content-Length: ' . (string)filesize($file));
        readfile($file);
    } else {
        header('Content-Length: ' . (string)strlen((string)$bytes));
        echo $bytes;
    }
    exit;
}

/**
 * Ménage du cache, appelé par le cleanup de `images.php` :
 *
 *   - les dossiers d'une ancienne empreinte de masque sont vidés en entier
 *     (le masque a changé, ces rendus ne servent plus) ;
 *   - dans le dossier courant, une version masquée part dès que son original
 *     n'existe plus — c'est le cleanup de snap/ qui porte la rétention, avec
 *     ses deux horloges ; le cache ne fait que le suivre.
 *
 * Seuls les noms du contrat caméra et les temporaires d'écriture sont
 * supprimés : rien d'autre trouvé dans `cache/` n'est touché.
 */
function cleanup_cache(): void
{
    $root = cache_root();
    if (!is_dir($root)) {
        return;
    }
    $current = MASK_ZONES === [] ? null : mask_version();
    $snap = snap_root();

    foreach (scan_dirs($root, '/^[0-9a-f]{12}$/') as $ver) {
        $stale = $ver !== $current;
        foreach (scan_dirs("$root/$ver", '/^\d{4}$/') as $y) {
            foreach (scan_dirs("$root/$ver/$y", '/^\d{2}$/') as $m) {
                foreach (scan_dirs("$root/$ver/$y/$m", '/^\d{2}$/') as $d) {
                    $dir = "$root/$ver/$y/$m/$d";
                    foreach (scandir($dir) ?: [] as $name) {
                        $path = "$dir/$name";
                        if (!is_file($path)) {
                            continue;
                        }
                        $isTmp = preg_match('/^\..+\.[0-9a-f]{8}\.tmp$/', $name) === 1;
                        if (!$isTmp && !is_cam_filename($name)) {
                            continue;
                        }
                        // Temporaire abandonné (process tué en cours d'écriture).
                        if ($isTmp) {
                            $mt = @filemtime($path);
                            if ($stale || ($mt !== false && time() - $mt > 300)) {
                                @unlink($path);
                            }
                            continue;
                        }
                        if ($stale || !is_file("$snap/$y/$m/$d/$name")) {
                            @unlink($path);
                        }
                    }
                    @rmdir($dir);
                }
                @rmdir("$root/$ver/$y/$m");
            }
            @rmdir("$root/$ver/$y");
        }
        @rmdir("$root/$ver");
    }
}

/** Limites d'un masque envoyé par l'éditeur : un masque réel en est loin. */
const MASK_MAX_ZONES = 32;
const MASK_MAX_POINTS = 64;

/**
 * Valide et normalise un masque reçu de l'éditeur : zones reconstruites
 * (aucune clé étrangère ne passe), coordonnées arrondies au dixième.
 * null si le masque est invalide, hors limites ou VIDE : depuis le web, on
 * peut changer le masque, jamais le retirer (voir doc/SECURITE.md).
 *
 * @return array<int,array{type:string,points:array<int,array{0:float,1:float}>}>|null
 */
function mask_normalize(mixed $input): ?array
{
    if (!is_array($input) || $input === [] || count($input) > MASK_MAX_ZONES
        || array_keys($input) !== range(0, count($input) - 1)) {
        return null;
    }
    $zones = [];
    foreach ($input as $zone) {
        if (!is_array($zone) || !is_array($zone['points'] ?? null)
            || count($zone['points']) > MASK_MAX_POINTS) {
            return null;
        }
        $points = [];
        foreach ($zone['points'] as $p) {
            if (!is_array($p) || count($p) !== 2 || !isset($p[0], $p[1])) {
                return null;
            }
            if (!(is_int($p[0]) || is_float($p[0])) || !(is_int($p[1]) || is_float($p[1]))) {
                return null;
            }
            $points[] = [round((float)$p[0], 1), round((float)$p[1], 1)];
        }
        $out = ['type' => $zone['type'] ?? null, 'points' => $points];
        // Niveau de flou : zones floues seulement (ignoré sur une zone opaque,
        // que l'éditeur a pu faire passer de floue à opaque), omis au défaut
        // pour garder la même empreinte — donc le même cache — qu'avant.
        if ($out['type'] === 'blur' && array_key_exists('level', $zone)) {
            if (!is_int($zone['level'])) {
                return null;
            }
            if ($zone['level'] !== MASK_BLUR_DEFAULT) {
                $out['level'] = $zone['level'];
            }
        }
        $zones[] = $out;
    }
    return config_mask_ok($zones) ? $zones : null;
}

/**
 * Enregistre le masque dans data/mask.json, de façon atomique (temporaire
 * puis rename) : un lecteur concurrent voit l'ancien masque ou le nouveau,
 * jamais un fichier à moitié écrit — qui arrêterait l'app (échec fermé).
 *
 * @param array<int,array{type:string,points:array,level?:int}> $zones Déjà normalisé.
 */
function mask_save(array $zones): bool
{
    return json_save_atomic(mask_store_path(), $zones, 'mask');
}
