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

**Étape 4 · Confirmation du paiement** : automatique, côté serveur, l'application n'a rien à appeler. Le serveur vérifie lui-même les transactions FineoPay **toutes les 5 minutes** (et accepte aussi la notification directe de FineoPay sur `POST /payments/webhook/fineopay` quand elle arrive) ; il contrôle le montant, marque la commande payée et émet les Pass (SMS et WhatsApp au spectateur). **Délai habituel : de quelques secondes à environ 7 minutes après le paiement.**

**Étape 5 · Suivre la commande** : `GET /orders/{reference}`, dès la fermeture de la vue web, puis toutes les 5 secondes pendant 2 minutes, puis toutes les 30 secondes jusqu'à 10 minutes. Pendant l'attente, afficher « Paiement en cours de vérification, cela peut prendre quelques minutes. Votre Pass vous sera aussi envoyé par SMS. »

```http
GET /orders/CMD-ASHKQWCG

→ 200
{"data": {"reference": "CMD-ASHKQWCG", "status": "payee", "paid_at": "2026-11-30T17:24:10+00:00", "passes": ["ET-3011-0512-ABO"], "…": "…"}}
```

| `data.status` | Signification | Action de l'application |
|---|---|---|
| `en_attente_paiement` | Paiement pas encore confirmé | Continuer d'attendre. Après 10 minutes, laisser le spectateur quitter l'écran (le Pass arrivera par SMS et dans « Mes Pass ») avec un bouton « Vérifier à nouveau ». **Ne pas proposer de payer de nouveau** tant que le statut est en attente : risque de double paiement. |
| `payee` | Paiement confirmé, Pass émis | Ouvrir « Mes Pass » ; `data.passes` contient les codes. |
| `echouee` | Paiement refusé ou annulé | Proposer de payer de nouveau (étape 2). |
| `expiree` | 15 minutes dépassées, places libérées | Recommencer la réservation (étape 1). |
| `a_rembourser` | Paiement arrivé après l'expiration, places revendues | Informer : le spectateur est remboursé par ACCES TRANS. |

**Étape 6 · Récupérer les Pass** : `GET /me/passes`. Pour chaque Pass, enregistrer `qr_token` sur le téléphone : le QR s'affiche ensuite **sans réseau** au moment de monter dans le bus. Champs utiles : `code` (ex. `ET-3011-0512-ABO`), `status`, `event` (nom, date, lieu), `outbound` et `return` (point, heure de convocation et de départ de chaque trajet).

**Règles à respecter**

- Ne jamais afficher « Paiement réussi » sur la seule foi de la page FineoPay : seul `status: payee` fait foi.
- Garder la commande en cours (`reference`) si l'application passe en arrière-plan ou redémarre, et reprendre l'étape 5 au retour.
- Ne relancer l'étape 2 (nouveau paiement) qu'après `echouee` : tant que la commande est `en_attente_paiement`, un paiement peut être en cours de confirmation.
- `GET /payment-methods` renvoie un seul moyen, `fineopay` (`type: checkout`, `requires_msisdn: false`) : inutile d'afficher un choix de moyen de paiement.
- Les remboursements (annulation de Pass, événement annulé) sont traités par ACCES TRANS ; l'application n'a rien à appeler côté FineoPay.
