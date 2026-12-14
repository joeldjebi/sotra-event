API REST d'**ACCES TRANS** pour l'**app spectateur** (ACCES EVENT × SOTRA) : découvrir les événements, acheter, montrer et suivre son Pass. Toutes les règles métier vivent côté serveur : l'application affiche et envoie, le serveur contrôle. L'app pro (convoyeurs, techniciens) a sa propre documentation : **/docs/api-pro**.

## Conventions

| Sujet | Règle |
|---|---|
| Adresse | `https://<domaine>/api/v1` (recette et production : adresses communiquées par ACCES EVENT ; en local `http://localhost:8000/api/v1`). Un changement incompatible donnera `/api/v2`. |
| Format | JSON, champs en `snake_case`, dates ISO 8601 avec fuseau (`2026-11-15T18:00:00+00:00`), montants en **FCFA entiers**. |
| En-têtes | `Accept: application/json` sur **toutes** les requêtes (sinon les erreurs reviennent en HTML). `Content-Type: application/json`, sauf l'envoi de photos (`multipart/form-data`). |
| Langue | Messages d'erreur et champs `*_label` en français, prêts à afficher. |
| Enveloppe | Les données sont dans `data`. |
| Identifiants | Un Pass s'identifie par son **code** (`ET-2611-0315-COC`), une commande par sa **référence** (`CMD-57MR68NR`), le reste par un entier. |

## Connexion (login)

La documentation regroupe ces appels en trois sections : **Register / login par OTP (spectateur)**, **Connexion par mot de passe** et **Mon compte**. Le personnel (convoyeurs, techniciens) a sa propre documentation : **/docs/api-pro**.

**Spectateur : register / login par OTP** (parcours principal, sans mot de passe). Le code SMS (fournisseur MTarget) a 6 chiffres, il est valable 5 minutes, accepte 5 essais, et un nouveau code peut être demandé après **60 secondes** (`resend_in` dans la réponse) : afficher un compte à rebours sur « Renvoyer le code » et garder le bouton désactivé jusqu'à 0. Trop tôt : **429** `OTP_RESEND_TOO_SOON` avec `retry_after` (secondes restantes). Si l'opérateur SMS refuse l'envoi, l'API répond **503** `SMS_NOT_SENT` : proposer de réessayer tout de suite.

| Étape | Spectateur déjà inscrit | Nouveau spectateur |
|---|---|---|
| 1. Écran « Numéro » | `POST /auth/otp` | `POST /auth/otp` |
| 2. Écran « Code » | `POST /auth/verify` → `status: logged_in` + `token` : **connecté**, ouvrir l'accueil | `POST /auth/verify` → `status: registration_required` + `registration_token` : ouvrir « Mes informations » |
| 3. Écran « Mes informations » | — | `POST /auth/register/complete` → `status: logged_in` + `token` : **connecté automatiquement**, ouvrir l'accueil |

Après `POST /auth/verify`, tester seulement `data.status`. Le `registration_token` n'est **pas** un jeton de connexion : il prouve que le numéro a été vérifié, vaut 15 minutes et ne sert qu'une fois. Expiré ou déjà utilisé : **422** `REGISTRATION_EXPIRED`, recommencer à l'étape 1. Le jeton de connexion (`token`) est à conserver dans le stockage sécurisé du téléphone (Keychain, Keystore).

**Exemple : nouveau spectateur**

```http
POST /auth/otp
{"phone": "0707070707", "audience": "customer"}

→ 202
{"message": "Code envoyé par SMS au 07 07 07 07 07. Il est valable 5 minutes.", "code": "OTP_SENT", "data": {"phone": "07 07 07 07 07", "expires_in": 300, "resend_in": 60}}
```

```http
POST /auth/verify
{"phone": "0707070707", "audience": "customer", "code": "482913", "device_name": "Tecno Spark 10"}

→ 200
{"data": {"status": "registration_required", "registration_token": "q8Vn…(64 caractères)", "registration_expires_in": 900, "phone": "+2250707070707"}}
```

```http
POST /auth/register/complete
{"registration_token": "q8Vn…", "first_name": "Awa", "last_name": "Koné", "email": "awa.kone@exemple.ci", "device_name": "Tecno Spark 10"}

→ 200
{"data": {
  "status": "logged_in", "token": "253|Xy7…", "token_type": "Bearer", "abilities": ["customer"],
  "next_step": "home", "is_new_account": true, "profile_completed": true, "must_change_password": false,
  "user": {"type": "customer", "id": 143, "phone": "+2250707070707", "first_name": "Awa", "last_name": "Koné", "email": "awa.kone@exemple.ci", "locale": "fr", "profile_completed": true}
}}
```

**Exemple : spectateur déjà inscrit** : même `POST /auth/otp`, puis

```http
POST /auth/verify
{"phone": "0707070707", "audience": "customer", "code": "193847", "device_name": "Tecno Spark 10"}

→ 200
{"data": {"status": "logged_in", "token": "254|Ab3…", "token_type": "Bearer", "abilities": ["customer"], "next_step": "home", "is_new_account": false, "profile_completed": true, "must_change_password": false, "user": {"type": "customer", "id": 143, "first_name": "Awa", "…": "…"}}}
```

Un compte créé sans nom (sur le site web, par exemple) suit le parcours « nouveau spectateur » : `POST /auth/register/complete` complète ce compte. Plus tard, le spectateur modifie ses informations depuis le profil avec `PUT /me/profile`.

**Par mot de passe** : `POST /auth/login` avec `phone`, `audience: customer`, `password` et `device_name`. Numéro inconnu ou mot de passe faux : **401** `INVALID_CREDENTIALS`, même réponse dans les deux cas. Le spectateur choisit son mot de passe avec `POST /auth/otp` puis `POST /auth/register` (`phone`, `code`, `password`, `password_confirmation`, `device_name` ; **409** `ACCOUNT_EXISTS` si le numéro a déjà un mot de passe).

**Mot de passe oublié** : `POST /auth/otp` puis `POST /auth/password/reset` avec `phone`, `audience`, `code`, `password`, `password_confirmation` et `device_name`. Les autres appareils sont déconnectés, celui-ci est connecté.

Envoyer ensuite `Authorization: Bearer <jeton>` sur chaque requête protégée (bouton **Authorize** pour essayer ici).

**Changer son mot de passe** (profil, tous) : `POST /auth/password`, connecté. Les autres appareils sont déconnectés.

**Suppression du compte** (exigée par les stores) : bouton « Supprimer mon compte » dans le profil, qui appelle `DELETE /me` après confirmation ; page web équivalente à déclarer dans les stores : `/suppression-compte`. Politique de confidentialité : `/confidentialite`. Le jeton n'expire pas ; `POST /auth/logout` le révoque. Hors login, une réponse **401** (ou **403** sans `code` métier) signifie qu'il faut revenir à l'écran de connexion.

Le jeton du spectateur porte la **capacité** `customer` : il ne donne accès qu'aux appels de l'app spectateur.

Numéros acceptés : numéro ivoirien à 10 chiffres (`0707070707`, `07 07 07 07 07`) ou format international (`+2250707070707`, `+33 6 12 34 56 78`).

## Parcours d'achat (app spectateur)

1. `GET /categories` pour les onglets ou puces de catégories, puis `GET /events` : chaque événement contient **toutes** ses informations (catégorie, lieu avec coordonnées, organisateur, transporteur, points d'embarquement avec zone et heure de convocation, zones de dépose et de reprise, offres, prix par zone `offers[].prices`, places restantes `offers[].remaining`, liens des CGV `terms`). `GET /events/{event}` renvoie le même contenu pour un seul événement.

   Filtres facultatifs de `GET /events`, combinables :

   | Paramètre | Exemple | Effet |
   |---|---|---|
   | `q` | `ebimpé` | Nom de l'événement ou du lieu |
   | `category` | `concert` ou `3` | Slug ou identifiant d'une catégorie |
   | `date_from`, `date_to` | `2026-12-01` | Période (jour de l'événement, bornes incluses) |
   | `commune` | `YOP` | Un point d'embarquement dans cette commune |
   | `venue_id` | `1` | Lieu de l'événement |
   | `offer` | `premium` | Offre en vente (`standard`, `premium`, `gold`) |
   | `max_price` | `3000` | Prix « dès » maximal en FCFA |
   | `featured` | `1` | Seulement les événements mis en avant |

   Exemple : `GET /events?category=football&commune=ABO&date_from=2026-12-01`.
   **Listes de choix** de l'écran d'achat (valeur à envoyer, texte à afficher) :

   | Liste | Appel | Valeur envoyée | Texte |
   |---|---|---|---|
   | Événement | `GET /events` | `event_id` ← `id` | `name` |
   | Point d'embarquement | `GET /events/{event}/boarding-points` | `boarding_point_id` ← `id` | `label` |
   | Arrêt où monter (facultatif) | même appel, `stops` du point choisi | `boarding_stop_id` ← `id` | `name`, `passage_at` |
   | Offre | `GET /events/{event}/offers?boarding_point_id=…` | `offer` ← `offer` | `label`, `tagline` |
   | Type de Pass | même appel, `pass_types` de l'offre choisie (seulement `available: true`) | `pass_type` ← `pass_type` | `label`, `price` |
   | Moyen de paiement | `GET /payment-methods` | `method` ← `method` | `label` ; si `requires_msisdn`, demander le numéro qui paie |

2. `POST /orders/quote` à chaque changement de point, d'offre, de type ou de quantité : total frais de paiement compris (2 %).
3. Connexion si besoin, en gardant la sélection.
4. `POST /orders` avec `accept_terms: true` (case « J'accepte les CGV et la politique de confidentialité ») : les places sont **bloquées 15 minutes** (`expires_at`) ; afficher le compte à rebours.
5. `POST /orders/{order}/pay` : avec l'agrégateur **FineoPay** (un seul moyen, `fineopay`, de type `checkout`), `method` peut être omis et aucun numéro n'est demandé. Ouvrir `instructions.redirect_url` dans une vue web : c'est la page de paiement sécurisée FineoPay, où le spectateur choisit Orange Money, MTN MoMo, Moov Money, Wave ou la carte. Ne rien conclure de la fermeture de cette page.
6. À la fin du paiement, FineoPay renvoie la vue web sur `https://<domaine>/paiement/retour/PAY-…` : la fermer, puis `GET /orders/{order}/payment-status` toutes les 3 secondes tant que `state` vaut `pending` (statut vérifié aussitôt chez FineoPay), jusqu'à `paid` (écran de succès, « Mes Pass »), `failed` (écran d'échec, proposer de réessayer) ou `expired` (recommencer).
7. `GET /me/passes` : enregistrer chaque Pass (avec `qr`) sur le téléphone pour afficher le QR **sans réseau**.

**Mes Pass : à venir et historique.** Deux onglets :

| Onglet | Appel | Contenu |
|---|---|---|
| À venir | `GET /me/passes` (ou `?status=upcoming`) | Pass encore utilisables, avec QR : les miens et ceux partagés avec moi |
| Historique | `GET /me/passes?status=history` | **Tous les Pass que j'ai achetés** (gardés, offerts ou transférés), chacun avec son statut, plus les Pass **utilisés**, **annulés**, **remboursés** ou d'un **événement terminé**, les plus récents d'abord |

Chaque Pass contient `history` : `reason` (`used`, `transferred`, `gifted` acheté pour quelqu'un, `cancelled`, `refunded`, `event_ended`, ou `null` s'il est encore valide), `reason_label` (prêt à afficher), `outbound_scanned_at` et `return_scanned_at` (heures de montée), et pour un Pass que j'ai transféré `transferred_to` (`name`, `phone`) et `transferred_at`. Dans l'historique, afficher sur chaque Pass son statut : `reason_label` s'il est renseigné (« Transféré », « Offert », « Utilisé »…), sinon `status_label` (« Valide »). Un Pass transféré ou offert n'a plus de QR chez moi.

Exemple : un spectateur achète 2 Pass et en transfère 1. Son historique contient **les 2** : le premier `ownership: owner`, `history.reason: null`, « Valide », avec QR ; le second `ownership: gifted`, `history.reason: transferred`, « Transféré à {nom} », sans QR. Dans « À venir », seul le premier apparaît.

**Affichage en accordéon : `group=event`.** Ajouter `group=event` à n'importe quelle vue (`GET /me/passes?group=event`, `?status=history&group=event`…) pour recevoir les mêmes Pass **regroupés par événement**, quelles que soient la commande et la date d'achat, puis **par offre et type de trajet**. Sans `group`, la réponse reste une liste plate (inchangée).

```json
{"data": [
  {"event": {"id": 7, "name": "Concert de Fally Ipupa", "starts_at": "2026-12-20T20:00:00+00:00", "venue": "Stade FHB"},
   "passes_count": 3,
   "groups": [
     {"offer": "standard", "offer_label": "Standard", "pass_type": "aller_retour", "pass_type_label": "Aller-retour",
      "label": "Standard · Aller-retour", "passes_count": 2, "passes": [{"code": "ET-2612-0008-ABO", "…": "…"}, {"code": "ET-2612-0009-ABO", "…": "…"}]},
     {"offer": "premium", "offer_label": "Premium", "pass_type": "aller_retour", "pass_type_label": "Aller-retour",
      "label": "Premium · Aller-retour", "passes_count": 1, "passes": [{"code": "ET-2612-0010-ABO", "…": "…"}]}
   ]},
  {"event": {"id": 12, "name": "Assini Beach Party", "…": "…"}, "passes_count": 1, "groups": ["…"]}
]}
```

- Niveau 1 (accordéon) : `event.name`, date, `passes_count` (« 3 Pass »). Ouvrir le premier par défaut.
- Niveau 2 : `label` et `passes_count` (« Standard · Aller-retour · 2 »).
- Niveau 3 : chaque Pass **complet** (mêmes champs que sans `group` : QR, `ownership`, `history`, `gift`…), avec son point de montée (`outbound.commune`) et son statut, selon les mêmes règles.
- Ordre : événements le plus proche d'abord pour « À venir », le plus récent d'abord pour l'historique ; groupes Standard, Premium, Gold puis aller-retour, aller simple, retour simple.

Ne jamais considérer un paiement comme réussi à partir du retour de l'écran de paiement : seul `GET /orders/{order}/payment-status` fait foi (statut relu chez l'agrégateur par le serveur). En local et en recette sans agrégateur (pilote simulé), `instructions.simulator_url` ouvre une page pour accepter ou refuser le paiement ; avec FineoPay, ce champ vaut `null`.

**Après l'achat** : partager le Pass (voir « Partager un Pass »), offrir le Pass (`POST /passes/{pass}/transfer` ; l'ancien QR devient invalide, le retirer du téléphone), suivre son bus (`GET /passes/{pass}/trip`, toutes les 15 à 30 s), annuler (`POST /passes/{pass}/cancel`, selon `cancellation`), donner son avis (`review.available`), faire une réclamation (`POST /passes/{pass}/complaints`, suivi dans `GET /me/complaints`).

**Annulation** : jusqu'à 24 h avant le départ aller, Pass non scanné, 8 % du total retenus (3 060 FCFA payés → 2 815 remboursés). Événement reporté : remboursement intégral, sans frais. Afficher les montants de `cancellation` et demander confirmation ; le bouton n'apparaît que si `cancellation.allowed`.

## Processus de paiement (FineoPay)

Tout le paiement, étape par étape (appels, payloads, variables, réponses, statuts et règles), est dans la rubrique **« Processus de paiement »** du menu : ouvrir « Étape 1 · Créer la commande », puis les étapes suivantes.

## Pass offert (acheté pour quelqu'un ou transféré)

Quand un spectateur achète un Pass pour quelqu'un (`beneficiary_phone` dans `POST /orders`) ou l'offre (`POST /passes/{pass}/transfer`) :

- **Le bénéficiaire** en devient le détenteur (`ownership: owner`) avec le QR. `gift.received` vaut `true` et `gift.offered_by` (`name`, `phone`) indique qui le lui a offert : dans la liste des Pass, afficher un badge bien visible « Cadeau de {nom} » (icône cadeau), et « Offert par {nom} · {numéro} » sur le Pass. Il est prévenu par SMS et WhatsApp, même sans compte, et retrouve le Pass en se connectant avec son numéro.
- **La personne qui l'a offert** le garde dans `GET /me/passes` avec `ownership: gifted` : `gift.offered_to` indique à qui. Elle le voit **sans QR** (`qr_token`, `public_url` et `wallet` à `null`) et sans action (pas de partage, d'offre, d'annulation, d'avis ni de réclamation) : elle ne peut plus le faire scanner. Afficher « Offert à {nom} ».

## Partager un Pass

Le détenteur d'un Pass peut le **partager** avec une autre personne, par son numéro : il **le garde** dans ses Pass, et la personne le voit aussi dans les siens, avec **le même QR** (un seul passage par trajet : le premier scan vaut pour l'aller, puis pour le retour). C'est différent d'**offrir** (`POST /passes/{pass}/transfer`), où le Pass change de détenteur et l'ancien QR devient invalide.

| Action | Appel | Qui |
|---|---|---|
| Partager (ou changer de personne) | `POST /passes/{pass}/share` avec `{"phone": "0555555555"}` | Détenteur, Pass encore utilisable (`sharing.shareable: true`) |
| Arrêter le partage | `DELETE /passes/{pass}/share` | Détenteur |

- **Une personne à la fois** : un nouveau numéro remplace le précédent.
- **Même sans compte**, la personne est prévenue par SMS et WhatsApp (lien de son Pass, invitation à installer l'application). Quand elle se connecte ensuite avec **ce numéro** (`POST /auth/otp` puis `POST /auth/verify`, ou inscription), le Pass est déjà dans `GET /me/passes`.
- Dans `GET /me/passes` et `GET /passes/{pass}`, chaque Pass indique :
  - `ownership` : `owner` (mon Pass), `shared_with_me` (partagé avec moi) ou `gifted` (offert ou transféré par moi, sans QR) ;
  - `sharing` : `shareable`, `shared`, `shared_with` (pour le détenteur : `name`, `phone`), `shared_by` (pour la personne : `name`, `phone`), `shared_at`.
- Pour un Pass `shared_with_me` : afficher « Partagé par {nom} », le QR, le trajet, le wallet, l'avis et la réclamation ; **masquer** Partager, Offrir et Annuler (`transferable: false`, `cancellation.allowed: false`). Ces actions répondent **403** `PASS_NOT_OWNED`.
- Offrir ou annuler le Pass met fin au partage.

## Afficher un Pass selon la situation

Un même Pass n'apparaît pas de la même façon pour chacun : la réponse dépend de **qui la demande**. Se fier à `ownership`, `gift`, `sharing` et `history` (jamais à la seule présence de champs) :

| Situation | Qui regarde | `ownership` | QR (`qr`, `qr_token`) | Onglet (`GET /me/passes`) | Champs utiles | À afficher |
|---|---|---|---|---|---|---|
| Acheté pour soi | l'acheteur | `owner` | oui | À venir | `transferable: true`, `sharing.shareable: true`, `cancellation.allowed` | Le Pass complet : QR tournant, trajet, wallet ; boutons **Offrir**, **Partager**, **Annuler** |
| Transféré (après l'achat) | celui qui l'a donné | `gifted` | **non** (`null`) | **Historique** | `history.reason: transferred`, `history.transferred_to` (`name`, `phone`), `history.transferred_at`, `gift.offered_to` | Carte grisée « Transféré à {nom} · {numéro} le {date} », **sans QR ni bouton** |
| Transféré (après l'achat) | celui qui l'a reçu | `owner` | oui | À venir | `gift.received: true`, **`gift.via: transfer`**, `gift.received_at`, `gift.offered_by` (`name`, `phone`) | Le Pass complet avec un badge **« Transféré par {nom} »** (date `received_at`) ; il peut à son tour l'offrir, le partager ou l'annuler |
| Offert à l'achat (`beneficiary_phone`) | l'acheteur | `gifted` | **non** | **Historique** | `history.reason: gifted`, `gift.offered_to` | Carte grisée « Offert à {nom} · {numéro} », **sans QR ni bouton** |
| Offert à l'achat | le bénéficiaire | `owner` | oui | À venir | `gift.received: true`, **`gift.via: purchase`**, `gift.received_at`, `gift.offered_by` | Badge **« Offert par {nom} »** |
| Partagé (même QR) | le détenteur | `owner` | oui | À venir | `sharing.shared: true`, `sharing.shared_with` | Le Pass complet + « Partagé avec {nom} » et bouton **Arrêter le partage** (`DELETE /passes/{pass}/share`) |
| Partagé (même QR) | la personne avec qui on partage | `shared_with_me` | oui | À venir | `sharing.shared_by` | Le QR, le trajet, l'avis, la réclamation + « Partagé par {nom} » ; **masquer** Offrir, Partager, Annuler |

- **Réponse de `POST /passes/{pass}/transfer`** : le Pass **vu par celui qui vient de le donner** (`ownership: gifted`, `history.reason: transferred`, sans QR). Afficher « Pass offert à {nom} », effacer le QR et le `qr_token` gardés sur le téléphone, et faire passer le Pass dans l'historique. Le nouveau détenteur reçoit un **nouveau QR** : l'ancien est refusé au bus (rouge, `qr_perime`).
- `cancellation.message` explique toujours pourquoi l'annulation est possible ou non : l'afficher sous le bouton (ou à la place).
- Les QR et liens publics (`qr`, `qr_token`, `public_url`, `wallet`) valent `null` dès que la personne ne peut pas faire scanner le Pass : ne jamais réafficher un QR gardé en cache pour un Pass `gifted`.

## QR tournant (anti-capture d'écran)

Le QR du Pass **change toutes les 30 secondes** : une capture d'écran transmise à quelqu'un d'autre est refusée au scan. L'app le calcule elle-même, **même sans réseau**, à partir du champ `qr` de chaque Pass (`GET /me/passes`, `GET /passes/{pass}`), à enregistrer sur le téléphone avec le Pass :

| Champ | Exemple | Rôle |
|---|---|---|
| `qr.format` | `{token}.{timestamp}.{totp}` | Contenu du QR à afficher |
| `qr.token` | `ET1.eyJw….MEUC…` | Partie fixe, signée |
| `qr.totp_secret_hex` | `3f7a…` (40 caractères) | Secret TOTP du Pass, en hexadécimal (stockage sécurisé : Keychain, Keystore) |
| `qr.algorithm`, `qr.digits`, `qr.period` | `SHA1`, `8`, `30` | Paramètres TOTP (RFC 6238) |
| `qr.server_time` | `1795622400` | Heure du serveur (secondes) : mesurer l'écart avec l'horloge du téléphone et le corriger |

Calcul, chaque seconde : `t` = heure du téléphone corrigée (secondes unix) ; `totp` = TOTP RFC 6238 (HMAC-SHA1, 8 chiffres, période 30 s) de `totp_secret_hex` à `t` ; QR = `{token}.{t}.{totp}`. Toute librairie TOTP standard convient (même calcul que Google Authenticator). Afficher un petit compte à rebours ou une animation pour montrer que le QR est « vivant ».

- Ne plus afficher `qr_token` seul : ce QR fixe est refusé au scan (`qr_expire`).
- Luminosité de l'écran au maximum quand le QR est affiché.
- Quand le Pass est offert (`POST /passes/{pass}/transfer`), le secret change : recharger le Pass.
- **Google Wallet** affiche aussi le QR tournant. **Apple Wallet** ne sait afficher qu'un QR fixe : il est accepté, mais le convoyeur vérifie alors la pièce d'identité.
- Le convoyeur peut toujours saisir le code `ET-AAMM-NNNN-COM` à la main (vérification de la pièce).

## Ajouter le Pass au wallet (Apple Wallet, Google Wallet)

Chaque Pass de `GET /me/passes` et `GET /passes/{pass}` contient `wallet.apple_url` et `wallet.google_url`. Afficher le bouton officiel « Ajouter à Apple Wallet » sur iOS et « Ajouter à Google Wallet » sur Android, seulement quand le lien correspondant n'est pas `null`.

| Plateforme | Action |
|---|---|
| iOS | Télécharger `wallet.apple_url` (fichier `.pkpass`, `Content-Type: application/vnd.apple.pkpass`) puis le présenter avec `PKAddPassesViewController`, ou ouvrir le lien dans Safari / `SFSafariViewController`, qui propose l'ajout. |
| Android | Ouvrir `wallet.google_url` (navigateur ou intent) : Google Wallet propose d'enregistrer le Pass. |

Dans **Google Wallet**, le QR tourne comme dans l'application. **Apple Wallet** n'affiche qu'un QR fixe : il est accepté au scan, mais le convoyeur vérifie la pièce d'identité. Après un transfert (`POST /passes/{pass}/transfer`), l'ancien Pass du wallet n'est plus accepté et l'ancien lien répond **410** : le nouveau détenteur ajoute le sien. Un lien `apple_url` modifié répond **403**. Le pass Apple affiche aussi l'événement, le point d'embarquement et les heures de départ, et apparaît sur l'écran verrouillé près du point d'embarquement à l'heure du départ.

## Notifications push (Firebase)

Les notifications passent par **Firebase Cloud Messaging** (Android et iOS, projet Firebase fourni à ACCES TRANS).

1. Après chaque connexion, et à chaque nouveau jeton FCM : `POST /me/devices` avec `{"token": "<jeton FCM>", "platform": "android" | "ios"}` (**201** la première fois, **200** ensuite).
2. `POST /auth/logout` retire le téléphone : plus aucune notification. Pour seulement couper les notifications : `DELETE /me/devices` avec `{"token": "…"}`.
3. Chaque notification a un titre et un texte affichés par le système, et des **données** (toutes en texte, exigence de FCM ; une liste arrive en JSON, ex. `codes: "[\"ET-2612-0001-YOP\"]"`). Ouvrir l'écran selon `data.type` :

| `type` | Quand | Écran à ouvrir |
|---|---|---|
| `trip_step` | Étapes du bus (`step`, `codes`, `eta`, `stop_id`) | Le Pass ou « Mon trajet » |
| `pass_ready` | Pass émis après paiement (`codes`) | Mes Pass |
| `pass_shared` | Un Pass est partagé avec moi (`codes`) | Le Pass |
| `bus_change`, `delay`, `reminder` | Changement de bus, retard, rappel la veille ou 2 h avant (`code`) | Le Pass |
| `event_disruption`, `event_message` | Annulation, report, message de l'organisateur (`event_id`) | L'événement |
| `refund` | Remboursement effectué (`code`) | Le Pass |

Demander l'autorisation des notifications (iOS, Android 13 et plus) avant d'enregistrer le jeton.

## Suivre son bus et alertes de trajet

Le convoyeur signale chaque étape de sa mission (départ du dépôt, bus au point, départ, arrivée) ; le serveur prévient les passagers concernés par **notification** (SMS en plus pour « bus au point », « bus parti sans vous » et « bus bientôt à votre arrêt »), avec l'heure d'arrivée estimée.

**Ciblage, côté serveur** : seuls les Pass de ce bus (ou, s'ils n'ont pas encore de bus, ceux du même point et de la même offre), dont le trajet de ce sens a été acheté et qui ne sont ni annulés ni remboursés. Une seule notification par personne et par étape, même avec plusieurs Pass. Sont prévenus : le détenteur, la personne avec qui il partage le Pass et l'acheteur d'un Pass offert (notification seule, sans SMS).

**App spectateur** : la notification porte dans ses données `type: "trip_step"`, `step` (`depart_depot`, `au_point`, `depart`, `arrivee`, `manque`, `arret_proche`), `direction` (`aller`, `retour`), `mission_id`, `codes` (les Pass concernés, pour ouvrir le bon Pass) et `eta` (heure estimée ISO 8601 ou `null`). `GET /passes/{pass}/trip` affiche ces étapes (« Votre bus a quitté le dépôt », « Bus à … · embarquement », « Départ du bus », « Arrivée… », puis au retour « Bus retour en route… », « Votre bus retour vous attend… ») et suit le bus en direct dès l'étape 0, y compris le bus retour avant d'y être monté.

## Points d'arrêt (PA)

Un point d'embarquement peut avoir des **arrêts facultatifs** saisis par ACCES TRANS : le bus s'y arrête en route vers le lieu de l'événement. Le spectateur peut y monter **au même prix** que le point, avec le **même QR** (le scan est vert : l'arrêt fait partie du trajet du point). Au retour, le bus y repasse dans l'ordre inverse (dépose possible).

- **Avant l'achat** : `stops` dans chaque point de `GET /events`, `GET /events/{event}` et `GET /events/{event}/boarding-points` : `id`, `name`, `latitude`, `longitude`, `minutes_after_departure`, `passage_at` (passage prévu à l'aller), `return_passage_at` (au retour). Liste vide : pas d'arrêt, rien à afficher. Afficher le trajet point → arrêts → lieu, sur la carte et en liste.
- **À l'achat** (facultatif) : `boarding_stop_id` dans `POST /orders` (« Où montez-vous ? »). Sans lui, le spectateur monte au point. Erreur **422** `STOP_NOT_FOUND` si l'arrêt n'est pas sur le trajet du point.
- **Après l'achat** : chaque Pass contient `boarding_stop` (arrêt choisi, ou `null` : au point), `stops` (arrêts au choix) et `can_choose_stop`. Changer d'arrêt : `PUT /passes/{pass}/stop` avec `{"boarding_stop_id": 12}` ou `{"boarding_stop_id": null}` (retour au point), par le détenteur ou la personne avec qui il partage le Pass, jusqu'au départ du bus aller. Erreurs **409** `STOP_NOT_EDITABLE`, **422** `STOP_NOT_FOUND`.
- **Alertes** pour un passager qui monte à un arrêt : au départ du dépôt, l'heure de passage estimée à son arrêt ; au départ du point, « passage à votre arrêt vers … » (pas de « bus parti sans vous ») ; puis, détecté par le GPS à environ 1,5 km, **« votre bus arrive à votre arrêt »** (`step: arret_proche`, notification + SMS, `stop_id` dans les données). Il ne reçoit pas « bus au point d'embarquement ».
- **Mon trajet** (`GET /passes/{pass}/trip`) ajoute l'étape « Passage à votre arrêt · … » (et « Passage à … · dépose possible » au retour).

## Erreurs

Une erreur a toujours un `message` lisible, à afficher tel quel.

- **Erreur métier** : `message` + `code` stable. Testez le `code`, jamais le texte.
- **Champ invalide (422)** : `message` + `errors` (pour chaque champ, la liste des messages à placer sous le champ).
- **401** non connecté · **403** pas le droit · **404** introuvable ou appartenant à un autre compte · **429** trop de requêtes (attendre l'en-tête `Retry-After`) · **5xx** réessayer plus tard.

| Code | HTTP | Signification et conduite à tenir |
|---|---|---|
| `ACCOUNT_DISABLED` | 403 | Compte suspendu par ACCES TRANS (connexion et appels refusés) : effacer le jeton, afficher le message et proposer de contacter le service client. Les Pass déjà enregistrés sur le téléphone restent valides au bus. |
| `INVALID_JSON` | 400 | Corps de la requête mal formé (virgule, guillemet ou accolade) : corriger le JSON envoyé. |
| `OTP_RESEND_TOO_SOON` | 429 | Un code vient d'être envoyé il y a moins de 60 s : attendre `retry_after` secondes (aussi dans l'en-tête `Retry-After`) avant d'en redemander un. |
| `OTP_NOT_FOUND` | 422 | Aucun code en cours pour ce numéro (jamais demandé ou déjà utilisé) : en redemander un. |
| `OTP_INVALID` | 422 | Code incorrect : `remaining_attempts` donne les essais restants (0 : en redemander un). |
| `OTP_EXPIRED` | 422 | Code expiré (valable 5 minutes) : en redemander un. |
| `OTP_TOO_MANY_ATTEMPTS` | 429 | 5 essais ratés : en redemander un. |
| `SMS_NOT_SENT` | 503 | L'opérateur SMS a refusé le message : réessayer. |
| `INVALID_CREDENTIALS` | 401 | Login : numéro ou mot de passe incorrect. Proposer « Mot de passe oublié ». |
| `ACCOUNT_EXISTS` | 409 | Inscription : ce numéro a déjà un mot de passe. Proposer la connexion ou « Mot de passe oublié ». |
| `INVALID_CURRENT_PASSWORD` | 422 | Changement : le mot de passe actuel est faux. |
| `REGISTRATION_EXPIRED` | 422 | Inscription : jeton d'inscription expiré (15 min) ou déjà utilisé. Recommencer à `POST /auth/otp`. |
| `EVENT_NOT_ON_SALE` | 422 | L'événement n'est plus en vente. |
| `CHANNEL_CLOSED` | 422 | Vente par l'application fermée pour cet événement. |
| `BOARDING_POINT_NOT_FOUND` | 404 | Point d'embarquement inconnu pour cet événement. |
| `DEPARTURE_CANCELLED` | 409 | Départ annulé : proposer un autre point. |
| `OFFER_UNAVAILABLE` | 422 | Offre non proposée pour cet événement. |
| `PRICE_UNAVAILABLE` | 422 | Ce type de Pass n'est pas vendu depuis ce point. |
| `QUANTITY_OUT_OF_RANGE` | 422 | De 1 à 10 Pass par commande. |
| `CAPACITY_REACHED` | 409 | Plus assez de places dans cette offre : afficher « complet ». |
| `ORDER_NOT_PAYABLE` | 422 | Commande expirée ou déjà payée : recommencer la réservation. |
| `INVALID_MSISDN` | 422 | Numéro Mobile Money invalide. |
| `EVENT_NOT_FOUND` | 404 | Événement inexistant, pas en vente ou pas ouvert à l'application : reprendre son `id` dans `GET /events`. |
| `ORDER_NOT_FOUND` | 404 | Référence de commande inconnue (ou commande d'un autre compte). |
| `PASS_NOT_FOUND` | 404 | Code de Pass inconnu (ou Pass d'un autre compte). |
| `NOT_FOUND` | 404 | Adresse inconnue, ou élément qui n'appartient pas à ce compte. |
| `PAYMENT_METHOD_UNAVAILABLE` | 422 | Moyen de paiement non proposé : reprendre la liste `GET /payment-methods`. |
| `PAYMENT_PROVIDER_UNAVAILABLE` | 502 | L'agrégateur de paiement ne répond pas : proposer de réessayer. |
| `PASS_NOT_OWNED` | 403 | Ce Pass n'appartient pas au spectateur connecté (ou action réservée au détenteur d'un Pass partagé). |
| `PASS_NOT_SHAREABLE` | 422 | Pass plus utilisable (annulé, terminé…) : il ne peut plus être partagé. |
| `PASS_NOT_TRANSFERABLE` | 422 | Pass déjà utilisé à l'aller, annulé ou terminé. |
| `PASS_SAME_HOLDER` | 422 | Le numéro est déjà celui du détenteur. |
| `PASS_NOT_CANCELLABLE` | 409 | Annulation impossible ; le message dit pourquoi (scanné, moins de 24 h, déjà annulé). |
| `PAYMENT_NOT_FOUND` | 409 | Paiement d'origine introuvable : contacter le support. |
| `REVIEW_NOT_AVAILABLE` | 422 | Avis possible seulement après un trajet scanné. |
| `REVIEW_ALREADY_SENT` | 409 | Un avis existe déjà pour ce Pass. |
| `COMPLAINT_NOT_ALLOWED` | 422 | Ce Pass ne permet pas de réclamation. |
| `COMPLAINT_LIMIT` | 429 | Déjà 3 réclamations en cours pour ce Pass. |
| `ACCOUNT_HAS_UPCOMING_PASSES` | 409 | Suppression de compte impossible : un Pass est à venir. Le message dit quoi faire. |

## Limites de requêtes

Au-delà, réponse **429** avec l'en-tête `Retry-After` (secondes). Limite générale : **300 appels par minute par compte**, 3 000 par adresse IP sans connexion (les opérateurs mobiles font sortir beaucoup d'abonnés par la même adresse). Les lectures du catalogue sont servies depuis un cache de quelques secondes : les places restantes peuvent avoir quelques secondes de retard, la commande revérifie toujours. Les limites propres à certaines routes sont indiquées dans leur réponse 429.

## Changements

| Date | Changement |
|---|---|
| 30/11/2026 | Catégories d'événements : `GET /categories` et champ `category` des événements. `GET /events` renvoie toutes les informations de chaque événement et accepte des filtres facultatifs (`category`, `date_from`, `date_to`, `commune`, `venue_id`, `offer`, `max_price`, `featured`). |
| 30/11/2026 | Les offres gardent leurs codes (`standard`, `premium`, `gold`), mais leur `label`, leur `tagline` et leur ordre dans `offers` sont réglés par ACCES TRANS : affichez-les tels que l'API les renvoie, sans les coder en dur. |
| 30/11/2026 | `offers[].remaining` à `null` : la capacité de l'offre n'est pas encore fixée et l'offre se vend **sans limite de places** (auparavant, elle n'était pas vendable). Affichez l'offre normalement, sans compteur de places. |
| 30/11/2026 | Listes de choix de l'écran d'achat : `GET /events/{event}/boarding-points`, `GET /events/{event}/offers` (types de Pass avec prix de la zone du point choisi) et `GET /payment-methods`. |
| 30/11/2026 | Paiement par **FineoPay** : `GET /payment-methods` renvoie un seul moyen, `fineopay` (`type: checkout`) ; `POST /orders/{order}/pay` sans `method` ni `msisdn` renvoie `instructions.redirect_url`, la page de paiement à ouvrir ; puis suivre `GET /orders/{order}`. Nouveaux codes `PAYMENT_METHOD_UNAVAILABLE` et `PAYMENT_PROVIDER_UNAVAILABLE` (502). |
| 30/11/2026 | Nouvelle rubrique **« Processus de paiement (FineoPay) »** : les 6 étapes du paiement, payloads, variables, réponses, statuts et règles. |
| 01/12/2026 | Paiement FineoPay : la confirmation peut prendre **jusqu'à environ 7 minutes** (vérification automatique toutes les 5 minutes). Suivre `GET /orders/{order}` toutes les 5 s pendant 2 min puis toutes les 30 s jusqu'à 10 min ; ne proposer un nouveau paiement qu'après `echouee`. |
| 02/12/2026 | **Retour de paiement et statut immédiat** : FineoPay renvoie la vue web sur `https://<domaine>/paiement/retour/PAY-…` à la fin du paiement (la fermer, ne pas croire son `status`). Nouvel appel `GET /orders/{order}/payment-status` : statut vérifié aussitôt chez FineoPay, `state` = `pending`, `paid`, `failed` ou `expired`, à appeler toutes les 3 s. Voir « Processus de paiement », étapes 3 et 4 ; le menu suit désormais l’ordre d’implémentation (étapes 1 à 4, puis annexes). |
| 02/12/2026 | **Plusieurs Pass différents dans une commande** : `POST /orders` et `POST /orders/quote` acceptent `items` (une ligne par point de montée, offre et type de Pass, 10 Pass au total), payés en une fois. Tout ou rien sur la capacité. Les réponses de commande et de devis contiennent `items` ; `offer`, `pass_type`, `unit_price` à la racine désignent la première ligne, `quantity` le total. L'ancien format à une ligne reste accepté. Voir « Processus de paiement », étape 1. |
| 02/12/2026 | **Erreurs 404 en français** avec un `code` : `EVENT_NOT_FOUND`, `ORDER_NOT_FOUND`, `PASS_NOT_FOUND`, `NOT_FOUND` (plus de message technique « No query results for model »). |
| 02/12/2026 | **Compte suspendu** : un spectateur suspendu par la console reçoit **403** `ACCOUNT_DISABLED` à la connexion et sur chaque appel ; ses sessions sont fermées. |
| 02/12/2026 | Nouvelle rubrique **« Afficher un Pass selon la situation »** (acheté, transféré, reçu, offert, partagé) ; `cancellation.message` corrigé pour un Pass offert ou transféré. |
| 02/12/2026 | **Offrir, partager, annuler un Pass que je ne détiens pas** (offert, transféré ou partagé avec moi, toujours visible dans ma liste) : **403** `PASS_NOT_OWNED` partout (avant : 404 pour l'offre et l'annulation). |
| 02/12/2026 | `gift.via` (`transfer` ou `purchase`) et `gift.received_at` : distinguer un Pass **transféré** d'un Pass **acheté pour moi**, et savoir quand je l'ai reçu. |
| 02/12/2026 | `GET /me/passes?status=purchased` : **tous les Pass que j'ai achetés**, même offerts ou transférés depuis (ceux que je ne détiens plus : `ownership: gifted`, sans QR) ; `status=all` : toute ma liste (à venir et historique). |
| 02/12/2026 | **Historique** : les Pass **achetés pour quelqu'un d'autre** y sont aussi (comme les Pass transférés), avec `history.reason: gifted` (« Offert ») ; ils ne sont plus dans « À venir » de l'acheteur. |
| 02/12/2026 | **Historique = tous mes achats** : `GET /me/passes?status=history` contient **tous les Pass que j'ai achetés** (gardés, offerts, transférés), chacun avec son statut, plus les Pass terminés. Exemple : 2 Pass achetés dont 1 transféré → 2 Pass dans l'historique, l'un `ownership: owner` (`history.reason: null`, « Valide », avec QR), l'autre `ownership: gifted` (`history.reason: transferred`, sans QR). « À venir » ne change pas. |
| 03/12/2026 | `GET /me/passes?group=event` : Pass regroupés **par événement** (quelle que soit la commande), puis par offre et type de trajet, pour un affichage en accordéon ; sans `group`, réponse inchangée. |
| 01/12/2026 | **Wallet** : champ `wallet` (`apple_url`, `google_url`) dans chaque Pass, pour ajouter le Pass à Apple Wallet ou Google Wallet (même QR que l'application). |
| 01/12/2026 | **Partager un Pass** : `POST /passes/{pass}/share` et `DELETE /passes/{pass}/share` ; champs `ownership` et `sharing` dans chaque Pass ; `GET /me/passes` inclut les Pass partagés avec moi. Nouveaux codes `PASS_NOT_SHAREABLE` et `PASS_NOT_OWNED`. |
| 01/12/2026 | Renvoi du code SMS : `OTP_RESEND_TOO_SOON` (429) renvoie désormais `retry_after` (secondes restantes) et l'en-tête `Retry-After` ; afficher un compte à rebours sur « Renvoyer le code ». |
| 01/12/2026 | **Pass offert** : l'acheteur (ou l'ancien détenteur après un transfert) garde le Pass dans `GET /me/passes` avec `ownership: gifted`, sans QR ni action ; champ `gift` (`offered_by`, `offered_to`) dans chaque Pass. |
| 01/12/2026 | **Points d'arrêt** : `stops` dans les points d'embarquement (événements, `GET /events/{event}/boarding-points`) et dans les missions (`waiting`) ; `boarding_stop_id` facultatif dans `POST /orders` ; champs `boarding_stop`, `stops`, `can_choose_stop` des Pass et `PUT /passes/{pass}/stop` ; nouvelle alerte `trip_step` `arret_proche` (GPS) ; codes `STOP_NOT_FOUND` et `STOP_NOT_EDITABLE`. Voir « Points d'arrêt (PA) ». |
| 01/12/2026 | **QR tournant** : afficher le QR calculé à partir du champ `qr` de chaque Pass (`{token}.{timestamp}.{totp}`, TOTP RFC 6238 recalculé toutes les 30 s, même sans réseau) au lieu de `qr_token` seul. Un QR fixe (capture d'écran) est refusé au scan. Voir « QR tournant ». |
| 01/12/2026 | **Pic de commandes** : lectures du catalogue servies depuis un cache de quelques secondes ; limite sans connexion portée à 3 000 appels par minute et par adresse IP. |
| 01/12/2026 | **Notifications push réelles (Firebase)** : enregistrer le téléphone avec `POST /me/devices` (`token` FCM, `platform`) après chaque connexion ; `DELETE /me/devices` pour couper ; champ `type` dans les données de chaque notification. Voir « Notifications push ». |
| 02/12/2026 | **Historique des Pass** : `GET /me/passes?status=history` (Pass utilisés, transférés, annulés, remboursés ou d'un événement terminé) et champ `history` dans chaque Pass (`reason`, `reason_label`, heures de scan, `transferred_to`, `transferred_at`). `GET /me/passes` ne renvoie plus que les Pass encore utilisables. `status=past` reste accepté (= `history`). |
| 13/11/2026 | **Obligatoire** : `POST /orders` exige `accept_terms: true` (CGV et politique de confidentialité) ; liens dans `terms` du détail d'un événement. |
| 13/11/2026 | Annulation et remboursement (`POST /passes/{pass}/cancel`, champs `cancellation` et `refund`), avis et réclamations, API du service technique, réponse 503 `SMS_NOT_SENT`. |
| 14/12/2026 | **Messages de connexion explicites** : `POST /auth/otp` répond `code: OTP_SENT` avec un `message` à afficher ; `POST /auth/verify` répond `code: LOGGED_IN` avec un `message` de bienvenue ; `OTP_INVALID` donne `remaining_attempts` (« Code incorrect. Il vous reste 4 essai(s). »). Toujours afficher `message` tel quel. |
