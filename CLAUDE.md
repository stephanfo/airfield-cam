# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Projet

Page webcam publique. Une caméra pousse des snapshots JPEG par FTP dans
`snap/AAAA/MM/JJ/<CAM_PREFIX>_<canal>_AAAAMMJJhhmmss.jpg`, sous-dossier à
côté de l'app PHP. Déployable à la racine d'un domaine ou dans un
sous-dossier (`RewriteBase` du `.htaccess`).

Contraintes dures : PHP 8.x sans Composer ni dépendance, JS/CSS vanilla
inline (zéro build), **pas de cron** (tout traitement se fait à la volée
dans les requêtes). Docs : `README.md` (installation), `doc/PRD.md`
(produit), `doc/TECHNIQUE.md` (architecture, contrats API),
`doc/SECURITE.md` (revue sécurité), `doc/DEPLOIEMENT.md` (checklist prod).

Configuration : `config.php` (local, non versionné) avec fallback sur
`config.example.php`. Toute valeur d'instance (préfixe caméra, titres,
URL, fenêtre/rétention, CORS, mode d'accès, jetons, masque) y vit — ne pas
la remettre en dur.

Accès : `ACCESS_MODE` (`public` | `token`, obligatoire), jetons nommés à
trois droits (`history`, `unmasked`, `admin`), masque de confidentialité
(`PRIVACY_MASK`) appliqué côté serveur. Conception :
`doc/CONCEPTION-ACCES-MASQUE.md`.

## Commandes

```bash
# Serveur de dev (la réécriture latest.jpg -> latest.php n'existe qu'en prod
# via Apache/.htaccess ; en dev, utiliser latest.php directement)
php -S 127.0.0.1:8000

# Lint
for f in *.php; do php -l "$f"; done

# Jetons, droits, masque, échec fermé : php -S sur un docroot jetable.
tools/test-acces.sh

# .htaccess sur un vrai Apache (docroot jetable, fichiers hostiles dans snap/,
# nominal + sans mod_headers + sans mod_rewrite). Sortie 0 si tout passe.
tools/test-htaccess.sh

# Site de documentation (npm N'EXISTE QUE ici ; jamais à la racine)
npm --prefix site install
./site/build-local.sh --serve   # construit _site/, sert sur :8080

# Déploiement SFTP (lftp ; accès dans .env, non versionné, ne jamais le lire
# ni l'afficher). Sans argument : état seul, lecture libre.
# Test sans réseau : tools/test-deploy.sh.
tools/deploy.sh
tools/deploy.sh envoyer --confirme   # seulement après approbation (ci-dessous)
```

**Déployer (procédure obligatoire, doc/DEPLOIEMENT.md §5)** : 1) lancer
`tools/deploy.sh` ; 2) demander l'approbation **par question interactive
(AskUserQuestion)**, en listant ce qui partirait et les points d'instance —
jamais d'envoi sur un accord implicite, ancien ou donné pour un autre envoi ;
3) `tools/deploy.sh envoyer --confirme`, puis rendre compte (relecture,
vérification en ligne, éléments laissés de côté). `config.php`, `.htaccess`,
`menage` et `retour` ne se lancent pas en `--confirme` : les proposer à
l'utilisateur, qui les fait en interactif dans son terminal.

Pas de build. Vérification = serveur dev + curl (`images.php` → JSON,
`latest.php` → image, en-têtes via `curl -I`), plus `tools/test-htaccess.sh`
dès qu'on touche au `.htaccess` (`php -S` ne peut structurellement pas le
remplacer), et `tools/test-acces.sh` dès qu'on touche à l'accès, au masque
ou aux endpoints. En dev, `php -S` sert `snap/` en statique : ce n'est pas
le comportement de prod.
Les dossiers `snap/2026/...` sont des données de test locales (ignorés
par git).

## Architecture

- `lib.php` — fonctions partagées. `snap_root()` = `__DIR__ . '/snap'`
  (même layout dev et prod). Parcours de l'arbre `AAAA/MM/JJ` via
  `scan_dirs()`/`list_day_dir()`. Thème commun des trois pages :
  `theme_css()` (variables clair/sombre, en-tête, `.btn`, `.card`) et
  `theme_header()`.
- `lib_access.php` — jeton (`?t=` ou cookie) → droits ; 404 générique.
- `lib_mask.php` — rendu du masque (GD), cache `cache/<empreinte>/`,
  `serve_image()`, `cleanup_cache()`.
- `latest.php` — streame la dernière image (URL stable pour applis
  tierces, exposée en `latest.jpg` via `.htaccess`). Anti-cache + garde-fou
  `realpath` ; masquée selon les droits, repli sur l'image précédente si la
  dernière ne se masque pas.
- `image.php` — **seule** porte vers un fichier de `snap/` (`?f=AAAA/MM/JJ/nom`).
- `images.php` — JSON de la fenêtre courante (ou d'une plage, droit
  `history`) **et** cleanup paresseux (`cleanup_throttled`, dans lib.php) :
  supprime images au-delà de `RETENTION_SECONDS` + dossiers vides + cache
  obsolète, throttlé à 1 passage/min, lancé **avant** le contrôle d'accès.
- `mask.php` — éditeur visuel du masque (droit `admin`). Son POST (JSON,
  même origine) écrit `data/mask.json`, qui prime sur `PRIVACY_MASK` :
  le code lit toujours `MASK_ZONES`, jamais `PRIVACY_MASK` directement.
- `reperes.php` + `lib_reperes.php` — repères de visibilité (points nommés
  avec distance) et cadrage de la manche à air (droit `admin`), dans
  `data/reperes.json`. Affichage seul, dessiné par le navigateur sur l'image
  déjà masquée ; fichier invalide = aucun repère (pas d'échec fermé : rien à
  protéger). `index.php` les injecte dans la page (calque, légende, vignette
  découpée dans l'image chargée, sans requête de plus).
- `config.example.php` — toutes les constantes de l'instance ; `lib.php`
  charge `config.php` s'il existe, sinon ce fichier.
- `index.php` — page unique, modes Live / Timelapse / Historique pilotés en
  JS, en-têtes de sécurité (CSP same-origin, inline autorisé). Dépose le
  cookie d'accès ; `?oublier=1` l'efface.
- `site/` — vitrine HTML/CSS écrite à la main (`/`) + documentation VitePress
  (`/doc/`), publiées sur https://airfield-cam.ratelet.fr par
  `.github/workflows/pages.yml`. **Seul endroit du dépôt avec npm et un
  build** ; jamais déployé sur l'hébergement. Les Markdown ne bougent pas :
  VitePress les lit sur place (`srcDir: '..'`), donc **aucune duplication de
  contenu** — ne jamais recopier un document dans `site/`. Le build échoue sur
  lien mort : renommer un `.md` casse la publication. Les liens vers du code
  (non publié) s'écrivent en URL absolues GitHub.

Invariants à ne pas casser :

- **L'heure d'une image vient de son nom de fichier** (`ts_from_name`),
  jamais de `filemtime` (faussé par l'upload FTP).
- **Deux horloges, jamais mélangées.** L'ancre du cleanup vient de
  l'horloge caméra (le nom de fichier) ; la purge des fichiers dont
  l'horodatage est inexploitable vient de `filemtime`, donc de l'horloge
  serveur. Croiser les deux seuils supprimerait trop tôt ou jamais.
- **Le verrou de throttle n'est pas une condition de correction** : s'il ne
  peut pas être écrit, le cleanup a lieu quand même (dégradé). Sans cron,
  le sauter désactive la rétention en silence.
- **Cleanup et fenêtre timelapse ancrés sur la dernière image**, pas sur
  `time()` : si la caméra s'arrête, la dernière fenêtre connue reste
  rejouable, jamais effacée. Mais l'ancre est **bornée à l'heure courante**
  (`anchor_ts`) : sans cela, une horloge caméra en avance ferait effacer
  tout l'historique. Ne pas retirer ce `min`.
- La fenêtre effective est `min(WINDOW_SECONDS, RETENTION_SECONDS)`
  (`EFFECTIVE_WINDOW_SECONDS`) : on n'annonce jamais une durée que la
  rétention a déjà supprimée.
- Les URLs du JSON (`image_url`) sont **relatives** à la page
  (`image.php?f=2026%2F06%2F11%2Fx.jpg&v=…`).
- Tout chemin manipulé reste confiné à `snap_root()` (ou `cache_root()`) ;
  le seul paramètre qui désigne un fichier (`f`) passe par
  `resolve_snap_rel()`.
- **Rien n'est servi directement depuis `snap/` ni `cache/`** : les noms
  sont devinables, Apache ne vérifie pas de jeton. Toute image passe par
  `image.php`/`latest.php`, qui revérifient accès, **droit temporel**
  (`access_can_see_ts` : sans `history`, fenêtre seulement) et original.
- **Masque : échec fermé.** Toute erreur de rendu → 503, jamais l'original.
  Le cache est une optimisation : non inscriptible = plus de CPU, pas de fuite.
- **Le cleanup tourne avant le contrôle d'accès** : sinon, en mode token,
  une webcam que personne ne consulte garderait ses images indéfiniment.
- `ACCESS_MODE` n'a **pas** de valeur implicite, et un jeton ne doit jamais
  apparaître dans un message d'erreur.

## Sécurité — pièges principaux

Le sous-dossier `snap/` est la cible des uploads FTP de la caméra. Le
`.htaccess` racine (unique) combine : liste blanche PHP
(`index|latest|images|image|mask|reperes.php`), refus **complet** de `snap/`,
`cache/` et `data/` (les images passent par `image.php`) + règle rewrite `[F]`
refusant tout PHP — extensions alternatives
(`.phtml`, `.phar`, `.pht`, `.phpN`) et casse comprises, car le mapping
handler Apache est insensible à la casse. La règle `[F]` est
indispensable car `FilesMatch` matche par nom de fichier, pas par
chemin : sans elle, un `index.php` déposé dans `snap/` serait exécuté.

Ne jamais rouvrir `snap/` en statique, même « seulement les `.jpg` du
contrat » : cela contournerait jetons, droit temporel et masque.

L'anti-cache global du `.htaccess` est en `Header setifempty` : un `set`
écraserait le cache long qu'`image.php` pose sur les snapshots.

Le même bloc de refus ferme `site/` et `_site/` (les sources et la sortie du
site de documentation, embarquées par un déploiement du dépôt tel quel) ;
`tools/test-htaccess.sh` couvre les deux.

Conséquences : un nouveau point d'entrée PHP doit être ajouté à la liste
blanche, sinon 403 en prod ; ne jamais mettre de code dans `snap/` ; et
**ne pas réordonner les règles rewrite** (passthrough `[L]` des entrées
légitimes avant les règles `[F]`). `php -S` ignore le `.htaccess` → ces
règles ne se vérifient qu'en prod (checklist dans `doc/DEPLOIEMENT.md` §2).

`config.php` contient la config de l'instance, **jetons compris en clair** :
il ne doit **jamais** être ajouté à la liste blanche des points d'entrée, pas
plus que `lib*.php`.
