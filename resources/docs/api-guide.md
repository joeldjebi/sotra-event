API REST d'**ACCES TRANS**, le Pass transport des grands événements (ACCES EVENT × SOTRA). Elle est consommée par trois applications mobiles : **spectateur** (acheter, montrer et suivre son Pass), **convoyeur** (contrôler les Pass à la montée, même sans réseau, et conduire la mission) et **service technique** (prendre en charge les pannes). Toutes les règles métier vivent côté serveur : l'application affiche et envoie, le serveur contrôle.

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

La documentation regroupe ces appels en trois sections : **Register / login par OTP (spectateur)**, **Connexion par mot de passe** et **Mon compte**.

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
{"message": "Si ce numéro est autorisé, un code vient d'être envoyé par SMS.", "data": {"expires_in": 300, "resend_in": 60}}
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

**Par mot de passe** (spectateur et personnel) : `POST /auth/login` avec `phone`, `audience` (`customer` pour le spectateur, `staff` pour le convoyeur et le technicien), `password` et `device_name`. Numéro inconnu ou mot de passe faux : **401** `INVALID_CREDENTIALS`, même réponse dans les deux cas. Le spectateur choisit son mot de passe avec `POST /auth/otp` puis `POST /auth/register` (`phone`, `code`, `password`, `password_confirmation`, `device_name` ; **409** `ACCOUNT_EXISTS` si le numéro a déjà un mot de passe).

**Mot de passe oublié** : `POST /auth/otp` puis `POST /auth/password/reset` avec `phone`, `audience`, `code`, `password`, `password_confirmation` et `device_name`. Les autres appareils sont déconnectés, celui-ci est connecté.

Envoyer ensuite `Authorization: Bearer <jeton>` sur chaque requête protégée (bouton **Authorize** pour essayer ici).

**Personnel (app pro)** : la compagnie crée le convoyeur ou le technicien et fixe son mot de passe, **exactement 8 chiffres** ; identifiant (son numéro) et mot de passe lui sont **envoyés par SMS**. Clavier numérique sur l'écran de connexion. Si `password_change_suggested` vaut `true` dans la réponse du login, proposer « Changer mon mot de passe » avec un bouton **« Plus tard »** : c'est facultatif, l'app est utilisable tout de suite. Changement : `POST /auth/password` avec `current_password`, `password` et `password_confirmation` (8 chiffres, pas une suite évidente comme 12345678 ; sinon **422**). Même règle pour « Mot de passe oublié » avec `audience: staff`. Si `must_change_password` vaut `true` (cas ancien), le changement reste obligatoire : sinon **403** `PASSWORD_CHANGE_REQUIRED`.

**Affectation** : un bus, un convoyeur. La compagnie peut changer l'affectation dans la journée (le convoyeur du bus 40 peut passer sur le bus 90) : `GET /me/missions` renvoie toujours les missions **actuellement** affectées au convoyeur ; rafraîchir la liste à l'ouverture de l'app et au retour au premier plan. Chaque changement est historisé côté compagnie.

**Changer son mot de passe** (profil, tous) : `POST /auth/password`, connecté. Les autres appareils sont déconnectés.

**Suppression du compte** (exigée par les stores) : bouton « Supprimer mon compte » dans le profil, qui appelle `DELETE /me` après confirmation ; page web équivalente à déclarer dans les stores : `/suppression-compte`. Politique de confidentialité : `/confidentialite`. Le jeton n'expire pas ; `POST /auth/logout` le révoque. Hors login, une réponse **401** (ou **403** sans `code` métier) signifie qu'il faut revenir à l'écran de connexion.

Le jeton porte une **capacité** selon le profil : `customer`, `conveyor` ou `tech`. Il ne donne accès qu'aux appels de son application. Pour le personnel, la demande de code répond toujours la même chose, que le numéro existe ou non ; les chauffeurs n'ont pas d'accès mobile.

Numéros acceptés : numéro ivoirien à 10 chiffres (`0707070707`, `07 07 07 07 07`) ou format international (`+2250707070707`, `+33 6 12 34 56 78`).

## Terminaux du personnel

Les applications convoyeur et technique envoient, sur **tous** leurs appels, deux en-têtes en plus du jeton :

| En-tête | Exemple | Rôle |
|---|---|---|
| `X-Device-Serial` | `TC21-0042` | Numéro de série du PDA. Un terminal enregistré puis bloqué par l'exploitation reçoit **403** `DEVICE_BLOCKED` : déconnecter l'utilisateur. Un smartphone personnel non enregistré est accepté. |
| `X-App-Version` | `1.4.0` | Version installée, affichée à l'exploitation avec la dernière synchronisation du terminal. |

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
6. `GET /orders/{order}` toutes les 5 secondes pendant 2 minutes, puis toutes les 30 secondes jusqu'à 10 minutes (confirmation FineoPay : jusqu'à environ 7 minutes), jusqu'à `payee` (ouvrir « Mes Pass »), `echouee` (autre moyen de paiement) ou `expiree` (recommencer). `a_rembourser` : paiement arrivé trop tard, places revendues, le spectateur est remboursé.
7. `GET /me/passes` : enregistrer chaque `qr_token` sur le téléphone pour afficher le QR **sans réseau**.

Ne jamais considérer un paiement comme réussi à partir du retour de l'écran de paiement : seul le statut de la commande fait foi (webhook signé de l'agrégateur). En local et en recette sans agrégateur (pilote simulé), `instructions.simulator_url` ouvre une page pour accepter ou refuser le paiement ; avec FineoPay, ce champ vaut `null`.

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
  - `ownership` : `owner` (mon Pass) ou `shared_with_me` (partagé avec moi) ;
  - `sharing` : `shareable`, `shared`, `shared_with` (pour le détenteur : `name`, `phone`), `shared_by` (pour la personne : `name`, `phone`), `shared_at`.
- Pour un Pass `shared_with_me` : afficher « Partagé par {nom} », le QR, le trajet, le wallet, l'avis et la réclamation ; **masquer** Partager, Offrir et Annuler (`transferable: false`, `cancellation.allowed: false`). Ces actions répondent **404** ou **403** (`PASS_NOT_OWNED`).
- Offrir ou annuler le Pass met fin au partage.

## Ajouter le Pass au wallet (Apple Wallet, Google Wallet)

Chaque Pass de `GET /me/passes` et `GET /passes/{pass}` contient `wallet.apple_url` et `wallet.google_url`. Afficher le bouton officiel « Ajouter à Apple Wallet » sur iOS et « Ajouter à Google Wallet » sur Android, seulement quand le lien correspondant n'est pas `null`.

| Plateforme | Action |
|---|---|
| iOS | Télécharger `wallet.apple_url` (fichier `.pkpass`, `Content-Type: application/vnd.apple.pkpass`) puis le présenter avec `PKAddPassesViewController`, ou ouvrir le lien dans Safari / `SFSafariViewController`, qui propose l'ajout. |
| Android | Ouvrir `wallet.google_url` (navigateur ou intent) : Google Wallet propose d'enregistrer le Pass. |

Le QR du Pass dans le wallet est **le même que dans l'application** (même jeton signé) : le convoyeur le scanne de la même façon, même hors ligne. Après un transfert (`POST /passes/{pass}/transfer`), l'ancien Pass du wallet n'est plus accepté et l'ancien lien répond **410** : le nouveau détenteur ajoute le sien. Un lien `apple_url` modifié répond **403**. Le pass Apple affiche aussi l'événement, le point d'embarquement et les heures de départ, et apparaît sur l'écran verrouillé près du point d'embarquement à l'heure du départ.

## Étapes du trajet (app convoyeur) et alertes aux passagers

Le convoyeur signale chaque étape de sa mission d'un appui. Chaque étape **prévient les passagers concernés** (notification dans l'app spectateur, SMS pour les plus importantes), avec l'**heure d'arrivée estimée** (GPS du bus, sinon horaires prévus).

| # | Étape | Appel (convoyeur) | Statut après | Passagers prévenus |
|---|---|---|---|---|
| 0 | Le bus quitte le dépôt (vers le point d'embarquement ; au retour, vers la zone de reprise) | `POST /missions/{mission}/leave-depot` | `vers_point` | Ceux qui n'ont pas encore embarqué, heure d'arrivée estimée au point |
| 1 | Le bus est au point : embarquement | `POST /missions/{mission}/at-stop` (le premier scan d'un Pass vaut aussi cette étape) | `embarquement` | Ceux qui n'ont pas encore embarqué, **notification + SMS** |
| 2 | Départ | `POST /missions/{mission}/depart` | `en_route` | À bord : heure d'arrivée estimée ; restés à quai : « bus parti sans vous » (**notification + SMS**) |
| 3 | Arrivée (aussi détectée par le GPS) | `POST /missions/{mission}/arrive` | `arrivee` | À bord |

- **Bouton à afficher** : la mission (`GET /me/missions`) contient `next_action` (`label` prêt à afficher, `path` à appeler en `POST`) et `steps` (`step`, `label`, `at`, `done`). Quand `next_action` vaut `null`, il n'y a plus d'étape à signaler.
- **GPS** : envoyer les positions (`POST /missions/{mission}/positions`) **dès l'étape 0**, pour l'heure d'arrivée estimée au point.
- Une étape ne se signale qu'une fois : un second appui répond **409** `MISSION_STATUS_INVALID`. `boarding-started` reste accepté (ancien nom de l'étape 1).

**Ciblage, côté serveur** : seuls les Pass de ce bus (ou, s'ils n'ont pas encore de bus, ceux du même point et de la même offre), dont le trajet de ce sens a été acheté et qui ne sont ni annulés ni remboursés. Une seule notification par personne et par étape, même avec plusieurs Pass. Sont prévenus : le détenteur, la personne avec qui il partage le Pass et l'acheteur d'un Pass offert (notification seule, sans SMS).

**App spectateur** : la notification porte dans ses données `type: "trip_step"`, `step` (`depart_depot`, `au_point`, `depart`, `arrivee`, `manque`, `arret_proche`), `direction` (`aller`, `retour`), `mission_id`, `codes` (les Pass concernés, pour ouvrir le bon Pass) et `eta` (heure estimée ISO 8601 ou `null`). `GET /passes/{pass}/trip` affiche ces étapes (« Votre bus a quitté le dépôt », « Bus à … · embarquement », « Départ du bus », « Arrivée… », puis au retour « Bus retour en route… », « Votre bus retour vous attend… ») et suit le bus en direct dès l'étape 0, y compris le bus retour avant d'y être monté.

## Points d'arrêt (PA)

Un point d'embarquement peut avoir des **arrêts facultatifs** saisis par ACCES TRANS : le bus s'y arrête en route vers le lieu de l'événement. Le spectateur peut y monter **au même prix** que le point, avec le **même QR** (le scan est vert : l'arrêt fait partie du trajet du point). Au retour, le bus y repasse dans l'ordre inverse (dépose possible).

- **Avant l'achat** : `stops` dans chaque point de `GET /events`, `GET /events/{event}` et `GET /events/{event}/boarding-points` : `id`, `name`, `latitude`, `longitude`, `minutes_after_departure`, `passage_at` (passage prévu à l'aller), `return_passage_at` (au retour). Liste vide : pas d'arrêt, rien à afficher. Afficher le trajet point → arrêts → lieu, sur la carte et en liste.
- **À l'achat** (facultatif) : `boarding_stop_id` dans `POST /orders` (« Où montez-vous ? »). Sans lui, le spectateur monte au point. Erreur **422** `STOP_NOT_FOUND` si l'arrêt n'est pas sur le trajet du point.
- **Après l'achat** : chaque Pass contient `boarding_stop` (arrêt choisi, ou `null` : au point), `stops` (arrêts au choix) et `can_choose_stop`. Changer d'arrêt : `PUT /passes/{pass}/stop` avec `{"boarding_stop_id": 12}` ou `{"boarding_stop_id": null}` (retour au point), par le détenteur ou la personne avec qui il partage le Pass, jusqu'au départ du bus aller. Erreurs **409** `STOP_NOT_EDITABLE`, **422** `STOP_NOT_FOUND`.
- **Alertes** pour un passager qui monte à un arrêt : au départ du dépôt, l'heure de passage estimée à son arrêt ; au départ du point, « passage à votre arrêt vers … » (pas de « bus parti sans vous ») ; puis, détecté par le GPS à environ 1,5 km, **« votre bus arrive à votre arrêt »** (`step: arret_proche`, notification + SMS, `stop_id` dans les données). Il ne reçoit pas « bus au point d'embarquement ».
- **Mon trajet** (`GET /passes/{pass}/trip`) ajoute l'étape « Passage à votre arrêt · … » (et « Passage à … · dépose possible » au retour).
- **App convoyeur** : chaque mission contient `stops`, avec `waiting` (passagers qui ont prévu d'y monter, à l'aller). Aucun appui supplémentaire : l'approche des arrêts est détectée par le GPS, il suffit de continuer à envoyer les positions.

## Contrôle hors ligne (app convoyeur)

L'application convoyeur doit tenir **une journée entière sans réseau**.

1. **Avant le départ**, dès qu'il y a du réseau : `GET /me/missions`, puis `GET /missions/{mission}/manifest` pour chaque mission.
2. **Vérifier un QR sans réseau** : signature Ed25519 avec `public_key` du manifeste ; Pass présent dans `passes` avec la même `token_version` ; absent de `revoked` ; trajet pas encore utilisé sur ce terminal.
3. **Décider la couleur** avec les mêmes règles qu'en ligne : `vert` (montée), `orange` (montée, à signaler : prévu dans un autre bus du même point ou autre point), `rouge` (refus, avec motif).
4. **Mettre en file** chaque scan avec un `client_uuid` généré et son heure `scanned_at`.
5. **Au retour du réseau** : `POST /scans/sync` (1 000 scans par lot au plus). Les réponses font foi ; `conflict: true` signale un même Pass accepté sur deux terminaux (le scan le plus ancien l'emporte).

En ligne, `POST /scans` contrôle immédiatement. Rejouer un même `client_uuid` ne compte jamais deux fois.

**Format du QR** : `ET1.<données>.<signature>` en base64url. Les données (JSON) : `p` identifiant du Pass, `e` événement, `b` point d'embarquement, `o` offre, `t` type de Pass, `v` version (augmente quand le Pass est offert : un QR d'une ancienne version est refusé). La signature Ed25519 porte sur la chaîne `ET1.<données>`. Le convoyeur peut aussi saisir le code lisible du Pass (`ET-AAMM-NNNN-COM`), vérifié en ligne.

**Mission** : `POST /missions/{mission}/boarding-started`, puis `…/depart` (l'heure réelle sert à la ponctualité : à l'heure jusqu'à +10 min ; au-delà de +20 min, une réclamation collective est ouverte automatiquement), positions toutes les 15 s par `POST /missions/{mission}/positions` (en file sans réseau), arrivée détectée à l'entrée de la zone de dépose ou confirmée par `…/arrive`. N'envoyer des positions que pendant une mission (loi ivoirienne n° 2013-450) : celles reçues hors mission sont ignorées.

## Pannes (apps convoyeur et technique)

1. Le convoyeur envoie `POST /breakdowns` (jusqu'à 4 photos). L'alerte est **urgente** d'office s'il y a des passagers à bord, ou en cas d'accident. Sans data : SMS `PANNE <n° du bus> <TYPE> [précisions]` au numéro de secours, par exemple `PANNE 27 MOTEUR fumée`.
2. Les techniciens des équipes mobilisées reçoivent une notification push (sonnerie si urgente) ; `GET /tech/alerts` liste les alertes, les urgentes d'abord, avec distance et temps estimé (après `POST /tech/position`).
3. Une seule équipe prend l'alerte : `POST /tech/alerts/{alert}/take` (sinon **409** `ALERT_ALREADY_TAKEN`, avec le code de l'équipe dans le message).
4. Étapes horodatées, sans retour en arrière : `POST /tech/interventions/{intervention}/steps` avec `en_route`, `sur_place`, `diagnostic`.
5. Clôture : `repare` (le bus repart), `remplace` (avec `replacement_bus_id`, choisi dans `GET /tech/reserve-buses?alert=…` : les Pass passent sur le bus de réserve, les passagers sont prévenus, le convoyeur fait un scan de contrôle à la montée) ou `remorquage`.

## Erreurs

Une erreur a toujours un `message` lisible, à afficher tel quel.

- **Erreur métier** : `message` + `code` stable. Testez le `code`, jamais le texte.
- **Champ invalide (422)** : `message` + `errors` (pour chaque champ, la liste des messages à placer sous le champ).
- **401** non connecté · **403** pas le droit · **404** introuvable ou appartenant à un autre compte · **429** trop de requêtes (attendre l'en-tête `Retry-After`) · **5xx** réessayer plus tard.

| Code | HTTP | Signification et conduite à tenir |
|---|---|---|
| `OTP_RESEND_TOO_SOON` | 429 | Un code vient d'être envoyé il y a moins de 60 s : attendre `retry_after` secondes (aussi dans l'en-tête `Retry-After`) avant d'en redemander un. |
| `OTP_NOT_FOUND` | 422 | Aucun code en cours pour ce numéro. |
| `OTP_INVALID` | 422 | Code incorrect. |
| `OTP_EXPIRED` | 422 | Code expiré : en redemander un. |
| `OTP_TOO_MANY_ATTEMPTS` | 429 | 5 essais ratés : en redemander un. |
| `SMS_NOT_SENT` | 503 | L'opérateur SMS a refusé le message : réessayer. |
| `ACCOUNT_NOT_ALLOWED` | 403 | Compte de personnel inactif ou sans accès mobile. |
| `INVALID_CREDENTIALS` | 401 | Login : numéro ou mot de passe incorrect. Proposer « Mot de passe oublié ». |
| `ACCOUNT_EXISTS` | 409 | Inscription : ce numéro a déjà un mot de passe. Proposer la connexion ou « Mot de passe oublié ». |
| `INVALID_CURRENT_PASSWORD` | 422 | Changement : le mot de passe actuel est faux. |
| `REGISTRATION_EXPIRED` | 422 | Inscription : jeton d'inscription expiré (15 min) ou déjà utilisé. Recommencer à `POST /auth/otp`. |
| `PASSWORD_LOGIN_REQUIRED` | 403 | `POST /auth/verify` est réservé aux spectateurs : le personnel utilise `POST /auth/login`. |
| `PASSWORD_CHANGE_REQUIRED` | 403 | Personnel : remplacer d'abord le mot de passe remis par l'exploitation (`POST /auth/password`). |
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
| `DEVICE_BLOCKED` | 403 | Terminal bloqué par l'exploitation : déconnecter l'utilisateur. |
| `MISSION_NOT_ASSIGNED` | 403 | Mission non affectée à ce convoyeur. |
| `MISSION_STATUS_INVALID` | 409 | Action impossible dans le statut actuel de la mission. |
| `NO_TEAM` | 403 | Technicien rattaché à aucune équipe. |
| `TEAM_NOT_ASSIGNED` | 403 | Équipe non mobilisée sur l'événement de cette panne. |
| `ALERT_ALREADY_TAKEN` | 409 | Une autre équipe a déjà pris l'alerte. |
| `INTERVENTION_OTHER_TEAM` | 403 | Intervention d'une autre équipe. |
| `INTERVENTION_STEP_INVALID` | 409 | Étape hors ordre. |
| `INTERVENTION_CLOSED` | 409 | Intervention déjà clôturée. |
| `ACCOUNT_HAS_UPCOMING_PASSES` | 409 | Suppression de compte impossible : un Pass est à venir. Le message dit quoi faire. |

## Limites de requêtes

Au-delà, réponse **429** avec l'en-tête `Retry-After` (secondes). Limite générale : **300 appels par minute par compte**, 600 par adresse IP sans connexion. Les limites propres à certaines routes sont indiquées dans leur réponse 429.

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
| 01/12/2026 | **Wallet** : champ `wallet` (`apple_url`, `google_url`) dans chaque Pass, pour ajouter le Pass à Apple Wallet ou Google Wallet (même QR que l'application). |
| 01/12/2026 | **Partager un Pass** : `POST /passes/{pass}/share` et `DELETE /passes/{pass}/share` ; champs `ownership` et `sharing` dans chaque Pass ; `GET /me/passes` inclut les Pass partagés avec moi. Nouveaux codes `PASS_NOT_SHAREABLE` et `PASS_NOT_OWNED`. |
| 01/12/2026 | Renvoi du code SMS : `OTP_RESEND_TOO_SOON` (429) renvoie désormais `retry_after` (secondes restantes) et l'en-tête `Retry-After` ; afficher un compte à rebours sur « Renvoyer le code ». |
| 01/12/2026 | **Pass offert** : l'acheteur (ou l'ancien détenteur après un transfert) garde le Pass dans `GET /me/passes` avec `ownership: gifted`, sans QR ni action ; champ `gift` (`offered_by`, `offered_to`) dans chaque Pass. |
| 01/12/2026 | **Étapes du trajet** : `POST /missions/{mission}/leave-depot` (étape 0, statut `vers_point`) et `POST /missions/{mission}/at-stop` (étape 1) ; `steps` et `next_action` dans chaque mission ; notifications `trip_step` aux passagers concernés à chaque étape (SMS pour « bus au point » et « bus parti sans vous ») ; `GET /passes/{pass}/trip` enrichi. |
| 01/12/2026 | **App pro** : mot de passe du personnel de **exactement 8 chiffres**, fixé par la compagnie et envoyé par SMS ; nouveau champ `password_change_suggested` dans la réponse du login (proposer le changement, facultatif) ; `POST /auth/password` et `POST /auth/password/reset` (`audience: staff`) exigent 8 chiffres pour le personnel. |
| 01/12/2026 | **Points d'arrêt** : `stops` dans les points d'embarquement (événements, `GET /events/{event}/boarding-points`) et dans les missions (`waiting`) ; `boarding_stop_id` facultatif dans `POST /orders` ; champs `boarding_stop`, `stops`, `can_choose_stop` des Pass et `PUT /passes/{pass}/stop` ; nouvelle alerte `trip_step` `arret_proche` (GPS) ; codes `STOP_NOT_FOUND` et `STOP_NOT_EDITABLE`. Voir « Points d'arrêt (PA) ». |
| 13/11/2026 | **Obligatoire** : `POST /orders` exige `accept_terms: true` (CGV et politique de confidentialité) ; liens dans `terms` du détail d'un événement. |
| 13/11/2026 | Annulation et remboursement (`POST /passes/{pass}/cancel`, champs `cancellation` et `refund`), avis et réclamations, API du service technique, réponse 503 `SMS_NOT_SENT`. |
