API REST d'**ACCES TRANS** pour l'**app pro** : **convoyeurs** (conduire la mission, signaler les étapes du trajet, contrôler les Pass à la montée, même sans réseau, signaler une panne) et **techniciens** (prendre en charge les pannes). Toutes les règles métier vivent côté serveur : l'application affiche et envoie, le serveur contrôle et prévient lui-même les passagers. L'app spectateur a sa propre documentation : **/docs/api**.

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

La compagnie enregistre chaque convoyeur et technicien (nom, prénoms, téléphone) : il reçoit un **SMS d'invitation**. **Pas de mot de passe** : il se connecte avec son numéro, et un **code à usage unique** lui est envoyé par SMS à chaque connexion. Les chauffeurs n'ont pas d'accès.

| Étape | Appel | À faire |
|---|---|---|
| 1. Recevoir le code | `POST /auth/otp` avec `phone`, `audience: "staff"` | Clavier téléphone. **202** `OTP_SENT` : afficher `message` et passer à la saisie du code ; bouton « Renvoyer » après `resend_in` secondes. Refus (aucun SMS) : **404** `STAFF_NOT_FOUND`, **403** `STAFF_DISABLED`, **403** `STAFF_NO_APP_ACCESS` : afficher `message` tel quel. |
| 2. Se connecter | `POST /auth/verify` avec `phone`, `audience: "staff"`, `code`, `device_name` | Clavier numérique, remplissage automatique du code SMS si possible. **200** `LOGGED_IN` : afficher `message` (« Connexion réussie. Bienvenue Moussa ! »). **422** `OTP_INVALID` (avec `remaining_attempts`), `OTP_EXPIRED`, `OTP_NOT_FOUND` ; **429** `OTP_TOO_MANY_ATTEMPTS` ; mêmes refus de compte qu'à l'étape 1. |
| Déconnexion | `POST /auth/logout` | Révoque le jeton de l'appareil. |

```http
POST /auth/otp
{"phone": "0758754662", "audience": "staff"}
→ 202 {"message": "Code envoyé par SMS au 07 58 75 46 62. Il est valable 5 minutes.", "code": "OTP_SENT",
       "data": {"phone": "07 58 75 46 62", "expires_in": 300, "resend_in": 60}}
→ 404 {"message": "Ce numéro n'est enregistré par aucune compagnie. Demandez à votre compagnie de vous ajouter (espace compagnie, « Chauffeurs & convoyeurs »).", "code": "STAFF_NOT_FOUND"}
→ 403 {"message": "Votre compte a été désactivé par votre compagnie. Contactez votre exploitation.", "code": "STAFF_DISABLED"}
→ 403 {"message": "L'app pro est réservée aux convoyeurs et aux techniciens : votre fonction (chauffeur) n'y a pas accès.", "code": "STAFF_NO_APP_ACCESS"}

POST /auth/verify
{"phone": "0758754662", "audience": "staff", "code": "482913", "device_name": "PDA TC21-0042"}

→ 422 {"message": "Code incorrect. Il vous reste 4 essai(s).", "code": "OTP_INVALID", "remaining_attempts": 4}

→ 200
{"message": "Connexion réussie. Bienvenue Moussa !", "code": "LOGGED_IN", "data": {"status": "logged_in", "token": "312|Kp9…", "token_type": "Bearer", "abilities": ["conveyor"], "next_step": "home",
  "must_change_password": false, "password_change_suggested": false,
  "is_new_account": false, "profile_completed": true,
  "user": {"type": "staff", "id": 18, "role": "convoyeur", "first_name": "Moussa", "last_name": "Bamba", "short_name": "Moussa B.", "phone": "+2250700000001", "company": {"id": 1, "name": "SOTRA"}}}}
```

Le jeton porte la **capacité** `conveyor` (convoyeur) ou `tech` (technicien) : il ne donne accès qu'aux appels de ce profil. À envoyer dans `Authorization: Bearer <jeton>`, avec les en-têtes du terminal (ci-dessous), sur chaque appel. Le jeton n'expire pas : le convoyeur ne refait la connexion par code qu'après une déconnexion ou sur un nouvel appareil. `POST /auth/login`, `POST /auth/password` et `POST /auth/password/reset` répondent **403** `OTP_LOGIN_REQUIRED` pour le personnel.

**Affectation** : un bus, un convoyeur. La compagnie peut changer l'affectation dans la journée (le convoyeur du bus 40 peut passer sur le bus 90) : `GET /me/missions` renvoie toujours les missions **actuellement** affectées. Rafraîchir la liste à l'ouverture de l'app, au retour au premier plan et avant chaque mission. Une mission retirée répond **403** `MISSION_NOT_ASSIGNED`.

## Terminaux du personnel

Les applications convoyeur et technique envoient, sur **tous** leurs appels, deux en-têtes en plus du jeton :

| En-tête | Exemple | Rôle |
|---|---|---|
| `X-Device-Serial` | `TC21-0042` | Numéro de série du PDA. Un terminal enregistré puis bloqué par l'exploitation reçoit **403** `DEVICE_BLOCKED` : déconnecter l'utilisateur. Un smartphone personnel non enregistré est accepté. |
| `X-App-Version` | `1.4.0` | Version installée, affichée à l'exploitation avec la dernière synchronisation du terminal. |

## Déroulé d'une mission (convoyeur)

1. `GET /me/missions` : **toutes** les missions du convoyeur par défaut, aujourd'hui et à venir d'abord (de la plus proche à la plus lointaine), puis les passées (de la plus récente à la plus ancienne). `?period=upcoming` : aujourd'hui et à venir seulement ; `?period=past` : passées seulement ; `?date=AAAA-MM-JJ` : une seule journée. Chaque mission a `next_action` (bouton à afficher), `steps`, `stops` et le bus.
2. Avant de partir, avec du réseau : `GET /missions/{mission}/manifest` (contrôle hors ligne, voir plus bas).
3. Signaler chaque étape avec le bouton `next_action` (tableau ci-dessous) et envoyer le GPS dès le départ du dépôt.
4. Scanner les Pass à la montée : `POST /scans` (en ligne) ou en file hors ligne puis `POST /scans/sync`.
5. Liste d'embarquement : `GET /missions/{mission}/boarding` (embarqués, attendus).

## Étapes du trajet et alertes aux passagers

Le convoyeur signale chaque étape de sa mission d'un appui ; le serveur prévient lui-même les passagers. Chaque étape **prévient les passagers concernés** (notification dans l'app spectateur, SMS pour les plus importantes), avec l'**heure d'arrivée estimée** (GPS du bus, sinon horaires prévus).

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

**GPS** : positions toutes les 15 s par `POST /missions/{mission}/positions` (en file sans réseau), **dès l'étape 0** et jusqu'à l'arrivée, détectée à l'entrée de la zone de dépose (ou confirmée par `…/arrive`). L'heure réelle de départ sert à la ponctualité : à l'heure jusqu'à +10 min ; au-delà de +20 min, une réclamation collective est ouverte automatiquement. N'envoyer des positions que pendant une mission (loi ivoirienne n° 2013-450) : celles reçues hors mission sont ignorées.

## Points d'arrêt (PA)

Une mission peut avoir des **arrêts** entre le point d'embarquement et le lieu de l'événement : `stops` de la mission (`name`, `latitude`, `longitude`, `passage_at`, `return_passage_at`) avec **`waiting`**, le nombre de passagers qui ont prévu d'y monter (aller). Afficher la liste dans l'ordre, sur la carte, avec le nombre de passagers attendus. Un passager qui monte à un arrêt présente le même QR : il se scanne normalement (vert). Aucun appui supplémentaire : l'approche de chaque arrêt est détectée par le **GPS** et les passagers sont prévenus ; il suffit de continuer à envoyer les positions.

## Contrôle hors ligne (scan des Pass)

L'application convoyeur doit tenir **une journée entière sans réseau**.

1. **Avant le départ**, dès qu'il y a du réseau : `GET /me/missions`, puis `GET /missions/{mission}/manifest` pour chaque mission.
2. **Vérifier un QR sans réseau** : signature Ed25519 avec `public_key` du manifeste ; Pass présent dans `passes` avec la même `token_version` ; absent de `revoked` ; trajet pas encore utilisé sur ce terminal ; **code tournant** valide (voir « QR tournant » ci-dessous).
3. **Décider la couleur** avec les mêmes règles qu'en ligne : `vert` (montée), `orange` (montée, à signaler : prévu dans un autre bus du même point ou autre point), `rouge` (refus, avec motif).
4. **Mettre en file** chaque scan avec un `client_uuid` généré et son heure `scanned_at`.
5. **Au retour du réseau** : `POST /scans/sync` (1 000 scans par lot au plus). Les réponses font foi ; `conflict: true` signale un même Pass accepté sur deux terminaux (le scan le plus ancien l'emporte).

En ligne, `POST /scans` contrôle immédiatement. Rejouer un même `client_uuid` ne compte jamais deux fois.

**Format du QR** : `ET1.<données>.<signature>[.<horodatage>.<code>]`. Les données (JSON, base64url) : `p` identifiant du Pass, `e` événement, `b` point d'embarquement, `o` offre, `t` type de Pass, `v` version (augmente quand le Pass est offert : un QR d'une ancienne version est refusé), `w: 1` pour le QR fixe d'Apple Wallet. La signature Ed25519 porte sur la chaîne `ET1.<données>`.

**QR tournant (anti-capture d'écran)** : l'app spectateur et Google Wallet ajoutent `.<horodatage unix>.<code>`, recalculés toutes les **30 s**. Le code est le **TOTP RFC 6238** (HMAC-SHA1, 8 chiffres, période `qr.period`) de `passes[].qr_secret_hex` (secret en hexadécimal) au compteur `floor(horodatage / 30)`. Le valider si : bon code pour ce compteur (ou ±1), **et** horodatage à `qr.tolerance_periods` période près de l'heure du scan (horloge du terminal). Décision :

| QR lu | Résultat |
|---|---|
| Tournant, code bon et récent | Règles habituelles (vert, orange ou rouge) |
| Tournant, code faux ou trop ancien | **Rouge** `qr_expire` : capture d'écran probable, demander d'ouvrir le Pass dans l'application |
| Fixe avec `w: 1` (Apple Wallet) | Accepté en **orange** `qr_fixe` : vérifier la pièce d'identité |
| Fixe sans `w` (capture du QR de l'app) | **Rouge** `qr_expire` si `qr.rotation_required` vaut `true` |
| Code `ET-AAMM-NNNN-COM` saisi | Vérifié en ligne, accepté en **orange** `code_saisi` : vérifier la pièce |

Garder l'heure du terminal juste (heure réseau automatique) : un écart de plus d'une minute fait refuser les QR.

## Notifications push (Firebase)

Les notifications passent par **Firebase Cloud Messaging** (même projet que l'app spectateur).

1. Après chaque connexion, et à chaque nouveau jeton FCM : `POST /me/devices` avec `{"token": "<jeton FCM>", "platform": "android" | "ios"}`.
2. `POST /auth/logout` retire le téléphone (un PDA partagé ne notifie plus l'agent précédent). `DELETE /me/devices` pour seulement couper.
3. Données de la notification (en texte) : `type: breakdown_alert`, `alert_id`, `sound` (`1` : panne **urgente**, passagers à bord : sonnerie forte et écran d'alerte ; `0` : panne simple). Ouvrir l'alerte (`GET /tech/alerts`).

Le convoyeur n'a rien à envoyer pour prévenir les passagers : chaque étape signalée et le GPS déclenchent leurs notifications côté serveur.

## Pannes (convoyeur et technicien)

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
| `INVALID_JSON` | 400 | Corps de la requête mal formé (virgule, guillemet ou accolade) : corriger le JSON envoyé. |
| `OTP_RESEND_TOO_SOON` | 429 | Un code vient d'être envoyé il y a moins de 60 s : attendre `retry_after` secondes (aussi dans l'en-tête `Retry-After`) avant d'en redemander un. |
| `OTP_NOT_FOUND` | 422 | Aucun code en cours pour ce numéro (jamais demandé ou déjà utilisé) : en redemander un. |
| `OTP_INVALID` | 422 | Code incorrect : `remaining_attempts` donne les essais restants (0 : en redemander un). |
| `OTP_EXPIRED` | 422 | Code expiré (valable 5 minutes) : en redemander un. |
| `OTP_TOO_MANY_ATTEMPTS` | 429 | 5 essais ratés : en redemander un. |
| `SMS_NOT_SENT` | 503 | L'opérateur SMS a refusé le message : réessayer. |
| `STAFF_NOT_FOUND` | 404 | Numéro enregistré par aucune compagnie : la compagnie doit d'abord ajouter la personne (aucun SMS envoyé). |
| `STAFF_DISABLED` | 403 | Compte désactivé par la compagnie (aucun SMS envoyé). |
| `STAFF_NO_APP_ACCESS` | 403 | Fonction sans accès à l'app pro (chauffeur) (aucun SMS envoyé). |
| `OTP_LOGIN_REQUIRED` | 403 | Le personnel n'a pas de mot de passe : se connecter par code SMS (`POST /auth/otp` puis `POST /auth/verify`, `audience: staff`). |
| `DEVICE_BLOCKED` | 403 | Terminal bloqué par l'exploitation : déconnecter l'utilisateur. |
| `MISSION_NOT_ASSIGNED` | 403 | Mission non affectée à ce convoyeur. |
| `MISSION_STATUS_INVALID` | 409 | Action impossible dans le statut actuel de la mission. |
| `NO_TEAM` | 403 | Technicien rattaché à aucune équipe. |
| `TEAM_NOT_ASSIGNED` | 403 | Équipe non mobilisée sur l'événement de cette panne. |
| `ALERT_ALREADY_TAKEN` | 409 | Une autre équipe a déjà pris l'alerte. |
| `INTERVENTION_OTHER_TEAM` | 403 | Intervention d'une autre équipe. |
| `INTERVENTION_STEP_INVALID` | 409 | Étape hors ordre. |
| `INTERVENTION_CLOSED` | 409 | Intervention déjà clôturée. |

## Limites de requêtes

Au-delà, réponse **429** avec l'en-tête `Retry-After` (secondes). Limite générale : **300 appels par minute par compte**, 3 000 par adresse IP sans connexion (les opérateurs mobiles font sortir beaucoup d'abonnés par la même adresse). Les limites propres à certaines routes sont indiquées dans leur réponse 429.

## Changements

| Date | Changement |
|---|---|
| 01/12/2026 | **Étapes du trajet** : `POST /missions/{mission}/leave-depot` (étape 0, statut `vers_point`) et `POST /missions/{mission}/at-stop` (étape 1) ; `steps` et `next_action` dans chaque mission ; notifications `trip_step` aux passagers concernés à chaque étape (SMS pour « bus au point » et « bus parti sans vous ») ; `GET /passes/{pass}/trip` enrichi. |
| 01/12/2026 | **App pro** : mot de passe du personnel de **exactement 8 chiffres**, fixé par la compagnie et envoyé par SMS ; nouveau champ `password_change_suggested` dans la réponse du login (proposer le changement, facultatif) ; `POST /auth/password` et `POST /auth/password/reset` (`audience: staff`) exigent 8 chiffres pour le personnel. |
| 01/12/2026 | **Points d'arrêt** : `stops` dans chaque mission, avec `waiting` (passagers attendus à chaque arrêt, à l'aller). L'approche des arrêts est détectée par le GPS : rien à signaler en plus. |

| 01/12/2026 | **Documentation séparée** : l'app pro a sa propre documentation (/docs/api-pro). |
| 01/12/2026 | **QR tournant** : `qr_secret_hex` dans chaque Pass du manifeste et bloc `qr` (période, tolérance, `rotation_required`) ; nouveaux motifs de scan `qr_expire` (rouge), `qr_fixe` et `code_saisi` (orange, vérifier la pièce). Voir « Contrôle hors ligne ». |

| 01/12/2026 | **Notifications push réelles (Firebase)** : `POST /me/devices` (`token` FCM, `platform`) après chaque connexion, retiré par `POST /auth/logout` ; alertes de panne au technicien avec `type: breakdown_alert`, `alert_id`, `sound`. |
| 02/12/2026 | **Manifeste** : nouveau champ `outbound_mission_id` dans chaque Pass (bus réservé à l'aller, `null` sans bus) : un Pass réservé dans un autre bus que celui-ci donne un scan **orange** `autre_bus`, comme en ligne. |
| 02/12/2026 | **Missions à venir** : sans `date`, `GET /me/missions` renvoie les missions d'aujourd'hui **et des 30 prochains jours** (avant : seulement le jour même). Afficher « Aujourd'hui » puis les jours suivants ; ne télécharger le manifeste qu'à l'approche du départ. La compagnie règle un convoyeur habituel par bus : il est placé automatiquement sur les départs de ce bus. |
| 14/12/2026 | **Connexion par code SMS uniquement** (convoyeurs et techniciens) : `POST /auth/otp` puis `POST /auth/verify` avec `audience: staff`. **Plus de mot de passe** : `POST /auth/login`, `POST /auth/password` et `POST /auth/password/reset` répondent 403 `OTP_LOGIN_REQUIRED` pour le personnel ; `PASSWORD_LOGIN_REQUIRED` et `PASSWORD_CHANGE_REQUIRED` n'existent plus. La compagnie invite chaque membre par SMS. |
| 14/12/2026 | **Messages de connexion explicites** : `POST /auth/otp` répond `code: OTP_SENT` avec un `message` à afficher (« Code envoyé par SMS au 07 58 75 46 62… ») ; un numéro refusé ne reçoit plus une réponse 202 neutre mais **404** `STAFF_NOT_FOUND`, **403** `STAFF_DISABLED` ou **403** `STAFF_NO_APP_ACCESS` (remplacent `ACCOUNT_NOT_ALLOWED`). `POST /auth/verify` : `code: LOGGED_IN` et `message` de bienvenue ; `OTP_INVALID` donne `remaining_attempts`. Toujours afficher `message` tel quel. |
| 14/12/2026 | **Toutes les missions par défaut** : sans paramètre, `GET /me/missions` renvoie toutes les missions du convoyeur (avant : aujourd'hui et 30 jours), à venir d'abord puis passées. Nouveau filtre `period` : `upcoming`, `past` ou `all` (défaut). `date` est inchangé. Utiliser `status` et `planned_departure_at` pour séparer « À venir » et « Terminées ». |
| 14/12/2026 | **Plus de bus réservé** : la compagnie crée ses départs à la main ; un Pass est accepté dans **n'importe quel bus** de son point de montée et de son offre. Le motif de scan `autre_bus` n'est plus renvoyé. Dans le manifeste, `outbound_mission_id` est le bus réellement pris à l'aller (`null` tant que le passager n'est pas monté) et `expected` vaut `true` pour tout Pass du même point de montée. La liste d'embarquement donne comme attendus les Pass du point et de l'offre pas encore montés. |
