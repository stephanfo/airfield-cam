<?php
/**
 * Webcam — contrôle d'accès par jeton.
 *
 * Inclus par lib.php ; pas un point d'entrée (refusé par le .htaccess comme
 * tout PHP hors liste blanche).
 *
 * Modèle (voir ACCESS_MODE / ACCESS_TOKENS dans config.example.php) :
 *
 *   - un jeton se présente par `?t=<jeton>` ou par le cookie déposé à la
 *     première visite de la page ;
 *   - chaque jeton porte trois droits indépendants : history, unmasked,
 *     admin ;
 *   - en mode 'token', l'absence de jeton valide donne un 404 générique sur
 *     toutes les URLs : rien ne révèle qu'une webcam existe ici ;
 *   - en mode 'public', l'absence de jeton donne les droits « anonymes »
 *     (fenêtre timelapse, image masquée) — comme avant les jetons.
 *
 * Copyright (C) 2026 Stephanfo
 *
 * Ce programme est un logiciel libre : vous pouvez le redistribuer et/ou le
 * modifier selon les termes de la GNU Affero General Public License version 3,
 * telle que publiée par la Free Software Foundation. Distribué sans aucune
 * garantie — voir le fichier LICENSE.
 */

declare(strict_types=1);

/** Paramètre d'URL qui porte le jeton. */
const ACCESS_PARAM = 't';

/** Cookie qui porte le jeton après la première visite. */
const ACCESS_COOKIE = 'webcam_acces';

/** Durée de vie du cookie : un an. La révocation, elle, est immédiate. */
const ACCESS_COOKIE_TTL = 365 * 86400;

/**
 * Jeton présenté par la requête, et d'où il vient.
 *
 * Le paramètre d'URL l'emporte sur le cookie : un nouveau lien remplace
 * l'ancien accès. Une valeur hors de la forme TOKEN_RE est traitée comme un
 * jeton présenté mais invalide — pas comme une absence, sinon une valeur
 * absurde dans l'URL retomberait silencieusement sur le cookie.
 *
 * @return array{0:?string,1:?string} [jeton, 'param'|'cookie'|null]
 */
function access_presented(): array
{
    $p = $_GET[ACCESS_PARAM] ?? null;
    if (is_string($p) && $p !== '') {
        return [$p, 'param'];
    }
    $c = $_COOKIE[ACCESS_COOKIE] ?? null;
    if (is_string($c) && $c !== '') {
        return [$c, 'cookie'];
    }
    return [null, null];
}

/**
 * Définition du jeton, ou null. Comparaison à temps constant contre chaque
 * jeton configuré (on ne court-circuite pas : le temps de réponse ne dit
 * rien de la position du jeton dans la liste).
 *
 * @return array{name:string,token:string,history:bool,unmasked:bool,admin:bool}|null
 */
function access_find(string $token): ?array
{
    $found = null;
    foreach (ACCESS_TOKENS as $name => $def) {
        if (hash_equals($def['token'], $token)) {
            $found = ['name' => (string)$name] + $def;
        }
    }
    return $found;
}

/**
 * Droits de la requête courante, ou null si elle n'a aucun accès.
 *
 * Calculé une fois par requête. Un cookie qui porte un jeton révoqué est
 * effacé au passage.
 *
 * @return array{name:?string,token:?string,via:?string,history:bool,unmasked:bool,admin:bool}|null
 */
function access_rights(): ?array
{
    static $memo = false;
    if ($memo !== false) {
        return $memo;
    }

    $anon = ['name' => null, 'token' => null, 'via' => null,
             'history' => false, 'unmasked' => false, 'admin' => false];

    [$token, $via] = access_presented();
    $def = $token === null ? null : access_find($token);

    if ($def !== null) {
        $memo = ['name' => $def['name'], 'token' => $def['token'], 'via' => $via,
                 'history' => $def['history'], 'unmasked' => $def['unmasked'],
                 'admin' => $def['admin']];
        return $memo;
    }
    if ($via === 'cookie') {
        access_clear_cookie();
    }
    // Jeton présenté mais inconnu : en mode public, la page reste visible
    // comme pour un anonyme (un vieux `latest.jpg?t=123` servant de
    // cache-buster ne casse pas) ; en mode token, aucun accès.
    $memo = ACCESS_MODE === 'public' ? $anon : null;
    return $memo;
}

/**
 * Droits de la requête, ou réponse 404 générique et fin du script.
 *
 * Pose aussi les en-têtes communs aux réponses sous contrôle d'accès.
 *
 * @return array{name:?string,token:?string,via:?string,history:bool,unmasked:bool,admin:bool}
 */
function access_require(): array
{
    access_headers();
    $r = access_rights();
    if ($r === null) {
        access_not_found();
    }
    return $r;
}

/**
 * En-têtes de discrétion. En mode token : pas d'indexation, et aucun
 * Referer — un jeton encore dans l'URL ne doit pas partir vers un tiers.
 */
function access_headers(): void
{
    if (ACCESS_MODE === 'token') {
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Referrer-Policy: no-referrer');
    }
}

/**
 * 404 générique, identique pour « pas de jeton », « jeton révoqué » et « URL
 * inexistante » : la réponse ne doit pas permettre de distinguer une webcam
 * fermée d'une adresse vide. Corps calqué sur la page 404 par défaut d'Apache.
 *
 * Pas de type de retour `never` : le projet vise PHP 8.0.
 */
function access_not_found(): void
{
    http_response_code(404);
    header('Content-Type: text/html; charset=iso-8859-1');
    header('Cache-Control: no-store, max-age=0');
    echo "<!DOCTYPE HTML PUBLIC \"-//IETF//DTD HTML 2.0//EN\">\n"
        . "<html><head>\n<title>404 Not Found</title>\n</head><body>\n"
        . "<h1>Not Found</h1>\n"
        . "<p>The requested URL was not found on this server.</p>\n"
        . "</body></html>\n";
    exit;
}

/** Réponse 403 pour un accès authentifié mais sans le droit demandé. */
function access_forbidden(string $why): void
{
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo $why, "\n";
    exit;
}

/**
 * Chemin du cookie : le dossier de l'app (ex. /webcam/), pour qu'il soit
 * envoyé à la page, au JSON, aux images et à latest.jpg — et nulle part
 * ailleurs sur le domaine.
 */
function access_cookie_path(): string
{
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    return rtrim($dir, '/') . '/';
}

/** La requête est-elle en HTTPS (directement ou derrière un proxy) ? */
function access_is_https(): bool
{
    $https = $_SERVER['HTTPS'] ?? '';
    return ($https !== '' && strtolower((string)$https) !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/**
 * Dépose le cookie d'accès. HttpOnly : aucun script de la page ne le lit ;
 * SameSite=Lax : envoyé en navigation normale, pas par les requêtes
 * intersites ; Secure dès que la page est en HTTPS.
 */
function access_set_cookie(string $token): void
{
    setcookie(ACCESS_COOKIE, $token, [
        'expires'  => time() + ACCESS_COOKIE_TTL,
        'path'     => access_cookie_path(),
        'secure'   => access_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** Efface le cookie d'accès (jeton révoqué, ou « oublier ce lien »). */
function access_clear_cookie(): void
{
    if (headers_sent()) {
        return;
    }
    setcookie(ACCESS_COOKIE, '', [
        'expires'  => 1,
        'path'     => access_cookie_path(),
        'secure'   => access_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * Droit temporel : cette image est-elle visible avec ces droits ?
 *
 * Sans `history`, seule la fenêtre timelapse courante est servie — sinon
 * deviner un nom de fichier (ils sont horodatés, donc prévisibles) suffirait
 * à contourner le droit. Une marge couvre l'image qui sort de la fenêtre
 * pendant qu'un visiteur rejoue la liste qu'il vient de recevoir.
 *
 * L'ancre (dernière image) n'est calculée que si elle sert : un jeton
 * `history` qui parcourt l'archive n'a pas à faire scanner l'arbre à chaque
 * image.
 *
 * @param array{history:bool} $rights
 */
function access_can_see_ts(array $rights, int $ts): bool
{
    if ($rights['history']) {
        return true;
    }
    $anchor = anchor_ts(latest_image());
    $grace = max(300, intdiv(LIST_MS, 1000) * 2);
    return $ts >= $anchor - EFFECTIVE_WINDOW_SECONDS - $grace;
}

/**
 * L'original (sans masque) est-il demandé ET permis ?
 *
 * Paramètre `o` : '1' original, '0' masqué ; absent → l'original pour qui y a
 * droit, la version masquée sinon. Demander l'original sans le droit est une
 * erreur explicite (403), pas un repli silencieux sur le masqué : un tiers
 * qui croit lire l'original doit le savoir.
 *
 * Sans masque configuré, il n'y a rien à retirer : tout le monde reçoit
 * l'original.
 *
 * @param array{unmasked:bool,admin:bool} $rights
 */
function access_wants_original(array $rights): bool
{
    if (MASK_ZONES === []) {
        return true;
    }
    $may = $rights['unmasked'] || $rights['admin'];
    $o = $_GET['o'] ?? null;
    if ($o === '1') {
        if (!$may) {
            access_forbidden("Image originale non autorisée pour ce jeton.");
        }
        return true;
    }
    if ($o === '0') {
        return false;
    }
    return $may;
}

/**
 * Réponse JSON d'un POST d'éditeur admin (mask.php, reperes.php), puis fin.
 *
 * @param array<string,mixed> $body
 */
function json_reply(int $code, array $body): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_UNICODE), "\n";
    exit;
}

/**
 * Corps JSON décodé d'un POST d'éditeur admin, après contrôle anti-CSRF.
 *
 * Le jeton voyage dans un cookie, qu'un site tiers ferait envoyer par le
 * navigateur. On exige donc une requête de même origine (Sec-Fetch-Site, à
 * défaut Origin) ET un corps application/json, qu'un formulaire tiers ne peut
 * pas produire sans prévol CORS — que rien ici n'autorise. Répond 403 ou 413
 * et s'arrête sinon. Le droit `admin` est vérifié par l'appelant, avant.
 */
function admin_json_input(int $maxBytes = 65536): mixed
{
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $sameOrigin = $site !== null
        ? $site === 'same-origin'
        : ($origin !== null && $host !== ''
            && strtolower((string)parse_url($origin, PHP_URL_HOST)
                . (parse_url($origin, PHP_URL_PORT) !== null ? ':' . parse_url($origin, PHP_URL_PORT) : '')) === $host);
    $isJson = stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === 0;
    if (!$sameOrigin || !$isJson) {
        json_reply(403, ['error' => 'Requête refusée (origine ou format).']);
    }
    $raw = (string)file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if (strlen($raw) > $maxBytes) {
        json_reply(413, ['error' => 'Contenu trop volumineux.']);
    }
    return json_decode($raw, true);
}
