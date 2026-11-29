# Documentation technique

**PRD (produit) :** voir [PRD.md](PRD.md)
**Déploiement :** voir [DEPLOIEMENT.md](DEPLOIEMENT.md)

Ce document couvre l'architecture, les contrats d'API et les contraintes
d'implémentation. Le « quoi » et le « pourquoi produit » sont dans le PRD.

---

## 1. Décisions techniques actées

| Sujet | Décision |
|-------|----------|
| Architecture | PHP + JS vanilla, zéro build, hébergement LAMP simple |
| Liste des images | Endpoint PHP renvoyant du JSON (URLs + timestamps) |
| Image stable | `latest.php` **streame** la dernière image (toujours frais) |
| Rétention | Conserver ≥ 1h. **Pas de cron** → cleanup paresseux dans `images.php` |
| Version PHP | **8.x** (prod + local 8.5) → syntaxe moderne autorisée |
| Intervalle cam | **~30 s** → ≈120 images/heure |
| Base path | App (PHP) et sous-dossier `snap/` colocalisés, à la racine ou dans un sous-dossier (`RewriteBase` du `.htaccess`) |
| Horodatage | **Parsé depuis le nom de fichier** (`<CAM_PREFIX>_<canal>_AAAAMMJJhhmmss`), fuseau `SITE_TIMEZONE` |
| Assets | Placeholders génériques régénérables (`tools/generate-assets.php`) |
| Configuration | `config.php` (local, non versionné), fallback sur `config.example.php` |
| Accès | `ACCESS_MODE` obligatoire (`public` / `token`), jetons nommés à trois droits (`history`, `unmasked`, `admin`), cookie après le premier lien |
| Masque | Polygones en %, opaques ou flous, appliqués **côté serveur** (GD) une fois par image, cache `cache/<empreinte>/`, **échec fermé** |
| Service des images | Plus aucun accès direct à `snap/` : toute image passe par `image.php` (ou `latest.php`) |

---

## 2. Architecture

```
Caméra ──FTP──> serveur:<base>/snap/AAAA/MM/JJ/<CAM_PREFIX>_<canal>_*.jpg
                         (jamais servi en direct : .htaccess [F])
                                    │
           lib_access.php (jeton → droits)   lib_mask.php (masque + cache/)
                                    │
      ┌──────────────┬──────────────┼───────────────┬──────────────┐
      │              │              │               │              │
  latest.php     image.php      images.php     cleanup        mask.php
(dernière image) (une image)  (liste JSON)   (rétention,    (éditeur,
                                             avant l'accès)  droit admin)
      │              │              │
      └──────────────┴──────┬───────┘
                            │
                        index.php
                (HTML + CSS + JS vanilla)
```

---

## 3. Composants

### `index.php` — page principale
- Sert le HTML/CSS/JS.
- À l'ouverture : affiche la dernière image (via `latest.php`).
- JS pilote les modes (Live / Timelapse / Historique), bascule sans recharger.
- Historique (droit `history`) : une **frise de disponibilité** sur toute
  l'archive (`images.php?dispo=1`) — barres = images par tranche, tranches
  vides hachurées (trous), résumé « N images, du … au …, k trous » —, la plage
  chargée en voile bleu et l'image affichée en trait vert. Glisser sur la
  frise choisit une plage, sur plusieurs jours si besoin ; un clic dans la
  plage chargée saute à l'image la plus proche, ailleurs il charge l'heure
  autour du clic. Champs début/fin (`datetime-local`, fuseau du site)
  synchronisés et raccourcis 1 h / 6 h / 24 h / Tout. La plage est relue avec
  `start`/`end` ; au-delà de `MAX_IMAGES`, échantillonnage régulier.

### `latest.php` — URL stable, endpoint qui streame
- Trouve la dernière image et la renvoie en flux
  (`readfile` + `Content-Type: image/jpeg`).
- Toujours frais : pas de cron, pas de copie. La vraie dernière image
  à chaque hit.
- Consommable directement par une appli tierce. Exposé en `latest.jpg`
  via `.htaccess` (mod_rewrite) : `latest.jpg` → `latest.php`. C'est l'URL
  « propre » affichée sur la page et destinée aux applis. La réécriture
  n'agit qu'en prod (Apache) ; en dev (`php -S`) on utilise `latest.php`.
- En-têtes anti-cache pour garantir la fraîcheur.
- Parcourt l'arbre `AAAA/MM/JJ` du plus récent au plus ancien et s'arrête au
  premier jour contenant une image valide : la dernière image reste
  retrouvable même après plusieurs jours de coupure caméra. En régime normal
  cela s'arrête sur le premier dossier ouvert.
- **CORS** : même liste blanche que `images.php` (inutile pour une balise
  `<img>`, nécessaire pour un `fetch()` cross-origin).

### `image.php` — une image, après contrôle d'accès
- `image.php?f=AAAA/MM/JJ/<nom>.jpg` : seule porte d'accès aux fichiers de
  `snap/` (le `.htaccess` refuse tout le dossier en direct). Les noms sont
  horodatés, donc devinables : Apache ne pouvant ni vérifier un jeton ni
  masquer, il ne sert plus rien de `snap/`.
- `f` est validé par `resolve_snap_rel()` : forme stricte, nom du contrat,
  dossier cohérent avec l'horodatage du nom, `realpath` sous `snap_root()`.
- Droit temporel : sans `history`, seule une image de la fenêtre courante
  (plus une marge) est servie ; sinon 404, comme une image inexistante.
- Original ou masqué : voir `access_wants_original()` (paramètre `o`).
- Cache navigateur long (`immutable`), `private` dès qu'un jeton est en jeu.

### `mask.php` — éditeur du masque (droit `admin`)
- Affiche la dernière image originale, on y dessine des polygones. Sans le
  droit : 404.
- `POST` (JSON, même origine) : enregistre les zones dans `data/mask.json`,
  qui prime sur `PRIVACY_MASK` (`MASK_ZONES`, source `MASK_SOURCE`).
  Contrôles : `Sec-Fetch-Site: same-origin` ou `Origin` = hôte, sinon 403 ;
  `Content-Type: application/json`, sinon 403 ; corps > 64 Ko → 413 ;
  zones invalides ou liste vide (`mask_normalize`, ≤ 32 zones, ≤ 64 points,
  `level` entier 1 à 8 sur une zone floue)
  → 422 ; écriture impossible → 500 ; sinon 200 `{ok, zones}`.
- Écriture atomique (temporaire + `rename`). Un `data/mask.json` illisible,
  invalide ou vide bloque le démarrage : le supprimer revient à
  `PRIVACY_MASK`. Le bloc de config reste proposé en copie de secours.

### `images.php` — endpoint JSON
- Scanne la fenêtre de la dernière heure (ou, avec le droit `history`, une
  plage d'un jour : `?date=AAAA-MM-JJ&from=HH:MM&to=HH:MM`, ou une plage
  libre sur plusieurs jours : `?start=AAAA-MM-JJTHH:MM&end=AAAA-MM-JJTHH:MM`).
- Avec `dispo=1` (droit `history`), ajoute la frise de disponibilité.
- Renvoie un tableau ordonné (ancien → récent).
- Sert de source à la vue timelapse et au refresh de l'image courante.
- Déclenche le cleanup paresseux (voir §5).
- Sous PHP-FPM, une fois la réponse envoyée (`fastcgi_finish_request`),
  préchauffe le cache des images masquées de la fenêtre (`mask_warm`, voir
  le masque ci-dessous). Ailleurs (`php -S`, mod_php), rien : le visiteur
  attendrait ce travail.
- **CORS** : renvoie `Access-Control-Allow-Origin` (+ `Vary: Origin`) pour
  les origines de la liste blanche `CORS_ALLOWED_ORIGINS` (vide par défaut,
  voir `config.example.php`). Lecture seule, données non sensibles. La page
  elle-même reste same-origin et n'en dépend pas.

### Accès par jeton (`lib_access.php`)
- Le jeton arrive par `?t=` ou par le cookie `webcam_acces` (HttpOnly,
  SameSite=Lax, Secure en HTTPS, 1 an, chemin = dossier de l'app). Le
  paramètre l'emporte sur le cookie.
- `index.php` dépose le cookie quand le jeton vient de l'URL, puis le JS
  retire `t` de la barre d'adresse (`history.replaceState`). Pas de
  redirection : un lien à jeton garde son aperçu Open Graph.
- Comparaison `hash_equals` contre **chaque** jeton (pas de court-circuit).
- Mode `token` : pas de jeton valide → 404 générique identique à celui d'une
  URL inexistante, sur tous les endpoints. Mode `public` : droits anonymes
  (fenêtre + masque) ; un jeton inconnu est traité comme une absence de
  jeton (un vieux `?t=<horodatage>` servant de cache-buster ne casse pas).
- Cookie portant un jeton révoqué : effacé au passage.
- `?oublier=1` sur la page efface le cookie de l'appareil. Le lien du pied de page qui y
  mène n'apparaît que si le jeton a un droit (historique, original ou admin).
- Le droit `admin` donne aussi accès à l'original (l'éditeur le montre).

### `reperes.php` — repères de visibilité (droit `admin`)
- Points nommés avec leur distance depuis la caméra, et rectangle autour de
  la manche à air, en % de l'image. Enregistrés dans `data/reperes.json`
  (`{points: [{nom, km, x, y}], manche: {x, y, w, h, taille, coin} | null}`).
  `taille` : largeur de la vignette en % de l'image (20, 30, 40 ou 50 ;
  30 par défaut) ; `coin` : `bas-gauche` (défaut), `bas-droite`,
  `haut-gauche` ou `haut-droite`. Absents d'un ancien fichier → défauts.
- `POST` : mêmes contrôles anti-CSRF que `mask.php` (`admin_json_input`,
  dans `lib_access.php`) ; `reperes_normalize` (≤ 30 repères, nom 1–60
  caractères sans caractère de contrôle, distance 0,1–300 km arrondie au
  dixième, cadre d'au moins 1 % de côté dans l'image) → 422 sinon. Une liste
  vide est permise : retirer un repère ne dévoile rien.
- Affichage seulement : `index.php` dessine les repères **par-dessus**
  l'image déjà masquée par le serveur, et la vignette de la manche à air est
  une découpe (canvas) de l'image chargée. Aucun pixel de plus n'est servi.
  Un repère placé dans une zone masquée est signalé dans l'éditeur.
- Fichier absent ou invalide : aucun repère (l'éditeur le signale) ; pas
  d'échec fermé, il n'y a rien à protéger.
- Écriture atomique partagée avec le masque (`json_save_atomic`, `lib.php`).

### Masque de confidentialité (`lib_mask.php`)
- Rendu GD : aplat `#202020` pour `opaque` ; pour `blur`, une copie de
  l'image réduite à 1/N, ré-agrandie à 1/M, floutée, puis remise à taille
  réelle. N, M et le nombre de passes dépendent du niveau de la zone
  (`level`, `MASK_BLUR_LEVELS`) : de 4 à 8, N = 24, 40, 64, 96, 128 avec
  M = 8 et 6 passes ; de 1 à 3 (adoucissement, minimal, très léger),
  N = 8, 12, 16 avec M = 4 et 1 à 3 passes — ceux-là ne masquent plus
  vraiment, voir doc/SECURITE.md. 6 par défaut, omis à l'enregistrement
  pour garder l'empreinte d'un masque sans niveau.
  Une copie par niveau utilisé, collée dans le polygone par `imagefilledpolygon(…, IMG_COLOR_TILED)`
  — pas de boucle pixel par pixel. ~100 ms en 1080p, **une fois par image**.
- Ré-encodage JPEG : les métadonnées EXIF de l'original disparaissent, dont
  la vignette embarquée (qui serait une copie non masquée).
- Cache : `cache/<empreinte>/AAAA/MM/JJ/<nom>.jpg`, écrit par fichier
  temporaire + `rename` atomique. L'empreinte (`mask_version()`) hache le
  masque, `MASK_ALGO_VERSION` et `MASK_JPEG_QUALITY` (90) : changer l'un
  d'eux change le dossier et les URLs.
  Un original de moins de 10 s (upload FTP peut-être en cours) est masqué
  mais pas mis en cache. Un `cache/` non inscriptible coûte du CPU, jamais
  une fuite.
- Préchauffage (`mask_warm`, depuis `images.php` après sa réponse) : masque
  les images de la fenêtre encore absentes du cache, du plus récent au plus
  ancien, dans un budget de 5 s (`MASK_WARM_SECONDS`), un seul passage à la
  fois (verrou non bloquant `cache/.warm.lock`). Il s'arrête au premier rendu
  qui échoue ou qui n'aboutit pas en cache. Pure optimisation : le timelapse
  trouve ses images prêtes au lieu de les faire masquer à la cadence de la
  lecture.
- **Échec fermé** : JPEG illisible ou tronqué, avertissement GD, erreur →
  503, jamais l'original. Masque non vide sans GD → l'app refuse de démarrer.
  `latest.php` se rabat sur l'une des deux images précédentes si la dernière
  ne se masque pas (upload en cours) — toujours masquée.

### Cleanup (rétention) — paresseux, pas de cron
- Lancé par `cleanup_throttled()` depuis `images.php` **et** `index.php`,
  **avant** le contrôle d'accès : en mode token, une requête sans jeton
  répond 404 mais fait avancer la rétention. Sinon une webcam que personne
  ne consulte garderait ses images indéfiniment.
- Purge aussi le cache : anciennes empreintes en entier, et toute version
  masquée dont l'original a disparu (`cleanup_cache`).
- Le cleanup supprime les images plus vieilles que 1h **par rapport à la
  dernière image disponible** (pas par rapport à l'heure courante).
- Conséquence : si la caméra s'arrête, on conserve la dernière heure
  d'images connue au lieu de vider le dossier → le timelapse reste rejouable
  après une coupure cam.
- La fenêtre renvoyée (`list_window`) est également ancrée sur la dernière
  image, pour la même raison.
- **L'ancre ne dépasse jamais l'heure courante** (`anchor_ts`). Sans cette
  borne, une caméra dont l'horloge est en avance produirait un seuil dans le
  futur et le cleanup viderait tout l'historique valide d'un coup. La borne
  n'a aucun effet dans le cas nominal (dernière image ≤ maintenant) et rend
  cette perte impossible par construction.
- En complément, `ts_from_name` refuse les dates impossibles et les
  horodatages à plus de 24 h dans le futur (`FUTURE_TOLERANCE_SECONDS`).
- Ne sont supprimés que les fichiers conformes au contrat de nommage. Après
  un changement de `CAM_PREFIX`, les anciennes images ne sont plus nettoyées
  et doivent être retirées à la main.
- Un fichier conforme au contrat mais dont l'horodatage est inexploitable
  (date impossible, ou horloge caméra perdue le datant dans le futur) est
  purgé sur `filemtime`, c'est-à-dire sur l'heure de réception FTP — donc sur
  l'horloge du **serveur**, jamais sur l'ancre, qui vient de l'horloge de la
  **caméra**. Sans ce second régime ces fichiers seraient indélébiles :
  invisibles à `list_day_dir`, donc jamais candidats à la suppression.
- Le cleanup n'est **pas** conditionné à l'écriture du verrou de throttle.
  Si le verrou ne peut pas être écrit, le ménage a lieu à chaque requête :
  dégradé, mais vivant. Sans cron, l'inverse revenait à désactiver la
  rétention en silence.
- Le cleanup a lieu même quand aucune image lisible n'existe (`anchor_ts`
  renvoie alors l'heure courante) : c'est précisément le cas où un dossier
  rempli d'horodatages inexploitables ne doit pas geler la rétention.
- Le ménage suppose que le compte du serveur web peut écrire dans `snap/`
  (voir doc/DEPLOIEMENT.md §1) : les erreurs de `unlink` sont silencieuses.
- La page rafraîchit ~toutes les 30s → dossier nettoyé tant qu'on regarde.
- `RETENTION_SECONDS` est aussi la profondeur de l'historique des jetons
  `history`.

---

## 4. Contrats d'API

### `GET images.php`

Réponse `application/json` :

```json
{
  "now": 1749672244,
  "last_ts": 1749672184,
  "count": 120,
  "images": [
    {
      "url": "image.php?f=2026%2F06%2F11%2Fcam_01_20260611193004.jpg&v=a2927016e442",
      "ts": 1749668404,
      "time": "19:30:04"
    }
  ]
}
```

- `now` = heure serveur (`time()`). Le front l'utilise pour estimer le
  décalage d'horloge client et calculer la fraîcheur.
- `last_ts` = epoch de la dernière image disponible (même si la liste est
  tronquée). Sert au calcul du warning « image périmée ».
- `images` ordonné ancien → récent.
- `ts` = epoch dérivé du **nom de fichier**, pas de `filemtime`.
- `time` = heure locale FR formatée pour affichage direct.
- Liste bornée à `MAX_IMAGES` : la fenêtre garde les plus récentes ; une
  plage d'historique est **échantillonnée** régulièrement, et `sampled`
  donne alors le nombre d'images de la plage.
- Avec le droit `history` seulement : `days` (jours disponibles,
  `AAAA-MM-JJ`) et, sur une plage, `sampled` (`null` si non échantillonnée).
  Sans ce droit, `date`/`from`/`to`, `start`/`end` et `dispo` → 403 ; une
  plage mal formée, une fin avant le début ou un mélange `date` + `start`
  → 400.
- Plage libre `start`/`end` : heure locale du site (format d'un
  `<input type="datetime-local">`), fin incluse jusqu'à `:59`. Elle est
  ramenée à l'archive réelle (début ≥ minuit du plus ancien jour, fin ≤
  maintenant + tolérance d'horloge) : le parcours jour par jour ne dépend pas
  d'une plage arbitrairement longue.
- `dispo` (avec `dispo=1`) : `{"start", "bucket", "counts", "total",
  "first_ts", "last_ts"}` — nombre d'images par tranche de `bucket`
  secondes à partir de `start`, de la plus ancienne image à l'ancre. La
  taille de tranche s'adapte à la durée (1 min à 1 jour, au plus ~288
  tranches) et s'aligne sur l'heure locale. Heure tirée du nom de fichier.
  Le coût est un parcours de l'archive : la page ne le demande qu'à
  l'ouverture de l'Historique et à chaque plage chargée.
- `v` = empreinte du masque (change l'URL quand le masque change).
- Les images s'affichent avec `&o=0|1` ajouté par la page pour un jeton
  `unmasked`, afin qu'une URL désigne toujours le même contenu.
- `url` est **relative à la racine de l'app**, jamais absolue (`image.php?…`). Un
  consommateur d'une autre origine (cas CORS) connaît déjà cette racine —
  c'est là qu'il a appelé `images.php` — et préfixe lui-même. Le format ne
  contient donc aucune URL à réécrire lors d'un changement de domaine.
- La fenêtre couvre **tous** les dossiers jour qu'elle traverse, pas
  seulement le premier et le dernier : une fenêtre de plus de 24 h reste
  complète.

#### Warning « image périmée »

Le front affiche un badge « Aucune nouvelle image depuis N min » dans la
ligne d'état sous l'image (live et timelapse ; en live il remplace
« il y a … » et la pastille passe à l'orange) si la dernière image date de plus de **5 min** (`now − last_ts > 300`).
Indique une caméra probablement hors service. Le calcul utilise l'heure
serveur (`now`) corrigée du décalage d'horloge client, pas l'horloge locale.

### `GET latest.php` / `GET image.php?f=…`

- Accès : jeton en `?t=` ou cookie ; sans accès (mode token) → 404.
- `o=1` original (403 sans droit `unmasked`/`admin`), `o=0` masqué, absent →
  original si le jeton y a droit, masqué sinon. Sans masque configuré, tout
  le monde reçoit l'original.
- 503 si le masque ne peut pas être appliqué (jamais l'original).
- Réponse : flux binaire JPEG.
- `Content-Type: image/jpeg`.
- En-têtes anti-cache (image toujours fraîche).
- Code 404 + message propre si aucune image disponible.

---

## 5. Format des fichiers source

- Chemin : `snap/AAAA/MM/JJ/<CAM_PREFIX>_<canal>_AAAAMMJJhhmmss.jpg`.
- Nom : `<CAM_PREFIX>_<canal>_<timestamp>.jpg`
  - `<CAM_PREFIX>` = préfixe device, configurable (`CAM_PREFIX`).
  - `<canal>` = canal caméra (un ou plusieurs chiffres).
  - `AAAAMMJJhhmmss` = horodatage (source de vérité pour l'heure affichée).
- Parsing du timestamp depuis le nom → indépendant de l'horloge serveur/FTP
  et de `filemtime` (qui peut être faussé par la copie/upload).

---

## 6. Sécurité

- Endpoints en lecture seule (sauf cleanup déclenché par `images.php`).
- Aucune entrée utilisateur passée à `unlink`/`copy`/chemin sans validation.
- Le scan reste confiné à `snap_root()` (pas de traversée de chemin).
- `images.php` borne le nombre d'images renvoyées (anti-abus) et **throttle
  le cleanup à 1 passage/min** (déclenchable sans jeton → pas de
  scandir/unlink à volonté).
- `latest.php` valide que le fichier servi est bien sous `snap_root()` ;
  `image.php` passe `f` par `resolve_snap_rel()` (forme, contrat, dossier
  cohérent, `realpath`).
- **Accès** : en mode token, chaque endpoint répond le même 404 générique
  sans jeton valide. `X-Robots-Tag: noindex` et `Referrer-Policy:
  no-referrer` en mode token. Les jetons ne figurent jamais dans les
  messages d'erreur de configuration. Voir [SECURITE.md](SECURITE.md) §7.
- **CORS `images.php`** : liste blanche d'origines explicite
  (`CORS_ALLOWED_ORIGINS`), jamais `*`. Endpoint en lecture seule de données
  ; l'écho de l'origine n'autorise pas de credentials
  (pas de `Access-Control-Allow-Credentials`) : en mode token, un
  consommateur tiers doit passer le jeton dans l'URL. Pour ajouter un consommateur,
  étendre la liste — ne pas passer en `*`.
- **`.htaccess` racine (unique)** : liste blanche PHP — tout `.php`
  refusé sauf `index|latest|images|image|mask|reperes.php` ; `lib*.php`,
  `config.php`, docs et listing de dossiers bloqués (`Options -Indexes`).
- **`snap/` (dossier d'upload FTP caméra) entièrement refusé** en accès
  direct, images conformes comprises : elles passent par `image.php`. Les
  fichiers hostiles (`index.php`, `evil.php.jpg`…) sont refusés par
  construction. **`cache/`** (images masquées) l'est aussi : le servir en
  statique rouvrirait toute l'archive sans jeton. Et **`data/`** (masque
  enregistré) : le servir dévoilerait ce que le masque cache.
- Une règle rewrite `[F]` générique refuse en plus tout `.php` hors des
  points d'entrée, y compris un fichier nommé `index.php` que la liste
  blanche accepterait par nom (`FilesMatch` matche le nom, pas le chemin).
  Ordre des règles significatif — voir commentaires du fichier.
- En-têtes : CSP stricte + `X-Frame-Options` + `Referrer-Policy` sur la
  page ; `X-Content-Type-Options: nosniff` partout (un faux `.jpg` déposé
  par FTP ne peut pas être réinterprété en HTML par le navigateur).
- Reste côté infra (hors code) : compte FTP caméra dédié et chrooté sur
  `snap/`, FTPS si la caméra le supporte. Voir [DEPLOIEMENT.md](DEPLOIEMENT.md).

---

## 7. Performance

- Les listings sont bornés aux dossiers jour couverts par la fenêtre (un ou
  deux en rétention 1 h). `latest_image` et le cleanup parcourent l'arbre,
  mais celui-ci reste minuscule sous une rétention courte, et le cleanup est
  throttlé à un passage par minute.
- En-têtes de cache :
  - image courante (`latest.php`) : non cachée.
  - vieilles images (timelapse, noms horodatés) : `Cache-Control: max-age=86400,
    immutable` posé par `image.php` (`public` en anonyme, `private` avec
    jeton). Le `.htaccess` pose son anti-cache par défaut en `setifempty`
    pour ne pas l'écraser.
- Masque : ~100 ms par image en 1080p, une seule fois (cache). Avec ~120
  images/h, la charge est négligeable ; seule la première lecture d'une
  image non encore masquée paie ce coût — et, sous PHP-FPM, le préchauffage
  le paie d'avance.
- Lecture du timelapse : le navigateur charge 4 images d'avance en parallèle
  et n'avance que sur une image prête. Si le serveur masque moins vite que la
  cadence (cache froid), la lecture ralentit (« chargement… ») au lieu de
  sauter ou de se figer — changer `src` annulerait l'image en cours.

---

## 7b. Charte graphique

Deux couleurs configurables (`THEME_COLOR`, `THEME_ACCENT`), déclinées en
variables CSS.

Les trois pages (`index.php`, `mask.php`, `reperes.php`) partagent le même
socle, émis par `theme_css()` dans `lib.php` : variables clair/sombre
(dérivées en PHP de la config), en-tête (`theme_header()`), boutons `.btn`
(`.secondary`, `.accent`) et cartes `.card`. Chaque page ajoute ensuite ses
propres règles.

| Token | Valeur | Usage |
|-------|--------|-------|
| `--bleu` | `#045BCB` | Primaire : titre, boutons actifs, accents, liens |
| `--bleu-fonce` | `#034399` | Hover / états pressés (bleu assombri) |
| `--vert` | `#AECD47` | Accent secondaire : bouton télécharger, lecture |
| `--blanc` | `#FFFFFF` | Fond logo, surfaces claires |

**Approche** : bleu dominant, vert en accent ponctuel, image webcam en
vedette. Thème auto via `prefers-color-scheme` :

- **Clair** : fond blanc/gris très clair, texte sombre, bleu primaire.
- **Sombre** : fond `#0d1117`-ish, texte clair, bleu éclairci si besoin
  pour le contraste (AA), vert inchangé.

Police : système (`system-ui`/sans-serif), pas de webfont (zéro dépendance).

---

## 8. Environnement & contraintes

- **PHP 8.x**, pas de Composer, pas de dépendance externe.
- **JS** vanilla ES6, pas de bundler, inline ou fichier(s) séparé(s).
- **CSS** fait main, thème auto via `prefers-color-scheme`.
- **Pas de cron** supposé disponible → tout traitement (image stable,
  cleanup) se fait à la volée dans les requêtes PHP.

---

## 9. Point de vigilance — test local

Le `.htaccess` est **ignoré par `php -S`** : les protections qu'il porte
(§6) ne se vérifient qu'en production, via la checklist de
[DEPLOIEMENT.md](DEPLOIEMENT.md).

En dev, `php -S` sert aussi `snap/` en statique (pas de `.htaccess`) :
ce n'est pas une fuite en prod, mais ne pas en conclure que les images y
sont protégées. `tools/test-acces.sh` vérifie jetons, droits et masque sur
un docroot jetable ; `tools/test-htaccess.sh` la fermeture de `snap/` et
`cache/` côté Apache.

Pour tester le timelapse en local, déposer quelques JPEG dans
`snap/AAAA/MM/JJ/` en respectant le format de nom (§5), avec des
horodatages compris dans la fenêtre courante — sinon le cleanup les
supprime au premier appel d'`images.php`.

Serveur de dev : `php -S 127.0.0.1:8000` à la racine du projet. En dev,
utiliser `latest.php` (la réécriture vers `latest.jpg` est faite par
Apache).
