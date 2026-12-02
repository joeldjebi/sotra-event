Paiement d'une commande de bout en bout, de l'écran « Récapitulatif » jusqu'au Pass. Le spectateur paie sur la **page sécurisée FineoPay** (Orange Money, MTN MoMo, Moov Money, Wave ou carte bancaire), ouverte dans une vue web : l'application ne demande ni moyen de paiement ni numéro. À la fin, FineoPay renvoie la vue web sur notre **adresse de retour** ; l'application la ferme et demande le statut au serveur, qui le **vérifie aussitôt chez FineoPay**. Seul ce statut fait foi.

Les appels de ce menu sont rangés dans l'ordre où l'application les fait : **Étape 1 → Étape 4**, puis les annexes.

| Étape | Écran de l'app | Appel | Résultat |
|---|---|---|---|
| 1 | Récapitulatif → bouton « Payer » | `POST /orders` | Commande `CMD-…`, places bloquées 15 min |
| 2 | (chargement) | `POST /orders/{reference}/pay` | Lien de la page FineoPay (`redirect_url`) |
| 3 | Vue web FineoPay | aucun appel : surveiller l'adresse de la vue web | Retour sur `https://<domaine>/paiement/retour/PAY-…` → fermer la vue |
| 4 | Attente → Succès ou Échec | `GET /orders/{reference}/payment-status` toutes les 3 s | `state` : `pending`, `paid`, `failed` ou `expired` |
| 5 | Mes Pass | `GET /me/passes` (menu « Pass ») | QR codes à enregistrer sur le téléphone |

Toutes les requêtes : `Accept: application/json`, `Authorization: Bearer <token>` (jeton du spectateur), et `Content-Type: application/json` quand il y a un corps.

**Résumé pour l'implémentation**

```text
commande = POST /orders                                   // étape 1
paiement = POST /orders/{commande.reference}/pay          // étape 2
ouvrir vue web sur paiement.instructions.redirect_url     // étape 3
  quand l'adresse commence par https://<domaine>/paiement/retour/ → fermer la vue
  (ou quand le spectateur ferme la vue)
afficher l'écran d'attente                                // étape 4
répéter toutes les 3 s (2 min), puis toutes les 30 s (jusqu'à 10 min) :
  r = GET /orders/{commande.reference}/payment-status
  si r.state == "paid"    → écran Succès, puis Mes Pass (GET /me/passes)   // étape 5
  si r.state == "failed"  → écran Échec, bouton « Réessayer » = étape 2
  si r.state == "expired" → écran Échec, bouton « Recommencer » = étape 1
  si r.state == "pending" → continuer d'attendre
```

**Étape 1 · Créer la commande** : `POST /orders`

Une commande peut réunir **plusieurs Pass de types, d'offres et de points de montée différents**, payés en une fois : les envoyer dans `items`, une ligne par combinaison (10 Pass au total au plus). Côté écran : un panier où le spectateur ajoute des lignes (« + Ajouter à ma commande »), avec `POST /orders/quote` (mêmes champs) pour afficher le total à chaque changement.

```http
POST /orders
{"event_id": 5, "accept_terms": true, "items": [
  {"boarding_point_id": 12, "offer": "premium",  "pass_type": "aller_retour", "quantity": 2},
  {"boarding_point_id": 14, "offer": "standard", "pass_type": "aller_simple", "quantity": 1, "boarding_stop_id": 3}
]}

→ 201
{"data": {"reference": "CMD-ASHKQWCG", "status": "en_attente_paiement", "quantity": 3, "subtotal": 14000, "fee_rate": 2, "fee_amount": 280, "total": 14280,
  "items": [
    {"boarding_point": {"id": 12, "commune": "Yopougon", "place": "Gare Siporex"}, "offer": "premium", "offer_label": "Premium", "pass_type": "aller_retour", "pass_type_label": "Aller-retour", "quantity": 2, "unit_price": 6000, "subtotal": 12000},
    {"boarding_point": {"id": 14, "commune": "Cocody", "place": "Riviera 2"}, "boarding_stop_id": 3, "offer": "standard", "offer_label": "Standard", "pass_type": "aller_simple", "pass_type_label": "Aller simple", "quantity": 1, "unit_price": 2000, "subtotal": 2000}],
  "expires_at": "2026-11-30T17:37:04+00:00", "paid_at": null, "…": "…"}}
```

| Variable | Obligatoire | D'où vient-elle | Rôle |
|---|---|---|---|
| `event_id` | oui | `GET /events` → `data[].id` | Événement acheté (un seul par commande). |
| `items` | oui | panier | Lignes de la commande (1 à 10 Pass au total). |
| `items[].boarding_point_id` | oui | `GET /events/{event}/boarding-points` → `data[].id` | Point de montée de la ligne ; sa zone fixe le prix. |
| `items[].offer` | oui | `GET /events/{event}/offers` → `data[].offer` | `standard`, `premium` ou `gold`. |
| `items[].pass_type` | oui | même appel → `pass_types[].pass_type` (si `available`) | `aller_retour`, `aller_simple` ou `retour_simple`. |
| `items[].quantity` | oui | saisie | Nombre de Pass de la ligne. |
| `items[].boarding_stop_id` | non | `stops` du point | Arrêt du trajet où ces passagers monteront (même prix). |
| `accept_terms` | oui | case à cocher | `true` : CGV et politique de confidentialité acceptées. |
| `beneficiary_phone` | non | saisie | Numéro de la personne à qui **tous** les Pass de la commande sont offerts. |

- **Tout ou rien** : si une ligne n'a plus de place, rien n'est réservé : **409** `CAPACITY_REACHED`, `message` cite l'offre (« Il ne reste que 4 place(s) en Premium. »). Plus de 10 Pass : **422** `QUANTITY_OUT_OF_RANGE`.
- Deux lignes identiques (même point, arrêt, offre et type) sont regroupées.
- **Ancien format toujours accepté** pour une seule ligne : `boarding_point_id`, `offer`, `pass_type`, `quantity` (et `boarding_stop_id`) à la racine, sans `items`. La réponse contient aussi `items` (une ligne).

À garder : `data.reference` (identifiant de la commande pour toutes les étapes suivantes), `data.total` (montant affiché), `data.expires_at` (fin du blocage des places : afficher un compte à rebours).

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
| `data.reference` | Référence du paiement (`PAY-…`) : c'est aussi la fin de l'adresse de retour ; à donner au support en cas de problème. |
| `data.amount` | Montant envoyé à FineoPay, en FCFA (total de la commande, frais compris). |
| `data.instructions.redirect_url` | Page de paiement FineoPay : **l'ouvrir dans une vue web** (WebView, Custom Tab, SFSafariViewController). |
| `data.instructions.message` | Texte à afficher au-dessus de la vue web. |

Un nouvel appel à l'étape 2 sur la même commande crée un nouveau lien (après un refus, par exemple). Erreurs : **502** `PAYMENT_PROVIDER_UNAVAILABLE` (FineoPay ne répond pas : proposer « Réessayer ») ; **422** `ORDER_NOT_PAYABLE` (commande expirée ou déjà payée : recommencer à l'étape 1).

**Étape 3 · Paiement dans la vue web FineoPay** (aucun appel à l'API) : le spectateur choisit son opérateur et valide (code ou confirmation sur son téléphone, ou 3-D Secure pour la carte). À la fin, FineoPay **renvoie automatiquement la vue web** sur :

```text
https://<domaine>/paiement/retour/PAY-AODRSKTWYHMC?reference=TRX…&syncRef=PAY-AODRSKTWYHMC&status=success|failed
```

- **Surveiller chaque adresse chargée par la vue web** (`shouldOverrideUrlLoading` sur Android, `decidePolicyFor navigationAction` sur iOS, `onNavigationStateChange` en React Native, `NavigationDelegate` en Flutter) : dès qu'elle commence par `https://<domaine>/paiement/retour/`, **fermer la vue web** et passer à l'étape 4.
- Le paramètre `status` de cette adresse **n'est pas fiable** (il vient du navigateur) : ne rien afficher d'après lui.
- Si le spectateur ferme la vue avant la fin (bouton retour) : passer aussi à l'étape 4. Le paiement a peut-être abouti.
- Si l'app ne ferme pas la vue, cette adresse affiche une page d'attente qui se met à jour seule, puis « Paiement confirmé » ou « Paiement non abouti ».

**Étape 4 · Suivre le paiement jusqu'au succès ou à l'échec** : `GET /orders/{reference}/payment-status`, dès la fermeture de la vue web, puis toutes les **3 secondes** tant que `state` vaut `pending` pendant 2 minutes, puis toutes les 30 secondes jusqu'à 10 minutes. À chaque appel, le serveur **relit le statut chez FineoPay** (au plus toutes les 10 secondes) : le résultat arrive en général en quelques secondes.

```http
GET /orders/CMD-ASHKQWCG/payment-status

→ 200
{"data": {"state": "paid", "message": "Paiement confirmé : votre Pass est prêt.", "order_status": "payee",
  "payment_reference": "PAY-AODRSKTWYHMC", "failure_reason": null, "passes": ["ET-3011-0512-ABO"], "expires_at": "2026-11-30T17:37:04+00:00"}}
```

| `data.state` | Signification | Écran à afficher |
|---|---|---|
| `pending` | Paiement pas encore confirmé | **Attente** (sablier) avec `message` et « Votre Pass vous sera aussi envoyé par SMS ». Après 10 minutes, laisser quitter l'écran avec « Vérifier à nouveau ». **Ne pas proposer de payer de nouveau** : risque de double paiement. |
| `paid` | Paiement confirmé, Pass émis | **Succès** : `data.passes` contient les codes ; bouton « Voir mes Pass » (étape 5). |
| `failed` | Paiement refusé ou annulé, rien n'a été débité | **Échec** : afficher `message`, bouton « Réessayer » = étape 2 (nouveau lien), tant que `expires_at` n'est pas passé. |
| `expired` | Délai de 15 minutes dépassé, places libérées | **Échec** : bouton « Recommencer » = étape 1. |

Limite : 40 appels par minute et par compte (au-delà, **429** avec `Retry-After`).

**Étape 5 · Récupérer les Pass** : `GET /me/passes` (menu « Pass »). Pour chaque Pass, enregistrer `qr_token` sur le téléphone : le QR s'affiche ensuite **sans réseau** au moment de monter dans le bus. Champs utiles : `code` (ex. `ET-3011-0512-ABO`), `status`, `event` (nom, date, lieu), `outbound` et `return` (point, heure de convocation et de départ de chaque trajet).

**Côté serveur (rien à appeler par l'application)** : FineoPay confirme aussi le paiement directement au serveur (`POST /payments/webhook/fineopay`), et le serveur revérifie seul toutes les 5 minutes les paiements en attente. Il contrôle le montant, marque la commande payée, émet les Pass et les envoie par SMS et WhatsApp. Ainsi, le Pass arrive même si l'application a été fermée pendant le paiement.

**Annexes (facultatif)**

- `GET /orders/{reference}` : détail complet de la commande (`data.status` : `en_attente_paiement`, `payee`, `echouee`, `expiree`, `a_rembourser`). `a_rembourser` : paiement arrivé après l'expiration, places revendues, le spectateur est remboursé par ACCES TRANS.
- `GET /payment-methods` : un seul moyen, `fineopay` (`type: checkout`, `requires_msisdn: false`) ; inutile d'afficher un choix de moyen de paiement.

**Règles à respecter**

- Ne jamais afficher « Paiement réussi » d'après la page FineoPay ou le `status` de l'adresse de retour : seul `state: paid` de l'étape 4 fait foi.
- Garder la commande en cours (`reference`) si l'application passe en arrière-plan ou redémarre, et reprendre l'étape 4 au retour.
- Ne relancer l'étape 2 (nouveau paiement) qu'après `failed` : tant que `state` vaut `pending`, un paiement peut être en cours de confirmation.
- Les remboursements (annulation de Pass, événement annulé) sont traités par ACCES TRANS ; l'application n'a rien à appeler côté FineoPay.
