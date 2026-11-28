# PRD — Page webcam

**Statut :** ✅ implémenté
**Date de rédaction :** 2026-06-11
**Doc technique :** voir [TECHNIQUE.md](TECHNIQUE.md)

> Document d'intention, conservé comme trace des décisions produit et de
> leur justification. Il décrit le « quoi » et le « pourquoi » ; l'état
> réel de l'implémentation fait foi.

---

## 1. Contexte

Une caméra pousse des snapshots par FTP sur le serveur, dans une
arborescence `snap/AAAA/MM/JJ/<CAM_PREFIX>_<canal>_AAAAMMJJhhmmss.jpg`.

Le besoin initial dépassait le simple affichage de la dernière image :
offrir une vraie page de consultation : image courante, téléchargement pour applis
tierces, et un mode "timelapse" rejouant la dernière heure en accéléré.

**Cible utilisateur :** membres de l'aéroclub consultant la météo / l'état
de la piste avant un vol, depuis ordinateur ou mobile.

---

## 2. Objectifs

1. Afficher immédiatement la dernière image reçue à l'ouverture de la page.
2. Fournir une URL stable de l'image pour consommation par des applis tierces.
3. Permettre le téléchargement de l'image (humain) avec nom horodaté.
4. Offrir un mode "live accéléré" rejouant les images de la dernière heure.
5. Dans ce mode : lecture/pause, réglage de vitesse, navigation manuelle
   image par image, retour à l'image courante, horodatage affiché.
6. Interface propre, sobre, responsive, sans dépendance externe.

### Non-objectifs (hors périmètre v1)

- Comptes utilisateurs (identifiant / mot de passe). L'accès par lien à
  jeton est venu ensuite : voir §7.
- Flux vidéo temps réel (RTSP/HLS) — on reste sur des snapshots JPEG.
- Multi-caméras (une seule caméra pour l'instant).
- Stockage long terme / archivage au-delà de la rétention configurée.
- Détection de mouvement, alertes, IA.

---

## 3. Décisions produit actées (revue du 2026-06-11)

| Sujet | Décision |
|-------|----------|
| Fenêtre timelapse | Dernière heure glissante, fixe |
| URL appli | URL stable qui renvoie toujours la dernière image + bouton download nom horodaté |
| Refresh image | Auto (~20-30s) **+** bouton manuel |
| Design | Sobre, fait main, responsive, sans framework |
| Migration | Nouvelle page substituée à l'ancienne une fois validée |
| Fin timelapse | Au choix (toggle **Boucle**) : rejoue en boucle, ou **bascule auto en mode Live** (défaut) |
| MAJ timelapse | **Oui** : recharge périodique de la liste, rattrape le présent |
| Vitesse | **Presets ×1 / ×2 / ×4 / ×8**, défaut **×2** |
| Préférences | Vitesse + boucle **persistées** (`localStorage`), restaurées à chaque visite |
| Thème | **Auto** (clair/sombre selon le système) |
| Identité | Titre et logo configurables (`SITE_TITLE`, `logo.png`) |
| Horodatage affiché | Heure locale FR, source = nom de fichier |
| Navigation | Live ↔ Timelapse **bascule, même page**, une seule URL |

> Décisions d'implémentation (archi, endpoints, rétention, versions) :
> voir [TECHNIQUE.md](TECHNIQUE.md).

---

## 4. Spécifications fonctionnelles

### 4.1 Vue par défaut — Image courante

- À l'ouverture, l'image la plus récente s'affiche en grand, centrée.
- Horodatage de l'image affiché (ex: « 11/06/2026 20:24:04 »).
- Rafraîchissement automatique toutes les ~20-30 s (sans recharger la page).
- Bouton **« Rafraîchir »** pour forcer la mise à jour immédiate.
- Indicateur discret « dernière mise à jour il y a Xs ».
- Gestion d'erreur : si aucune image / image cassée → message propre,
  pas d'icône "image brisée".

### 4.2 Téléchargement

- Bouton **« Télécharger l'image »** :
  - force le téléchargement du fichier JPEG courant ;
  - nom de fichier horodaté, ex. `cam_20260611_202404.jpg`.
- URL stable de l'image (toujours la dernière) documentée sur la page
  (lien copiable) pour les applis tierces qui veulent l'image brute.

### 4.3 Mode Timelapse (« live accéléré »)

- Bascule **« Timelapse »** depuis la vue courante.
- Charge la liste de la dernière heure.
- Lecture automatique en accéléré (images jouées en séquence).
- **Contrôles :**
  - **Lecture / Pause**.
  - **Vitesse** : presets ×1 / ×2 / ×4 / ×8 (défaut ×2, choix mémorisé
    dans le navigateur via `localStorage`).
  - **Boucle** : toggle ; à la fin, rejoue depuis le début au lieu de
    revenir au Live (choix mémorisé également).
  - **Image suivante / précédente** (navigation manuelle pas-à-pas).
  - **Slider / timeline** : position dans l'heure, déplaçable.
  - **« Revenir à l'image courante »** : saute à la plus récente et
    repasse en vue courante.
- **Horodatage** de l'image affichée, mis à jour à chaque frame.
- À la fin de la séquence : **bascule automatiquement en mode Live**,
  sauf si la **boucle** est activée (rejeu depuis le début).
- Pendant la lecture, la liste se rafraîchit pour intégrer les images
  fraîches (le timelapse rattrape le présent).

### 4.4 Responsive / mobile

- Image s'adapte à la largeur de l'écran.
- Contrôles utilisables au doigt (boutons assez grands).
- Pas de scroll horizontal.

---

## 5. Découpage de livraison

- **Lot 1 — Socle**
  - Endpoint liste JSON (dernière heure).
  - Endpoint image stable (dernière image).
- **Lot 2 — Vue courante**
  - `index.php` : affichage image + horodatage + auto-refresh + bouton.
  - Bouton download + URL appli affichée.
- **Lot 3 — Timelapse**
  - Mode timelapse : lecture/pause, vitesse, pas-à-pas, slider,
    retour image courante, horodatage.
- **Lot 4 — Finitions**
  - CSS responsive, gestion d'erreurs, rétention/cleanup.
  - Bascule vers la nouvelle page.

Détail des composants et contrats : voir [TECHNIQUE.md](TECHNIQUE.md).

**État de livraison :** Lots 1-4 implémentés — `index.php`, `lib.php`,
`latest.php`, `images.php`.

---

## 6. Critères d'acceptation

- [ ] Ouvrir la page affiche la dernière image en < 2 s.
- [ ] L'image se rafraîchit seule et via le bouton.
- [ ] L'URL stable renvoie toujours l'image la plus récente.
- [ ] Le bouton télécharge un JPEG au nom horodaté.
- [ ] Le timelapse rejoue la dernière heure, vitesse réglable, pause OK.
- [ ] Navigation pas-à-pas et retour image courante fonctionnent.
- [ ] L'horodatage affiché correspond à l'image montrée.
- [ ] Page utilisable et lisible sur mobile.
- [ ] Aucune image conservée au-delà de la fenêtre de rétention.

---

## 7. Accès réservé et masque de confidentialité (2026-11-06)

### Contexte

Un adhérent a signalé que la webcam exposait les personnes entrant et
sortant de l'aéroclub, diffusées à tout Internet. La caméra est déplacée,
et deux mesures s'ajoutent :

1. **Masque de confidentialité** : des zones de l'image sont masquées
   (opaques ou floues) sur tout ce qui est diffusé.
2. **Accès réservé** : la page n'est plus publique. Elle se partage avec les
   adhérents par un lien à jeton.

### Décisions

| Sujet | Décision |
|---|---|
| Mode d'accès | Choix explicite et obligatoire en config (`public` / `token`). Le mode public reste possible si tous les participants consentent à la diffusion. |
| Jetons | Plusieurs, nommés, révocables un par un. Trois droits indépendants : historique, original, admin. |
| Sans jeton | 404 générique : rien ne révèle la webcam. |
| Lien | Le jeton de l'URL devient un cookie (1 an) puis disparaît de la barre d'adresse. Lien discret « Oublier ce lien » en pied de page pour les jetons à droit historique, original ou admin (`?oublier=1` pour tous). |
| Masque | Zones dessinées dans un éditeur visuel (droit admin), qui génère la config. Appliqué côté serveur. |
| Historique | Onglet « Historique » (droit dédié) : frise de disponibilité sur toute la rétention (densité d'images, trous), plage choisie en glissant sur la frise ou par champs début/fin, sur plusieurs jours si besoin, rejouée par le lecteur du timelapse. Plage longue échantillonnée. Profondeur = rétention, égale par défaut à la fenêtre pour ne pas trahir l'option. |
| Original | Jeton `unmasked` : vue masquée par défaut à chaque ouverture (choix non mémorisé), bascule vers l'original. *(Révisé le 2026-11-27 : l'original était affiché par défaut.)* |
| Mode discret (admin) | Un jeton `admin` ouvre la page comme un adhérent : vue masquée, ni onglet Historique, ni bascule, ni lien vers l'éditeur, ni URL stable (elle affiche le jeton). Un petit lien « Admin » dans le pied de page les révèle ; le refermer rend l'aspect adhérent. Rien n'est mémorisé ; le cookie (1 an) ne change pas. |
| Téléchargement | L'image affichée se télécharge dans tous les modes, masquée ou non selon les droits. |
| Sites tiers | Les sites publics du club retirent la webcam : un jeton embarqué dans une page publique serait publié. |
| Déplacement caméra | Purge manuelle de `snap/` et `cache/`, puis nouveau masque. |

### Critères d'acceptation

- [ ] Sans jeton (mode token) : 404 sur la page, le JSON, les images,
      `latest.jpg`, l'éditeur.
- [ ] Jeton adhérent : Live + Timelapse, images masquées, ni original ni
      historique (même en devinant une URL).
- [ ] Jeton historique : onglet Historique sur toute la rétention ; la frise
      montre les trous ; une plage sur plusieurs jours se rejoue d'un bout à
      l'autre.
- [ ] Jeton original : vue masquée à l'ouverture, bascule vers l'original.
- [ ] Jeton admin : page identique à celle d'un adhérent à l'ouverture ;
      le lien « Admin » du pied de page révèle ses contrôles.
- [ ] Jeton admin : éditeur de masque ; le bloc généré, collé en config,
      donne le rendu prévu.
- [ ] Un jeton retiré de la config cesse immédiatement de fonctionner, cookie
      compris.
- [ ] Une image impossible à masquer n'est jamais servie en original.

### RGPD (à porter par le club)

Même masquée, la webcam filme un lieu de passage ; l'original non masqué
reste une donnée personnelle. À prévoir côté club : information des
personnes (panneau), rétention courte, liste restreinte de jetons
`unmasked`, et décision écrite avant tout passage en mode public.

## 8. Pistes d'évolution (non planifiées)

### Réglages modifiables depuis l'interface

Étendre à d'autres réglages ce que l'éditeur fait pour le masque : une page
réservée au droit `admin` qui enregistre des valeurs dans un fichier de
`data/`, prioritaire sur `config.php`, sans redéploiement.

| Réglages | Depuis l'interface ? |
|---|---|
| Textes (`SITE_TITLE`, `SITE_HEADING`, `SITE_FOOTER`, descriptions), `WINDOW_SECONDS`, `MAX_IMAGES`, `REFRESH_MS`, `LIST_MS`, `BASE_FPS`, `WARN_STALE_S` | Oui, sans risque particulier |
| `RETENTION_SECONDS` | Avec prudence : la baisser efface des images au ménage suivant, sans retour. Borne basse et confirmation obligatoires ; un jeton `admin` volé pourrait sinon vider l'archive |
| `ACCESS_MODE`, `ACCESS_TOKENS`, `CORS_ALLOWED_ORIGINS`, `SITE_BASE_URL`, `CAM_PREFIX`, `SITE_TIMEZONE` | Non : clés d'accès, ou réglages dont une erreur casse l'app. Restent dans `config.php` |

Coût : les réglages sont des constantes lues directement à de nombreux
endroits. Il faudrait la même couche de surcharge que `MASK_ZONES` (valeur
effective = fichier de `data/` validé, sinon `config.php`, échec fermé sur
un fichier invalide), une page de réglages, ses contrôles (droit `admin`,
même origine, JSON) et ses tests.

Non retenu pour l'instant (2026-11-27) : ces valeurs se règlent à
l'installation et bougent rarement ; modifier `config.php` et le renvoyer
par FTP suffit. À reconsidérer si un réglage précis change souvent : une
page limitée à ce réglage-là.

## 9. Repères de visibilité et manche à air (2026-11-28)

### Besoin

L'image montre des points remarquables (manche à air, villages et clochers
au loin) qui renseignent un pilote sur le vent et la visibilité
horizontale, mais il faut les connaître pour s'en servir.

### Décisions

- **Repères sur l'image** : des points nommés avec leur distance depuis la
  caméra (« Clocher de … — 6 km »), affichés par défaut, masquables (bouton
  « Repères », touche R, choix mémorisé). Le repère le plus lointain qu'on
  distingue donne un ordre de grandeur de la visibilité.
- **Légende** sous l'image, triée du plus proche au plus lointain ; un clic
  fait clignoter le repère sur l'image.
- **Vignette « Manche à air »** : agrandissement de la zone encadrée, en
  incrustation sur l'image, découpé dans l'image déjà chargée.
- Visible en Live, Timelapse et Historique : on suit la brume se lever ou
  monter.
- **Configuration** par un éditeur réservé au droit `admin`
  (`reperes.php`), sans redéploiement. Les distances sont saisies par le
  club, mesurées sur une carte.
- **Pas d'estimation automatique** de la visibilité : elle serait peu fiable
  et donnerait une fausse assurance. La page le dit : « Aide à
  l'appréciation, pas une observation météo officielle ».
- Affichage seulement : aucun effet sur le masque de confidentialité.

### Critères d'acceptation

- Un adhérent voit les repères, la légende et la vignette sans réglage.
- Un repère placé dans une zone masquée est signalé dans l'éditeur.
- Sans repère enregistré, la page est inchangée.
