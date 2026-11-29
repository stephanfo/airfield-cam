<?php
/**
 * Webcam — fonctions partagées.
 *
 * Les images sont poussées par FTP par la caméra dans :
 *   <SNAP_ROOT>/AAAA/MM/JJ/<CAM_PREFIX>_<canal>_AAAAMMJJhhmmss.jpg
 *
 * Voir doc/TECHNIQUE.md pour les contrats et contraintes.
 *
 * Copyright (C) 2026 Stephanfo
 *
 * Ce programme est un logiciel libre : vous pouvez le redistribuer et/ou le
 * modifier selon les termes de la GNU Affero General Public License version 3,
 * telle que publiée par la Free Software Foundation. Distribué sans aucune
 * garantie — voir le fichier LICENSE.
 */

declare(strict_types=1);

// Configuration : config.php (local, non versionné) sinon config.example.php.
// Le fallback permet de faire tourner le projet sans étape d'installation.
if (is_file(__DIR__ . '/config.php')) {
    require __DIR__ . '/config.php';
} elseif (is_file(__DIR__ . '/config.example.php')) {
    require __DIR__ . '/config.example.php';
} else {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Configuration absente : copier config.example.php en config.php.\n");
}

/**
 * Contrat de configuration : constante => forme attendue.
 *
 * Un `config.php` écrit pour une version antérieure peut manquer une clé
 * ajoutée depuis ; une valeur peut aussi être présente mais inutilisable.
 * Les deux cas se manifestaient tard et mal — fatale « Undefined constant »
 * au milieu d'une requête, donc page blanche en production, ou pire : un
 * silence. Un fuseau mal orthographié fait retomber PHP sur UTC et décale
 * toutes les heures affichées sans rien signaler.
 *
 * On contrôle donc présence ET forme, avant toute utilisation. Trois règles
 * ne sont pas cosmétiques :
 *
 *   'prefix' — CAM_PREFIX est le seul fragment de config qui atteigne un
 *   nom de fichier et un en-tête HTTP. Le `.htaccess` ne sert que les noms
 *   `[A-Za-z0-9_-]+_<canal>_<horodatage>.jpg` : un préfixe hors de ce jeu
 *   produirait une liste JSON dont Apache refuse chaque image (403), panne
 *   invisible en dev où le `.htaccess` n'est pas lu.
 *
 *   'color' — THEME_COLOR et THEME_ACCENT sont injectés dans un bloc
 *   <style> d'index.php. `htmlspecialchars` n'y protège de rien : <style>
 *   est un élément à texte brut, les entités n'y sont jamais décodées.
 *   C'est cette contrainte de forme, et elle seule, qui empêche l'injection
 *   de règles CSS.
 *
 *   'timezone' — vérifié contre la base IANA plutôt qu'en testant le retour
 *   de `date_default_timezone_set`, pour nommer la constante fautive.
 *
 *   'access-mode' — pas de valeur implicite : ouvrir la webcam au public
 *   doit être écrit, jamais l'effet d'une constante oubliée à la mise à jour.
 *
 *   'tokens' / 'mask' — une forme fausse ouvrirait l'accès ou laisserait
 *   passer une image non masquée : on refuse de démarrer. Le message ne cite
 *   jamais un jeton (il s'affiche sur des endpoints publics).
 *
 * Voir doc/DEPLOIEMENT.md §5.
 */
const CONFIG_SPEC = [
    'CAM_PREFIX'           => 'prefix',
    'SITE_TIMEZONE'        => 'timezone',
    'SITE_TITLE'           => 'string',
    'SITE_HEADING'         => 'string',
    'SITE_LOGO_ALT'        => 'string',
    'SITE_FOOTER'          => 'string',
    'SITE_DESCRIPTION'     => 'string',
    'SITE_BASE_URL'        => 'string',
    'SITE_OG_DESCRIPTION'  => 'string',
    'SITE_OG_IMAGE'        => 'string',
    'THEME_COLOR'          => 'color',
    'THEME_ACCENT'         => 'color',
    'CORS_ALLOWED_ORIGINS' => 'origins',
    'ACCESS_MODE'          => 'access-mode',
    'ACCESS_TOKENS'        => 'tokens',
    'PRIVACY_MASK'         => 'mask',
    'WINDOW_SECONDS'       => 'positive-int',
    'RETENTION_SECONDS'    => 'positive-int',
    'MAX_IMAGES'           => 'positive-int',
    'REFRESH_MS'           => 'positive-int',
    'LIST_MS'              => 'positive-int',
    'BASE_FPS'             => 'positive-int',
    'WARN_STALE_S'         => 'positive-int',
];

/**
 * Forme attendue, en clair, pour le message d'erreur.
 *
 * Ne jamais y reprendre la valeur reçue : ce message s'affiche sur des
 * endpoints publics. Nommer la constante et la forme suffit à diagnostiquer
 * (les noms sont de toute façon publics, ils sont dans config.example.php)
 * et n'expose pas le contenu de la configuration.
 */
const CONFIG_EXPECTED = [
    'string'       => 'chaîne de caractères attendue',
    'prefix'       => 'lettres, chiffres, tiret et underscore uniquement',
    'timezone'     => "identifiant de fuseau IANA attendu (ex. 'Europe/Paris')",
    'color'        => "couleur hexadécimale attendue (ex. '#045BCB')",
    'origins'      => 'tableau de chaînes attendu',
    'positive-int' => 'entier strictement positif attendu',
    'access-mode'  => "'public' ou 'token' attendu",
    'tokens'       => "tableau nom => ['token' => ≥ 16 caractères [A-Za-z0-9_-], "
        . "'history' => bool, 'unmasked' => bool, 'admin' => bool] attendu, "
        . 'noms [A-Za-z0-9_-], jetons tous différents',
    'mask'         => "liste de zones ['type' => 'opaque'|'blur', 'points' => "
        . "au moins 3 [x, y] entre 0 et 100] attendue ; une zone 'blur' peut "
        . "ajouter 'level' => 1 à 8 (6 par défaut)",
];

/** Forme d'un jeton (et d'un nom de jeton) : sûr en URL, en cookie et en log. */
const TOKEN_RE = '/^[A-Za-z0-9_-]{16,128}$/';
const TOKEN_NAME_RE = '/^[A-Za-z0-9_-]{1,64}$/';

/** Validation de ACCESS_TOKENS (voir CONFIG_SPEC, règle 'tokens'). */
function config_tokens_ok(mixed $v): bool
{
    if (!is_array($v)) {
        return false;
    }
    $seen = [];
    foreach ($v as $name => $def) {
        if (!is_string($name) || preg_match(TOKEN_NAME_RE, $name) !== 1 || !is_array($def)) {
            return false;
        }
        // Exactement ces quatre clés : une faute de frappe (« unmask ») ne doit
        // pas passer pour un droit refusé — ni l'inverse.
        if (count($def) !== 4) {
            return false;
        }
        foreach (['history', 'unmasked', 'admin'] as $k) {
            if (!array_key_exists($k, $def) || !is_bool($def[$k])) {
                return false;
            }
        }
        $t = $def['token'] ?? null;
        if (!is_string($t) || preg_match(TOKEN_RE, $t) !== 1 || isset($seen[$t])) {
            return false;
        }
        $seen[$t] = true;
    }
    return true;
}

/** Validation de PRIVACY_MASK (voir CONFIG_SPEC, règle 'mask'). */
function config_mask_ok(mixed $v): bool
{
    if (!is_array($v)) {
        return false;
    }
    foreach ($v as $zone) {
        if (!is_array($zone)
            || !in_array($zone['type'] ?? null, ['opaque', 'blur'], true)
            || !is_array($zone['points'] ?? null) || count($zone['points']) < 3) {
            return false;
        }
        // 'level' (niveau de flou, 1 à 8, voir MASK_BLUR_LEVELS) : facultatif,
        // zones floues seulement.
        $hasLevel = array_key_exists('level', $zone);
        if (count($zone) !== ($hasLevel ? 3 : 2)
            || ($hasLevel && ($zone['type'] !== 'blur' || !is_int($zone['level'])
                || $zone['level'] < 1 || $zone['level'] > 8))) {
            return false;
        }
        foreach ($zone['points'] as $p) {
            if (!is_array($p) || count($p) !== 2 || !isset($p[0], $p[1])) {
                return false;
            }
            foreach ([$p[0], $p[1]] as $c) {
                if (!(is_int($c) || is_float($c)) || $c < 0 || $c > 100) {
                    return false;
                }
            }
        }
    }
    return true;
}

$configErrors = [];
foreach (CONFIG_SPEC as $name => $rule) {
    if (!defined($name)) {
        $configErrors[] = "$name : constante absente";
        continue;
    }
    $v = constant($name);
    $ok = match ($rule) {
        'string'   => is_string($v),
        'prefix'   => is_string($v) && preg_match('/^[A-Za-z0-9_-]+$/', $v) === 1,
        'timezone' => is_string($v)
            && in_array($v, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true),
        'color'    => is_string($v)
            && preg_match('/^#(?:[0-9A-Fa-f]{3,4}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})$/', $v) === 1,
        // Pas de contrôle de « liste » : `in_array` se moque des clés, et
        // array_is_list() exigerait PHP 8.1 (le projet vise 8.0).
        'origins'  => is_array($v)
            && count(array_filter($v, 'is_string')) === count($v),
        'positive-int' => is_int($v) && $v > 0,
        'access-mode'  => $v === 'public' || $v === 'token',
        'tokens'       => config_tokens_ok($v),
        'mask'         => config_mask_ok($v),
    };
    if (!$ok) {
        $configErrors[] = "$name : " . CONFIG_EXPECTED[$rule];
    }
}
/**
 * Fichier du masque enregistré depuis l'éditeur (mask.php). Données, pas
 * code : jamais servi (refusé par le .htaccess), jamais inclus par PHP.
 */
function mask_store_path(): string
{
    return __DIR__ . '/data/mask.json';
}

/**
 * Écrit $data en JSON dans $path, de façon atomique (temporaire
 * `.<tag>.<8 hex>.tmp` dans le même dossier, puis rename) : un lecteur
 * concurrent voit l'ancien contenu ou le nouveau, jamais un fichier à moitié
 * écrit. Crée le dossier au besoin.
 */
function json_save_atomic(string $path, mixed $data, string $tag): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return false;
    }
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE) . "\n";
    $tmp = $dir . '/.' . $tag . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $json) !== strlen($json)) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

// Masque en service (MASK_ZONES) : celui enregistré par l'éditeur s'il
// existe, sinon PRIVACY_MASK. ÉCHEC FERMÉ : un fichier présent mais illisible,
// invalide ou vide arrête l'app au lieu de retomber sur la config — qui peut
// être plus permissive, voire vide. Seul config.php peut retirer le masque.
$maskZones = defined('PRIVACY_MASK') ? PRIVACY_MASK : [];
$maskSource = 'config';
if (file_exists(mask_store_path())) {
    $raw = @file_get_contents(mask_store_path());
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($data) && $data !== [] && config_mask_ok($data)) {
        $maskZones = $data;
        $maskSource = 'data';
    } else {
        $configErrors[] = 'data/mask.json : illisible, invalide ou vide'
            . ' (le supprimer pour revenir à PRIVACY_MASK)';
    }
    unset($raw, $data);
}
define('MASK_ZONES', $maskZones);
define('MASK_SOURCE', $maskSource);
unset($maskZones, $maskSource);

// Masque déclaré mais impossible à appliquer : on refuse de démarrer plutôt
// que de servir des originaux. Échec fermé, et nommé.
if (is_array(MASK_ZONES) && MASK_ZONES !== []
    && !(function_exists('imagecreatefromjpeg') && function_exists('imagejpeg'))) {
    $configErrors[] = 'Masque : extension PHP GD avec support JPEG requise';
}
if ($configErrors !== []) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Configuration invalide :\n- "
        . implode("\n- ", $configErrors) . "\n"
        . "Comparer config.php avec config.example.php (doc/DEPLOIEMENT.md §5).\n");
}
unset($configErrors, $name, $rule, $v, $ok);

// Fuseau pour le formatage des heures affichées. Validé ci-dessus, donc
// jamais de repli silencieux sur UTC.
date_default_timezone_set(SITE_TIMEZONE);

/**
 * Marge au-delà de laquelle un horodatage de nom de fichier est jugé faux.
 *
 * Une caméra qui perd son horloge (RTC vidée après coupure) peut pousser des
 * noms datés de plusieurs années dans le futur. Comme l'heure vient du nom,
 * cette image deviendrait la plus récente — donc l'ancre du cleanup et de la
 * fenêtre. On la refuse en amont.
 *
 * La marge est large à dessein : un fuseau caméra mal réglé décale de
 * quelques heures, ce qui reste exploitable, alors qu'une horloge perdue
 * décale d'années. Le vrai filet de sécurité contre l'effacement reste
 * `anchor_ts()`, qui ne dépasse jamais l'heure courante.
 */
const FUTURE_TOLERANCE_SECONDS = 86400;

/**
 * Fenêtre timelapse réellement exploitable.
 *
 * WINDOW_SECONDS et RETENTION_SECONDS sont indépendants, mais dans un seul
 * sens : on ne peut pas rejouer ce que le cleanup a déjà supprimé. Une
 * fenêtre plus large que la rétention serait tronquée silencieusement — on
 * la borne ici pour que l'affichage n'annonce jamais une durée indisponible.
 *
 * Garder RETENTION >= WINDOW pour utiliser la fenêtre configurée.
 */
define('EFFECTIVE_WINDOW_SECONDS', min(WINDOW_SECONDS, RETENTION_SECONDS));

/**
 * Racine du dossier des snapshots : sous-dossier snap/ à côté de l'app.
 * La caméra y pousse ses images par FTP ; aucun code applicatif dedans.
 * C'est le `.htaccess` de la racine — il n'y en a pas d'autre — qui n'y
 * laisse servir que les `.jpg` du contrat de nommage. Même layout en dev
 * et en prod.
 */
function snap_root(): string
{
    return __DIR__ . '/snap';
}

/**
 * Motif du contrat de nommage caméra, horodatage capturé en \1.
 *
 * Source unique : c'est lui qui filtre les noms acceptés dans tout le projet.
 * Strictement ancré et insensible à la casse. `preg_quote` neutralise un
 * préfixe qui contiendrait des métacaractères — même si la validation de
 * config (règle 'prefix') les exclut déjà.
 */
function cam_filename_re(): string
{
    return '/^' . preg_quote(CAM_PREFIX, '/') . '_\d+_(\d{14})\.jpg$/i';
}

/**
 * Le nom suit-il le contrat de nommage, indépendamment de la validité de
 * son horodatage ?
 *
 * Distinction utile au seul cleanup : un fichier peut être manifestement un
 * upload caméra tout en portant une date inexploitable (horloge perdue). Il
 * faut alors pouvoir le supprimer sans pour autant s'arroger le droit de
 * supprimer n'importe quel fichier trouvé dans `snap/`. Voir cleanup_old().
 */
function is_cam_filename(string $filename): bool
{
    return preg_match(cam_filename_re(), $filename) === 1;
}

/**
 * Extrait l'epoch depuis un nom <CAM_PREFIX>_<canal>_AAAAMMJJhhmmss.jpg.
 * Source de vérité pour l'heure (indépendant de filemtime, faussé par FTP).
 *
 * Deux contrôles suivent le motif, parce qu'un nom bien formé peut mentir :
 * une date impossible (que `mktime` reporterait en silence) et un horodatage
 * trop loin dans le futur (horloge caméra perdue) sont refusés.
 *
 * @return int|null epoch, ou null si le nom ne correspond pas ou si son
 *                  horodatage est inexploitable.
 */
function ts_from_name(string $filename): ?int
{
    if (!preg_match(cam_filename_re(), $filename, $m)) {
        return null;
    }
    $d = $m[1];
    $an   = (int)substr($d, 0, 4);
    $mois = (int)substr($d, 4, 2);
    $jour = (int)substr($d, 6, 2);
    $h    = (int)substr($d, 8, 2);
    $min  = (int)substr($d, 10, 2);
    $sec  = (int)substr($d, 12, 2);

    // Sans ce contrôle, mktime reporte en silence : 20260231 -> 3 mars,
    // 20261345996060 -> février 2027. Un nom corrompu donnerait une heure
    // parfaitement crédible.
    if (!checkdate($mois, $jour, $an) || $h > 23 || $min > 59 || $sec > 59) {
        return null;
    }

    $ts = mktime($h, $min, $sec, $mois, $jour, $an);
    if ($ts === false) {
        return null;
    }

    // Horloge caméra déréglée : voir FUTURE_TOLERANCE_SECONDS.
    return $ts > time() + FUTURE_TOLERANCE_SECONDS ? null : $ts;
}

/**
 * Liste les images d'un jour donné (dossier AAAA/MM/JJ), triées par ts croissant.
 *
 * @return array<int,array{path:string,name:string,ts:int}>
 */
function list_day(int $ts): array
{
    $root = snap_root();
    $dir = sprintf('%s/%s/%s/%s', $root, date('Y', $ts), date('m', $ts), date('d', $ts));
    return list_day_dir($dir);
}

/**
 * Liste les images valides d'un dossier jour, triées par ts croissant.
 *
 * @return array<int,array{path:string,name:string,ts:int}>
 */
function list_day_dir(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }

    $out = [];
    foreach (scandir($dir) ?: [] as $name) {
        $ts2 = ts_from_name($name);
        if ($ts2 === null) {
            continue;
        }
        $out[] = ['path' => $dir . '/' . $name, 'name' => $name, 'ts' => $ts2];
    }
    usort($out, fn($a, $b) => $a['ts'] <=> $b['ts']);
    return $out;
}

/**
 * Sous-dossiers de $dir dont le nom matche $pattern (ex. années, mois, jours),
 * triés par nom. Les noms AAAA/MM/JJ étant zéro-paddés, l'ordre lexical
 * est l'ordre chronologique.
 *
 * @return array<int,string> Noms de dossiers (pas les chemins complets).
 */
function scan_dirs(string $dir, string $pattern, bool $desc = false): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $sort = $desc ? SCANDIR_SORT_DESCENDING : SCANDIR_SORT_ASCENDING;
    $out = [];
    foreach (scandir($dir, $sort) ?: [] as $name) {
        if (preg_match($pattern, $name) && is_dir($dir . '/' . $name)) {
            $out[] = $name;
        }
    }
    return $out;
}

/**
 * Images sur une fenêtre glissante [now - $seconds, now].
 * Triées par ts croissant (ancien → récent).
 *
 * Balaie **tous** les dossiers jour couverts par la fenêtre, pas seulement
 * celui de début et celui de fin : WINDOW_SECONDS est librement configurable,
 * et une fenêtre de plus de 24 h perdrait sinon les jours intermédiaires.
 * En régime normal (fenêtre 1 h) cela reste un ou deux dossiers.
 *
 * L'avance de curseur passe par `mktime` plutôt que par `+ 86400` : au
 * changement d'heure, un jour ne fait pas 86400 secondes.
 *
 * @return array<int,array{path:string,name:string,ts:int}>
 */
function list_window(int $seconds, ?int $now = null): array
{
    $now ??= time();
    $start = $now - $seconds;

    $merged = [];
    $cursor = mktime(0, 0, 0, (int)date('n', $start), (int)date('j', $start), (int)date('Y', $start));
    while ($cursor !== false && $cursor <= $now) {
        foreach (list_day($cursor) as $img) {
            $merged[] = $img;
        }
        $cursor = mktime(0, 0, 0, (int)date('n', $cursor), (int)date('j', $cursor) + 1, (int)date('Y', $cursor));
    }

    $win = array_filter($merged, fn($i) => $i['ts'] >= $start && $i['ts'] <= $now);
    usort($win, fn($a, $b) => $a['ts'] <=> $b['ts']);
    return array_values($win);
}

/**
 * Dernière image disponible, quelle que soit son ancienneté : parcourt
 * l'arbre AAAA/MM/JJ du plus récent au plus ancien et s'arrête au premier
 * jour contenant des images valides. Le cleanup conservant la dernière
 * heure connue même caméra coupée, on la retrouve ici sans limite de durée.
 *
 * @return array{path:string,name:string,ts:int}|null
 */
function latest_image(): ?array
{
    $root = snap_root();
    foreach (scan_dirs($root, '/^\d{4}$/', true) as $y) {
        foreach (scan_dirs("$root/$y", '/^\d{2}$/', true) as $m) {
            foreach (scan_dirs("$root/$y/$m", '/^\d{2}$/', true) as $d) {
                $imgs = list_day_dir("$root/$y/$m/$d");
                if ($imgs !== []) {
                    return end($imgs) ?: null;
                }
            }
        }
    }
    return null;
}

/**
 * Ancre temporelle commune au cleanup et à la fenêtre timelapse.
 *
 * On se cale sur la dernière image plutôt que sur `time()` : si la caméra
 * s'arrête, la dernière fenêtre connue reste rejouable au lieu d'être effacée
 * (voir cleanup_old dans images.php).
 *
 * Mais on ne dépasse jamais l'heure courante. Une caméra dont l'horloge est
 * en avance produirait sinon une ancre dans le futur, et le cleanup — dont le
 * seuil vaut « ancre moins rétention » — effacerait tout l'historique valide
 * d'un coup. Le `min` rend cette perte impossible par construction, quelle
 * que soit la confiance qu'on accorde aux noms de fichiers.
 *
 * @param array{path:string,name:string,ts:int}|null $last Dernière image, ou null.
 */
function anchor_ts(?array $last, ?int $now = null): int
{
    $now ??= time();
    return $last === null ? $now : min($last['ts'], $now);
}

/**
 * Chemin d'une image relatif à snap/ : AAAA/MM/JJ/xxx.jpg. C'est la forme
 * qu'`image.php` accepte dans son paramètre `f`.
 */
function snap_rel(string $absPath): string
{
    $root = snap_root();
    // Strip du préfixe racine uniquement (pas un str_replace global).
    $rel = str_starts_with($absPath, $root)
        ? substr($absPath, strlen($root))
        : $absPath;
    return ltrim($rel, '/');
}

/**
 * Vrai si $path est un fichier dont le chemin résolu (`realpath`, liens
 * symboliques suivis) reste sous snap_root(). Slash final : un dossier frère
 * préfixé (/a/snapXXX) ne passe pas. Seul garde-fou de confinement de snap/ :
 * resolve_snap_rel() et latest.php s'y fient.
 */
function snap_confined(string $path): bool
{
    $root = realpath(snap_root());
    $real = realpath($path);
    return $root !== false && $real !== false && is_file($real)
        && str_starts_with($real, rtrim($root, '/') . '/');
}

/**
 * Résout un chemin relatif reçu d'un client (paramètre `f`) en image de
 * snap/, ou null. Toute entrée utilisateur passe par ici avant de toucher le
 * système de fichiers :
 *
 *   1. forme stricte AAAA/MM/JJ/<nom> — ni `..`, ni slash en trop ;
 *   2. nom conforme au contrat caméra, horodatage exploitable ;
 *   3. dossier cohérent avec l'horodatage du nom (sinon une image hors
 *      fenêtre se ferait passer pour récente en changeant de dossier) ;
 *   4. `realpath` sous snap_root() — un lien symbolique ne sort pas.
 *
 * @return array{path:string,name:string,ts:int}|null
 */
function resolve_snap_rel(string $rel): ?array
{
    if (preg_match('~^(\d{4})/(\d{2})/(\d{2})/([^/]+)$~', $rel, $m) !== 1) {
        return null;
    }
    $ts = ts_from_name($m[4]);
    if ($ts === null || date('Y/m/d', $ts) !== "$m[1]/$m[2]/$m[3]") {
        return null;
    }
    if (!snap_confined(snap_root() . '/' . $rel)) {
        return null;
    }
    // Chemin non résolu, comme ceux de list_day_dir() : snap_rel() et le
    // cache raisonnent sur snap_root() tel quel (qui peut lui-même passer par
    // un lien symbolique, /tmp sur macOS par exemple).
    return ['path' => snap_root() . '/' . $rel, 'name' => $m[4], 'ts' => $ts];
}

/**
 * URL d'une image pour le JSON et la page : `image.php?f=…`, relative à la
 * page (jamais d'URL absolue). Le fichier n'est plus servi directement par
 * Apache : seul `image.php` sait vérifier un jeton et appliquer le masque.
 *
 * `v` porte l'empreinte du masque : les images masquées sont mises en cache
 * longtemps par le navigateur, et un nouveau masque doit changer l'URL.
 */
function image_url(string $absPath): string
{
    $q = ['f' => snap_rel($absPath)];
    if (MASK_ZONES !== []) {
        $q['v'] = mask_version();
    }
    return 'image.php?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Jours (AAAA-MM-JJ) qui contiennent au moins un dossier de snapshots, du
 * plus ancien au plus récent. Sert au sélecteur de l'historique ; le cleanup
 * supprimant les dossiers vides, un dossier présent a presque toujours des
 * images.
 *
 * @return array<int,string>
 */
function list_days(): array
{
    $root = snap_root();
    $out = [];
    foreach (scan_dirs($root, '/^\d{4}$/') as $y) {
        foreach (scan_dirs("$root/$y", '/^\d{2}$/') as $m) {
            foreach (scan_dirs("$root/$y/$m", '/^\d{2}$/') as $d) {
                if (checkdate((int)$m, (int)$d, (int)$y)) {
                    $out[] = "$y-$m-$d";
                }
            }
        }
    }
    return $out;
}

/** Tailles de tranche possibles pour la frise de disponibilité (s). */
const DISPO_BUCKETS = [60, 120, 300, 600, 900, 1800, 3600, 7200, 10800, 21600, 43200, 86400];
/** Nombre de tranches visé au plus : assez fin pour voir un trou, lisible sur mobile. */
const DISPO_MAX_BUCKETS = 288;

/**
 * Disponibilité des images, pour la frise de l'historique : nombre d'images
 * par tranche régulière, de la plus ancienne image conservée à l'ancre.
 * L'heure vient du nom de fichier, comme partout. Les tranches sont alignées
 * sur l'heure locale du site (une tranche d'1 h commence à hh:00), et leur
 * taille s'adapte à la durée couverte (au plus DISPO_MAX_BUCKETS tranches).
 *
 * Réservé au droit `history` : la frise révèle l'étendue de l'archive.
 *
 * @return array{start:int,bucket:int,counts:array<int,int>,total:int,first_ts:?int,last_ts:?int}
 */
function availability(int $anchor): array
{
    $days = list_days();
    $empty = ['start' => $anchor, 'bucket' => DISPO_BUCKETS[0], 'counts' => [],
              'total' => 0, 'first_ts' => null, 'last_ts' => null];
    if ($days === []) {
        return $empty;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $days[0]));
    $from = mktime(0, 0, 0, $m, $d, $y);
    if ($from === false || $from > $anchor) {
        return $empty;
    }
    $imgs = list_window($anchor - $from, $anchor);
    if ($imgs === []) {
        return $empty;
    }
    $first = $imgs[0]['ts'];
    $last = $imgs[count($imgs) - 1]['ts'];

    $bucket = DISPO_BUCKETS[count(DISPO_BUCKETS) - 1];
    foreach (DISPO_BUCKETS as $b) {
        if (intdiv($last - $first, $b) + 1 <= DISPO_MAX_BUCKETS) {
            $bucket = $b;
            break;
        }
    }
    // Alignement local : décalage UTC du début (un changement d'heure dans
    // la plage décale les tranches suivantes d'une heure, sans conséquence
    // pour une frise).
    $off = (int)date('Z', $first);
    $start = intdiv($first + $off, $bucket) * $bucket - $off;
    $counts = array_fill(0, intdiv($last - $start, $bucket) + 1, 0);
    foreach ($imgs as $i) {
        $counts[intdiv($i['ts'] - $start, $bucket)]++;
    }
    return ['start' => $start, 'bucket' => $bucket, 'counts' => $counts,
            'total' => count($imgs), 'first_ts' => $first, 'last_ts' => $last];
}

/**
 * Cleanup paresseux, throttlé à un passage par minute : supprime les images
 * plus vieilles que la rétention par rapport à l'ancre (voir cleanup_old),
 * puis les versions masquées devenues inutiles (cleanup_cache).
 *
 * Appelé AVANT tout contrôle d'accès (images.php, index.php) : en mode token,
 * une requête sans jeton répond 404, mais doit quand même faire avancer la
 * rétention. Sinon une webcam que personne ne consulte garderait ses images
 * indéfiniment — précisément ce que la rétention doit empêcher. Le throttle
 * borne ce qu'un anonyme peut déclencher.
 *
 * Le nom du verrou inclut un hash du chemin d'installation : sur hébergement
 * mutualisé, sys_get_temp_dir() est partagé, et deux instances du projet se
 * voleraient mutuellement leur créneau de cleanup.
 *
 * @param array{path:string,name:string,ts:int}|null|false $last Dernière
 *        image si l'appelant l'a déjà (null = aucune), false = à calculer —
 *        seulement si le ménage a effectivement lieu : la page n'a pas à
 *        parcourir l'arbre à chaque affichage pour un throttle qui dit non.
 */
function cleanup_throttled(int $now, array|null|false $last = false): void
{
    $lock = sys_get_temp_dir() . '/webcam_cleanup_'
        . substr(hash('sha256', __DIR__), 0, 12) . '.ts';
    // Pas de garde sur $last : quand aucune image lisible n'existe, anchor_ts
    // renvoie l'heure courante, et c'est précisément le cas où il faut
    // nettoyer — un dossier plein de fichiers aux horodatages inexploitables
    // ne doit pas geler la rétention.
    if (is_file($lock) && $now - (int)filemtime($lock) < 60) {
        return;
    }
    // Le verrou est un throttle, jamais une condition de correction. S'il ne
    // peut pas être écrit (tmp non inscriptible, open_basedir), @touch
    // échoue, is_file reste faux et le ménage a lieu à chaque requête :
    // dégradé, mais vivant. L'inverse — sauter le ménage faute de verrou —
    // désactivait la rétention en silence, et sans cron plus rien ne
    // supprime : le dossier grossit jusqu'à saturer le quota. Un scandir non
    // throttlé sur un arbre d'un à deux dossiers jour est le moindre mal.
    @touch($lock);
    if ($last === false) {
        $last = latest_image();
    }
    cleanup_old(anchor_ts($last, $now), RETENTION_SECONDS, $now);
    cleanup_cache();
}

/**
 * Supprime les images plus vieilles que $retention par rapport à $anchor,
 * l'ancre fournie par anchor_ts() : la dernière image disponible, bornée à
 * l'heure courante.
 *
 * Se caler sur la dernière image plutôt que sur `time()` fait que, si la
 * caméra s'arrête, on conserve la dernière heure d'images connue au lieu de
 * vider le dossier : le timelapse survit à une coupure. La borne haute, elle,
 * évite le cas inverse — une horloge caméra en avance qui ferait tout effacer.
 *
 * Balaie tout l'arbre AAAA/MM/JJ (couvre une reprise après plusieurs jours
 * de coupure, pas seulement J/J-1) et supprime au passage les dossiers
 * jour/mois/année devenus vides. L'arbre reste minuscule en régime normal
 * (rétention 1h → 1-2 dossiers jour). Confiné à snap_root().
 *
 * Deux régimes de suppression, sur **deux horloges différentes** :
 *
 *   - horodatage lisible → comparé à `$anchor - $retention`, donc à l'horloge
 *     de la caméra, celle qui a écrit le nom ;
 *   - horodatage inexploitable (date impossible, ou horloge caméra perdue
 *     datant le fichier dans le futur) → comparé à `filemtime`, donc à
 *     l'horloge du serveur, celle qui a reçu l'upload FTP.
 *
 * Mélanger les deux — purger sur `filemtime` avec un seuil dérivé de $anchor,
 * ou l'inverse — supprimerait trop tôt ou jamais. Ce second régime existe
 * parce que sans lui ces fichiers étaient **indélébiles** : invisibles à
 * `list_day_dir`, donc jamais candidats à la suppression, et assez nombreux
 * après une panne d'horloge pour saturer le disque. `filemtime` reste
 * inutilisable pour *dater* une image (l'upload FTP le fausse), mais reste un
 * repère acceptable pour décider qu'un fichier illisible a fait son temps.
 *
 * Ne touche que les noms conformes au contrat (`is_cam_filename`) : ce qui
 * n'est pas un upload caméra n'est jamais supprimé, quel que soit son âge.
 * Conséquence à connaître — après un changement de CAM_PREFIX, les anciennes
 * images ne correspondent plus au contrat et ne sont plus nettoyées (voir
 * doc/DEPLOIEMENT.md §3).
 *
 * @param int $anchor Ancre temporelle (epoch), issue de anchor_ts().
 */
function cleanup_old(int $anchor, int $retention, ?int $now = null): void
{
    $now ??= time();
    $cutoff = $anchor - $retention;       // horloge caméra (nom de fichier)
    $mtimeCutoff = $now - $retention;     // horloge serveur (réception FTP)
    $root = snap_root();

    foreach (scan_dirs($root, '/^\d{4}$/') as $y) {
        foreach (scan_dirs("$root/$y", '/^\d{2}$/') as $m) {
            foreach (scan_dirs("$root/$y/$m", '/^\d{2}$/') as $d) {
                $dir = "$root/$y/$m/$d";
                foreach (scandir($dir) ?: [] as $name) {
                    $path = $dir . '/' . $name;
                    if (!is_cam_filename($name) || !is_file($path)) {
                        continue;
                    }
                    $ts = ts_from_name($name);
                    if ($ts === null) {
                        $mtime = @filemtime($path);
                        if ($mtime !== false && $mtime < $mtimeCutoff) {
                            @unlink($path);
                        }
                    } elseif ($ts < $cutoff) {
                        @unlink($path);
                    }
                }
                @rmdir($dir); // no-op si non vide
            }
            @rmdir("$root/$y/$m");
        }
        @rmdir("$root/$y");
    }
}

/**
 * CORS : liste blanche d'origines (CORS_ALLOWED_ORIGINS), jamais `*`, jamais
 * de credentials. Inutile pour une balise <img> (jamais soumise au CORS),
 * nécessaire à un fetch()/XHR depuis une autre origine. En mode token, le
 * jeton doit passer dans l'URL : le CORS n'ouvre rien à lui seul. `Vary:
 * Origin` pour ne pas empoisonner les caches.
 */
function cors_headers(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (is_string($origin) && $origin !== '' && in_array($origin, CORS_ALLOWED_ORIGINS, true)) {
        header("Access-Control-Allow-Origin: $origin");
        header('Vary: Origin');
    }
}

/*
 * Thème commun aux pages (index.php, mask.php, reperes.php).
 *
 * Teintes dérivées de THEME_COLOR / THEME_ACCENT. Les couleurs de base
 * venaient de la config, mais tout ce qui en dérivait restait en dur : le
 * survol repassait au bleu d'origine, et le thème sombre écrasait purement
 * THEME_COLOR — une instance aux couleurs personnalisées n'en voyait donc
 * aucune trace chez les visiteurs en mode sombre.
 *
 * Calculées en PHP plutôt qu'avec `color-mix()` en CSS : la valeur est déjà
 * validée comme littéral hexadécimal (CONFIG_SPEC), le calcul est trivial, et
 * le résultat ne demande ni `@supports` ni repli en dur — un repli en dur
 * étant précisément le bug corrigé ici. Un éventuel canal alpha de la config
 * n'est pas repris dans les dérivées : survol et voile ont leur propre opacité.
 */

/** @return array{int, int, int} */
function theme_rgb(string $hex): array
{
    $x = ltrim($hex, '#');
    if (strlen($x) === 3 || strlen($x) === 4) {
        $x = (string)preg_replace('/(.)/', '$1$1', $x);
    }
    return [(int)hexdec(substr($x, 0, 2)), (int)hexdec(substr($x, 2, 2)), (int)hexdec(substr($x, 4, 2))];
}

/**
 * @param float $keep   Part de la couleur conservée (0.8 = 80 %).
 * @param int   $toward Cible du mélange : 0 pour assombrir, 255 pour éclaircir.
 */
function theme_shade(string $hex, float $keep, int $toward): string
{
    $m = static fn(int $c): int => (int)round($keep * $c + (1 - $keep) * $toward);
    [$r, $g, $b] = theme_rgb($hex);
    return sprintf('#%02x%02x%02x', $m($r), $m($g), $m($b));
}

/** Voile translucide de la couleur (fonds de survol discrets). */
function theme_tint(string $hex, float $alpha): string
{
    [$r, $g, $b] = theme_rgb($hex);
    return sprintf('rgba(%d, %d, %d, %s)', $r, $g, $b, rtrim(rtrim(number_format($alpha, 3, '.', ''), '0'), '.'));
}

/**
 * CSS commun, à placer en tête du <style> de chaque page : variables (clair
 * et sombre), base, en-tête, boutons (.btn, .secondary, .accent) et cartes.
 * Les règles propres à une page viennent après et peuvent l'affiner.
 *
 * THEME_COLOR / THEME_ACCENT sont insérés tels quels : la garantie vient de
 * la validation de config (CONFIG_SPEC, règle 'color'), pas d'un échappement
 * — <style> est un élément à texte brut, l'échappement HTML n'y neutraliserait
 * aucune syntaxe CSS.
 */
function theme_css(): string
{
    $bleu = THEME_COLOR;
    $vert = THEME_ACCENT;
    // Éclairci pour rester lisible sur fond sombre, mais dérivé de THEME_COLOR.
    // Le facteur 0.7 reproduit le contraste de l'ancienne valeur en dur (5.0
    // sur --surface, AA). Les trois teintes sont redéfinies explicitement :
    // --bleu-fonce et --bleu-voile portent des littéraux, pas des var(--bleu).
    $bleuSombre = theme_shade($bleu, .7, 255);
    $bleuFonce  = theme_shade($bleu, .8, 0);
    $bleuVoile  = theme_tint($bleu, .08);
    $vertFonce  = theme_shade($vert, .8, 0);
    // Composantes de l'accent, pour les halos translucides :
    // rgba(var(--vert-rgb), .5). Jamais de rgba() en dur dans une page.
    $vertRgb    = implode(', ', theme_rgb($vert));
    $sFonce     = theme_shade($bleuSombre, .8, 0);
    $sVoile     = theme_tint($bleuSombre, .12);

    return <<<CSS
  :root {
    --bleu: {$bleu};
    --bleu-fonce: {$bleuFonce};
    --bleu-voile: {$bleuVoile};
    --vert: {$vert};
    --vert-fonce: {$vertFonce};
    --vert-rgb: {$vertRgb};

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
      --bleu: {$bleuSombre};
      --bleu-fonce: {$sFonce};
      --bleu-voile: {$sVoile};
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
  button, .btn {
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
  .demo-notice {
    margin: 0;
    padding: .4rem 1rem;
    text-align: center;
    font-size: .85rem;
    font-weight: 600;
    color: var(--bleu);
    background: var(--surface);
    border-bottom: 3px solid var(--vert);
  }
  header h1 {
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--bleu);
    margin: 0;
  }
  @media (max-width: 640px) {
    header img.logo { height: 32px; }
    header h1 {
      font-size: .95rem;
      min-width: 0; /* enfant flex : autorise le rétrécissement → ellipsis */
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
  }

  .card {
    background: var(--surface);
    border: 1px solid var(--bordure);
    border-radius: 12px;
    box-shadow: var(--ombre);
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
  .btn:disabled { opacity: .45; cursor: default; transform: none; }
  .btn:disabled:hover { background: var(--bleu); }
  .btn.secondary:disabled:hover { background: transparent; }
  .btn.accent:disabled:hover { background: var(--vert); }

CSS;
}

/** En-tête commun : logo + titre de l'instance. */
function theme_header(): string
{
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return '<header>' . "\n"
        . '  <img class="logo" src="logo.png" alt="' . $h(SITE_LOGO_ALT) . '">' . "\n"
        . '  <h1>' . $h(SITE_HEADING) . '</h1>' . "\n"
        . '</header>' . "\n"
        . demo_notice_html();
}

/**
 * Bandeau d'instance de démonstration (SITE_DEMO_NOTICE, optionnelle : une
 * config.php existante sans cette constante reste valide). Vide = rien.
 */
function demo_notice_html(): string
{
    $txt = defined('SITE_DEMO_NOTICE') && is_string(SITE_DEMO_NOTICE)
        ? trim(SITE_DEMO_NOTICE) : '';
    if ($txt === '') {
        return '';
    }
    return '<p class="demo-notice" role="note">'
        . htmlspecialchars($txt, ENT_QUOTES, 'UTF-8') . '</p>' . "\n";
}

/**
 * En-têtes des éditeurs (mask.php, reperes.php) : CSP stricte (rien hors de
 * l'origine, POST JSON par fetch seulement), pas d'encadrement, pas
 * d'indexation, pas de cache.
 */
function editor_headers(): void
{
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; "
        . "script-src 'unsafe-inline'; style-src 'unsafe-inline'; "
        . "connect-src 'self'; base-uri 'none'; form-action 'none'; "
        . "frame-ancestors 'none'");
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: no-store, max-age=0');
}

/** CSS commun aux éditeurs, à placer après theme_css(). */
function editor_css(): string
{
    return <<<'CSS'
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

CSS;
}

require __DIR__ . '/lib_access.php';
require __DIR__ . '/lib_mask.php';
require __DIR__ . '/lib_reperes.php';
