# Déploiement

Installation et vérification en production. L'installation de base est dans
le [README](../README.md) ; ce document couvre ce qui ne se teste **qu'en
ligne**.

Dans ce qui suit, `<base>` désigne le chemin d'installation : `/webcam/`
pour un sous-dossier, `/` pour une installation à la racine du domaine.

## 1. Avant la mise en ligne

- [ ] `cp config.example.php config.php`, puis renseigner au minimum
      `CAM_PREFIX`, `SITE_TITLE`, `SITE_BASE_URL`, `SITE_TIMEZONE`.
- [ ] `.htaccess` : ajuster `RewriteBase` sur `<base>`, et les deux
      `ErrorDocument` sur la même valeur — les trois lignes sont marquées
      « ⚠️ À ADAPTER » dans le fichier.
- [ ] Dossier `snap/` créé et inscriptible par **deux** comptes : celui de
      la caméra (dépôt FTP) et celui du serveur web (ménage). Il n'y a pas
      de cron : c'est PHP qui supprime, donc il lui faut le droit d'écrire
      dans les dossiers `AAAA/MM/JJ`, pas seulement de les lire.
      Sur la plupart des mutualisés les deux comptes n'en font qu'un et
      `chmod 755` suffit. S'ils diffèrent, un groupe commun et `chmod 775`
      (plus `chmod g+s snap` pour que les sous-dossiers créés par FTP
      l'héritent) sont nécessaires — sinon `unlink` échoue en silence et
      `snap/` grossit jusqu'à saturer le quota.
- [ ] **Accès** : choisir `ACCESS_MODE` (`'token'` pour réserver la webcam,
      `'public'` seulement si toutes les personnes filmées y consentent) et
      créer les jetons (§6). Sans jeton en mode token, tout répond 404.
- [ ] **Masque** : extension PHP **GD avec JPEG** présente si
      `PRIVACY_MASK` n'est pas vide (`php -m | grep gd`, ou un `phpinfo()`
      temporaire) — sinon l'app refuse de démarrer, en le disant.
- [ ] Dossier `cache/` (à côté de l'app) inscriptible par le serveur web. Il
      est créé à la première image masquée ; s'il ne peut pas l'être, l'app
      masque à chaque requête (plus de CPU, aucune fuite).
- [ ] PHP servi par **PHP-FPM** (un `phpinfo()` temporaire affiche
      « Server API : FPM/FastCGI »). Sans lui, `images.php` ne préchauffe pas le cache des images masquées : le
      timelapse fonctionne, mais ralentit à la première lecture des images.
- [ ] Dossier `data/` (à côté de l'app) créable ou inscriptible par le
      serveur web : l'éditeur y enregistre le masque (`data/mask.json`).
      Sinon « Enregistrer » échoue en le disant ; le bloc `PRIVACY_MASK`
      reste utilisable à la main.
- [ ] Assets remplacés si vous ne gardez pas les placeholders
      (`logo.png`, `favicon.png`, `apple-touch-icon.png`, `og-image.jpg`).
- [ ] Caméra configurée : envoi FTP vers `snap/`, création des
      sous-dossiers `AAAA/MM/JJ`, nom de fichier
      `<CAM_PREFIX>_<canal>_AAAAMMJJhhmmss.jpg`.

## 2. Checklist après mise en ligne

⚠️ **`php -S` ignore totalement le `.htaccess`** : rien de ce qui suit n'est
confirmé par le serveur de développement.

Il l'est en revanche par un vrai Apache, même local :

```bash
tools/test-htaccess.sh
```

Le script monte un docroot jetable, y copie votre `.htaccess` (donc il valide
aussi votre `RewriteBase`), dépose dans `snap/` les fichiers qu'un compte FTP
compromis y mettrait, et vérifie le code HTTP de chaque URL — en configuration
nominale, puis sans `mod_headers`, puis sans `mod_rewrite`. Sortie 0 si tout
passe. À lancer avant chaque mise en ligne touchant au `.htaccess`.

Les vérifications ci-dessous restent utiles : elles confirment que
l'hébergeur applique bien le fichier, ce qu'aucun test local ne peut dire.

### L'application répond

En mode token, ajouter `?t=<jeton>` aux URLs ci-dessous (ou ouvrir d'abord
le lien à jeton dans le navigateur, qui dépose le cookie).

- [ ] `GET <base>` → la page s'affiche, le timelapse charge ses images.
- [ ] `GET <base>latest.jpg` → **200**, une image JPEG.
- [ ] `GET <base>images.php` → **200**, du JSON dont les `url` sont
      **relatives** (`image.php?f=AAAA%2FMM%2F...`).

### L'accès est fermé (mode token)

Dans une fenêtre de navigation privée, **sans** jeton :

- [ ] `GET <base>`, `<base>latest.jpg`, `<base>images.php`,
      `<base>mask.php`, `<base>reperes.php` → **404**, page générique.
- [ ] `GET <base>?t=nimportequoi` → **404**.
- [ ] Avec un jeton adhérent : l'image est masquée ; `latest.jpg?t=…&o=1` →
      **403** ; l'onglet Historique n'apparaît pas.
- [ ] Avec un jeton `history` : une image de plus d'une heure s'affiche dans
      l'onglet Historique ; avec un jeton adhérent, la même URL `image.php`
      → **404**.

`tools/test-acces.sh` rejoue tout cela (et davantage) en local, sur un
docroot jetable.

### Les fichiers internes sont inaccessibles

- [ ] `GET <base>lib.php` → **403**
- [ ] `GET <base>config.php` → **403** ← contient votre configuration
- [ ] `GET <base>config.example.php` → **403**
- [ ] `GET <base>doc/SECURITE.md` → **403**
- [ ] `GET <base>site/index.html` → **403** et `GET <base>_site/index.html` →
      **403** (si le dépôt est déployé tel quel : ni les sources du site de
      documentation ni sa version assemblée n'ont à être servies ici)
- [ ] `GET <base>.git/HEAD` → **403/404** (si le dépôt est déployé tel quel)
- [ ] `GET <base>snap/2026/` → **403**, pas de listing de dossier
- [ ] `GET <base>snap/AAAA/MM/JJ/<une image réelle>.jpg` → **403** : plus
      rien n'est servi en direct depuis `snap/`, images comprises
- [ ] `GET <base>cache/` et une image sous `cache/…` → **403**
- [ ] `GET <base>data/mask.json`, `<base>data/reperes.json` → **403**
- [ ] `GET <base>lib_access.php`, `<base>lib_mask.php`, `<base>lib_reperes.php` → **403**
- [ ] `GET <base>snap/` → **301** vers `<base>` (ancienne adresse de la page)

### Le dossier d'upload n'exécute rien

Le test qui compte. Déposer **par FTP** dans un dossier jour de `snap/`, puis
demander chaque fichier par le navigateur :

- [ ] `test.php` → **403**
- [ ] `index.php` → **403** ← le cas que la liste blanche seule laisserait
      passer (elle filtre par nom de fichier, pas par chemin)
- [ ] `test.PhP` → **403** (le mapping handler Apache est insensible à la
      casse)
- [ ] `test.phtml` → **403**
- [ ] `test.html` → **403**
- [ ] `evil.php.jpg` → **403** ← double extension : le nom finit bien par
      `.jpg`, mais un serveur en `AddHandler ... .php` l'exécuterait. C'est
      la raison d'être de la liste blanche de chemins.
- [ ] `cam_01_20260611193004.jpg` déposé **à plat** dans `snap/` (hors
      `AAAA/MM/JJ/`) → **403**.

**Supprimer ces fichiers de test ensuite.**

### En-têtes

- [ ] `curl -I` sur une URL `image.php?f=…` du JSON → `Cache-Control:
      private, max-age=86400, immutable` (`public` en mode public sans
      jeton), **sans** `Pragma` ni `Expires`. Si `no-store` apparaît, le
      `.htaccess` écrase l'en-tête PHP : vérifier le `Header setifempty`.
- [ ] `curl -I <base>logo.png` → `Cache-Control: public, max-age=604800`.
- [ ] `curl -I <base>` → `Content-Security-Policy`, `X-Frame-Options`,
      `X-Content-Type-Options` présents ; `X-Powered-By` absent.

## 3. Problèmes courants

**Erreur 500 au premier accès** — l'hébergeur refuse une directive du
`.htaccess`. Premier suspect : `Options -Indexes`, souvent interdit selon la
valeur d'`AllowOverride`. La retirer et retester ; les directives `Require`
passent sur tout Apache 2.4.

Second suspect : **`mod_rewrite` absent**. Le log Apache dit alors
`Invalid command 'RewriteEngine'`. Ce 500 est volontaire et ne doit pas être
contourné en enveloppant le bloc rewrite dans un `<IfModule>` : mesuré, cela
rend `snap/AAAA/MM/JJ/index.php`, `evil.php.jpg` et n'importe quel fichier
déposé par FTP servables (200 au lieu de 403), parce que la liste blanche
`FilesMatch` porte sur le nom de fichier et non sur le chemin. Il faut
activer le module, ou changer d'hébergeur.

`mod_headers`, lui, est déjà enveloppé dans un `<IfModule>` : son absence
fait perdre les en-têtes de cache, rien de plus.

**La page s'affiche mais reste vide** — presque toujours le format des noms
de fichiers. Vérifier qu'un fichier de `snap/` correspond exactement à
`<CAM_PREFIX>_<canal>_AAAAMMJJhhmmss.jpg`, et que `CAM_PREFIX` dans
`config.php` correspond à ce que la caméra envoie réellement. Tout fichier
non conforme est ignoré **en silence**.

Deuxième suspect, si les noms sont bons : le **fuseau**. L'horodatage du nom
est interprété dans `SITE_TIMEZONE`. Si la caméra écrit en UTC et que
`SITE_TIMEZONE` vaut `Europe/Paris`, chaque image paraît vieille de deux
heures et sort de la fenêtre. Régler la caméra sur le même fuseau que
`SITE_TIMEZONE`. Un décalage dans l'autre sens (images datées dans le futur)
est également rejeté au-delà de 24 h.

**Après un changement de `CAM_PREFIX`** — les images à l'ancien préfixe
deviennent invisibles *et* ne sont plus nettoyées : le cleanup ne supprime
que ce qu'il sait lire. Les retirer de `snap/` à la main.

**`snap/` grossit sans fin / les vieilles images ne disparaissent pas** —
le compte du serveur web n'a pas le droit de supprimer dans `snap/` (voir
§1). Les erreurs de `unlink` sont volontairement silencieuses : la seule
façon de le voir est de comparer le nombre de fichiers d'un jour ancien
avant et après un chargement de `images.php`. Second suspect : un
`CAM_PREFIX` changé depuis (ci-dessus).

**403 sur toute l'application** — `RewriteBase` ne correspond pas au chemin
réel, ou les règles du `.htaccess` ont été réordonnées : les passthrough
`[L]` doivent précéder la règle `[F]` générique.

**Les images ne se rafraîchissent pas** — vérifier que la caméra pousse bien
dans `snap/AAAA/MM/JJ/` et non à plat dans `snap/`.

**Le timelapse est plus court qu'attendu** — `RETENTION_SECONDS` est
probablement inférieur à `WINDOW_SECONDS` : l'app borne la fenêtre à ce qui
est réellement conservé.

## 4. À traiter côté infrastructure

Hors du périmètre du code, mais déterminant pour la sécurité de l'ensemble.

| Sujet | Recommandation |
|---|---|
| **Compte FTP caméra** | Compte **dédié**, jamais le compte principal de l'hébergement. Restreint (chrooté) au dossier `snap/`, mot de passe long généré aléatoirement. C'est la porte d'entrée du risque résiduel. |
| **FTPS** | Le FTP transmet le mot de passe en clair. Activer FTPS si la caméra le supporte. |
| **Caméra** | Firmware à jour, mot de passe admin fort, interface web **non exposée à Internet** (pas de redirection de port ni d'UPnP vers elle). |
| **HTTPS** | Vérifier que `http://` redirige vers `https://`. |
| **Compte d'hébergement** | Authentification à deux facteurs, mot de passe unique. |
| **Surveillance** | La page signale une caméra muette depuis plus de 5 minutes, mais seulement si quelqu'un regarde. Un service de ping externe sur `latest.jpg`, avec alerte sur 404, comble le manque. |
| **Sauvegardes** | Rien à sauvegarder côté images (rétention courte volontaire). Le code doit avoir une copie hors de la machine de développement. |

## 5. Mise à jour

**Mise à jour vers la version à jetons** : `ACCESS_MODE`, `ACCESS_TOKENS`
et `PRIVACY_MASK` sont obligatoires ; un `config.php` antérieur refuse de
démarrer tant qu'ils manquent. C'est voulu : rien ne s'ouvre au public par
oubli. Les applis tierces qui lisaient `latest.jpg` doivent désormais passer
`?t=<jeton>` en mode token — et une page **publique** ne doit jamais
l'embarquer (le jeton y serait lisible par tous).


`config.php` et le dossier `snap/` ne sont pas versionnés : une mise à jour
consiste à remplacer les fichiers de code sans y toucher.

### Avec le script de déploiement (SFTP)

`tools/deploy.sh` fait cette mise à jour en SFTP (il faut `lftp` en local :
`brew install lftp`). Les accès vont dans un fichier `.env` à la racine du
projet, jamais versionné : copier `tools/deploy.env.exemple`, le remplir,
puis `chmod 600 .env`. Sans mot de passe dans `.env`, le script le demande
une fois par lancement. La clé de l'hôte doit être connue d'avance : se
connecter une fois avec `sftp` et vérifier l'empreinte avant d'accepter.

| Commande | Effet |
|---|---|
| `tools/deploy.sh` | État du serveur, sans rien modifier : fichiers à jour ou non, données, intrus. |
| `tools/deploy.sh envoyer` | Contrôles, sauvegarde, envoi des fichiers changés, relecture, vérification en ligne. |
| `tools/deploy.sh envoyer --confirme` | Même envoi sans aucune question (réponses fixées, voir plus bas). Réservé à un agent ayant votre accord. |
| `tools/deploy.sh menage` | Propose chaque intrus : copie locale, puis suppression si vous répondez `o`. |
| `tools/deploy.sh retour` | Remet les fichiers d'avant le dernier envoi (ou `retour AAAAMMJJ-hhmmss`). |

Garanties :

- **Ce qui part** : les PHP et images suivis par git à la racine, et
  seulement ceux qui diffèrent du serveur. Les images de `brand/` remplacent
  les placeholders. Ni docs, ni `tools/`, ni `site/`.
- **Avant l'envoi** : refus si ces fichiers ont des modifications non
  commitées, question si la branche n'est pas `main`, `php -l`, puis
  `tools/test-acces.sh` (et `tools/test-htaccess.sh` si `.htaccess` part).
- **`config.php` et `.htaccess`** ne partent qu'avec votre accord, au cas par
  cas : le script montre la différence (les jetons de `config.php` sont
  masqués) ou signale l'absence, puis demande. Non par défaut.
- **Jamais touchés** : `snap/`, `cache/`, `data/mask.json`.
- **Envoi** : chaque fichier est écrit sous un nom temporaire puis renommé
  (pas de PHP à moitié écrit servi), dans l'ordre config → bibliothèques →
  images → points d'entrée → `.htaccess`, puis relu et comparé octet par
  octet.
- **Après l'envoi** : la page doit répondre (200, ou 404 en mode jeton), et
  `config.php`, `lib*.php`, `.htaccess`, `data/mask.json`, `cache/`, `snap/`
  doivent être refusés. Sinon le script propose le retour arrière.
- **Sauvegardes** : les versions du serveur remplacées sont copiées dans
  `sauvegardes-deploiement/<horodatage>/` (non versionné ; il contient
  `config.php`, donc les jetons). `journal.tsv` y garde chaque envoi et son
  commit.

**Intrus** : tout ce qui n'est ni un fichier de l'app, ni un fichier
d'instance, ni une donnée attendue (image de `snap/` au bon nom, cache,
`data/mask.json`). Un fichier exécutable (`.php`, `.phtml`, `.sh`…) est
signalé en **ALERTE**, surtout dans `snap/`, qui ne doit contenir que des
JPEG de la caméra (voir [SECURITE.md](SECURITE.md)). Un dossier intrus est
proposé en bloc. Un nom avec espace ou caractère inhabituel est seulement
signalé : à traiter à la main. `DEPLOY_TOLERER` liste des préfixes à ignorer
(par défaut `.well-known/`).

Le script se teste sans réseau contre un faux serveur local :
`tools/test-deploy.sh`.

### Déploiement par un agent (Claude Code)

Un agent peut déployer, **jamais sans votre approbation explicite, donnée
pour cet envoi-là** en réponse à une question interactive (outil
AskUserQuestion). Un accord ne vaut que pour l'envoi qu'il décrit, pas pour
les suivants. Procédure :

1. `tools/deploy.sh` (lecture seule) pour établir ce qui partirait.
2. Question interactive : fichiers à envoyer, intrus éventuels, et tout point
   d'instance (`config.php`, `.htaccess`, `data/` absent). Sans « oui »
   explicite, rien ne part.
3. `tools/deploy.sh envoyer --confirme`, puis compte rendu : relecture,
   vérification en ligne, et ce qui a été laissé de côté.

En `--confirme`, les réponses sont fixées dans le script, jamais lues sur
l'entrée (elles ne peuvent donc pas se décaler) :

| Question | Réponse |
|---|---|
| Branche autre que `main` | oui |
| Lancer l'envoi | oui |
| Envoyer ou remplacer `config.php` / `.htaccess` | **non** (signalé en fin d'envoi) |
| Créer `data/` | **non** (signalé) |
| Retour arrière si la vérification en ligne échoue | oui |
| Supprimer un fichier nouveau lors de ce retour | **non** |
| Toute autre question | arrêt du script, rien n'est envoyé |

Les contrôles locaux (commit, `php -l`, tests) restent bloquants.
`config.php`, `.htaccess`, `menage` et `retour` restent interactifs : c'est
vous qui les lancez dans votre terminal (`--confirme` y est refusé).

Après mise à jour, comparer `config.example.php` avec votre `config.php` :
une constante ajoutée en amont doit être reportée chez vous. À défaut, l'app
refuse de démarrer avec un message qui **nomme les constantes fautives** — et
non par une page blanche :

```
Configuration invalide :
- MAX_IMAGES : constante absente
- SITE_TIMEZONE : identifiant de fuseau IANA attendu (ex. 'Europe/Paris')
Comparer config.php avec config.example.php (doc/DEPLOIEMENT.md §5).
```

Le contrôle porte sur la **présence et la forme** (voir `CONFIG_SPEC` dans
`lib.php`) : type attendu, fuseau existant dans la base IANA, couleurs en
hexadécimal, `CAM_PREFIX` limité à `[A-Za-z0-9_-]`. C'est délibérément plus
strict qu'un simple contrôle de présence, parce que les erreurs de forme sont
celles qui ne se voient pas — un fuseau mal orthographié faisait auparavant
retomber PHP sur UTC et décalait toutes les heures affichées sans un mot, et
un `CAM_PREFIX` hors charset produit une page dont Apache refuse chaque image
alors que le serveur de dev l'affiche parfaitement.

Le message ne reprend jamais la valeur reçue : il s'affiche sur des endpoints
publics.

Le premier chargement de la page après mise à jour suffit donc à valider la
configuration.

## 6. Accès par jeton et masque de confidentialité

### Créer et partager un jeton

```bash
php -r 'echo bin2hex(random_bytes(16)), "\n";'
```

Ajouter une ligne nommée dans `ACCESS_TOKENS` (voir `config.example.php`),
avec ses trois droits : `history` (archive complète, sur la rétention),
`unmasked` (original), `admin` (éditeur de masque, et donc l'original). Le
lien à partager est :

```
https://<domaine><base>?t=<jeton>
```

À la première visite, le jeton passe dans un cookie d'un an et disparaît de
la barre d'adresse. Sur un appareil partagé, le lien « Oublier ce lien » du pied de page
l'efface (affiché pour les jetons à droit historique, original ou admin ;
sinon, ouvrir `<base>?oublier=1`).

**Révoquer** : retirer la ligne de `ACCESS_TOKENS`. Les cookies qui portent
ce jeton cessent de fonctionner à la requête suivante. Un jeton par usage
(adhérents, bureau…) permet d'en révoquer un sans renvoyer de lien à tous.

**HTTPS obligatoire** en mode token : le jeton circule dans l'URL et le
cookie.

### Définir le masque

1. Ouvrir `<base>mask.php` avec un jeton `admin`.
2. Dessiner les zones sur la dernière image originale (opaques ou floues ;
   pour une zone floue, choisir le niveau de flou).
3. **Enregistrer** : le masque est écrit dans `data/mask.json` et appliqué
   tout de suite, sans redéploiement. Il prime sur `PRIVACY_MASK`.
   Secours (`data/` non inscriptible) : copier le bloc généré à la place de
   `const PRIVACY_MASK = [...]` dans `config.php`, déployer.
4. « Masque en service » dans l'éditeur, ou la page avec un jeton
   adhérent : vérifier le rendu réel.

Changer le masque invalide le cache seul (nouvelle empreinte) ; l'ancien
dossier de `cache/` est purgé au passage suivant du ménage.

Retirer le masque : supprimer `data/mask.json` et mettre
`PRIVACY_MASK = []` dans `config.php` (l'éditeur refuse d'enregistrer un
masque vide). Un `data/mask.json` corrompu bloque l'app en le disant : le
supprimer revient à `PRIVACY_MASK`.

### Repères de visibilité et manche à air

1. Ouvrir `<base>reperes.php` avec un jeton `admin` (lien « Éditeur de
   repères » dans la zone Admin de la page).
2. **Ajouter un repère**, cliquer sur l'image à son emplacement, saisir son
   nom et sa distance depuis la caméra (mesurée sur une carte, par exemple
   Géoportail). Viser des repères proches, moyens et lointains, dans
   plusieurs directions.
3. **Encadrer la manche à air** : un rectangle assez large pour qu'elle y
   reste quand elle bouge. Choisir ensuite la taille de la vignette agrandie
   et son coin (le cadre jaune pointillé en montre la place).
4. **Enregistrer** : écrit `data/reperes.json`, affiché tout de suite.

Les adhérents voient les repères sur l'image (bouton « Repères » ou touche
R pour les cacher), la légende triée par distance sous l'image, et la
vignette agrandie de la manche à air.

### Après un déplacement de la caméra

Les images déjà stockées ont l'ancien cadrage : le nouveau masque ne les
couvre pas.

1. Couper l'envoi FTP de la caméra (ou passer en `ACCESS_MODE = 'token'`
   sans jeton le temps de l'opération).
2. Vider `snap/` (garder le dossier lui-même) et `cache/`.
3. Repositionner la caméra, la relancer, attendre une image.
4. Redessiner le masque (`mask.php`), l'enregistrer, vérifier avec un jeton
   adhérent.
5. Replacer les repères et le cadre de la manche à air (`reperes.php`).

### Ce que le masque ne couvre pas

Le masque est appliqué à ce que **ce site** diffuse. L'original reste
stocké sur l'hébergement pendant la rétention (pour les jetons `unmasked`),
transite en FTP depuis la caméra, et reste accessible à qui administre
l'hébergement. Si l'original ne doit exister nulle part, utiliser le masque
natif de la caméra — au prix de l'accès non masqué.
