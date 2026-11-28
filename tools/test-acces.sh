#!/usr/bin/env bash
#
# Vérifie le contrôle d'accès par jeton et le masque de confidentialité.
#
# Monte un docroot jetable (copie des fichiers PHP du projet + une config de
# test), génère des images de test avec GD, lance `php -S` et vérifie par curl
# ce que chaque profil obtient : anonyme, jeton adhérent (fenêtre + masque),
# jeton bureau (historique + original + admin), jeton inconnu, mode public.
#
# Ce script ne lit pas le .htaccess (php -S l'ignore) : la fermeture de snap/
# et cache/ côté Apache se vérifie avec tools/test-htaccess.sh. Les deux
# tests sont complémentaires.
#
# Usage :  tools/test-acces.sh          depuis la racine du projet
#          PORT=9999 tools/test-acces.sh
#
# Sortie 0 si tout passe, 1 si une attente est violée, 2 si PHP/GD manque.
#
# Copyright (C) 2026 Stephanfo
#
# Ce programme est un logiciel libre : vous pouvez le redistribuer et/ou le
# modifier selon les termes de la GNU Affero General Public License version 3,
# telle que publiée par la Free Software Foundation. Distribué sans aucune
# garantie — voir le fichier LICENSE.

set -u

PORT="${PORT:-8790}"
PROJET="$(cd "$(dirname "$0")/.." && pwd)"
command -v php >/dev/null || { echo "php introuvable"; exit 2; }
php -r 'exit(function_exists("imagecreatefromjpeg") ? 0 : 1);' || { echo "Extension GD (JPEG) absente"; exit 2; }

TMP="$(mktemp -d "${TMPDIR:-/tmp}/acces-test.XXXXXX")"
APP="$TMP/app"
SRV_PID=""
trap '[ -n "$SRV_PID" ] && { kill "$SRV_PID"; wait "$SRV_PID"; } 2>/dev/null; rm -rf "$TMP"' EXIT
mkdir -p "$APP"
for f in index.php latest.php images.php image.php mask.php reperes.php lib.php lib_access.php lib_mask.php lib_reperes.php config.example.php; do
    cp "$PROJET/$f" "$APP/"
done

ADH='adherents0123456789abcdef'
BUR='bureau0123456789abcdef0000'

# config.php de test : variantes par mode / masque / jetons.
ecrire_config() {  # ecrire_config <mode> [jetons-php]
    sed -e "s/^const ACCESS_MODE = .*/const ACCESS_MODE = '$1';/" \
        -e "s/^const RETENTION_SECONDS = .*/const RETENTION_SECONDS = 172800;/" \
        -e "s/^const MAX_IMAGES = .*/const MAX_IMAGES = 5;/" \
        "$APP/config.example.php" > "$APP/config.php"
    php -r '
        $f = $argv[1]; $s = file_get_contents($f);
        $s = str_replace("const ACCESS_TOKENS = [];", "const ACCESS_TOKENS = " . $argv[2] . ";", $s);
        $s = str_replace("const PRIVACY_MASK = [];",
            "const PRIVACY_MASK = [[\"type\" => \"opaque\", \"points\" => [[0, 0], [50, 0], [50, 50], [0, 50]]],"
            . " [\"type\" => \"blur\", \"points\" => [[50, 50], [100, 50], [100, 100], [50, 100]]]];", $s);
        file_put_contents($f, $s);' "$APP/config.php" "${2:-[]}"
}
JETONS="['adherents' => ['token' => '$ADH', 'history' => false, 'unmasked' => false, 'admin' => false],
         'bureau'    => ['token' => '$BUR', 'history' => true,  'unmasked' => true,  'admin' => true]]"
ecrire_config token "$JETONS"

# Images : 8 récentes (une par minute), une de 2 h (hors fenêtre, dans la
# rétention), une récente corrompue. Fond blanc + damier noir : le masque
# opaque noircit le quart haut gauche, le flou grise le quart bas droit.
php -r '
    date_default_timezone_set("Europe/Paris");
    $root = $argv[1]; $now = time();
    $mk = function (int $ts, bool $ok) use ($root, $now) {
        $dir = $root . "/snap/" . date("Y/m/d", $ts);
        @mkdir($dir, 0777, true);
        $f = "$dir/cam_01_" . date("YmdHis", $ts) . ".jpg";
        if ($ok) {
            $im = imagecreatetruecolor(400, 300);
            imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
            $noir = imagecolorallocate($im, 0, 0, 0);
            for ($x = 0; $x < 400; $x += 20) for ($y = 0; $y < 300; $y += 20)
                if ((($x + $y) / 20) % 2) imagefilledrectangle($im, $x, $y, $x + 9, $y + 9, $noir);
            imagejpeg($im, $f, 90);
        } else {
            file_put_contents($f, "\xFF\xD8\xFF\xE0 tronqué");
        }
        touch($f, $now - 3600);   // assez vieux pour être mis en cache
        return $f;
    };
    for ($i = 8; $i >= 1; $i--) $mk($now - 60 * $i - 30, true);
    $mk($now - 7200, true);
    file_put_contents($argv[2], $mk($now - 20, false));
' "$APP" "$TMP/corrompue.txt" || { echo "Génération des images impossible"; exit 2; }
CORROMPUE_REL="$(sed "s|^$APP/snap/||" "$TMP/corrompue.txt")"
VIEILLE_REL="$(cd "$APP/snap" && find . -name '*.jpg' | sed 's|^\./||' | sort | head -1)"
RECENTE_REL="$(cd "$APP/snap" && find . -name '*.jpg' | sed 's|^\./||' | sort | sed -n 2p)"

# Une image d'hier (30 h : toujours un autre jour calendaire), dans la
# rétention de test (48 h) : plage sur plusieurs jours et frise. Créée après
# le calcul de VIEILLE_REL / RECENTE_REL pour ne pas les déplacer.
HIER_TS="$(php -r 'echo time() - 30 * 3600;')"
HIER_REL="$(php -r '
    date_default_timezone_set("Europe/Paris");
    $ts = (int)$argv[2]; $rel = date("Y/m/d", $ts) . "/cam_01_" . date("YmdHis", $ts) . ".jpg";
    @mkdir(dirname($argv[1] . "/snap/" . $rel), 0777, true);
    $im = imagecreatetruecolor(400, 300); imagejpeg($im, $argv[1] . "/snap/" . $rel, 90);
    echo $rel;' "$APP" "$HIER_TS")"
HIER_JOUR="$(echo "$HIER_REL" | cut -d/ -f1-3 | tr / -)"
AUJ_JOUR="$(echo "$RECENTE_REL" | cut -d/ -f1-3 | tr / -)"

# Un dossier de cache d'une ancienne empreinte : le premier passage du
# cleanup doit le supprimer, même sur une requête sans jeton.
mkdir -p "$APP/cache/0123456789ab/2026/06/11"
echo vieux > "$APP/cache/0123456789ab/2026/06/11/cam_01_20260611193004.jpg"

# Sans opcache : la config est réécrite en cours de test, et un opcache CLI
# actif (revalidate_freq) continuerait de servir l'ancienne.
(cd "$APP" && exec php -d opcache.enable=0 -d opcache.enable_cli=0 -S "127.0.0.1:$PORT" >"$TMP/srv.log" 2>&1) &
SRV_PID=$!
for _ in 1 2 3 4 5 6 7 8 9 10; do
    curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break
    sleep 0.3
done

URL="http://127.0.0.1:$PORT"
echec=0
ok()   { printf '  ok     %s\n' "$1"; }
ko()   { printf '  ECHEC  %s\n' "$1"; echec=1; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
attendre() {  # attendre <code> <intitulé> <curl args...>
    local att="$1" lib="$2"; shift 2
    local c; c="$(code "$@")"
    [ "$c" = "$att" ] && ok "$c  $lib" || ko "$c  $lib  (attendu $att)"
}
md5f() { php -r 'echo md5_file($argv[1]);' "$1"; }
md5u() { curl -s "$@" | php -r 'echo md5(stream_get_contents(STDIN));'; }

echo "[1] Sans jeton (mode token) — tout répond 404"
attendre 404 'page'                 "$URL/"
attendre 404 'images.php'           "$URL/images.php"
attendre 404 'latest.php'           "$URL/latest.php"
attendre 404 'image.php récente'    "$URL/image.php?f=$RECENTE_REL"
attendre 404 'mask.php'             "$URL/mask.php"
attendre 404 'jeton inconnu'        "$URL/?t=inconnu0123456789abcdef"
attendre 404 'cookie inconnu'       -b "webcam_acces=inconnu0123456789abcdef" "$URL/"
curl -s -D - -o /dev/null -b "webcam_acces=inconnu0123456789abcdef" "$URL/" | grep -qi '^set-cookie: webcam_acces=deleted' \
    && ok 'cookie révoqué effacé' || ko 'cookie révoqué non effacé'
[ ! -e "$APP/cache/0123456789ab" ] && ok 'cleanup lancé sans jeton : ancienne empreinte purgée' \
    || ko 'ancienne empreinte de cache toujours là'

echo "[2] Jeton adhérent — fenêtre + masque"
J="$TMP/jar-adh"
hdr="$(curl -s -D - -o /dev/null -c "$J" "$URL/?t=$ADH")"
echo "$hdr" | head -1 | grep -q ' 200' && ok '200  page avec ?t=' || ko 'page avec ?t= : pas 200'
echo "$hdr" | grep -i '^set-cookie: webcam_acces=' | grep -qi 'httponly' && ok 'cookie HttpOnly déposé' || ko 'cookie absent ou sans HttpOnly'
echo "$hdr" | grep -qi '^referrer-policy: no-referrer' && ok 'Referrer-Policy: no-referrer' || ko 'Referrer-Policy manquant'
attendre 200 'page avec le cookie seul'  -b "$J" "$URL/"
json="$(curl -s -b "$J" "$URL/images.php")"
echo "$json" | php -r '$d = json_decode(stream_get_contents(STDIN), true);
    exit(count($d["images"]) === 5 && str_starts_with($d["images"][0]["url"], "image.php?f=") && !isset($d["days"]) ? 0 : 1);' \
    && ok 'JSON : 5 images (MAX_IMAGES), URLs image.php relatives, pas de « days »' || ko "JSON inattendu : $json"
attendre 200 'image récente'             -b "$J" "$URL/image.php?f=$RECENTE_REL"
attendre 404 'image hors fenêtre (2 h)'  -b "$J" "$URL/image.php?f=$VIEILLE_REL"
attendre 403 'original demandé (o=1)'    -b "$J" "$URL/image.php?f=$RECENTE_REL&o=1"
attendre 403 'latest.php original'       -b "$J" "$URL/latest.php?o=1"
attendre 403 'historique (date=)'        -b "$J" "$URL/images.php?date=2026-01-01"
attendre 403 'historique (start=/end=)'  -b "$J" "$URL/images.php?start=${HIER_JOUR}T00:00&end=${AUJ_JOUR}T23:59"
attendre 403 'disponibilité (dispo=)'    -b "$J" "$URL/images.php?dispo=1"
attendre 404 'image d’hier (30 h)'       -b "$J" "$URL/image.php?f=$HIER_REL"
attendre 404 'mask.php sans droit admin' -b "$J" "$URL/mask.php"
attendre 503 'image corrompue : échec fermé, jamais l’original' -b "$J" "$URL/image.php?f=$CORROMPUE_REL"
orig="$(md5f "$APP/snap/$RECENTE_REL")"
[ "$(md5u -b "$J" "$URL/image.php?f=$RECENTE_REL")" != "$orig" ] && ok 'image servie ≠ original' || ko 'ORIGINAL SERVI À UN ADHÉRENT'
curl -s -b "$J" "$URL/image.php?f=$RECENTE_REL" -o "$TMP/masquee.jpg"
# Opaque : aplat sombre. Flou : le damier (0 ↔ 255) devient quasi uniforme.
php -r '$i = imagecreatefromjpeg($argv[1]); $o = imagecolorat($i, 50, 50) & 0xFF;
        $min = 255; $max = 0;
        for ($x = 220; $x < 380; $x += 3) for ($y = 170; $y < 280; $y += 3) {
            $v = imagecolorat($i, $x, $y) & 0xFF; $min = min($min, $v); $max = max($max, $v); }
        exit($o < 60 && $max - $min < 60 ? 0 : 1);' "$TMP/masquee.jpg" \
    && ok 'zone opaque sombre, zone floue sans contraste' || ko 'rendu du masque inattendu'
ls "$APP"/cache/*/"$RECENTE_REL" >/dev/null 2>&1 && ok 'version masquée mise en cache' || ko 'pas de cache écrit'
[ "$(md5u -b "$J" "$URL/latest.php")" != "$(md5f "$APP/snap/$(cd "$APP/snap" && find . -name '*.jpg' | sed 's|^\./||' | sort | tail -2 | head -1)")" ] \
    && ok 'latest.php masqué' || ko 'latest.php sert l’original'
# Repli de latest.php (dernière corrompue) : une candidate qui est un lien
# symbolique vers un fichier hors de snap/ ne doit pas être servie. Image
# « dehors » de 123 px de large, reconnaissable même masquée.
php -r '$i = imagecreatetruecolor(123, 45); imagejpeg($i, $argv[1], 90);' "$TMP/dehors.jpg"
LIEN="$(php -r 'date_default_timezone_set("Europe/Paris"); $ts = time() - 25;
    echo date("Y/m/d", $ts) . "/cam_01_" . date("YmdHis", $ts) . ".jpg";')"
ln -s "$TMP/dehors.jpg" "$APP/snap/$LIEN"
curl -s -b "$J" "$URL/latest.php" -o "$TMP/latest-lien.jpg"
php -r '$s = @getimagesize($argv[1]); exit($s && $s[0] !== 123 ? 0 : 1);' "$TMP/latest-lien.jpg" \
    && ok 'repli de latest.php : lien hors snap/ ignoré' || ko 'LATEST.PHP SERT UN FICHIER HORS SNAP/'
rm -f "$APP/snap/$LIEN"

echo "[3] Entrées hostiles"
attendre 404 'f=../config.php'           -b "$J" "$URL/image.php?f=../config.php"
attendre 404 'f avec ..'                 -b "$J" "$URL/image.php?f=2026/06/11/../../../../config.php"
attendre 404 'f dans un dossier menteur' -b "$J" "$URL/image.php?f=2001/01/01/$(basename "$RECENTE_REL")"
attendre 404 'f tableau'                 -b "$J" "$URL/image.php?f[]=x"
attendre 400 'date invalide'             "$URL/images.php?t=$BUR&date=2026-02-31"
attendre 400 'fin avant début'           "$URL/images.php?t=$BUR&date=2026-01-01&from=10:00&to=09:00"
attendre 400 'start mal formé'           "$URL/images.php?t=$BUR&start=2026-01-01&end=2026-01-02T00:00"
attendre 400 'start inexistant'          "$URL/images.php?t=$BUR&start=2026-02-30T00:00&end=2026-03-01T00:00"
attendre 400 'start tableau'             "$URL/images.php?t=$BUR&start[]=x&end=2026-01-02T00:00"
attendre 400 'end avant start'           "$URL/images.php?t=$BUR&start=2026-01-02T10:00&end=2026-01-01T10:00"
attendre 400 'date et start mélangés'    "$URL/images.php?t=$BUR&date=2026-01-01&start=2026-01-01T00:00&end=2026-01-01T01:00"
attendre 200 'plage démesurée bornée'    "$URL/images.php?t=$BUR&start=1000-01-01T00:00&end=9999-12-31T23:59"

echo "[4] Jeton bureau (?t= sans cookie) — historique + original + admin"
attendre 200 'image hors fenêtre (2 h)'  "$URL/image.php?f=$VIEILLE_REL&t=$BUR"
[ "$(md5u "$URL/image.php?f=$RECENTE_REL&t=$BUR&o=1")" = "$orig" ] && ok 'o=1 : original octet pour octet' || ko 'o=1 ne renvoie pas l’original'
[ "$(md5u "$URL/image.php?f=$RECENTE_REL&t=$BUR")" = "$orig" ] && ok 'sans o : original par défaut' || ko 'sans o : pas l’original'
[ "$(md5u "$URL/image.php?f=$RECENTE_REL&t=$BUR&o=0")" != "$orig" ] && ok 'o=0 : version masquée' || ko 'o=0 sert l’original'
attendre 200 'image corrompue en original' "$URL/image.php?f=$CORROMPUE_REL&t=$BUR&o=1"
attendre 200 'mask.php'                  "$URL/mask.php?t=$BUR"
day="$(echo "$RECENTE_REL" | cut -d/ -f1-3 | tr / -)"
json="$(curl -s "$URL/images.php?t=$BUR&date=$day&from=00:00&to=23:59")"
echo "$json" | php -r '$d = json_decode(stream_get_contents(STDIN), true);
    exit(count($d["images"]) === 5 && ($d["sampled"] ?? 0) > 5 && in_array($argv[1], $d["days"], true) ? 0 : 1);' "$day" \
    && ok 'historique : plage échantillonnée à MAX_IMAGES, jours listés' || ko "historique inattendu : $json"
json="$(curl -s "$URL/images.php?t=$BUR&start=${HIER_JOUR}T00:00&end=${AUJ_JOUR}T23:59")"
echo "$json" | php -r '$d = json_decode(stream_get_contents(STDIN), true); $i = $d["images"];
    exit(count($i) === 5 && $d["sampled"] === 11 && $i[0]["ts"] === (int)$argv[1]
         && $i[4]["ts"] > time() - 120 && str_starts_with($i[0]["url"], "image.php?f=") ? 0 : 1);' "$HIER_TS" \
    && ok 'plage sur deux jours : d’hier à maintenant, échantillonnée' || ko "plage multi-jours inattendue : $json"
attendre 200 'image d’hier (30 h)'       "$URL/image.php?f=$HIER_REL&t=$BUR"
json="$(curl -s "$URL/images.php?t=$BUR&dispo=1")"
echo "$json" | php -r '$d = json_decode(stream_get_contents(STDIN), true)["dispo"] ?? null;
    exit($d !== null && $d["total"] === 11 && array_sum($d["counts"]) === 11 && $d["first_ts"] === (int)$argv[1]
         && $d["start"] <= $d["first_ts"] && count($d["counts"]) <= 289
         && in_array(0, $d["counts"], true) ? 0 : 1);' "$HIER_TS" \
    && ok 'dispo : 11 images comptées, depuis hier, trous visibles' || ko "dispo inattendue : $json"
curl -s -D - -o /dev/null "$URL/image.php?f=$RECENTE_REL&t=$BUR" | grep -i '^cache-control' | grep -q private \
    && ok 'Cache-Control private avec jeton' || ko 'Cache-Control non private'

echo "[5] Oublier ce lien"
curl -s -D - -o /dev/null -b "$J" "$URL/?oublier=1" | grep -qi '^set-cookie: webcam_acces=deleted' \
    && ok 'cookie effacé' || ko 'cookie non effacé'
curl -s "$URL/?t=$ADH" | grep -q 'href="?oublier=1"' \
    && ko 'bouton Oublier affiché à un jeton sans droit' || ok 'pas de bouton Oublier sans droit'
curl -s "$URL/?t=$BUR" | grep -q 'href="?oublier=1"' \
    && ok 'bouton Oublier affiché au jeton à droits' || ko 'bouton Oublier absent pour le jeton à droits'

echo "[6] Mode public"
ecrire_config public "$JETONS"
attendre 200 'page sans jeton'           "$URL/"
attendre 200 'image récente sans jeton'  "$URL/image.php?f=$RECENTE_REL"
attendre 404 'image hors fenêtre'        "$URL/image.php?f=$VIEILLE_REL"
attendre 403 'original sans jeton'       "$URL/image.php?f=$RECENTE_REL&o=1"
attendre 200 'jeton inconnu = anonyme'   "$URL/images.php?t=1234567890"
attendre 403 'dispo sans jeton'          "$URL/images.php?dispo=1"
# La plus récente est corrompue (upload en cours) : latest.php se rabat sur la
# précédente, masquée, plutôt que d'échouer ou de servir l'original.
attendre 200 'latest.php : repli sur l’image précédente' "$URL/latest.php"
[ "$(md5u "$URL/image.php?f=$RECENTE_REL")" != "$orig" ] && ok 'anonyme : image masquée' || ko 'ORIGINAL SERVI EN PUBLIC'
attendre 200 'bureau garde ses droits'   "$URL/image.php?f=$VIEILLE_REL&t=$BUR"

echo "[7] Enregistrement du masque depuis l'éditeur (data/mask.json)"
ecrire_config token "$JETONS"
TOUT='[{"type":"opaque","points":[[0,0],[100,0],[100,100],[0,100]]}]'
post() {  # post <corps> <curl args...>
    local corps="$1"; shift
    code -X POST --data-binary "$corps" "$@"
}
JSONH='Content-Type: application/json'
SAME='Sec-Fetch-Site: same-origin'
v_avant="$(curl -s -b "$J" "$URL/images.php" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["images"][0]["url"];')"
attendre 404 'POST sans droit admin'           -X POST --data-binary "$TOUT" -H "$JSONH" -H "$SAME" -b "$J" "$URL/mask.php"
c="$(post "$TOUT" -H "$JSONH" -H 'Sec-Fetch-Site: cross-site' "$URL/mask.php?t=$BUR")"
[ "$c" = 403 ] && ok '403  POST cross-site (CSRF)' || ko "$c  POST cross-site accepté"
c="$(post "$TOUT" -H "$JSONH" -H 'Origin: https://evil.example' "$URL/mask.php?t=$BUR")"
[ "$c" = 403 ] && ok '403  POST Origin étrangère' || ko "$c  POST Origin étrangère accepté"
c="$(post "$TOUT" -H "$JSONH" "$URL/mask.php?t=$BUR")"
[ "$c" = 403 ] && ok '403  POST sans Origin ni Sec-Fetch-Site' || ko "$c  POST sans origine accepté"
c="$(post "$TOUT" -H 'Content-Type: text/plain' -H "$SAME" "$URL/mask.php?t=$BUR")"
[ "$c" = 403 ] && ok '403  POST text/plain (formulaire tiers)' || ko "$c  POST text/plain accepté"
c="$(post '[]' -H "$JSONH" -H "$SAME" "$URL/mask.php?t=$BUR")"
[ "$c" = 422 ] && ok '422  masque vide refusé (seul config.php démasque)' || ko "$c  masque vide accepté"
c="$(post '[{"type":"opaque","points":[[0,0],[150,0],[0,100]]}]' -H "$JSONH" -H "$SAME" "$URL/mask.php?t=$BUR")"
[ "$c" = 422 ] && ok '422  coordonnée hors 0–100' || ko "$c  coordonnée hors bornes acceptée"
c="$(post '[{"type":"exec","points":[[0,0],[50,0],[0,50]]}]' -H "$JSONH" -H "$SAME" "$URL/mask.php?t=$BUR")"
[ "$c" = 422 ] && ok '422  type inconnu' || ko "$c  type inconnu accepté"
[ ! -e "$APP/data/mask.json" ] && ok 'rien écrit après les refus' || ko 'data/mask.json écrit malgré un refus'
c="$(post "$TOUT" -H "$JSONH" -H "Origin: $URL" "$URL/mask.php?t=$BUR")"
[ "$c" = 200 ] && ok '200  POST même Origin (sans Sec-Fetch-Site)' || ko "$c  POST légitime refusé"
c="$(post "$TOUT" -H "$JSONH" -H "$SAME" "$URL/mask.php?t=$BUR")"
[ "$c" = 200 ] && [ -f "$APP/data/mask.json" ] && ok '200  POST same-origin, data/mask.json écrit' || ko "$c  enregistrement échoué"
v_apres="$(curl -s -b "$J" "$URL/images.php" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["images"][0]["url"];')"
[ "$v_avant" != "$v_apres" ] && ok 'empreinte du masque changée dans les URLs' || ko 'URLs inchangées après enregistrement'
curl -s -b "$J" "$URL/image.php?f=$RECENTE_REL" -o "$TMP/masquee2.jpg"
php -r '$i = imagecreatefromjpeg($argv[1]); exit((imagecolorat($i, 300, 250) & 0xFF) < 60 ? 0 : 1);' "$TMP/masquee2.jpg" \
    && ok 'nouveau masque appliqué (image entière opaque)' || ko 'nouveau masque non appliqué'
# Niveau de flou (clé 'level', zones floues seulement, 1 à 8, omise au défaut 6).
flou() { echo "[{\"type\":\"blur\",$1\"points\":[[0,0],[100,0],[100,100],[0,100]]}]"; }
for l in 0 9 '"6"' 2.5; do
    c="$(post "$(flou "\"level\":$l,")" -H "$JSONH" -H "$SAME" "$URL/mask.php?t=$BUR")"
    [ "$c" = 422 ] && ok "422  niveau de flou $l refusé" || ko "$c  niveau de flou $l accepté"
done
c="$(post "$(flou '"level":6,')" -H "$JSONH" -H "$SAME" "$URL/mask.php?t=$BUR")"
[ "$c" = 200 ] && ! grep -q level "$APP/data/mask.json" && ok 'niveau 6 (défaut) : enregistré sans « level »' \
    || ko "$c  niveau par défaut mal enregistré"
v_defaut="$(curl -s -b "$J" "$URL/images.php" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["images"][0]["url"];')"
post "$(flou '')" -H "$JSONH" -H "$SAME" "$URL/mask.php?t=$BUR" >/dev/null
[ "$v_defaut" = "$(curl -s -b "$J" "$URL/images.php" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["images"][0]["url"];')" ] \
    && ok 'sans « level » = niveau 6 : même empreinte, même cache' || ko 'niveau 6 et absence de niveau divergent'
ecart() {  # contraste max-min sur la zone du damier de l'image servie
    curl -s -b "$J" "$URL/image.php?f=$RECENTE_REL" -o "$TMP/niv.jpg"
    php -r '$i = imagecreatefromjpeg($argv[1]); $min = 255; $max = 0;
        for ($x = 220; $x < 380; $x += 3) for ($y = 170; $y < 280; $y += 3) {
            $v = imagecolorat($i, $x, $y) & 0xFF; $min = min($min, $v); $max = max($max, $v); }
        echo $max - $min;' "$TMP/niv.jpg"
}
post "$(flou '"level":4,')" -H "$JSONH" -H "$SAME" "$URL/mask.php?t=$BUR" >/dev/null
grep -q '"level": 4' "$APP/data/mask.json" && ok 'niveau 4 enregistré' || ko 'niveau 4 non enregistré'
e1="$(ecart)"; md1="$(md5f "$TMP/niv.jpg")"
post "$(flou '"level":8,')" -H "$JSONH" -H "$SAME" "$URL/mask.php?t=$BUR" >/dev/null
e5="$(ecart)"
[ "$md1" != "$(md5f "$TMP/niv.jpg")" ] && [ "$e5" -le "$e1" ] && [ "$e1" -lt 60 ] \
    && ok "niveaux 4 et 8 rendus différemment, 4 reste flou (contraste $e1 ≥ $e5)" \
    || ko "rendu des niveaux inattendu (contraste niveau 4 : $e1, niveau 8 : $e5)"
post "$(flou '"level":1,')" -H "$JSONH" -H "$SAME" "$URL/mask.php?t=$BUR" >/dev/null
grep -q '"level": 1' "$APP/data/mask.json" && en2="$(ecart)" && [ "$en2" -gt "$e1" ] \
    && ok "niveau 1 (adoucissement) enregistré, plus léger que le 4 (contraste $en2 > $e1)" \
    || ko "niveau 1 non enregistré ou pas plus léger (contraste ${en2:-?}, niveau 4 : $e1)"
echo '[{"type":"opaque","level":2,"points":[[0,0],[50,0],[0,50]]}]' > "$APP/data/mask.json"
[ "$(code -b "$J" "$URL/image.php?f=$RECENTE_REL")" = 500 ] && ok 'niveau sur une zone opaque (fichier) : refus' \
    || ko 'niveau sur une zone opaque accepté'
echo 'pas du json' > "$APP/data/mask.json"
c="$(code -b "$J" "$URL/image.php?f=$RECENTE_REL")"
[ "$c" = 500 ] && curl -s "$URL/" | grep -q 'data/mask.json' && ok '500 nommant data/mask.json si corrompu (échec fermé)' \
    || ko "$c  data/mask.json corrompu toléré"
echo '[]' > "$APP/data/mask.json"
[ "$(code -b "$J" "$URL/image.php?f=$RECENTE_REL")" = 500 ] && ok 'data/mask.json vide : refus (jamais de démasquage)' \
    || ko 'data/mask.json vide démasque'
rm -rf "$APP/data"

echo "[7b] Repères de visibilité (reperes.php, data/reperes.json)"
RP='{"points":[{"nom":"Clocher <b>&amp; X</b>","km":6,"x":40,"y":30},{"nom":"Château d’eau","km":1.25,"x":80,"y":50}],"manche":{"x":10,"y":60,"w":8,"h":6}}'
attendre 404 'reperes.php anonyme'                    "$URL/reperes.php"
attendre 404 'reperes.php sans droit admin'           -b "$J" "$URL/reperes.php?t=$ADH"
attendre 200 'reperes.php admin'                      "$URL/reperes.php?t=$BUR"
attendre 404 'POST repères sans droit admin' -X POST --data-binary "$RP" -H "$JSONH" -H "$SAME" "$URL/reperes.php?t=$ADH"
c="$(post "$RP" -H "$JSONH" -H 'Sec-Fetch-Site: cross-site' "$URL/reperes.php?t=$BUR")"
[ "$c" = 403 ] && ok 'POST repères inter-sites : 403' || ko "$c  POST repères inter-sites"
c="$(post "$RP" -H 'Content-Type: text/plain' -H "$SAME" "$URL/reperes.php?t=$BUR")"
[ "$c" = 403 ] && ok 'POST repères hors JSON : 403' || ko "$c  POST repères hors JSON"
for mauvais in '{"points":[{"nom":"","km":3,"x":1,"y":1}],"manche":null}' \
               '{"points":[{"nom":"A","km":0,"x":1,"y":1}],"manche":null}' \
               '{"points":[{"nom":"A","km":3,"x":101,"y":1}],"manche":null}' \
               '{"points":[{"nom":"A\u0007","km":3,"x":1,"y":1}],"manche":null}' \
               '{"points":[],"manche":{"x":95,"y":0,"w":10,"h":5}}' \
               '{"points":[]}' '[]'; do
    c="$(post "$mauvais" -H "$JSONH" -H "$SAME" "$URL/reperes.php?t=$BUR")"
    [ "$c" = 422 ] && ok "refusé : $mauvais" || ko "$c  accepté : $mauvais"
done
[ ! -e "$APP/data/reperes.json" ] && ok 'rien écrit sur refus' || ko 'data/reperes.json écrit malgré un refus'
c="$(post "$RP" -H "$JSONH" -H "$SAME" "$URL/reperes.php?t=$BUR")"
[ "$c" = 200 ] && [ -f "$APP/data/reperes.json" ] && ok 'repères enregistrés' || ko "$c  enregistrement des repères"
grep -q '"km": 1.3' "$APP/data/reperes.json" && ok 'distance arrondie au dixième' || ko 'distance non arrondie'
page="$(curl -s -b "$J" "$URL/?t=$ADH")"
echo "$page" | grep -q 'Clocher &lt;b&gt;&amp;amp; X&lt;/b&gt;' && ok 'nom échappé dans la légende' || ko 'nom NON échappé dans la légende'
echo "$page" | grep -q '<b>&amp; X</b>' && ko 'HTML DU NOM INJECTÉ' || ok 'aucun HTML injecté'
echo "$page" | grep -o 'data-i="[0-9]"' | head -1 | grep -q 'data-i="0"' \
    && echo "$page" | grep -A1 'data-i="0"' | grep -q 'Château' && ok 'légende triée par distance' || ko 'légende non triée'
echo "$page" | grep -q 'id="ws"' && ok 'vignette manche à air présente' || ko 'vignette absente'
echo "$page" | grep -q 'reperes.php' && ko 'lien éditeur montré à un adhérent' || ok 'pas de lien éditeur pour un adhérent'
c="$(post '{"points":[],"manche":null}' -H "$JSONH" -H "$SAME" "$URL/reperes.php?t=$BUR")"
[ "$c" = 200 ] && ok 'tout retirer : permis' || ko "$c  retrait des repères refusé"
echo 'pas du json' > "$APP/data/reperes.json"
c="$(code -b "$J" "$URL/?t=$ADH")"
[ "$c" = 200 ] && ! curl -s -b "$J" "$URL/?t=$ADH" | grep -q 'id="rp-toggle"' && ok 'reperes.json corrompu : page servie, sans repères' \
    || ko "$c  reperes.json corrompu"
curl -s "$URL/reperes.php?t=$BUR" | grep -q 'illisible ou invalide' && ok 'éditeur signale le fichier corrompu' || ko 'corruption non signalée'
rm -rf "$APP/data"

echo "[8] Configuration invalide — refus de démarrer, sans divulguer"
ecrire_config token "['x' => ['token' => 'court-$ADH', 'history' => 1, 'unmasked' => false, 'admin' => false]]"
body="$(curl -s "$URL/")"
c="$(code "$URL/")"
[ "$c" = 500 ] && echo "$body" | grep -q 'ACCESS_TOKENS' && ok '500 nommant ACCESS_TOKENS' || ko "attendu 500 nommant ACCESS_TOKENS, reçu $c"
echo "$body" | grep -q "$ADH" && ko 'LE MESSAGE CITE UN JETON' || ok 'le message ne cite pas le jeton'
sed -i.bak '/^const ACCESS_MODE/d' "$APP/config.php"
curl -s "$URL/" | grep -q 'ACCESS_MODE : constante absente' && ok 'ACCESS_MODE absent : refus explicite' || ko 'ACCESS_MODE absent accepté'

echo
if [ "$echec" -eq 0 ]; then
    echo "Tout passe."
else
    echo "Au moins une attente est violée."
    echo "--- journal php -S ---"; tail -20 "$TMP/srv.log"
fi
exit "$echec"
