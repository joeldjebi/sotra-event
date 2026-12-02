Paiement d'une commande de bout en bout, de l'écran « Récapitulatif » jusqu'au Pass. Le spectateur paie sur la **page sécurisée FineoPay** (Orange Money, MTN MoMo, Moov Money, Wave ou carte bancaire) ; l'application ne demande ni moyen de paiement ni numéro. Seul le serveur fait foi : à la fin du paiement, FineoPay renvoie la vue web sur notre **adresse de retour**, et l'application demande le statut au serveur, qui le **vérifie aussitôt chez FineoPay**.

| Étape | Qui | Appel | Résultat |
|---|---|---|---|
| 1 | App | `POST /orders` | Commande `CMD-…`, places bloquées 15 min |
| 2 | App | `POST /orders/{reference}/pay` | Lien de la page FineoPay (`redirect_url`) |
| 3 | Spectateur | Page FineoPay dans une vue web | Paiement, puis retour automatique sur `https://<domaine>/paiement/retour/PAY-…` |
| 4 | FineoPay → serveur | Callback (automatique) | Commande payée, Pass émis |
| 5 | App | `GET /orders/{reference}/payment-status` | `state` : `pending`, `paid`, `failed` ou `expired` |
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

**Étape 3 · Paiement sur la page FineoPay** : le spectateur choisit son opérateur et valide (code ou confirmation sur son téléphone, ou 3-D Secure pour la carte). À la fin, FineoPay **renvoie automatiquement la vue web** sur `https://<domaine>/paiement/retour/PAY-…?reference=TRX…&syncRef=PAY-…&status=success|failed`.

- **Surveiller l'adresse chargée par la vue web** : dès qu'elle commence par `https://<domaine>/paiement/retour/`, fermer la vue web et passer à l'étape 5. Le paramètre `status` de cette adresse **n'est pas fiable** (il vient du navigateur) : ne rien afficher d'après lui.
- Si la vue reste ouverte, cette adresse affiche elle-même une page d'attente qui se met à jour seule, puis « Paiement confirmé » ou « Paiement non abouti ».
- Si le spectateur ferme la vue avant la fin : passer aussi à l'étape 5.

**Étape 4 · Confirmation du paiement** : automatique, côté serveur, l'application n'a rien à appeler. Le serveur vérifie lui-même les transactions FineoPay **toutes les 5 minutes** (et accepte aussi la notification directe de FineoPay sur `POST /payments/webhook/fineopay` quand elle arrive) ; il contrôle le montant, marque la commande payée et émet les Pass (SMS et WhatsApp au spectateur). **Délai habituel : de quelques secondes à environ 7 minutes après le paiement.**

**Étape 5 · Suivre le paiement** : `GET /orders/{reference}/payment-status`, dès le retour (ou la fermeture de la vue web), puis toutes les **3 secondes** tant que `state` vaut `pending`, pendant 2 minutes, puis toutes les 30 secondes jusqu'à 10 minutes. À chaque appel, le serveur **relit le statut chez FineoPay** (au plus toutes les 10 secondes) sans attendre le callback : le résultat arrive en général en quelques secondes. Afficher pendant l'attente : « Paiement en cours de confirmation… Votre Pass vous sera aussi envoyé par SMS. »

```http
GET /orders/CMD-ASHKQWCG/payment-status

→ 200
{"data": {"state": "paid", "message": "Paiement confirmé : votre Pass est prêt.", "order_status": "payee",
  "payment_reference": "PAY-AODRSKTWYHMC", "failure_reason": null, "passes": ["ET-3011-0512-ABO"], "expires_at": "2026-11-30T17:37:04+00:00"}}
```

| `data.state` | Signification | Écran à afficher |
|---|---|---|
| `pending` | Paiement pas encore confirmé | Attente (sablier). Après 10 minutes, laisser quitter l'écran (le Pass arrivera par SMS et dans « Mes Pass ») avec « Vérifier à nouveau ». **Ne pas proposer de payer de nouveau** : risque de double paiement. |
| `paid` | Paiement confirmé, Pass émis | **Succès** : ouvrir « Mes Pass » ; `data.passes` contient les codes. |
| `failed` | Paiement refusé ou annulé | **Échec** : afficher `message` et proposer « Réessayer » (étape 2, nouveau lien). |
| `expired` | Délai de 15 minutes dépassé | **Échec** : places libérées, recommencer la réservation (étape 1). |

`GET /orders/{reference}` reste disponible pour le détail de la commande (`data.status` : `en_attente_paiement`, `payee`, `echouee`, `expiree`, `a_rembourser`).

**Étape 6 · Récupérer les Pass** : `GET /me/passes`. Pour chaque Pass, enregistrer `qr_token` sur le téléphone : le QR s'affiche ensuite **sans réseau** au moment de monter dans le bus. Champs utiles : `code` (ex. `ET-3011-0512-ABO`), `status`, `event` (nom, date, lieu), `outbound` et `return` (point, heure de convocation et de départ de chaque trajet).

**Règles à respecter**

- Ne jamais afficher « Paiement réussi » d'après la page FineoPay ou le `status` de l'adresse de retour : seul `state: paid` de l'étape 5 fait foi.
- Garder la commande en cours (`reference`) si l'application passe en arrière-plan ou redémarre, et reprendre l'étape 5 au retour.
- Ne relancer l'étape 2 (nouveau paiement) qu'après `failed` : tant que `state` vaut `pending`, un paiement peut être en cours de confirmation.
- `GET /payment-methods` renvoie un seul moyen, `fineopay` (`type: checkout`, `requires_msisdn: false`) : inutile d'afficher un choix de moyen de paiement.
- Les remboursements (annulation de Pass, événement annulé) sont traités par ACCES TRANS ; l'application n'a rien à appeler côté FineoPay.
