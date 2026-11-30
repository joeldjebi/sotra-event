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

**Spectateur : register / login par OTP** (parcours principal, sans mot de passe). Le code SMS (fournisseur MTarget) a 6 chiffres, il est valable 5 minutes, accepte 5 essais, et un nouveau code peut être demandé après 60 secondes. Si l'opérateur SMS refuse l'envoi, l'API répond **503** `SMS_NOT_SENT` : proposer de réessayer tout de suite.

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

**Personnel** : le convoyeur et le technicien reçoivent de leur exploitation un **mot de passe initial**. Tant que `must_change_password` vaut `true` dans la réponse du login, ouvrir l'écran « Nouveau mot de passe » : `POST /auth/password` avec `current_password`, `password` et `password_confirmation`. Avant ce changement, les appels de mission et de panne répondent **403** `PASSWORD_CHANGE_REQUIRED`.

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
   | Offre | `GET /events/{event}/offers?boarding_point_id=…` | `offer` ← `offer` | `label`, `tagline` |
   | Type de Pass | même appel, `pass_types` de l'offre choisie (seulement `available: true`) | `pass_type` ← `pass_type` | `label`, `price` |
   | Moyen de paiement | `GET /payment-methods` | `method` ← `method` | `label` ; si `requires_msisdn`, demander le numéro qui paie |

2. `POST /orders/quote` à chaque changement de point, d'offre, de type ou de quantité : total frais de paiement compris (2 %).
3. Connexion si besoin, en gardant la sélection.
4. `POST /orders` avec `accept_terms: true` (case « J'accepte les CGV et la politique de confidentialité ») : les places sont **bloquées 15 minutes** (`expires_at`) ; afficher le compte à rebours.
5. `POST /orders/{order}/pay` : avec l'agrégateur **FineoPay** (un seul moyen, `fineopay`, de type `checkout`), `method` peut être omis et aucun numéro n'est demandé. Ouvrir `instructions.redirect_url` dans une vue web : c'est la page de paiement sécurisée FineoPay, où le spectateur choisit Orange Money, MTN MoMo, Moov Money, Wave ou la carte. Ne rien conclure de la fermeture de cette page.
6. `GET /orders/{order}` toutes les 3 secondes, 2 minutes au plus, jusqu'à `payee` (ouvrir « Mes Pass »), `echouee` (autre moyen de paiement) ou `expiree` (recommencer). `a_rembourser` : paiement arrivé trop tard, places revendues, le spectateur est remboursé.
7. `GET /me/passes` : enregistrer chaque `qr_token` sur le téléphone pour afficher le QR **sans réseau**.

Ne jamais considérer un paiement comme réussi à partir du retour de l'écran de paiement : seul le statut de la commande fait foi (webhook signé de l'agrégateur). En local et en recette sans agrégateur (pilote simulé), `instructions.simulator_url` ouvre une page pour accepter ou refuser le paiement ; avec FineoPay, ce champ vaut `null`.

**Après l'achat** : offrir le Pass (`POST /passes/{pass}/transfer` ; l'ancien QR devient invalide, le retirer du téléphone), suivre son bus (`GET /passes/{pass}/trip`, toutes les 15 à 30 s), annuler (`POST /passes/{pass}/cancel`, selon `cancellation`), donner son avis (`review.available`), faire une réclamation (`POST /passes/{pass}/complaints`, suivi dans `GET /me/complaints`).

**Annulation** : jusqu'à 24 h avant le départ aller, Pass non scanné, 8 % du total retenus (3 060 FCFA payés → 2 815 remboursés). Événement reporté : remboursement intégral, sans frais. Afficher les montants de `cancellation` et demander confirmation ; le bouton n'apparaît que si `cancellation.allowed`.

## Processus de paiement (FineoPay)

Paiement d'une commande de bout en bout, de l'écran « Récapitulatif » jusqu'au Pass. Le spectateur paie sur la **page sécurisée FineoPay** (Orange Money, MTN MoMo, Moov Money, Wave ou carte bancaire) ; l'application ne demande ni moyen de paiement ni numéro. Seul le serveur reçoit la confirmation de FineoPay : l'application suit le **statut de la commande**.

| Étape | Qui | Appel | Résultat |
|---|---|---|---|
| 1 | App | `POST /orders` | Commande `CMD-…`, places bloquées 15 min |
| 2 | App | `POST /orders/{reference}/pay` | Lien de la page FineoPay (`redirect_url`) |
| 3 | Spectateur | Page FineoPay dans une vue web | Paiement sur son téléphone ou par carte |
| 4 | FineoPay → serveur | Callback (automatique) | Commande payée, Pass émis |
| 5 | App | `GET /orders/{reference}` | Statut `payee`, codes des Pass |
| 6 | App | `GET /me/passes` | QR codes à enregistrer sur le téléphone |

Toutes les requêtes : `Accept: application/json`, `Authorization: Bearer <token>` (jeton du spectateur), et `Content-Type: application/json` quand il y a un corps.

**Étape 1 · Créer la commande** : `POST /orders`

```http
POST /orders
{"event_id": 5, "boarding_point_id": 12, "offer": "standard", "pass_type": "aller_retour", "quantity": 1, "accept_terms": true}

→ 201
{"data": {"reference": "CMD-ASHKQWCG", "status": "en_attente_paiement", "unit_price": 4000, "subtotal": 4000, "fee_rate": 2, "fee_amount": 80, "total": 4080, "expires_at": "2026-11-30T17:37:04+00:00", "paid_at": null, "…": "…"}}
```

| Variable | Obligatoire | D'où vient-elle | Rôle |
|---|---|---|---|
| `event_id` | oui | `GET /events` → `data[].id` | Événement acheté. |
| `boarding_point_id` | oui | `GET /events/{event}/boarding-points` → `data[].id` | Point de montée ; sa zone fixe le prix. |
| `offer` | oui | `GET /events/{event}/offers` → `data[].offer` | `standard`, `premium` ou `gold`. |
| `pass_type` | oui | même appel → `pass_types[].pass_type` (si `available`) | `aller_retour`, `aller_simple` ou `retour_simple`. |
| `quantity` | oui | saisie | Nombre de Pass, de 1 à 10. |
| `accept_terms` | oui | case à cocher | `true` : CGV et politique de confidentialité acceptées. |
| `beneficiary_phone` | non | saisie | Numéro de la personne à qui le Pass est offert. |

À garder : `data.reference` (identifiant de la commande pour les étapes suivantes), `data.total` (montant affiché), `data.expires_at` (fin du blocage des places : afficher un compte à rebours).

**Étape 2 · Lancer le paiement** : `POST /orders/{reference}/pay`, **sans corps**

```http
POST /orders/CMD-ASHKQWCG/pay

→ 202
{"data": {"reference": "PAY-AODRSKTWYHMC", "status": "en_attente", "amount": 4080,
  "instructions": {"message": "Finalisez le paiement sur la page sécurisée FineoPay : Orange Money, MTN MoMo, Moov Money, Wave ou carte bancaire.",
                   "redirect_url": "https://…fineopay.com/…/checkout", "simulator_url": null}}}
```

| Variable / champ | Rôle |
|---|---|
| `{reference}` | Référence de la commande reçue à l'étape 1 (`CMD-…`). |
| `data.reference` | Référence du paiement (`PAY-…`), à donner au support en cas de problème. |
| `data.amount` | Montant envoyé à FineoPay, en FCFA (total de la commande, frais compris). |
| `data.instructions.redirect_url` | Page de paiement FineoPay : **l'ouvrir dans une vue web** (WebView, Custom Tab, SFSafariViewController). |
| `data.instructions.message` | Texte à afficher au-dessus de la vue web. |

Un nouvel appel à l'étape 2 sur la même commande crée un nouveau lien (après un refus, par exemple). Erreurs : **502** `PAYMENT_PROVIDER_UNAVAILABLE` (FineoPay ne répond pas : proposer « Réessayer ») ; **422** `ORDER_NOT_PAYABLE` (commande expirée ou déjà payée : recommencer à l'étape 1).

**Étape 3 · Paiement sur la page FineoPay** : le spectateur choisit son opérateur et valide (code ou confirmation sur son téléphone, ou 3-D Secure pour la carte). La fermeture de la vue web ne dit **rien** du résultat : passer à l'étape 5 dans tous les cas.

**Étape 4 · Confirmation par FineoPay** : automatique, de serveur à serveur. FineoPay appelle `POST /payments/webhook/fineopay` ; le serveur vérifie le jeton et le montant, marque la commande payée et émet les Pass (SMS et WhatsApp au spectateur). L'application **n'appelle jamais** cette adresse.

**Étape 5 · Suivre la commande** : `GET /orders/{reference}`, toutes les 3 secondes pendant 2 minutes au plus, et dès la fermeture de la vue web.

```http
GET /orders/CMD-ASHKQWCG

→ 200
{"data": {"reference": "CMD-ASHKQWCG", "status": "payee", "paid_at": "2026-11-30T17:24:10+00:00", "passes": ["ET-3011-0512-ABO"], "…": "…"}}
```

| `data.status` | Signification | Action de l'application |
|---|---|---|
| `en_attente_paiement` | Paiement pas encore confirmé | Continuer d'attendre ; après 2 minutes, proposer « Vérifier à nouveau » ou « Payer de nouveau » (étape 2). |
| `payee` | Paiement confirmé, Pass émis | Ouvrir « Mes Pass » ; `data.passes` contient les codes. |
| `echouee` | Paiement refusé ou annulé | Proposer de payer de nouveau (étape 2). |
| `expiree` | 15 minutes dépassées, places libérées | Recommencer la réservation (étape 1). |
| `a_rembourser` | Paiement arrivé après l'expiration, places revendues | Informer : le spectateur est remboursé par ACCES TRANS. |

**Étape 6 · Récupérer les Pass** : `GET /me/passes`. Pour chaque Pass, enregistrer `qr_token` sur le téléphone : le QR s'affiche ensuite **sans réseau** au moment de monter dans le bus. Champs utiles : `code` (ex. `ET-3011-0512-ABO`), `status`, `event` (nom, date, lieu), `outbound` et `return` (point, heure de convocation et de départ de chaque trajet).

**Règles à respecter**

- Ne jamais afficher « Paiement réussi » sur la seule foi de la page FineoPay : seul `status: payee` fait foi.
- Garder la commande en cours (`reference`) si l'application passe en arrière-plan ou redémarre, et reprendre l'étape 5 au retour.
- `GET /payment-methods` renvoie un seul moyen, `fineopay` (`type: checkout`, `requires_msisdn: false`) : inutile d'afficher un choix de moyen de paiement.
- Les remboursements (annulation de Pass, événement annulé) sont traités par ACCES TRANS ; l'application n'a rien à appeler côté FineoPay.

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
| `OTP_RESEND_TOO_SOON` | 429 | Un code vient d'être envoyé : attendre `resend_in` secondes. |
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
| `PASS_NOT_OWNED` | 403 | Ce Pass n'appartient pas au spectateur connecté. |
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
| 13/11/2026 | **Obligatoire** : `POST /orders` exige `accept_terms: true` (CGV et politique de confidentialité) ; liens dans `terms` du détail d'un événement. |
| 13/11/2026 | Annulation et remboursement (`POST /passes/{pass}/cancel`, champs `cancellation` et `refund`), avis et réclamations, API du service technique, réponse 503 `SMS_NOT_SENT`. |
