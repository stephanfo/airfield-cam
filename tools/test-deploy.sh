#!/usr/bin/env bash
#
# Vérifie tools/deploy.sh contre un faux serveur : un dossier local ouvert par
# lftp en file://, à la place du SFTP. Rien ne part sur le réseau.
#
# Couvre : envoi sur serveur vide, fichiers d'instance au cas par cas, refus
# de config.php par défaut, détection des intrus (dont un PHP dans snap/),
# données intouchées, retour arrière, ménage avec copie, détection d'une
# production qui sert ce qu'elle ne devrait pas.
#
# Couvre aussi le mode --confirme (aucune lecture de l'entrée).
# Usage :  tools/test-deploy.sh      depuis la racine du projet
# Sortie 0 si tout passe, 1 sinon, 2 si lftp ou php manque.
#
# Copyright (C) 2026 Stephanfo — AGPL-3.0, voir LICENSE.

set -u

PROJET="$(cd "$(dirname "$0")/.." && pwd)"
command -v lftp >/dev/null || { echo "lftp introuvable"; exit 2; }
command -v php >/dev/null || { echo "php introuvable"; exit 2; }

TMP="$(mktemp -d "${TMPDIR:-/tmp}/deploy-test.XXXXXX")"
SRV_PID=""
trap '[ -n "$SRV_PID" ] && { kill "$SRV_PID"; wait "$SRV_PID"; } 2>/dev/null; rm -rf "$TMP"' EXIT
DIST="$TMP/serveur"; mkdir -p "$DIST"
touch "$TMP/env"

export DEPLOY_ENV="$TMP/env"
export DEPLOY_SAUVEGARDES="$TMP/sauv"
export DEPLOY_LFTP_CIBLE="file://$DIST"
export DEPLOY_SANS_TESTS=1
export DEPLOY_URL=""

ECHECS=0
ok()  { printf '  ok   %s\n' "$1"; }
ko()  { printf '  ÉCHEC %s\n' "$1"; ECHECS=$((ECHECS+1)); }
verif() { if eval "$2"; then ok "$1"; else ko "$1"; fi; }
deploy() { "$PROJET/tools/deploy.sh" "$@" > "$TMP/sortie" 2>&1; }
# Réponse à la question « branche pas main » seulement hors de main.
B=""; [ "$(git -C "$PROJET" rev-parse --abbrev-ref HEAD)" = main ] || B="o"$'\n'
PFX="$(cd "$PROJET" && php -r '@include "config.php"; echo defined("CAM_PREFIX") ? CAM_PREFIX : "cam";')"

echo "[1] Serveur vide : envoi, config.php refusé, .htaccess accepté, data/ créé"
# Réponses : (branche) config.php → N, .htaccess → o, data/ → o, lancer → o
printf '%sn\no\no\no\n' "$B" | deploy envoyer
verif "envoi réussi" "grep -q 'Déploiement terminé' '$TMP/sortie'"
verif "index.php envoyé à l'identique" "cmp -s '$PROJET/index.php' '$DIST/index.php'"
verif "lib_mask.php envoyé" "[ -f '$DIST/lib_mask.php' ]"
verif "config.php PAS envoyé (réponse non)" "[ ! -e '$DIST/config.php' ]"
verif ".htaccess envoyé" "cmp -s '$PROJET/.htaccess' '$DIST/.htaccess'"
verif "data/ créé" "[ -d '$DIST/data' ]"
verif "pas de docs ni d'outils envoyés" "[ ! -e '$DIST/README.md' ] && [ ! -e '$DIST/tools' ] && [ ! -e '$DIST/CLAUDE.md' ]"
verif "pas de fichier temporaire laissé" "! ls -A '$DIST' | grep -q '^\.in\.'"
if [ -f "$PROJET/brand/logo.png" ]; then
    verif "logo pris dans brand/" "cmp -s '$PROJET/brand/logo.png' '$DIST/logo.png'"
fi

echo "[2] Serveur à jour : rien à envoyer"
printf '%sn\n' "$B" | deploy envoyer
verif "rien à envoyer" "grep -q 'Rien à envoyer' '$TMP/sortie'"

echo "[3] Intrus et données"
mkdir -p "$DIST/snap/2026/11/27" "$DIST/cache/abc123def456/2026/11/27" "$DIST/doc/sous"
echo img > "$DIST/snap/2026/11/27/${PFX}_01_20261127120000.jpg"
echo '<?php' > "$DIST/snap/2026/11/27/evil.php"
echo x > "$DIST/snap/2026/11/27/notes.txt"
echo m > "$DIST/cache/abc123def456/2026/11/27/${PFX}_01_20261127120000.jpg"
echo > "$DIST/cache/.warm.lock"
echo '{}' > "$DIST/data/mask.json"
echo '{}' > "$DIST/data/reperes.json"
echo '{}' > "$DIST/data/.reperes.0123abcd.tmp"
echo doc > "$DIST/doc/sous/a.md"; echo '<?php' > "$DIST/doc/sous/x.php"
echo prod > "$DIST/.htaccess.prod"
echo bizarre > "$DIST/nom espace.txt"
deploy etat
verif "image légitime comptée" "grep -q 'snap/ : 1 images' '$TMP/sortie'"
verif "cache compté" "grep -q 'cache/ : 1 images' '$TMP/sortie'"
verif "mask.json reconnu" "grep -q 'data/mask.json : masque' '$TMP/sortie'"
verif "reperes.json reconnu, pas intrus" "grep -q 'data/reperes.json : repères' '$TMP/sortie' && ! grep -q 'reperes.0123abcd' '$TMP/sortie'"
verif "PHP dans snap/ en ALERTE" "grep -q 'ALERTE  snap/2026/11/27/evil.php' '$TMP/sortie'"
verif "PHP dans un dossier intrus en ALERTE" "grep -q 'ALERTE  doc/sous/x.php' '$TMP/sortie'"
verif "texte dans snap/ intrus" "grep -q 'snap/2026/11/27/notes.txt' '$TMP/sortie'"
verif "dossier intrus regroupé" "grep -q 'doc/  (dossier' '$TMP/sortie' && ! grep -q 'doc/sous/a.md' '$TMP/sortie'"
verif ".htaccess.prod intrus" "grep -q '\.htaccess\.prod' '$TMP/sortie'"
verif "image légitime pas intrus" "! grep -q '${PFX}_01_20261127120000.jpg' '$TMP/sortie'"
verif "verrou du préchauffage pas intrus" "! grep -q 'warm.lock' '$TMP/sortie'"

echo "[4] Fichier modifié sur le serveur, envoi puis retour"
echo '// modif serveur' >> "$DIST/lib.php"; cp "$DIST/lib.php" "$TMP/lib-serveur.php"
printf '%sn\no\n' "$B" | deploy envoyer
verif "lib.php remplacé" "cmp -s '$PROJET/lib.php' '$DIST/lib.php'"
verif "lib.php seul envoyé" "grep -q 'remplacer  lib.php' '$TMP/sortie' && ! grep -q 'remplacer  index.php' '$TMP/sortie'"
verif "sauvegarde de la version serveur" "ls '$TMP/sauv'/*/distant/lib.php >/dev/null 2>&1 && cmp -s \"\$(ls -1d '$TMP/sauv'/2*[0-9] | tail -1)/distant/lib.php\" '$TMP/lib-serveur.php'"
verif "données intouchées" "[ -f '$DIST/data/mask.json' ] && [ -f '$DIST/snap/2026/11/27/${PFX}_01_20261127120000.jpg' ]"
printf 'o\n' | deploy retour
verif "retour : lib.php restauré" "cmp -s '$TMP/lib-serveur.php' '$DIST/lib.php'"
printf '%sn\no\n' "$B" | deploy envoyer   # remet à jour pour la suite

echo "[5] config.php différent : diff sans jeton, refus par défaut"
if [ -f "$PROJET/config.php" ]; then
    sed 's/^const SITE_TITLE .*/const SITE_TITLE = "autre";/' "$PROJET/config.php" > "$DIST/config.php"
    echo "const FAUX_JETON = 'abcdefghijklmnop0123';" >> "$DIST/config.php"
    cp "$DIST/config.php" "$TMP/config-serveur.php"
    printf '%sn\n' "$B" | deploy envoyer
    verif "diff affiché" "grep -q 'Différences pour config.php' '$TMP/sortie'"
    verif "aucun jeton affiché" "grep -q '«masqué»' '$TMP/sortie' && ! grep -q 'abcdefghijklmnop0123' '$TMP/sortie'"
    verif "config.php du serveur inchangé" "cmp -s '$TMP/config-serveur.php' '$DIST/config.php'"
else
    echo "  (pas de config.php local : sauté)"
fi

echo "[6] Ménage : tout supprimer, avec copie ; nom inhabituel laissé"
printf 't\n' | deploy menage
verif "evil.php supprimé" "[ ! -e '$DIST/snap/2026/11/27/evil.php' ]"
verif "doc/ supprimé" "[ ! -e '$DIST/doc' ]"
verif ".htaccess.prod supprimé" "[ ! -e '$DIST/.htaccess.prod' ]"
verif "copie gardée" "ls '$TMP/sauv'/*-menage/snap/2026/11/27/evil.php '$TMP/sauv'/*-menage/doc/sous/a.md >/dev/null 2>&1"
verif "nom inhabituel laissé" "[ -e '$DIST/nom espace.txt' ] && grep -q 'nom inhabituel' '$TMP/sortie'"
verif "image, cache, masque, config intacts" "[ -f '$DIST/snap/2026/11/27/${PFX}_01_20261127120000.jpg' ] && [ -f '$DIST/cache/abc123def456/2026/11/27/${PFX}_01_20261127120000.jpg' ] && [ -f '$DIST/data/mask.json' ] && [ -f '$DIST/data/reperes.json' ] && [ -f '$DIST/index.php' ] && [ -f '$DIST/.htaccess' ]"

echo "[7] Réponse N au ménage : rien supprimé"
echo x > "$DIST/vieux.bak"
printf '\n' | deploy menage
verif "vieux.bak gardé" "[ -e '$DIST/vieux.bak' ]"

echo "[8] Production qui sert config.php : vérification en échec, retour proposé"
rm -f "$DIST/config.php"
PORT=8791
php -S 127.0.0.1:$PORT -t "$DIST" >/dev/null 2>&1 & SRV_PID=$!
sleep 0.5
echo '// modif' >> "$DIST/index.php"
printf '%sn\no\nn\n' "$B" | DEPLOY_URL="http://127.0.0.1:$PORT/" deploy envoyer
CODE=$?
verif "sortie en erreur" "[ $CODE -ne 0 ]"
verif "fuite détectée (mask.json servi)" "grep -q 'data/mask.json : 200 (attendu 403)' '$TMP/sortie'"
verif "retour proposé" "grep -q 'Revenir à la version' '$TMP/sortie'"

echo "[9] --confirme : envoi sans question, instance laissée de côté"
kill "$SRV_PID" 2>/dev/null; wait "$SRV_PID" 2>/dev/null; SRV_PID=""
echo "// autre" >> "$DIST/index.php"
echo "<?php // config serveur" > "$DIST/config.php"; cp "$DIST/config.php" "$TMP/config-serveur.php"
"$PROJET/tools/deploy.sh" envoyer --confirme < /dev/null > "$TMP/sortie" 2>&1
verif "envoi réussi sans entrée" "grep -q 'Déploiement terminé' '$TMP/sortie'"
verif "index.php remis à jour" "cmp -s '$PROJET/index.php' '$DIST/index.php'"
verif "config.php du serveur intact" "cmp -s '$TMP/config-serveur.php' '$DIST/config.php'"
verif "config.php signalé comme laissé de côté" "grep -q 'Laissé de côté' '$TMP/sortie'"
"$PROJET/tools/deploy.sh" menage --confirme < /dev/null > "$TMP/sortie" 2>&1
verif "menage --confirme refusé" "grep -q 'ne vaut que pour envoyer' '$TMP/sortie' && [ -e '$DIST/vieux.bak' ]"

echo
if [ "$ECHECS" = 0 ]; then echo "Tout passe."; exit 0; fi
echo "$ECHECS échec(s)."; tail -30 "$TMP/sortie"; exit 1
