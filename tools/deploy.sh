#!/usr/bin/env bash
#
# Déploiement de l'application sur l'hébergement, en SFTP (via lftp).
#
#   tools/deploy.sh [etat]     état du serveur, sans rien modifier (défaut)
#   tools/deploy.sh envoyer    contrôles, sauvegarde, envoi, vérification
#   tools/deploy.sh envoyer --confirme
#                              même chose sans question : réponses fixées (instance
#                              et suppressions refusées). Pour un agent, et seulement
#                              après l'accord explicite de l'utilisateur.
#   tools/deploy.sh menage     traite les intrus un par un (sauvegarde puis suppression)
#   tools/deploy.sh retour     remet les fichiers d'avant le dernier envoi
#                              (ou `retour AAAAMMJJ-hhmmss` pour un envoi donné)
#
# Accès : fichier .env à la racine du projet (non versionné), modèle dans
# tools/deploy.env.exemple. Documentation : doc/DEPLOIEMENT.md §1.
#
# Ce que le script ne fait JAMAIS sans demander, au cas par cas :
#   - envoyer config.php ou .htaccess (fichiers de l'instance) ;
#   - supprimer quoi que ce soit (seul `menage` supprime, fichier par fichier,
#     après en avoir téléchargé une copie).
# Il ne touche jamais à snap/, cache/ ni data/ (données vivantes).
#
# Copyright (C) 2026 Stephanfo
#
# Ce programme est un logiciel libre : vous pouvez le redistribuer et/ou le
# modifier selon les termes de la GNU Affero General Public License version 3,
# telle que publiée par la Free Software Foundation. Distribué sans aucune
# garantie — voir le fichier LICENSE.

set -u -o pipefail

PROJET="$(cd "$(dirname "$0")/.." && pwd)"
ENV_FICHIER="${DEPLOY_ENV:-$PROJET/.env}"
SAUV_RACINE="${DEPLOY_SAUVEGARDES:-$PROJET/sauvegardes-deploiement}"
TMP="$(mktemp -d "${TMPDIR:-/tmp}/deploy.XXXXXX")"
trap 'rm -rf "$TMP"' EXIT
umask 077

# Fichiers de l'instance : jamais envoyés sans accord explicite.
INSTANCE="config.php .htaccess"
# Noms acceptés pour une action automatique (envoi, sauvegarde, suppression).
NOM_SUR='^[A-Za-z0-9._/@+~-]+$'

if [ -t 1 ]; then R=$'\e[31m'; V=$'\e[32m'; J=$'\e[33m'; G=$'\e[1m'; N=$'\e[0m'; else R= V= J= G= N=; fi
titre()  { printf '\n%s%s%s\n' "$G" "$1" "$N"; }
bon()    { printf '  %s✓%s %s\n' "$V" "$N" "$1"; }
avert()  { printf '  %s!%s %s\n' "$J" "$N" "$1"; }
mauvais(){ printf '  %s✗%s %s\n' "$R" "$N" "$1"; }
mourir() { printf '%sErreur :%s %s\n' "$R" "$N" "$1" >&2; exit 1; }

# Question oui/non, réponse lue sur l'entrée standard. Non par défaut.
#
# Mode --confirme (envoi non interactif, pour un agent qui a reçu l'accord
# explicite de l'utilisateur) : chaque question a un identifiant et une
# réponse fixée ici, jamais lue sur l'entrée. Le prudent l'emporte :
# fichiers d'instance et créations refusés, suppressions refusées, retour
# arrière accepté. Une question sans réponse prévue arrête tout.
demander() {
    local id="$1" rep
    shift
    if [ "${CONFIRME:-}" = 1 ]; then
        case "$id" in
            branche|lancer|retour-auto) printf '%s oui (--confirme)\n' "$1"; return 0 ;;
            instance|data|retour-suppr)
                printf '%s non (--confirme)\n' "$1"
                [ "$id" = retour-suppr ] || NON_TRAITE="$NON_TRAITE|$1"
                return 1 ;;
            *) mourir "question imprévue en mode --confirme : « $1 ». Relancer en interactif." ;;
        esac
    fi
    printf '%s [o/N] ' "$1"
    read -r rep || rep=""
    case "$rep" in o|O|oui|Oui|OUI) return 0 ;; *) return 1 ;; esac
}

# --- Configuration -----------------------------------------------------------

# Lecture du .env sans l'exécuter (pas de `source`) : un mot de passe avec $,
# espaces ou guillemets reste tel quel.
charger_env() {
    [ -f "$ENV_FICHIER" ] || mourir "$ENV_FICHIER introuvable. Copier tools/deploy.env.exemple vers .env et le remplir."
    local ligne cle val
    while IFS= read -r ligne || [ -n "$ligne" ]; do
        case "$ligne" in ''|'#'*) continue ;; esac
        cle="${ligne%%=*}"; val="${ligne#*=}"
        case "$cle" in DEPLOY_[A-Z_]*) ;; *) continue ;; esac
        case "$val" in \"*\") val="${val#\"}"; val="${val%\"}" ;; \'*\') val="${val#\'}"; val="${val%\'}" ;; esac
        # La variable d'environnement, si elle existe, l'emporte (tests).
        if [ -z "$(eval "printf '%s' \"\${$cle:-}\"")" ]; then
            eval "$cle=\$val"
        fi
    done < "$ENV_FICHIER"

    DEPLOY_PORT="${DEPLOY_PORT:-22}"
    DEPLOY_URL="${DEPLOY_URL:-}"
    DEPLOY_TOLERER="${DEPLOY_TOLERER:-.well-known/}"
    DEPLOY_CLE="${DEPLOY_CLE:-}"
    DEPLOY_MOT_DE_PASSE="${DEPLOY_MOT_DE_PASSE:-}"
    DEPLOY_LFTP_CIBLE="${DEPLOY_LFTP_CIBLE:-}"   # tests uniquement (file:///…)

    if [ -n "$DEPLOY_LFTP_CIBLE" ]; then
        DEPLOY_CHEMIN="${DEPLOY_CHEMIN:-.}"
        CIBLE="$DEPLOY_LFTP_CIBLE"
        return
    fi
    [ -n "${DEPLOY_HOTE:-}" ] || mourir "DEPLOY_HOTE manquant dans $ENV_FICHIER"
    [ -n "${DEPLOY_UTILISATEUR:-}" ] || mourir "DEPLOY_UTILISATEUR manquant dans $ENV_FICHIER"
    [ -n "${DEPLOY_CHEMIN:-}" ] || mourir "DEPLOY_CHEMIN manquant dans $ENV_FICHIER (dossier de l'app sur le serveur)"
    [[ "$DEPLOY_CHEMIN" =~ $NOM_SUR ]] || mourir "DEPLOY_CHEMIN contient des caractères inattendus"
    [[ "$DEPLOY_HOTE" =~ ^[A-Za-z0-9.-]+$ ]] || mourir "DEPLOY_HOTE invalide"
    [[ "$DEPLOY_PORT" =~ ^[0-9]+$ ]] || mourir "DEPLOY_PORT invalide"
    CIBLE="$DEPLOY_UTILISATEUR@$DEPLOY_HOTE:$DEPLOY_CHEMIN"

    if [ -n "$DEPLOY_MOT_DE_PASSE" ]; then
        local droits
        droits="$(stat -f '%Lp' "$ENV_FICHIER" 2>/dev/null || stat -c '%a' "$ENV_FICHIER")"
        [ "$droits" = 600 ] || [ "$droits" = 400 ] \
            || avert "$ENV_FICHIER contient le mot de passe et est lisible par d'autres (droits $droits) : chmod 600 .env"
    fi

    # Clé d'hôte : jamais acceptée à l'aveugle (sinon un intermédiaire
    # recevrait le mot de passe). Elle doit déjà être dans known_hosts.
    local nom_hote="$DEPLOY_HOTE"
    [ "$DEPLOY_PORT" = 22 ] || nom_hote="[$DEPLOY_HOTE]:$DEPLOY_PORT"
    if ! ssh-keygen -F "$nom_hote" >/dev/null 2>&1; then
        mourir "clé de l'hôte $nom_hote inconnue. Se connecter une fois à la main :
    sftp -P $DEPLOY_PORT $DEPLOY_UTILISATEUR@$DEPLOY_HOTE
  et vérifier l'empreinte affichée avec celle que donne l'hébergeur avant de répondre « yes »."
    fi

    if [ -z "$DEPLOY_CLE" ] && [ -z "$DEPLOY_MOT_DE_PASSE" ]; then
        [ "${CONFIRME:-}" = 1 ] && mourir "--confirme exige DEPLOY_MOT_DE_PASSE ou DEPLOY_CLE dans .env"
        printf 'Mot de passe SFTP pour %s : ' "$DEPLOY_UTILISATEUR@$DEPLOY_HOTE" >/dev/tty
        IFS= read -rs DEPLOY_MOT_DE_PASSE </dev/tty
        printf '\n' >/dev/tty
    fi
}

# Exécute un script lftp (lu sur l'entrée standard) dans le dossier de l'app.
# Le mot de passe passe par l'environnement, jamais par la ligne de commande.
lftp_exec() {
    local ouvrir ssh_cmd="ssh -a -x -o StrictHostKeyChecking=yes"
    if [ -n "$DEPLOY_LFTP_CIBLE" ]; then
        ouvrir="open \"$DEPLOY_LFTP_CIBLE\""
    elif [ -n "$DEPLOY_CLE" ]; then
        ssh_cmd="$ssh_cmd -i \\\"$DEPLOY_CLE\\\""
        ouvrir="open -u \"$DEPLOY_UTILISATEUR,\" -p $DEPLOY_PORT sftp://$DEPLOY_HOTE"
    else
        ouvrir="open --env-password -u \"$DEPLOY_UTILISATEUR\" -p $DEPLOY_PORT sftp://$DEPLOY_HOTE"
    fi
    {
        echo "set cmd:fail-exit yes"
        echo "set net:max-retries 2"
        echo "set net:timeout 30"
        echo "set net:reconnect-interval-base 5"
        echo "set sftp:connect-program \"$ssh_cmd\""
        echo "set xfer:clobber yes"
        echo "$ouvrir"
        echo "cd \"$DEPLOY_CHEMIN\""
        cat
    } | LFTP_PASSWORD="$DEPLOY_MOT_DE_PASSE" lftp
}

# --- Ce qui se déploie --------------------------------------------------------

# Fichiers de l'application : ceux du dépôt à la racine (PHP et images), hors
# fichiers d'instance. Un nouveau point d'entrée est pris en compte sans
# toucher au script.
fichiers_geres() {
    git -C "$PROJET" ls-files \
        | grep -E '^[^/]+\.(php|png|jpg|jpeg|svg|ico|webmanifest)$' \
        | grep -vxF -e config.php -e .htaccess
}

# Source locale d'un fichier : brand/ remplace les placeholders du dépôt.
source_locale() {
    if [ -f "$PROJET/brand/$1" ]; then echo "$PROJET/brand/$1"; else echo "$PROJET/$1"; fi
}

# Préfixe caméra de l'instance, pour reconnaître les images légitimes de snap/.
prefixe_camera() {
    local p=""
    if [ -f "$PROJET/config.php" ] && command -v php >/dev/null; then
        p="$(cd "$PROJET" && php -r 'require "config.php"; echo defined("CAM_PREFIX") ? CAM_PREFIX : "";' 2>/dev/null)"
    fi
    [[ "$p" =~ ^[A-Za-z0-9_-]+$ ]] && echo "$p" || echo '[A-Za-z0-9_-]+'
}

# --- Analyse du serveur -------------------------------------------------------

# Remplit $TMP : liste (find distant), classes (catégorie<TAB>chemin), et
# télécharge dans $1/distant les fichiers gérés et d'instance présents.
analyser() {
    local dest="$1"
    mkdir -p "$dest/distant"
    fichiers_geres > "$TMP/geres"

    echo "find ." | lftp_exec > "$TMP/liste" || mourir "connexion ou listage impossible ($CIBLE)"
    grep -q '^\./$' "$TMP/liste" || mourir "listage distant inattendu (dossier $DEPLOY_CHEMIN absent ?)"

    awk -v GERES="$TMP/geres" -v INST="$INSTANCE" -v TOL="$DEPLOY_TOLERER" -v PFX="$(prefixe_camera)" '
        function php_like(p) { p = tolower(p); return p ~ /\.(php[0-9]*|phtml|phar|pht|cgi|pl|py|sh)(\.|\/|$)/ || p ~ /(^|\/)\.htaccess$/ && p !~ /^\.htaccess$/ }
        BEGIN {
            while ((getline l < GERES) > 0) g[l] = 1
            ni = split(INST, inst, " "); for (i = 1; i <= ni; i++) ist[inst[i]] = 1
            nt = split(TOL, tol, " ")
            Y = "[0-9][0-9][0-9][0-9]"; D = "[0-9][0-9]"; H = "[0-9a-f]"
            IMG = "^snap/" Y "/" D "/" D "/" PFX "_[0-9]+_" D D D D D D D "\\.[jJ][pP][gG]$"
            skip = ""
        }
        {
            p = $0; sub(/^\.\//, "", p)
            if (p == "") next
            if (skip != "" && index(p, skip) == 1) {
                if (php_like(p)) print "alerte\t" p
                next
            }
            skip = ""
            if (p in g)   { print "gere\t" p; next }
            if (p in ist) { print "instance\t" p; next }
            for (i = 1; i <= nt; i++) if (tol[i] != "" && index(p, tol[i]) == 1) { print "tolere\t" p; next }

            if (p ~ ("^snap/(\\.gitkeep)?$") || p ~ ("^snap/" Y "/(" D "/(" D "/)?)?$")) next
            if (p ~ IMG) { print "image\t" p; next }
            if (p ~ ("^cache/(" H "+/(" Y "/(" D "/(" D "/)?)?)?)?$")) next
            if (p == "cache/.warm.lock") next   # verrou du préchauffage (lib_mask.php)
            if (p ~ ("^cache/" H "+/" Y "/" D "/" D "/[^/]+\\.[jJ][pP][gG]$") \
             || p ~ ("^cache/" H "+/" Y "/" D "/" D "/\\.[^/]+\\." H H H H H H H H "\\.tmp$")) { print "cache\t" p; next }
            if (p == "data/" || p == "data/mask.json" || p == "data/reperes.json" || p ~ ("^data/\\.(mask|reperes)\\." H H H H H H H H "\\.tmp$")) { print "donnee\t" p; next }

            print (php_like(p) ? "alerte" : "intrus") "\t" p
            if (p ~ /\/$/) skip = p
        }' "$TMP/liste" > "$TMP/classes"

    # Copie des fichiers gérés et d'instance présents sur le serveur.
    local script="" p
    while IFS=$'\t' read -r cat p; do
        case "$cat" in gere|instance) script="${script}get \"$p\" -o \"$dest/distant/$p\""$'\n' ;; esac
    done < "$TMP/classes"
    if [ -n "$script" ]; then
        printf '%s' "$script" | lftp_exec >/dev/null || mourir "téléchargement des fichiers du serveur impossible"
    fi
}

# Statut d'un fichier : identique | modifie | absent (du serveur).
statut() {
    local loc="$1" dist="$2"
    if [ ! -f "$dist" ]; then echo absent
    elif cmp -s "$loc" "$dist"; then echo identique
    else echo modifie; fi
}

# Diff de config.php sans jamais afficher un jeton (ni une chaîne qui y ressemble).
diff_masque() {
    diff -u "$1" "$2" | sed -E "s/(['\"])[A-Za-z0-9_-]{16,128}(['\"])/\1«masqué»\2/g" | sed -n '3,$p' | head -60
}

rapport() {
    local dest="$1" f s n
    titre "Serveur : $CIBLE"

    titre "Fichiers de l'application"
    while IFS= read -r f; do
        s="$(statut "$(source_locale "$f")" "$dest/distant/$f")"
        case "$s" in
            identique) bon "$f" ;;
            modifie)   avert "$f : diffère, sera envoyé" ;;
            absent)    avert "$f : absent du serveur, sera envoyé" ;;
        esac
    done < "$TMP/geres"

    titre "Fichiers de l'instance (envoyés seulement avec votre accord)"
    for f in $INSTANCE; do
        if [ ! -f "$PROJET/$f" ]; then avert "$f : pas de version locale"
        else
            s="$(statut "$PROJET/$f" "$dest/distant/$f")"
            case "$s" in
                identique) bon "$f : identique" ;;
                modifie)   avert "$f : la version locale diffère de celle du serveur" ;;
                absent)    mauvais "$f : absent du serveur" ;;
            esac
        fi
    done

    titre "Données"
    n="$(grep -c '^image	' "$TMP/classes")"; bon "snap/ : $n images"
    n="$(grep -c '^cache	' "$TMP/classes")"; bon "cache/ : $n images masquées"
    if grep -q '^donnee	data/$' "$TMP/classes"; then
        if grep -q '^donnee	data/mask.json$' "$TMP/classes"; then bon "data/mask.json : masque enregistré depuis l'éditeur"
        else bon "data/ : présent, pas de masque enregistré (PRIVACY_MASK de config.php)"; fi
        grep -q '^donnee	data/reperes.json$' "$TMP/classes" && bon "data/reperes.json : repères de visibilité"
    else
        avert "data/ absent : l'éditeur de masque ne pourra pas enregistrer (envoyer propose de le créer)"
    fi
    n="$(grep -c '^tolere	' "$TMP/classes")"; [ "$n" = 0 ] || bon "tolérés (DEPLOY_TOLERER) : $n"

    titre "Intrus"
    if ! grep -qE '^(intrus|alerte)	' "$TMP/classes"; then bon "aucun"; return 0; fi
    while IFS=$'\t' read -r cat f; do
        case "$cat" in
            alerte) mauvais "ALERTE  $f  (fichier exécutable, à examiner)" ;;
            intrus) avert "$f$([ "${f%/}" != "$f" ] && echo '  (dossier, avec son contenu)')" ;;
        esac
    done < "$TMP/classes"
    echo "  → tools/deploy.sh menage pour les traiter un par un."
}

# --- Contrôles locaux ----------------------------------------------------------

controles_locaux() {
    titre "Contrôles locaux"
    local f ok=0
    # Ce qui part doit être commité : sinon le serveur porte un code que le
    # dépôt ne connaît pas, et un retour arrière devient de l'archéologie.
    if git -C "$PROJET" diff --quiet HEAD -- $(fichiers_geres) .htaccess; then
        bon "fichiers à déployer identiques au commit $(git -C "$PROJET" rev-parse --short HEAD)"
    else
        mauvais "modifications non commitées dans les fichiers à déployer :"
        git -C "$PROJET" diff --name-only HEAD -- $(fichiers_geres) .htaccess | sed 's/^/      /'
        ok=1
    fi
    local branche; branche="$(git -C "$PROJET" rev-parse --abbrev-ref HEAD)"
    if [ "$branche" != main ]; then
        avert "branche « $branche », pas main"
        demander branche "  Déployer quand même depuis cette branche ?" || ok=1
    fi
    for f in $(fichiers_geres | grep '\.php$') config.php; do
        [ -f "$PROJET/$f" ] || continue
        php -l "$PROJET/$f" >/dev/null 2>&1 || { mauvais "erreur de syntaxe : $f"; ok=1; }
    done
    [ "$ok" = 0 ] && bon "syntaxe PHP"
    if [ "${DEPLOY_SANS_TESTS:-}" = 1 ]; then
        avert "tests sautés (DEPLOY_SANS_TESTS=1, réservé aux tests du script)"
    elif "$PROJET/tools/test-acces.sh" > "$TMP/test-acces.log" 2>&1; then
        bon "tools/test-acces.sh"
    else
        mauvais "tools/test-acces.sh échoue :"; tail -5 "$TMP/test-acces.log" | sed 's/^/      /'; ok=1
    fi
    [ "$ok" = 0 ] || mourir "contrôles locaux en échec, rien n'a été envoyé"
}

# --- Vérification HTTP après envoi ---------------------------------------------

verifier_http() {
    titre "Vérification en ligne"
    if [ -z "$DEPLOY_URL" ]; then avert "DEPLOY_URL vide : vérification sautée"; return 0; fi
    local base="${DEPLOY_URL%/}/" ok=0 code p
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$base")"
    case "$code" in
        200|404) bon "page : $code" ;;   # 404 = mode jeton sans jeton : PHP a répondu
        *) mauvais "page : $code (attendu 200, ou 404 en mode jeton)"; ok=1 ;;
    esac
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "${base}latest.jpg")"
    case "$code" in 200|404) bon "latest.jpg : $code" ;; *) mauvais "latest.jpg : $code"; ok=1 ;; esac
    # Rien de ceci ne doit jamais être servi.
    for p in config.php config.example.php lib.php lib_access.php lib_mask.php lib_reperes.php .htaccess \
             data/mask.json data/reperes.json cache/ snap/2000/01/01/sonde.php snap/2000/01/01/sonde.jpg; do
        code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$base$p")"
        case "$code" in
            403|404) bon "$p refusé ($code)" ;;
            *) mauvais "$p : $code (attendu 403)"; ok=1 ;;
        esac
    done
    return "$ok"
}

# --- Commandes -----------------------------------------------------------------

cmd_etat() {
    charger_env
    analyser "$TMP"
    rapport "$TMP"
}

cmd_envoyer() {
    charger_env
    controles_locaux
    local ts; ts="$(date +%Y%m%d-%H%M%S)"
    local sauv="$SAUV_RACINE/$ts"
    mkdir -p "$sauv"
    analyser "$sauv"
    rapport "$sauv"

    local f s liste="" instance_ok=""
    while IFS= read -r f; do
        s="$(statut "$(source_locale "$f")" "$sauv/distant/$f")"
        [ "$s" = identique ] || liste="$liste $f"
    done < "$TMP/geres"

    titre "Fichiers de l'instance"
    for f in $INSTANCE; do
        [ -f "$PROJET/$f" ] || continue
        s="$(statut "$PROJET/$f" "$sauv/distant/$f")"
        case "$s" in
            identique) continue ;;
            absent) demander instance "  $f est absent du serveur. Envoyer la version locale ?" && instance_ok="$instance_ok $f" ;;
            modifie)
                echo "  Différences pour $f (- serveur, + local) :"
                if [ "$f" = config.php ]; then diff_masque "$sauv/distant/$f" "$PROJET/$f"
                else diff -u "$sauv/distant/$f" "$PROJET/$f" | sed -n '3,$p' | head -60; fi
                demander instance "  Remplacer $f du serveur par la version locale ?" && instance_ok="$instance_ok $f"
                ;;
        esac
    done
    [ -n "$instance_ok" ] || bon "aucun fichier d'instance à envoyer"

    if [[ " $instance_ok " == *" .htaccess "* ]] && [ "${DEPLOY_SANS_TESTS:-}" != 1 ]; then
        if "$PROJET/tools/test-htaccess.sh" > "$TMP/test-htaccess.log" 2>&1; then bon "tools/test-htaccess.sh"
        else
            mauvais "tools/test-htaccess.sh échoue ou ne peut pas tourner :"; tail -5 "$TMP/test-htaccess.log" | sed 's/^/      /'
            demander htaccess-test "  Envoyer .htaccess malgré tout ?" || instance_ok="${instance_ok/ .htaccess/}"
        fi
    fi

    local creer_data=""
    if ! grep -q '^donnee	data/$' "$TMP/classes"; then
        demander data "  Créer le dossier data/ (enregistrement du masque depuis l'éditeur) ?" && creer_data=1
    fi

    if [ -z "$liste$instance_ok$creer_data" ]; then
        titre "Rien à envoyer : le serveur est à jour."
        rmdir "$sauv/distant" "$sauv" 2>/dev/null || true
        return 0
    fi

    # Ordre d'envoi : config d'abord (le nouveau code peut exiger une nouvelle
    # constante), puis les bibliothèques, les images, les points d'entrée, et
    # .htaccess en dernier (il peut ouvrir un nouveau point d'entrée).
    local ordre="" g
    for f in $instance_ok; do [ "$f" = config.php ] && ordre="$ordre $f"; done
    for g in 'lib*.php config.example.php' '*.png *.jpg *.jpeg *.svg *.ico *.webmanifest' '*.php'; do
        for f in $liste; do
            [[ " $ordre " == *" $f "* ]] && continue
            for motif in $g; do
                # shellcheck disable=SC2053
                [[ "$f" == $motif ]] && { ordre="$ordre $f"; break; }
            done
        done
    done
    for f in $instance_ok; do [ "$f" = .htaccess ] && ordre="$ordre $f"; done

    titre "Envoi prévu vers $CIBLE"
    [ -n "$creer_data" ] && echo "  créer   data/"
    for f in $ordre; do
        if [ -f "$sauv/distant/$f" ]; then echo "  remplacer  $f"; else echo "  ajouter    $f"; fi
    done
    echo "  Sauvegarde des versions actuelles du serveur : ${sauv#$PROJET/}/distant"
    demander lancer "Lancer l'envoi ?" || { echo "Abandon : rien n'a été envoyé."; return 1; }

    # Chaque fichier est écrit sous un nom temporaire puis renommé : une
    # requête pendant l'envoi ne lit jamais un PHP à moitié écrit.
    local script="set xfer:use-temp-file yes"$'\n'
    [ -n "$creer_data" ] && script="${script}mkdir data"$'\n'
    : > "$sauv/envoyes.txt"
    for f in $ordre; do
        if [ "$f" = config.php ] || [ "$f" = .htaccess ]; then s="$PROJET/$f"; else s="$(source_locale "$f")"; fi
        script="${script}put \"$s\" -o \"$f\""$'\n'
        if [ -f "$sauv/distant/$f" ]; then echo "remplace	$f" >> "$sauv/envoyes.txt"
        else echo "nouveau	$f" >> "$sauv/envoyes.txt"; fi
    done
    titre "Envoi"
    if ! printf '%s' "$script" | lftp_exec; then
        mauvais "l'envoi s'est interrompu"
        echo "  Revenir à l'état d'avant : tools/deploy.sh retour $ts"
        return 1
    fi

    # Relecture : ce qui est sur le serveur doit être, octet pour octet, ce
    # qui est parti.
    mkdir -p "$TMP/relu"; script=""
    for f in $ordre; do script="${script}get \"$f\" -o \"$TMP/relu/$f\""$'\n'; done
    local ok=0
    if printf '%s' "$script" | lftp_exec >/dev/null; then
        for f in $ordre; do
            if [ "$f" = config.php ] || [ "$f" = .htaccess ]; then s="$PROJET/$f"; else s="$(source_locale "$f")"; fi
            cmp -s "$s" "$TMP/relu/$f" || { mauvais "$f : relu différent de l'original"; ok=1; }
        done
    else ok=1; mauvais "relecture impossible"; fi
    [ "$ok" = 0 ] && bon "$(echo $ordre | wc -w | tr -d ' ') fichier(s) envoyés et relus à l'identique"

    printf '%s\t%s\t%s\t%s\n' "$ts" "$(git -C "$PROJET" rev-parse --short HEAD)" "$CIBLE" "$(echo $ordre)" >> "$SAUV_RACINE/journal.tsv"

    if ! verifier_http || [ "$ok" != 0 ]; then
        mauvais "la production ne répond pas comme prévu"
        if demander retour-auto "Revenir à la version d'avant cet envoi ?"; then retour "$ts"; fi
        return 1
    fi
    titre "Déploiement terminé ($ts)."
}

retour() {
    local ts="$1" sauv="$SAUV_RACINE/$1" type f script="" nouveaux=""
    [ -f "$sauv/envoyes.txt" ] || mourir "pas d'envoi $ts dans ${SAUV_RACINE#$PROJET/}"
    titre "Retour à l'état d'avant l'envoi $ts"
    while IFS=$'\t' read -r type f; do
        case "$type" in
            remplace) echo "  restaurer  $f"; script="${script}put \"$sauv/distant/$f\" -o \"$f\""$'\n' ;;
            nouveau)  nouveaux="$nouveaux $f" ;;
        esac
    done < "$sauv/envoyes.txt"
    if [ -n "$script" ]; then
        printf 'set xfer:use-temp-file yes\n%s' "$script" | lftp_exec || mourir "restauration interrompue"
        bon "fichiers restaurés"
    fi
    for f in $nouveaux; do
        demander retour-suppr "  $f n'existait pas avant cet envoi. Le supprimer du serveur ?" \
            && { echo "rm \"$f\"" | lftp_exec && bon "$f supprimé"; }
    done
    verifier_http || mauvais "la vérification en ligne échoue encore après le retour"
}

cmd_retour() {
    charger_env
    local ts="${1:-}"
    if [ -z "$ts" ]; then
        ts="$(ls -1 "$SAUV_RACINE" 2>/dev/null | grep -E '^[0-9]{8}-[0-9]{6}$' | while read -r d; do
                  [ -f "$SAUV_RACINE/$d/envoyes.txt" ] && echo "$d"; done | tail -1)"
        [ -n "$ts" ] || mourir "aucun envoi sauvegardé"
    fi
    echo "Envoi $ts :"; sed 's/^/  /' "$SAUV_RACINE/$ts/envoyes.txt"
    demander retour-confirme "Revenir à l'état d'avant cet envoi ?" || return 1
    retour "$ts"
}

cmd_menage() {
    charger_env
    analyser "$TMP"
    local sauv; sauv="$SAUV_RACINE/$(date +%Y%m%d-%H%M%S)-menage"
    grep -E '^(intrus|alerte)	' "$TMP/classes" > "$TMP/intrus" || true
    if [ ! -s "$TMP/intrus" ]; then titre "Aucun intrus sur $CIBLE."; return 0; fi

    titre "Ménage sur $CIBLE"
    echo "  Chaque élément supprimé est d'abord copié dans ${sauv#$PROJET/}/"
    echo "  Réponses : o = supprimer, N = garder (défaut), t = supprimer celui-ci et tous les suivants, q = arrêter"
    local cat f rep tous="" fait=0 garde=0 script
    while IFS=$'\t' read -r cat f <&3; do
        # Un intrus sous un dossier déjà traité est parti avec lui.
        [ -n "${dernier_dossier:-}" ] && [[ "$f" == "$dernier_dossier"* ]] && continue
        if ! [[ "$f" =~ $NOM_SUR ]] || [[ "$f" == *..* ]]; then
            avert "$f : nom inhabituel, à traiter à la main"; garde=$((garde+1)); continue
        fi
        if [ -z "$tous" ]; then
            printf '  %s %s ? [o/N/t/q] ' "$([ "$cat" = alerte ] && echo "${R}ALERTE${N}" || echo intrus)" "$f"
            read -r rep || rep=q
            case "$rep" in
                o|O) ;;
                t|T) tous=1 ;;
                q|Q) break ;;
                *) garde=$((garde+1)); continue ;;
            esac
        fi
        mkdir -p "$sauv/$(dirname "$f")"
        if [ "${f%/}" != "$f" ]; then
            script="mirror \"$f\" \"$sauv/${f%/}\""$'\n'"rm -r \"$f\""
            dernier_dossier="$f"
        else
            script="get \"$f\" -o \"$sauv/$f\""$'\n'"rm \"$f\""
        fi
        if printf '%s\n' "$script" | lftp_exec >/dev/null; then
            bon "$f supprimé (copie gardée)"; fait=$((fait+1))
        else
            mauvais "$f : échec, rien n'a été supprimé si la copie a échoué"
        fi
    done 3< "$TMP/intrus"
    titre "Ménage : $fait supprimé(s), $garde gardé(s)."
}

CONFIRME=""; NON_TRAITE=""
if [ "${2:-}" = --confirme ]; then
    [ "${1:-}" = envoyer ] || mourir "--confirme ne vaut que pour envoyer (menage et retour restent interactifs)"
    CONFIRME=1
fi

case "${1:-etat}" in
    etat)    cmd_etat ;;
    envoyer) cmd_envoyer
             code=$?
             if [ -n "$NON_TRAITE" ]; then
                 titre "Laissé de côté par --confirme (à traiter en interactif) :"
                 printf '%s\n' "$NON_TRAITE" | tr '|' '\n' | sed '/^$/d; s/^ */  /'
             fi
             exit "$code" ;;
    menage)  cmd_menage ;;
    retour)  cmd_retour "${2:-}" ;;
    -h|--help|aide) sed -n '3,23p' "$0" | sed 's/^# \{0,1\}//' ;;
    *) mourir "commande inconnue : $1 (etat | envoyer | menage | retour)" ;;
esac
