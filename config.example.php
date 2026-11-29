<?php
/**
 * config.example.php — configuration de référence.
 *
 * Pour personnaliser une instance : copier ce fichier en `config.php` et
 * l'adapter. `config.php` n'est pas versionné ; s'il est absent, c'est ce
 * fichier qui est chargé, et le projet tourne tel quel (utile en dev).
 *
 *     cp config.example.php config.php
 *
 * Attention : `RewriteBase` et les `ErrorDocument` du `.htaccess` ne sont
 * PAS pilotés par ce fichier — Apache ne lit pas la config PHP. Voir
 * doc/DEPLOIEMENT.md.
 *
 * Toutes les constantes de ce fichier sont obligatoires, et leur forme est
 * vérifiée au démarrage : `lib.php` refuse de démarrer si l'une manque ou
 * n'a pas le type attendu, en la nommant (voir CONFIG_SPEC). Après une mise
 * à jour, comparer son `config.php` à ce fichier.
 *
 * Copyright (C) 2026 Stephanfo
 *
 * Ce programme est un logiciel libre : vous pouvez le redistribuer et/ou le
 * modifier selon les termes de la GNU Affero General Public License version 3,
 * telle que publiée par la Free Software Foundation. Distribué sans aucune
 * garantie — voir le fichier LICENSE.
 */

declare(strict_types=1);

// --- Caméra ---------------------------------------------------------------

/**
 * Préfixe des fichiers poussés par la caméra. Le contrat de nommage est :
 *
 *     <CAM_PREFIX>_<canal>_AAAAMMJJhhmmss.jpg      ex. cam_01_20260611193004.jpg
 *
 * C'est de ce nom qu'est extraite l'heure de l'image (jamais de filemtime,
 * faussé par l'upload FTP). Un fichier qui ne matche pas est ignoré : si
 * rien ne s'affiche, c'est le premier point à vérifier.
 *
 * Caractères autorisés : lettres, chiffres, tiret et underscore — contrainte
 * vérifiée au démarrage. Ce n'est pas cosmétique : le `.htaccess` ne sert que
 * les noms de cette forme, donc un préfixe hors de ce jeu donnerait une page
 * dont Apache refuse chaque image (403), sans que le serveur de dev — qui ne
 * lit pas le `.htaccess` — ne le montre.
 *
 * Changer ce préfixe sur une instance déjà en service rend les anciennes
 * images invisibles — et le cleanup ne les supprimera plus, puisqu'il ne
 * touche que ce qu'il sait lire. Les retirer de `snap/` à la main.
 */
const CAM_PREFIX = 'cam';

/** Fuseau utilisé pour interpréter et afficher les horodatages. */
const SITE_TIMEZONE = 'Europe/Paris';

// --- Identité du site -----------------------------------------------------

const SITE_TITLE       = 'Webcam';
const SITE_HEADING     = 'Webcam';
const SITE_LOGO_ALT    = 'Logo';
const SITE_FOOTER      = 'Image rafraîchie automatiquement';
const SITE_DESCRIPTION = 'Image en direct et timelapse de la dernière heure.';

/**
 * Bandeau d'instance de démonstration, affiché sous l'en-tête de chaque page
 * (ex. « Démonstration — images figées du 29/11/2026, 12 h–13 h »). Vide en
 * production. Optionnelle : absente, aucun bandeau.
 */
const SITE_DEMO_NOTICE = '';

/**
 * URL publique de l'app, slash final inclus. Sert uniquement à construire
 * les balises Open Graph (aperçu de lien WhatsApp/iMessage/réseaux
 * sociaux), qui exigent des URLs absolues : les crawlers ne résolvent pas
 * les chemins relatifs. Tout le reste de l'app fonctionne en relatif.
 *
 * Laisser vide ('') pour ne pas émettre de balises Open Graph — c'est le
 * défaut, pour qu'une instance non configurée n'annonce pas une URL fausse.
 */
const SITE_BASE_URL = '';

/** Description courte pour l'aperçu de lien (Open Graph). */
const SITE_OG_DESCRIPTION = 'Image en direct et timelapse de la dernière heure.';

/** Image d'aperçu (1200×630 recommandé), relative à SITE_BASE_URL. */
const SITE_OG_IMAGE = 'og-image.jpg';

/** Couleur de thème (barre d'adresse mobile) et teintes de l'interface. */
const THEME_COLOR  = '#045BCB';
const THEME_ACCENT = '#AECD47';

// --- Partage inter-origines (CORS) ---------------------------------------

/**
 * Origines autorisées à lire `images.php` et `latest.php` depuis un autre
 * domaine (lecture seule, données publiques non sensibles). Laisser `[]` si
 * l'app est consommée uniquement par sa propre page — c'est le cas par défaut.
 *
 * Inutile pour afficher l'image dans une balise `<img>` : celle-ci n'est
 * jamais soumise au CORS. Ne sert qu'aux consommateurs en fetch()/XHR.
 *
 * Les `url` du JSON sont relatives à la racine de l'app : un consommateur
 * d'une autre origine doit les préfixer lui-même par l'URL de l'app.
 *
 * Comparaison stricte, sans joker : indiquer le schéma et le port exact,
 * ex. 'https://exemple.fr', 'http://localhost:9200'.
 */
const CORS_ALLOWED_ORIGINS = [];
// En mode 'token', un consommateur tiers doit aussi passer `?t=<jeton>` : le
// CORS n'ouvre rien à lui seul. Et une page publique qui l'embarque publie le
// jeton.

// --- Accès ---------------------------------------------------------------

/**
 * Mode d'accès — OBLIGATOIRE, sans valeur implicite : un `config.php` qui ne
 * le déclare pas refuse de démarrer. C'est voulu : ouvrir la webcam au public
 * doit être une décision écrite, jamais l'effet d'un oubli à la mise à jour.
 *
 *   'public' — tout le monde voit la page, masquée (PRIVACY_MASK), sur la
 *              fenêtre timelapse. Les jetons restent utilisables pour aller
 *              au-delà (historique, original, éditeur). À réserver au cas où
 *              toutes les personnes filmées ont consenti à la diffusion.
 *   'token'  — sans jeton valide, toutes les URLs répondent 404 : rien ne
 *              révèle qu'une webcam existe à cette adresse.
 *
 * Le défaut de ce fichier est 'token' sans aucun jeton : une instance non
 * configurée est fermée.
 */
const ACCESS_MODE = 'token';

/**
 * Jetons d'accès, nommés. Le lien à partager est `<URL de l'app>?t=<jeton>` :
 * à la première visite, le jeton est déposé dans un cookie (1 an) et retiré de
 * la barre d'adresse. `latest.jpg?t=<jeton>` fonctionne sans cookie.
 *
 * Trois droits indépendants par jeton :
 *   history  — tout ce que la rétention conserve (RETENTION_SECONDS), jour
 *              par jour, au lieu de la seule fenêtre timelapse ;
 *   unmasked — l'image originale, sans le masque de confidentialité ;
 *   admin    — l'éditeur de masque (mask.php). Il montre forcément l'image
 *              originale : ce droit donne donc aussi accès à l'original.
 *
 * Nom : lettres, chiffres, tiret, underscore. Jeton : au moins 16 caractères
 * parmi les mêmes. Générer un jeton :
 *
 *     php -r 'echo bin2hex(random_bytes(16)), "\n";'
 *
 * Révoquer = retirer la ligne : les cookies qui portent ce jeton cessent
 * aussitôt de fonctionner. Ne jamais publier un lien à jeton (site public,
 * balise <img> d'une page publique) : il donne l'accès à quiconque le lit.
 *
 * Exemple :
 *     const ACCESS_TOKENS = [
 *         'adherents' => ['token' => '…', 'history' => false, 'unmasked' => false, 'admin' => false],
 *         'bureau'    => ['token' => '…', 'history' => true,  'unmasked' => true,  'admin' => true],
 *     ];
 */
const ACCESS_TOKENS = [];

// --- Masque de confidentialité --------------------------------------------

/**
 * Zones masquées sur toute image servie sans le droit `unmasked`. Chaque zone
 * est un polygone (3 points au moins), coordonnées en POURCENTAGE de la
 * largeur et de la hauteur (0–100) : le masque survit à un changement de
 * résolution de la caméra.
 *
 *   'opaque' — zone remplie d'un aplat sombre ; rien ne subsiste.
 *   'blur'   — zone fortement floutée ; on devine le décor, pas les personnes.
 *              Clé facultative 'level' => 1 (le plus léger) à 8 (très fort),
 *              6 par défaut. De 4 (léger) à 8, visages et plaques restent
 *              illisibles ; 1 à 3 (adoucissement, minimal, très léger) ne le
 *              garantissent plus : à réserver au décor.
 *
 * Le plus simple pour les définir : l'éditeur visuel `mask.php` (jeton
 * `admin`), qui l'enregistre directement (data/mask.json, prioritaire sur
 * cette constante) et propose aussi ce bloc à coller ici.
 *
 * Le masque est appliqué côté serveur, une fois par image, puis mis en cache
 * dans `cache/` (à côté de l'app, inscriptible par PHP). Il exige l'extension
 * GD avec le support JPEG : sans elle, l'app refuse de démarrer plutôt que de
 * servir des images non masquées. Modifier le masque invalide le cache tout
 * seul.
 *
 * Après un déplacement de la caméra, purger `snap/` et `cache/` : les images
 * de l'ancien cadrage ne correspondent pas au nouveau masque.
 *
 * Exemple :
 *     const PRIVACY_MASK = [
 *         ['type' => 'opaque', 'points' => [[0, 60], [25, 60], [25, 100], [0, 100]]],
 *         ['type' => 'blur',   'points' => [[70, 40], [90, 40], [90, 70], [70, 70]]],
 *     ];
 */
const PRIVACY_MASK = [];

// --- Fenêtre et rétention -------------------------------------------------

/**
 * Deux réglages indépendants — mais dans un seul sens : on ne peut pas
 * rejouer ce que le cleanup a déjà supprimé.
 *
 *   RETENTION >= WINDOW  → la fenêtre configurée est utilisée
 *   RETENTION <  WINDOW  → la fenêtre est ramenée à la rétention
 *
 * Le second cas n'est pas une erreur : l'app borne la fenêtre et affiche la
 * durée réellement disponible, plutôt que d'annoncer 2 h et n'en montrer
 * qu'une. Pour un timelapse de 2 h, passer les DEUX à 7200.
 *
 * Il n'y a pas de cron : le ménage se fait à la volée dans `images.php`,
 * throttlé à un passage par minute.
 *
 * RETENTION_SECONDS est aussi la profondeur d'historique des jetons `history`.
 * Égale par défaut à la fenêtre : rien ne laisse deviner que l'option existe
 * tant qu'on ne l'allonge pas.
 */
const WINDOW_SECONDS    = 3600; // fenêtre rejouable en timelapse : 1 h
const RETENTION_SECONDS = 3600; // au-delà, les images sont supprimées

/**
 * Borne sur le nombre d'images renvoyées par `images.php` (contenu de snap/
 * alimenté par FTP) : la réponse reste bornée même si le cleanup échoue ou si
 * le dossier est rempli.
 *
 * En régime normal une caméra à 30 s produit ~120 images/h, soit 5 h de
 * marge. Au-delà, c'est cette borne — et non la rétention — qui tronque la
 * fenêtre timelapse : l'augmenter si WINDOW_SECONDS dépasse ~5 h. Dans
 * l'historique (jetons `history`), une plage plus longue est échantillonnée
 * régulièrement à MAX_IMAGES images au lieu d'être tronquée.
 */
const MAX_IMAGES = 600;

// --- Interface (injecté en JS) -------------------------------------------

const REFRESH_MS   = 30000; // cadence de l'image live (aligner sur la caméra)
const LIST_MS      = 30000; // cadence de rechargement de la liste, en timelapse
const BASE_FPS     = 4;     // images/s à ×1 (×2/×4/×8 multiplient)
                            // ~120 img/h → ×1 rejoue l'heure en ~30 s
const WARN_STALE_S = 300;   // alerte si la dernière image dépasse cet âge
