# Conception — accès par jeton et masque de confidentialité

> Branche locale `acces-jetons-masque`, non poussée. Implémenté le
> 2026-11-06 ; la référence à jour est dans TECHNIQUE.md, SECURITE.md §7 et
> DEPLOIEMENT.md §6. Ce document garde le raisonnement de conception.

## Contexte

Un adhérent a signalé que la webcam expose les personnes qui entrent et
sortent de l'aéroclub. Deux réponses :

1. **Masque de confidentialité** sur les photos (zones opaques et/ou floues).
2. **Fin de la diffusion publique** : accès par lien à jeton, partagé avec
   les adhérents. Certains jetons ouvrent l'historique complet et/ou l'image
   non masquée.

La caméra sera aussi déplacée. Au moment du déplacement, on purge `snap/` à
la main (procédure à ajouter dans `DEPLOIEMENT.md`).

Les sites aeroclub-ancenis.fr et brief.aeroclub-ancenis.fr sont publics, donc
ils retirent la webcam : un jeton mis dans un `<img>` y serait lisible par
tous. Le site webcam devient le seul point d'accès.

## Décisions

| Sujet | Décision |
|---|---|
| Mode d'accès | `ACCESS_MODE` obligatoire, `'public'` ou `'token'`, vérifié au démarrage (CONFIG_SPEC). Le site ne peut pas s'ouvrir par oubli. `'public'` = fonctionnement actuel, si tous les participants y consentent. |
| Jetons | Liste nommée dans la config. Chaque jeton a trois droits indépendants : `history`, `unmasked`, `admin`. Un jeton qui fuit se révoque seul. |
| Sans jeton (mode token) | 404 générique partout : on ne révèle même pas qu'une webcam existe. |
| Persistance | `?t=…` dépose un cookie (HttpOnly, Secure, SameSite=Lax, 1 an), et le JS retire le jeton de la barre d'adresse (`history.replaceState`). Pas de 302 : l'aperçu Open Graph d'un lien à jeton reste possible. `latest.jpg?t=…` reste accepté sans cookie. |
| Masque | Zones (polygones en % de l'image) de type `opaque` ou `blur`, appliquées **côté serveur** une seule fois par image, puis gardées en cache. Le front-end ne peut pas masquer : l'original arriverait au navigateur. |
| Historique | Droit `history` : 3ᵉ onglet, frise de disponibilité et choix d'une plage (sur plusieurs jours si besoin), rejouée par le lecteur du timelapse. Au-delà de `MAX_IMAGES`, échantillonnage régulier. |
| Interface | Bascule masqué/original (jeton `unmasked`, vue masquée à chaque ouverture), téléchargement de l'image affichée dans tous les modes, « Oublier ce lien » (jetons à droit historique, original ou admin), lien vers l'éditeur (admin). Jeton `admin` : mode discret, contrôles cachés derrière un petit lien « Admin » du pied de page (voir PRD §7). |
| Cookie / jetons | Cookie 1 an ; jetons en clair dans `config.php`. |
| Durée historique | Toute la rétention (`RETENTION_SECONDS`). Par défaut, elle vaut la fenêtre timelapse, pour que l'option ne se devine pas. *(Ton instance : 24 h.)* |
| Éditeur de masque | Page visuelle réservée au droit `admin`. On y dessine les zones sur la dernière image originale, et le bouton **Enregistrer** le met en service (`data/mask.json`, prioritaire sur `PRIVACY_MASK`). Le bloc de config reste proposé en copie de secours. |

## Configuration (esquisse)

```php
const ACCESS_MODE = 'token';          // 'public' | 'token' — obligatoire

// Générer : php -r 'echo bin2hex(random_bytes(16)), "\n";'
const ACCESS_TOKENS = [
    'adherents' => ['token' => '…32 hex…', 'history' => false, 'unmasked' => false, 'admin' => false],
    'bureau'    => ['token' => '…32 hex…', 'history' => true,  'unmasked' => true,  'admin' => true],
];

// Coordonnées en % (0–100) de la largeur/hauteur : indépendantes de la résolution.
const PRIVACY_MASK = [
    ['type' => 'opaque', 'points' => [[0, 60], [25, 60], [25, 100], [0, 100]]],
    ['type' => 'blur',   'points' => [[70, 40], [90, 40], [90, 70], [70, 70]]],
];
```

En mode `public`, un visiteur anonyme a les droits d'un jeton sans droit
(fenêtre + masque). Les jetons restent utilisables pour aller au-delà.

## Architecture

### Les images ne sont plus servies directement

Aujourd'hui, Apache sert `snap/…/*.jpg` en statique. Avec des jetons, ça
ne tient plus : les noms horodatés se devinent, et Apache ne sait pas
vérifier un jeton PHP. Donc :

- `.htaccess` : **tout** `snap/` est refusé en HTTP. On garde la redirection
  `snap/` → page, et on ajoute un dossier `cache/` refusé de la même façon.
  L'anti-cache global passe en `Header setifempty` pour ne pas écraser le
  cache long posé par `image.php`.
- Nouveau point d'entrée **`image.php?f=AAAA/MM/JJ/<nom>.jpg`**, ajouté à la
  liste blanche (FilesMatch + passthrough). Il :
  1. authentifie (cookie ou `?t=`), sinon 404 ;
  2. valide `f` par regex stricte (contrat de nommage), puis vérifie avec
     `realpath` que le fichier est sous `snap_root()` ;
  3. **vérifie le droit temporel** : sans `history`, seule une image de la
     fenêtre courante est servie. Sinon, deviner un nom suffirait à
     contourner le droit ;
  4. sert l'original (`unmasked`) ou la version masquée.
- `images.php` renvoie des URLs `image.php?f=…`, toujours relatives. Avec
  `history`, il accepte `date` + `from`/`to`.
- `latest.php` suit les mêmes règles d'accès et de masque.
- En-têtes de cache : `private` au lieu de `public, immutable`, puisque le
  contenu dépend du jeton.

### Masquage et cache

- Version masquée produite **à la demande** (pas de cron), à la première
  requête, puis écrite dans `cache/<empreinte-masque>/AAAA/MM/JJ/<nom>.jpg`.
  L'écriture passe par un fichier temporaire suivi d'un `rename` atomique.
- L'empreinte = hash de `PRIVACY_MASK`. Changer le masque invalide tout le
  cache sans rien à faire. Les anciens dossiers d'empreinte sont purgés par
  le cleanup.
- Le cleanup purge aussi `cache/` : une version masquée part quand son
  original a disparu (c'est `snap/` qui porte la rétention et ses deux
  horloges). Il tourne **avant** le contrôle d'accès, pour que la rétention
  avance même si personne n'a de jeton.
- `latest.php` se rabat sur l'une des images précédentes si la dernière ne
  se masque pas (upload FTP en cours), toujours masquée.
- **Échec fermé** : si GD manque ou si le masquage échoue → 503, **jamais**
  l'original. Masque non vide sans extension GD → erreur de config au
  démarrage.
- Coût : opaque = `imagefilledpolygon`. Flou = la zone est réduite puis
  agrandie (`imagecopyresampled`), puis on applique un léger flou. Comptez
  quelques dizaines de ms par image, une seule fois, soit environ 120
  traitements/h. Négligeable.

### Authentification

- Comparaison avec `hash_equals` contre chaque jeton configuré. Jetons de
  128 bits aléatoires : pas besoin de limiter les tentatives.
- Si le cookie contient un jeton révoqué, on le traite comme une absence de
  jeton (404) et on efface le cookie.
- Un nouveau lien `?t=` remplace le cookie existant.
- `Referrer-Policy: no-referrer` et `X-Robots-Tag: noindex` en mode token.
- Open Graph : on garde uniquement l'image statique `og-image.jpg`, jamais
  une photo de la caméra.

### Éditeur de masque

Nouveau point d'entrée `mask.php` (droit `admin`, sinon 404), en JS vanilla
inline. Il affiche la dernière image originale, permet de dessiner, déplacer
et supprimer des polygones, de choisir opaque ou flou — et pour une zone floue
son niveau, de 1 (adoucissement) à 8 (très fort), 6 par défaut ; 1 à 3 sont
réservés au décor — et propose un aperçu.
Le bouton **Enregistrer** envoie les zones en POST JSON à `mask.php`, qui les
valide et les écrit dans `data/mask.json` (fichier temporaire + `rename`).
Ce fichier, s'il existe, prime sur `PRIVACY_MASK` ; illisible ou invalide, il
bloque le démarrage (échec fermé). Un masque vide est refusé : retirer le
masque passe par `config.php` et la suppression de `data/mask.json`. Le bloc
`PRIVACY_MASK` reste affiché en copie de secours.

*Révision : la première version n'écrivait rien sur le serveur et imposait de
copier le bloc dans `config.php` à la main.*

## Impacts

- `.htaccess` + `tools/test-htaccess.sh` : `snap/` et `cache/` sont
  entièrement fermés, et deux nouveaux points d'entrée sont autorisés.
  **Ne pas réordonner les règles.**
- `CONFIG_SPEC` : `ACCESS_MODE`, `ACCESS_TOKENS`, `PRIVACY_MASK`, avec
  validation de forme. Les jetons ne doivent jamais apparaître dans les
  messages d'erreur.
- `CORS_ALLOWED_ORIGINS` : il n'y a plus de consommateur tiers.
  Le mécanisme est conservé, et la doc précise qu'en mode token le jeton
  doit passer dans l'URL.
- Docs : `TECHNIQUE.md` (contrats), `SECURITE.md`, `DEPLOIEMENT.md`
  (génération des jetons, purge au déplacement), `PRD.md` (l'auth n'est
  plus un non-objectif). `CLAUDE.md` : invariants « tout passe par
  image.php » et « échec fermé du masque ».
- **RGPD** (à trancher côté club) : un historique non masqué reste de la
  vidéo de personnes identifiables. Il faut un panneau d'information, une
  rétention courte et une liste de jetons `unmasked` restreinte.

## Plan d'implémentation (réalisé)

1. Config + validation + module d'accès (jetons, cookie, droits).
2. `image.php` + fermeture de `snap/` dans `.htaccess` + tests htaccess.
3. Masquage GD + cache + cleanup du cache.
4. `images.php` / `latest.php` / `index.php` (404, redirection, URLs).
5. Mode historique (sélecteur jour + plage).
6. Éditeur `mask.php`.
7. Documentation.
