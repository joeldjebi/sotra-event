# ACCES TRANS — Document de référence technique (équipe web & API)

> **Le Pass en route** · Partenariat ACCES EVENT × compagnies de transport (première compagnie : SOTRA)
> Ce document **complète** le *Cahier des charges développeurs* (CDC, 12 nov. 2026). Il ne le remplace pas.
> Il traduit le CDC en choix techniques, modèle de données, API et algorithmes pour notre équipe.

| Version | Date | Source | Contenu |
|---|---|---|---|
| 0.1 → 0.4 | 2026-11-12 | Présentation, réponses, maquettes mobiles et web | Construction progressive du cadrage |
| **1.0** | 2026-11-13 | **Cahier des charges développeurs** | Alignement complet sur le CDC ; référence pour le développement |

## 0. Ordre de priorité des sources
1. **CDC développeurs** (exigences SP-, CV-, ST-, AD-, CO-, QU-, PR-, WA-, RG-, PA-, NF-) : il fait foi.
2. **Maquettes** (16 écrans) : elles font foi pour la disposition et les libellés (NF-15). Leurs chiffres sont des exemples.
3. **Ce document** : choix techniques et précisions là où le CDC est muet.
4. **Journal des décisions** (§ 12).

Les identifiants du CDC (ex. `RG-08`, `CV-08`) sont repris dans le code (tests, commentaires) pour garder la traçabilité.

---

## 1. Périmètre de notre équipe

| Nous livrons | Hors de notre périmètre |
|---|---|
| **API ACCES TRANS** unique, qui porte toutes les règles de gestion | Apps mobiles spectateur, convoyeur et technique (équipe mobile) |
| **Site web spectateur** responsive (mêmes écrans que l'app, § 4 CDC) | Transport régulier, billetterie d'accès (ACCES TICKETS) |
| **Console ACCES EVENT** (§ 7 CDC) | Points de vente physiques (désactivés en V1, AD-04) |
| **Espace compagnie** : commercial, qualité, exploitation / technique (§ 8 CDC) | |
| **Espace promoteur** (§ 9 CDC) | |
| Intégrations : agrégateur, SMS, push (FCM), cartographie | |
| Bot WhatsApp (§ 10 CDC, **lot 5**) : **reporté sur décision du 12/11, à reconfirmer** (Q-A1) | |

---

## 2. Profils, espaces et authentification

| Profil | Application | Authentification | Portée des données |
|---|---|---|---|
| Spectateur | Site web, app (API), WhatsApp | Téléphone + OTP (inscription ou connexion), ou téléphone + mot de passe dans l'app | Ses commandes et ses Pass |
| Convoyeur | App convoyeur (API) | Téléphone + mot de passe remis par l'exploitation (à changer), appareil enregistré | Ses missions du jour |
| Technicien | App technique (API) | Téléphone + mot de passe remis par l'exploitation (à changer) | Alertes de son équipe et de son secteur |
| Super Admin / opérateur ACCES EVENT | Console | Identifiant + mot de passe + **2FA** | Tout |
| Direction commerciale | Espace compagnie | Mot de passe + 2FA | Sa compagnie |
| Direction qualité | Espace compagnie | Mot de passe + 2FA | Sa compagnie |
| Exploitation / Direction technique | Espace compagnie | Mot de passe + 2FA | Sa compagnie |
| Chef de projet transport | Espace promoteur | Mot de passe + 2FA | Ses événements |

- L'**espace compagnie** est unique : son menu dépend du rôle (§ 8 CDC). Le sélecteur d'événement en haut à droite filtre tous les écrans.
- Le profil « Exploitation compagnie » du CDC (écran « non maquetté ») et la maquette web « Direction technique » (Exploitation en direct, Plan de transport, Bus & affectations, Chauffeurs & convoyeurs, Pannes & interventions, Équipes service technique, PDA & terminaux) sont traités comme **un seul profil** (Q-A2).
- Le chauffeur n'a **pas de compte** : c'est une fiche Personnel (rôle chauffeur).
- Commission, frais et grille tarifaire ne sont **modifiables que dans la console**, et chaque modification est journalisée (règles d'accès § 2 CDC).

---

## 3. Règles de gestion — synthèse et précisions d'implémentation

### 3.1 Pass (RG-01 à RG-05)
- Types : `aller_retour`, `aller_simple`, `retour_simple`. Un Pass = 1 passager + 1 événement + 1 point + 1 offre + 1 ou 2 **segments**.
- Code `ET-AAMM-NNNN-COM` : AAMM = année et mois **de l'événement** ; NNNN = séquence (par événement, à confirmer, Q-B1) ; COM = code commune sur 3 lettres.
- QR = jeton signé **Ed25519** (`sodium_crypto_sign`) qui contient l'identifiant du Pass, l'événement, les segments et une version. L'app convoyeur reçoit la **clé publique** de vérification.
- Chaque segment n'est scanné qu'une fois. Le segment retour reste valable même si l'aller n'a pas été scanné.
- Transfert (« Offrir ») possible tant que l'aller n'est pas scanné. Il crée une **nouvelle version** du jeton ; l'ancien est mis sur liste noire (diffusée dans les manifestes).
- Au retour : n'importe quel bus **du même point et de la même offre**, dans la limite des places.

**Statuts** (machine à états, transitions interdites rejetées) :
`en_attente_paiement` → `valide` | `expire` ; `valide` → `aller_utilise` | `retour_utilise` | `annule` ; `aller_utilise` / `retour_utilise` → `termine` ; `annule` → `rembourse`.
Pour un Pass aller simple, le scan aller mène directement à `termine` (idem pour un retour simple).
L'annulation par le spectateur (RG-19) mène à `annule` → `rembourse`.

### 3.2 Capacité, quotas et bus (RG-08 à RG-10)
- Avant l'ouverture des ventes, la compagnie saisit **par offre** : nombre de bus × places par bus. Capacité de l'offre = bus × places.
- Le **quota est global par offre** (pas par point). La vente d'une offre s'arrête quand sa capacité est atteinte. Pas de surréservation, pas d'heure limite de vente.
- **Blocage de places** pendant 15 min au statut `en_attente_paiement` : verrou atomique (Redis + contrainte en base) pour empêcher toute double vente (NF-05).
- Aller simple et retour simple : vendus seulement s'il reste de la place sur le segment concerné. La capacité est donc suivie **par segment** (aller / retour).
- Après les ventes : **bus nécessaires** par point et par offre = ⌈Pass vendus ÷ places par bus⌉. Ce calcul sert à générer les **missions**.
- Premium et Gold : **bus dédiés**, une seule offre par bus. Un Pass ne monte que dans un bus de son offre.

### 3.3 Prix, frais, commission (RG-06, RG-07, RG-11 à RG-16)
- La zone est **calculée** à partir de la distance du point au lieu : Z1 < 15 km, Z2 de 15 à 25 km, Z3 > 25 km. Le calcul est automatique, avec forçage possible et tracé (Q-B2).
- Prix = grille de l'événement (zone × offre × type de Pass), en FCFA hors frais. Le prix « dès » est le minimum de la grille.
- Frais client = 2 % du prix, acquis à ACCES EVENT. Commission = 10 % du prix hors frais. Part compagnie = 90 %.
- **Taux figés sur chaque vente** : chaque ligne de commande garde prix, taux de frais et taux de commission.
- Montants en **entiers FCFA**, arrondis à l'unité. Exemple de contrôle : 3 000 → frais 60 → total 3 060 → commission 300 → compagnie 2 700.
- Reversement = 90 % de la recette brute hors frais − remboursements, à J + 5 jours ouvrés (calendrier des jours fériés ivoiriens à paramétrer).

### 3.4 Annulation, report, panne (RG-17 à RG-20)
| Cas | Règle | Calcul |
|---|---|---|
| Événement ou départ annulé | Remboursement intégral, frais compris | 100 % du total payé |
| Événement reporté | Pass valable à la nouvelle date ; remboursement sur demande sous 48 h, sans retenue | 100 % |
| Annulation par le spectateur | Jusqu'à 24 h avant le départ aller, Pass non scanné ; remboursement sous 72 h | total − 8 % du total (3 060 → 245 retenus → 2 815) |
| Bus remplacé | Pass transférés automatiquement sur le bus de réserve ; retard tracé | — |

### 3.5 Résultats du scan (CV-08)
| Couleur | Cas |
|---|---|
| **Vert** | Pass valide pour cet événement, ce sens, cette offre, ce bus |
| **Orange** (montée autorisée, tracée) | Valide mais **autre bus** du même point, ou **autre point** |
| **Rouge** + motif | Déjà utilisé · autre événement · offre différente de celle du bus · segment non acheté · annulé / remboursé · falsifié (signature invalide) · ancien QR après transfert |
| Blocage | Bus plein (CV-09) |

### 3.6 Indicateurs (calculs du CDC)
- **À l'heure** : départ réel confirmé (CV-14) ≤ départ prévu + 10 min.
- **Note d'un chauffeur ou d'un convoyeur** : moyenne des avis des passagers de son bus.
- **Bus arrivé** : position GPS dans le périmètre de la zone de dépose, ou arrivée confirmée par le convoyeur. Ses passagers scannés comptent alors comme arrivés.
- **Flux prévu** : départ prévu + **durée de trajet estimée par point**, un champ à saisir par point (Q-B5).
- **Pass refusés** : scans rouges + oranges « mauvais bus » (QU-01).

---

## 4. Architecture et choix techniques

Le CDC recommande « Node.js (NestJS) ou Laravel » et accepte une alternative argumentée pour le web.

| Couche | Choix | Justification |
|---|---|---|
| API | **Laravel 13** (PHP 8.3), REST JSON versionnée `/api/v1`, OpenAPI généré (Scramble) | Proposé par le CDC ; projet déjà initialisé |
| Web (site, console, espaces) | **Laravel uniquement : Blade + Livewire 3 (+ Alpine) + Tailwind**. Pas de framework JavaScript | Décision du 13/11 ; une seule base de code, rendu serveur adapté à la 3G |
| Base de données | **PostgreSQL + PostGIS** (positions, périmètres, distances) | Recommandé par le CDC ; validé le 13/11 |
| Cache, verrous, files | **Redis** + **Laravel Horizon** | Blocage des places, tâches (notifications, réconciliation, reversements) |
| Temps réel | **Laravel Reverb** (WebSocket) | Tableaux de bord jour J, carte, alertes ; repli sur un rafraîchissement ≤ 30 s (NF-06) |
| Authentification | **Sanctum** (jetons mobiles), **Fortify** (web + 2FA TOTP) | NF-03 |
| Rôles | `spatie/laravel-permission` + cloisonnement par compagnie et par promoteur (policies, scopes globaux) | Règles d'accès § 2 CDC |
| Audit | Table d'audit en ajout seul (tarifs, commissions, transferts, remboursements, reversements, droits) | NF-04 |
| PDF / Excel | DomPDF ou Browsershot ; Laravel Excel | QU-05, CO-06, PA-05 |
| Hébergement | Conteneurs Docker, environnements **recette** et **production** séparés | § 13 CDC ; fournisseur à décider (NF-13) |

**Adaptateurs remplaçables** (interface + implémentation simulée en dev et en recette) :
| Service | Implémentation provisoire | Implémentation cible |
|---|---|---|
| Paiement | `FakeAggregator` : succès / échec / attente, webhook signé simulé, réconciliation | Agrégateur ACCES EVENT (documentation à recevoir, PA-01) |
| SMS | Journal + écran de consultation | Passerelle SMS (à choisir) |
| WhatsApp | Journal | API WhatsApp Business / BSP |
| Push | Journal | Firebase Cloud Messaging |
| Cartographie | OpenStreetMap / OSRM (distance, temps) | Google Maps Platform si nécessaire |

---

## 5. Modèle de données (tables principales)

```
companies            id, name, contract_ref, default_commission_rate, payout_account (json), logo
users                id, name, email, phone, password, 2fa, company_id?, promoter_id?, type(web|staff|customer)
staff                id, company_id, role(chauffeur|convoyeur|technicien), name, phone, matricule, team_id?
devices              id, company_id, serial, label, staff_id?, app_version, last_sync_at, revoked_at
tech_teams           id, company_id, code(T1…), type(léger|lourd), sector_id?, status(disponible|en_intervention), last_position (geography)
depots               id, company_id, name, address, position, phone
buses                id, company_id, number, plate, capacity, status(en_service|reserve|en_panne)

promoters            id, name, contacts (json)
venues               id, name, address, position (geography)

events               id, name, venue_id, promoter_id, company_id, transport_lead (name, phone),
                     starts_at, ends_at, doors_open_at, commission_rate, fee_rate, channels (json),
                     status(brouillon|propose|en_negociation|accepte|en_vente|termine|annule|reporte),
                     visual, featured
event_negotiations   id, event_id, author_id, subject(tarifs|volume|autre), message, created_at
event_offer_capacity id, event_id, offer(standard|premium|gold), bus_count, seats_per_bus     ← RG-08
boarding_points      id, event_id, commune, commune_code, place, position, distance_km, zone, zone_forced,
                     depart_aller_at, depart_retour_at, travel_minutes
price_grid           id, event_id, zone, offer, pass_type, price
drop_zones           id, event_id, name, usage(depose|reprise|accueil), time?, perimeter (geography polygon)
sectors              id, event_id, name

missions             id, event_id, bus_id, offer, direction(aller|retour), boarding_point_id,
                     driver_id, conveyor_id, device_id, planned_departure_at, actual_departure_at,
                     arrived_at, status(planifiee|embarquement|en_route|arrivee|incident|terminee),
                     replaced_by_mission_id?
positions            id, mission_id | tech_team_id, recorded_at, location (geography), accuracy   (partitionnée)

customers            id, phone, first_name, last_name, locale
orders               id, customer_id, event_id, channel(web|app|whatsapp|pdv), subtotal, fee_amount, total,
                     fee_rate, commission_rate, status, expires_at
passes               id, order_id, holder_customer_id, passenger_name, offer, pass_type, boarding_point_id,
                     code, token_version, status, price, commission_amount, company_amount,
                     outbound_mission_id?, return_mission_id?
pass_transfers       id, pass_id, from_customer_id, to_phone, created_at
scans                id, pass_id, mission_id, segment(aller|retour|controle), staff_id, device_id,
                     scanned_at, offline(bool), result(vert|orange|rouge), reason, client_uuid (unique)

payments             id, order_id, method(orange|mtn|moov|wave|carte), msisdn, provider_ref, amount, status, raw (json)
refunds              id, pass_id, reason(annulation_evenement|report|client|reclamation), amount, retained_fee, status, mode(api|manuel)
payouts              id, company_id, event_id, gross, refunds, commission, net, due_date, status(calcule|valide|paye), proof

breakdown_alerts     id, mission_id, type, details, photos, location, accuracy, place_label,
                     passengers_on_board, urgency(urgent|normal), status, tech_team_id?, channel(app|sms)
interventions        id, alert_id, number(PN-NNNN), tech_team_id, steps (horodatages), result(repare|remplace|remorquage),
                     diagnosis, parts, duration_min, photos, replacement_bus_id?

reviews              id, pass_id, mission_id, punctuality, comfort, conveyor_courtesy, driver_driving, information, comment
complaints           id, pass_id?, mission_id?, alert_id?, title, description, status(ouverte|en_cours|traitee), handled_by, resolution
messages             id, event_id, author_id, target (json : tous|point|bus|offre), body, channels, recipients_count, status
notifications_log    id, customer_id, channel(push|sms|whatsapp), template, payload, status
audit_logs           id, actor_id, action, subject, before, after, created_at
```

---

## 6. API (`/api/v1`, JSON, Sanctum)

Les chemins reprennent ceux du CDC (§ 13), complétés.

**Spectateur** (site web et app)
| Méthode | Chemin | Exigences |
|---|---|---|
| POST | `/auth/login`, `/auth/otp`, `/auth/register`, `/auth/password/reset`, `/auth/password`, `/auth/logout` | Connexion téléphone + mot de passe ; code SMS pour l'inscription et le mot de passe oublié (avec limitation des tentatives). `/auth/verify` : inscription ou connexion du spectateur par code seul. |
| GET / PATCH | `/me` | SP-01, SP-24 |
| GET | `/events?featured=&q=` | SP-01 à SP-03 |
| GET | `/events/{id}`, `/events/{id}/offers` | SP-04 à SP-05 : points, horaires, types, offres, prix par zone, disponibilité |
| POST | `/orders` | SP-06 à SP-08 : bloque les places 15 min ; `beneficiary_phone` pour un cadeau |
| POST | `/orders/{id}/pay` · GET `/orders/{id}` | SP-09 à SP-13 |
| POST | `/payments/webhook/{provider}` | PA-02 : signature vérifiée, traitement idempotent |
| GET | `/me/passes`, `/passes/{id}` | SP-14 à SP-17, SP-20 |
| POST | `/passes/{id}/transfer` | SP-19, RG-04 |
| GET | `/missions/{id}/live` | SP-18 : position, heure d'arrivée estimée, statut |
| POST | `/passes/{id}/review` · `/passes/{id}/complaints` · `/passes/{id}/cancel` | SP-22, SP-23, SP-25 |
| GET | `/me/complaints` (suivi des réclamations) | SP-23 |
| — | `cancellation` et `refund` dans le détail d'un Pass (montants, date limite, statut du remboursement) | SP-25 |
| GET | `/me/notifications` · POST `/me/devices` | SP-21, jeton FCM |

**Convoyeur**
| Méthode | Chemin | Exigences |
|---|---|---|
| GET | `/me/missions?date=` | CV-01 à CV-03 |
| GET | `/missions/{id}/manifest` | Pass attendus, Pass acceptables au retour (même point et même offre), liste noire, clé publique, version |
| POST | `/scans/sync` | Lot de scans (avec `client_uuid` pour l'idempotence) → résultats et conflits |
| POST | `/missions/{id}/positions` | Lot de positions (une toutes les 15 s) |
| POST | `/missions/{id}/depart` · `/missions/{id}/arrive` · `/missions/{id}/status` | CV-05, CV-14 |
| POST | `/breakdowns` | CV-15 à CV-19 (multipart avec photos) |
| POST | `/sms/inbound/{provider}` | CV-19 : alerte panne en mode dégradé, reçue par SMS au format codé |

**Technicien**
| Méthode | Chemin | Exigences |
|---|---|---|
| GET / PATCH | `/me/team` | ST-01 : disponibilité |
| GET | `/breakdowns?status=open` | ST-02, ST-03 : triées par urgence puis ancienneté, avec distance et temps |
| POST | `/breakdowns/{id}/take` | ST-04 : verrou, réponse 409 si déjà prise |
| GET | `/reserve-buses?near=` | ST-05 |
| GET | `/interventions/{id}` · POST `/interventions/{id}/steps` | ST-08 à ST-11 |
| POST | `/interventions/{id}/close` | ST-12 à ST-16 : en cas de remplacement, transfert de la mission et des Pass |

**Espaces web** : ils passent par des contrôleurs Inertia qui partagent les mêmes services métier. Les rapports sont aussi exposés en API (`GET /reports/sales`, `/reports/quality`, `/reports/arrivals`) pour de futures intégrations (BIG ACCESS).

**Temps réel (Reverb)** — canaux privés :
- `event.{id}.ops` : missions, positions, alertes ;
- `event.{id}.arrivals` : promoteur ;
- `team.{id}` : nouvelles alertes (ST-06).

---

## 7. Algorithmes clés

1. **Réservation** : transaction et verrou Redis `capacity:{event}:{offer}:{segment}`. Le compteur est décrémenté à la création de la commande et relâché à l'expiration (tâche planifiée chaque minute), ou confirmé par le webhook.
2. **Génération des missions** (bouton « Générer le plan » + ajustement manuel) : pour chaque point × offre × sens, ⌈vendus ÷ places⌉ missions, puis affectation des Pass aller dans l'ordre d'achat, en gardant ensemble les Pass d'une même commande. Les achats faits après la génération vont dans la première mission qui a de la place, ou dans une nouvelle mission si la capacité de l'offre le permet.
3. **Manifeste hors ligne** : instantané versionné. L'app télécharge les différences. Au retour, le manifeste contient tous les Pass du point et de l'offre.
4. **Synchronisation des scans** : traitement idempotent par `client_uuid`. Si deux scans du même segment arrivent de deux appareils, le **plus ancien** est retenu et l'autre est marqué en conflit (copie suspectée, NF-01), avec une alerte au tableau de bord.
5. **Transfert après panne** : la mission d'origine passe en `incident`, puis une mission de remplacement est créée (bus de réserve, même convoyeur). Les Pass y sont rattachés, un scan de `controle` est attendu, et les passagers sont notifiés.
6. **Arrivée** : à chaque position reçue, test d'appartenance au périmètre de la zone de dépose (`ST_Within`).
7. **Reversement** : à la clôture de l'événement, calcul du relevé, puis validation dans la console, paiement et dépôt du justificatif.
8. **Réconciliation** : interrogation de l'agrégateur toutes les 5 minutes pour les paiements en attente depuis plus de 2 minutes.

---

## 8. Correspondance avec les lots du CDC

| Lot CDC | Notre contenu (web + API) | Condition de sortie |
|---|---|---|
| 1 — Socle et console | Socle Laravel, authentification (OTP, 2FA), rôles, audit ; console : événements (4 étapes), compagnies, promoteurs, utilisateurs ; paiement simulé + webhook | Événement configuré, vente ouverte, paiement test confirmé par webhook |
| 2 — Vente | Site web spectateur ; API spectateur ; Pass + QR signé ; SMS et notifications (adaptateurs) | Achat complet avec frais de 2 %, Pass reçu |
| 3 — Exploitation jour J | API convoyeur (missions, manifeste, synchronisation, positions, départ) ; génération des missions ; « Suivre mon bus » ; espace Exploitation (plan, affectations, carte en direct) | 500 scans hors ligne synchronisés sans perte ni doublon |
| 4 — Incidents et espaces partenaires | API technique, pannes et remplacement ; espace commercial et espace qualité ; espace promoteur ; avis, réclamations, PDF | Panne simulée traitée jusqu'au remplacement du bus ; indicateurs conformes |
| 5 — WhatsApp et pilote | Bot WhatsApp ; ACCES TICKETS ; reversements complets ; pilote | Bilan J+1 produit |

---

## 9. Écrans à concevoir (non maquettés, livrable « maquettes complémentaires »)
- **Console** : tableau de bord jour J, compagnies, promoteurs, Pass & ventes, reversements, utilisateurs & rôles, annulation / report.
- **Commercial** : événements proposés (fil de négociation), offres & grille (en lecture seule, car modifiables uniquement dans la console), demande par commune, reversements, rapports.
- **Qualité** : avis, réclamations, ponctualité, équipages, bilans du pilote.
- **Exploitation** : plan de transport (capacité par offre, génération des missions), bus & affectations, chauffeurs & convoyeurs, pannes & interventions, équipes, PDA & terminaux.
- **Promoteur** : fiche événement, zones de dépose, historique des messages, bilan.
- **Site spectateur** : Mes Pass, Mon trajet, avis, réclamation, profil, annulation.

---

## 10. Points ouverts

### A. Périmètre
| # | Question |
|---|---|
| Q-A1 | Le **bot WhatsApp** est obligatoire (M) dans le CDC (lot 5), mais il a été reporté le 12/11. Faut-il le garder en lot 5 ? |
| Q-A2 | Profil « Exploitation compagnie » (CDC) = maquette « Direction technique » ? Un seul profil, ou deux (coordination / dépôt) ? |

### B. Règles à préciser
| # | Question |
|---|---|
| Q-B1 | Le numéro NNNN du code Pass est-il séquentiel par événement, par mois ou global ? (4 chiffres = 9 999 au maximum) |
| Q-B2 | **Contradiction CDC** : § 2 « la Direction commerciale gère offres et grille tarifaire », mais les règles d'accès disent « grille modifiable uniquement dans la console ». Proposition : la compagnie propose (négociation), et seule la console enregistre. |
| Q-B3 | **Limite de Pass par commande** (SP-06) : quelle valeur ? Proposition : 10. |
| Q-B4 | Prix aller simple / retour simple : seul Standard Z1 = 2 000 est connu. Les autres prix seront saisis dans la console : est-ce bien le cas ? |
| Q-B5 | Durées de trajet par point (flux prévu) : saisies par l'admin ou calculées par l'outil d'itinéraire ? |
| Q-B6 | Commission « par défaut » de la compagnie (AD-08) reprise automatiquement à la création de l'événement : à confirmer. |

### C. Technique et intégrations
| # | Question |
|---|---|
| Q-C1 | Passer de MySQL à **PostgreSQL + PostGIS**, comme le recommande le CDC ? |
| Q-C2 | Nom de l'**agrégateur de paiement** et date de remise de sa documentation (PA-01). Simulation en attendant. |
| Q-C3 | Fournisseurs **SMS** et **WhatsApp** (BSP) ; numéro court ou long pour le mode dégradé panne par SMS (CV-19). |
| Q-C4 | ~~Pic de commandes par minute à tenir (NF-05).~~ Tranché le 01/12/2026 : **3 000 commandes/min**. |
| Q-C5 | Hébergement : cloud local ou international (NF-13) ? |
| Q-C6 | ~~QR qui change régulièrement dans l'app (NF-02) : retenu ou non ?~~ Tranché le 01/12/2026 : **retenu**, toutes les 30 s. |
| Q-C7 | Système SOTRA existant à connecter (flotte) ? Sinon, saisie manuelle et import Excel des bus et du personnel. |
| Q-C8 | ACCES TICKETS / BIG ACCESS (S, lot 5) : documentation d'API disponible ? |

---

## 11. Données d'essai
Un seeder reproduit l'exemple du CDC : Concert au stade d'Ebimpé, 15/11/2026, 5 points (Yopougon, Abobo, Cocody, Marcory, Plateau), grille Z1/Z2/Z3, bus 12, 27, 08, 33, 19, 41 (réserve), 52 (réserve), équipes T1 et T3. Il sert à la démo et aux tests des calculs (RG-13, RG-19, ponctualité, notes).

---

## 12. Journal des décisions
| Date | Décision |
|---|---|
| 2026-11-12 | Périmètre de l'équipe : web, backoffice et API. Les apps mobiles sont hors périmètre. |
| 2026-11-12 | Paiement et envois (SMS, WhatsApp) **simulés** derrière des adaptateurs, en attendant les fournisseurs. |
| 2026-11-12 | Suivi des bus : GPS (téléphone ou PDA du convoyeur) + statuts manuels. Scan hors ligne obligatoire. |
| 2026-11-13 | **Le CDC développeurs devient la référence fonctionnelle.** Il remplace les propositions faites le 12/11 là où il statue (offres en bus dédiés, quotas par offre, types de Pass, annulation à 24 h avec 8 % de frais, OTP pour le personnel, 2FA sur le web). |
| 2026-11-13 | Stack : **back et front 100 % Laravel** (Blade + Livewire + Tailwind), PostgreSQL/PostGIS, Redis, Reverb, Sanctum, Fortify. Plan d'exécution : [GUIDE_DEVELOPPEMENT.md](GUIDE_DEVELOPPEMENT.md). |
| 2026-11-13 | Profils Exploitation et Direction technique fusionnés en **un seul profil « Exploitation »**. Chauffeur sans compte. |
| 2026-11-13 | Grille : la compagnie **propose** via la négociation, seule la console **enregistre** ; grille verrouillée à l'ouverture des ventes (Q-B2 résolue). |
| 2026-11-13 | WhatsApp maintenu en **lot 5** ; envois WhatsApp simulés dès le lot 2 ; demande d'accès à WhatsApp Business à lancer par ACCES EVENT (Q-A1 résolue). |
| 2026-11-13 | 10 Pass maximum par commande (réglable) ; NNNN = séquence par événement et par commune ; durée de trajet calculée + 30 %, modifiable ; objectif de charge 300 commandes par minute ; commission par défaut reprise de la fiche compagnie (Q-B1, B3, B5, B6, C4 résolues). |
| 2026-11-13 | Pilote : agrégateur, SMS et WhatsApp simulés jusqu'à réception des accès ; cloud international (Europe de l'Ouest) ; flotte SOTRA importée par Excel ; QR fixe signé, sans rafraîchissement (Q-C5, C6, C7). |
| 2026-11-13 | Zones (RG-06) : calculées sur la distance **à vol d'oiseau** (PostGIS) en attendant l'outil d'itinéraire ; bornes : < 15 km, 15 à 25 km inclus, > 25 km ; forçage justifié possible. |
| 2026-11-13 | Événement verrouillé (informations, points, grille, taux) dès sa proposition à la compagnie ; à nouveau modifiable pendant une négociation. La publication (canaux, zones de dépose, visuel) reste modifiable. |
| 2026-11-13 | Zones de dépose et de reprise : cercle centre + rayon (150 m par défaut) ; au moins une zone de dépose et une de reprise avant l'ouverture des ventes. |
| 2026-11-13 | La compagnie peut fixer bus × places par offre dès la proposition, et jusqu'à l'ouverture des ventes. |
| 2026-11-24 | **Applications mobiles : connexion par téléphone + mot de passe** (remplace la connexion par code SMS seul). Spectateur : inscription et mot de passe oublié par code SMS. Convoyeur et technicien : mot de passe initial généré par l'exploitation, à changer à la première connexion. Le site web spectateur garde la connexion par code SMS. |
| 2026-11-24 | Spectateur : la connexion par code SMS seul (`/auth/otp` + `/auth/verify`) reste une méthode officielle d'inscription et de connexion, à côté du mot de passe. Elle est fermée au personnel, qui se connecte par mot de passe. |
| 2026-11-24 | Connexion du spectateur par code SMS : la réponse indique l'écran suivant (`next_step` : `complete_profile` ou `home`) ; les informations personnelles (prénom, nom, e-mail facultatif) s'enregistrent par `PUT /me/profile`. |
| 2026-11-24 | Register / login par OTP : `/auth/verify` connecte un spectateur inscrit (`status: logged_in`) ; pour un nouveau numéro, il ne crée pas de compte et remet un jeton d'inscription (15 min, usage unique). `POST /auth/register/complete` crée le compte avec prénom, nom et e-mail facultatif, puis connecte automatiquement. |
| 2026-11-26 | **Lignes par défaut** de la compagnie (espace compagnie › Lignes par défaut) : pour chacune des 13 communes d'Abidjan, lieu d'embarquement habituel et bus par offre ; places par bus par offre au niveau de la compagnie. Une compagnie qui a des lignes **accepte d'office** : « Valider l'événement » le fait passer directement à « Accepté » ; capacité d'une offre = bus des communes desservies × places par bus ; ajustable ensuite dans le plan de transport. L'étape 2 peut reprendre ces lignes comme points d'embarquement (horaires proposés, modifiables). |
| 2026-11-26 | Lignes par défaut : **plusieurs lieux d'embarquement par commune**, chacun vers une **destination** (un lieu d'événement, ou tous les lieux) avec ses bus par offre. Seules les lignes vers le lieu de l'événement (ou sans destination) s'appliquent : acceptation d'office, points repris, capacité = bus des lignes reprises comme points × places par bus. Le point d'embarquement garde la ligne dont il est issu. |
| 2026-11-30 | Un point d'embarquement saisi à la main est **rattaché automatiquement** à la ligne de la compagnie de la même commune la plus proche (moins de 500 m) desservant le lieu : ses bus comptent dans la capacité. La capacité encore vide est reprise des lignes à l'ouverture de la vente. L'admin gère aussi les lignes d'une compagnie (Compagnies › ⋯ › Lignes de bus par défaut). |
| 2026-11-30 | L'admin modifie **toutes les informations d'un événement à tout moment** (informations, points, grille, publication), y compris après proposition, acceptation ou ouverture de la vente. Garde-fous : la compagnie ne change plus après la proposition ; un point avec des commandes ne se supprime pas (passer par « Annuler ou reporter ») ; une offre vendue ne se désactive pas. Les Pass vendus gardent leur prix ; les spectateurs ne sont prévenus que via « Annuler ou reporter ». |
| 2026-11-30 | **Catégories d'événements** gérées par l'admin (Catégories) ; chaque événement en a une (les existants rangés dans « Autre »). Une catégorie utilisée se désactive au lieu d'être supprimée. API mobile : `GET /categories` et filtres facultatifs de `GET /events` (catégorie, période, commune, lieu, offre, prix maximal, mis en avant). |
| 2026-11-30 | L'admin fixe **bus × places par offre** dans l'éditeur (étape 3, sous la grille), à tout moment, y compris en vente : jamais sous les places déjà vendues. Vide, la capacité vient des lignes par défaut de la compagnie (proposition reprenable en un clic) ou de la compagnie (Plan de transport, avant la vente). |
| 2026-11-30 | **Offres** gérées par l'admin (Offres) : nom affiché, description, ordre et activation de Standard, Premium et Gold. Les codes restent fixes (pas de création ni de suppression d'offre). Une offre désactivée n'est plus proposée pour un nouvel événement ; les événements qui l'ont la gardent. Au moins une offre reste active. |
| 2026-11-30 | **Flotte** : chaque bus a un type (minibus, midibus, bus standard, articulé, autocar), des équipements (climatisation, accès PMR, Wi-Fi, prises USB, toilettes), une marque, un modèle et une année, saisis ou importés (colonnes facultatives). Sa gamme porte le nom de l'offre réglé par l'admin. Le Plan de transport et l'éditeur admin **avertissent** (sans bloquer) quand les bus demandés pour une offre dépassent les bus de cette gamme en service ou en réserve, ou quand les places par bus dépassent celles du plus grand bus de la gamme. |
| 2026-11-30 | L'admin **renseigne la flotte d'une compagnie** (Compagnies › ⋯ › Flotte de bus : saisie et import Excel), comme ses lignes par défaut. Quand une compagnie n'a encore saisi aucun bus, l'avertissement le dit (« n'a pas encore saisi sa flotte ») et propose un lien « Renseigner la flotte ». |
| 2026-11-30 | L'admin gère **tous les éléments opérationnels d'une compagnie** depuis Compagnies › ⋯ (lignes, flotte, dépôts, chauffeurs et convoyeurs, équipes techniques, terminaux), avec les écrans de l'espace compagnie cloisonnés sur la compagnie choisie. Page **Documentation** (console) : guide de création d'un événement complet et de mise en service d'une compagnie, état de préparation de chaque compagnie et de chaque événement à venir, avec un lien vers chaque élément manquant. |
| 2026-11-30 | **Bus et places par offre facultatifs** : on connaît le besoin vers J-2. La vente s'ouvre sans eux ; une offre sans capacité se vend sans limite de places (`remaining: null`). Une fois fixée (admin à l'étape 3, lignes par défaut à l'ouverture, ou compagnie dans son Plan de transport, vente ouverte comprise), la vente s'arrête à la capacité, jamais sous les places vendues. Les missions se génèrent avec les places par bus de la compagnie si celles de l'événement ne sont pas fixées. |
| 2026-11-30 | Côté compagnie, le **détail d'un événement est une page entière** (`/compagnie/evenements/{id}`) : informations, carte (lieu, points, zones), offres et capacité avec ventes et avertissements de flotte, points avec Pass vendus, grille, conditions financières, ventes, transport (missions, affectations), contacts, échanges ; accepter et négocier s'y font. Côté admin, à la création d'un événement, la compagnie est choisie d'office s'il n'y a qu'une compagnie active ; sinon l'admin la choisit. |
| 2026-11-30 | **Agrégateur FineoPay** (compte TOO AUTO), sur le modèle de l'intégration TOO AUTO : lien de paiement hébergé (`checkout-link`, en-têtes `businessCode` et `apiKey`, `syncRef` = référence PAY-…), où le spectateur choisit son opérateur ; confirmation par callback sur `/api/v1/payments/webhook/fineopay`, protégé par un jeton partagé, montant vérifié, traitement idempotent. FineoPay ne documente ni statut ni remboursement : pas de réconciliation (une commande non confirmée expire, un paiement tardif part en remboursement) et remboursements manuels. Activation : `PAYMENT_DRIVER=fineopay` ; le simulateur disparaît. |
| 2026-12-01 | Adresse FineoPay : `https://api.fineopay.com/api/v1/business/dev` (le compte est inconnu sur `dev.fineopay.com`). Commande `php artisan payments:confirm PAY-… --operator-reference=TRX…` (ou `--refuse --reason=…`) pour valider ou refuser à la main un paiement resté en attente, après vérification dans le tableau de bord FineoPay : même traitement qu'une confirmation de l'agrégateur, tracé dans le journal d'audit. |
| 2026-12-01 | **Vérification automatique FineoPay** (les callbacks n'arrivent pas, compte partagé avec TOO AUTO) : la réconciliation (toutes les 5 minutes, paiements en attente depuis 2 minutes) lit `GET /transactions?page=&limit=50` (le plus récent d'abord, 10 pages au plus) et retrouve nos paiements par la référence PAY-… placée à la fin du titre du lien de paiement ; montant vérifié ; `success` → payé (référence TRX gardée), échec → en échec, sinon toujours en attente. |
| 2026-12-01 | Éditeur d'événement : **bus et places par offre** passent dans un **5e onglet « Bus et places »**, après « Canaux & publication », entièrement facultatif. Le **chef de projet transport** n'est plus un champ : il est repris d'office du promoteur choisi (premier chef de projet transport actif, à défaut son administrateur) ; sans chef de projet chez le promoteur, l'éditeur le signale et la proposition reste bloquée. |
| 2026-12-01 | **Pass dans Apple Wallet et Google Wallet**, sur le modèle de dashboard_structure (même configuration, valeurs reprises telles quelles en attendant un compte propre) : .pkpass signé (PKCS#7, certificat Pass Type ID + WWDR) téléchargé par lien signé versionné, et lien « Enregistrer dans Google Wallet » (JWT RS256 du compte de service, objet générique de la classe existante). Le QR est le jeton signé du Pass : scannable par les convoyeurs, invalidé par un transfert. API : `wallet.apple_url`, `wallet.google_url` ; boutons sur le site. |
| 2026-12-01 | **Plateforme web de l'app** (site spectateur) : style Apple sobre et premium, un seul accent bleu nuit `#0a2540` (le backoffice garde l'orange) ; accueil avec catégories et filtres (période, commune de départ, offre, prix maximal, comme `GET /events`), cartes avec visuel ; fiche événement enrichie (visuel, informations, carte des départs et zones de dépose) ; page « Mes réclamations » ; **PWA** installable (manifeste, icônes, service worker) : pages du site en réseau d'abord avec copie locale, Pass à venir gardés hors ligne avec leur QR, page /hors-ligne, cache effacé à la déconnexion. |
| 2026-12-01 | **Partager un Pass** (en plus d'« Offrir ») : le détenteur le garde et une personne choisie par son numéro le voit aussi, avec le même QR (un passage par trajet) ; une personne à la fois ; sans compte, elle reçoit un compte en attente et est prévenue par SMS et WhatsApp (lien du Pass, invitation à installer l'app) et retrouve le Pass en se connectant avec ce numéro ; seul le détenteur partage, offre, annule ou arrête le partage ; offrir met fin au partage ; une réclamation déposée par la personne est à son nom. API : `POST`/`DELETE /passes/{pass}/share`, champs `ownership` et `sharing` ; site : bouton Partager, mention « Partagé par / avec ». |
| 2026-12-01 | Renvoi d'un code OTP : délai minimal de 60 s appliqué par le serveur (API et site) ; l'erreur `OTP_RESEND_TOO_SOON` donne les secondes restantes (`retry_after`, en-tête Retry-After) ; le site affiche un compte à rebours et n'envoie pas de nouveau SMS avant la fin du délai. |
| 2026-12-01 | **Code OTP passe-partout** (`OTP_MASTER_CODE`, ex. 019999) accepté **uniquement** pour les numéros de test listés dans `OTP_MASTER_PHONES` (comptes de démonstration, revue des stores) : aucun SMS envoyé à ces numéros, chaque connexion tracée (journal et audit `otp_master_code_used`) ; refusé pour tout autre numéro ; désactivé si la variable est vide. |
| 2026-12-01 | **Pass offert** (achat pour un bénéficiaire ou transfert) : l'acheteur ou l'ancien détenteur garde le Pass dans ses Pass, en consultation seule et **sans QR** (il ne peut plus le faire scanner), avec « Offert à … » ; le bénéficiaire voit « Offert par … » (nom et numéro), aussi dans le SMS. API : `ownership: gifted`, champ `gift`. |
| 2026-12-01 | **Étapes du trajet signalées par le convoyeur** (API seulement, l'app est faite par l'équipe mobile) : 0 départ du dépôt (statut `vers_point`), 1 bus au point / embarquement (le 1er scan vaut cette étape), 2 départ, 3 arrivée (aussi par GPS) ; à l'aller comme au retour. Chaque étape prévient les passagers concernés par leur Pass (bus, ou point + offre + sens acheté ; ni annulés ni remboursés ; une fois par personne et par étape), avec l'heure estimée (GPS, sinon horaires) : notification à chaque étape, SMS pour « bus au point » et « bus parti sans vous » ; la personne qui partage le Pass et l'acheteur d'un Pass offert reçoivent la notification. Envoi en tâche de fond. |
| 2026-12-01 | **Points d'arrêt (PA)**, facultatifs : l'admin ajoute à chaque point d'embarquement des arrêts du bus jusqu'au lieu (nom, position, minutes après le départ, au plus la durée du trajet ; étape 2, bouton « Arrêts »). Même prix et même QR que le point (scan vert), pas de quota par arrêt. Le spectateur les voit avant l'achat (site, API) et choisit facultativement son arrêt à l'achat ou ensuite, jusqu'au départ du bus aller (détenteur ou personne avec qui il partage). Alertes : heure de passage à son arrêt au départ du dépôt et du point, puis « bus bientôt à votre arrêt » détecté par GPS (1,5 km, notification + SMS, une fois) ; ni « bus au point » ni « parti sans vous » pour lui. Le convoyeur voit les passagers attendus à chaque arrêt. Au retour, le bus repasse par les arrêts (dépose possible, affichée dans « Mon trajet »). Arrêt supprimé : les spectateurs qui l'avaient choisi montent au point. |
| 2026-12-01 | **Personnel de l'app pro** (convoyeurs, techniciens ; mêmes règles) : créé par la compagnie (nom, prénoms, téléphone) avec un mot de passe de **exactement 8 chiffres** saisi ou généré par la compagnie (suites évidentes refusées), envoyé par SMS avec l'identifiant, masqué dans le journal des SMS ; si le SMS échoue, affiché une fois à l'écran. Changement proposé à la première connexion mais facultatif (`password_change_suggested`) ; changement et « mot de passe oublié » en 8 chiffres. Les chauffeurs n'ont pas d'accès. **Affectation** : un bus, un convoyeur par mission ; elle peut changer dans la journée et chaque changement est historisé (avant, après, par qui, quand), visible dans « Bus & affectations › Historique ». |
| 2026-12-01 | **QR tournant (NF-02)** : le QR du Pass change toutes les **30 s** (TOTP RFC 6238, HMAC-SHA1, 8 chiffres, secret propre à chaque Pass, renouvelé quand le Pass est offert) : `<jeton signé>.<horodatage>.<code>`, calculé par l'app, le site (même hors ligne) et Google Wallet. Au scan (en ligne et hors ligne via le manifeste) : code accepté à une période près de l'heure du scan ; code périmé ou QR fixe de l'app (capture d'écran) refusé en rouge `qr_expire` ; QR fixe d'Apple Wallet (qui ne sait pas faire tourner un QR, marqué `w`) et code saisi à la main acceptés en **orange** (« vérifier la pièce »). Variable `QR_ROTATION_REQUIRED` (true) pour la transition. |
| 2026-12-01 | **Pic de commandes (NF-05) : 3 000 commandes/min.** Pool PHP-FPM réglé (32 processus au lieu de 5 par défaut, `PHP_FPM_MAX_CHILDREN`), catalogue public servi depuis un cache Redis de 10 s (places restantes avec quelques secondes de retard ; la commande revérifie toujours), places restantes calculées en une requête au lieu de neuf par offre, travail réduit sous le verrou de l'offre, limite sans connexion portée à 3 000 appels/min par IP (CGNAT des opérateurs mobiles). Mesuré en local (portable, base Docker plus lente que la prod) : **3 093 commandes/min**, p95 535 ms, 2 800 places vendues sur 2 800 et 200 refus « complet », aucune survente ni erreur ; avant : 1 689/min, p95 2,3 s. |
| 2026-12-01 | **Documentation séparée** : app spectateur `/docs/api` (guide `resources/docs/api-guide.md`) et app pro, convoyeurs et techniciens, `/docs/api-pro` (guide `resources/docs/api-guide-pro.md`, Swagger `/docs/swagger-pro`) ; la connexion figure dans les deux. Export : `php artisan api:docs` (openapi.json et openapi-pro.json). |
| 2026-12-01 | **Notifications push réelles (Firebase Cloud Messaging, API HTTP v1)**, pour l'app spectateur et l'app pro : chaque app enregistre le jeton FCM du téléphone (`POST /me/devices`, retiré à la déconnexion, transféré si un autre compte se connecte sur le même téléphone) ; envoi à tous les téléphones du destinataire, priorité haute et son ; jetons désinstallés supprimés ; chaque envoi tracé (sent, no_device, failed) sans jamais bloquer une étape de mission ou un paiement ; champ `type` dans les données de chaque notification. Configuration : `PUSH_DRIVER=fcm`, compte de service Firebase (`FIREBASE_SERVICE_ACCOUNT_PATH`). Diagnostic : `php artisan push:test <numéro> [--staff]`. |
| 2026-12-01 | **Suppression définitive d'un événement** (super administrateur seulement, liste des événements) : efface l'événement et tout ce qui lui est lié, y compris les ventes payées (commandes, Pass, paiements, remboursements, reversements, missions et leurs scans, positions, pannes, points et arrêts, offres, grille, zones, avis, réclamations, messages, visuel) ; comptes des spectateurs conservés. Garde-fous : récapitulatif de ce qui sera effacé (Pass payés, montant encaissé…), nom de l'événement à retaper, récapitulatif conservé dans le journal d'audit (`event_deleted`). Les spectateurs ne sont ni prévenus ni remboursés (« Annuler ou reporter » pour cela). |
| 2026-12-02 | **Grille tarifaire sans contrainte entre les prix** : la règle RG-07 (trajet simple supérieur à la moitié de l'aller-retour, sans le dépasser) est retirée, ainsi que l'obligation de saisir l'aller-retour avant un prix simple. Restent : montant entier d'au moins 1 FCFA, aller-retour obligatoire dans les zones qui ont un point d'embarquement. |
| 2026-12-02 | **Historique des Pass** (app et site, onglet « Passés ») : Pass utilisés, transférés à quelqu'un d'autre, annulés, remboursés ou d'un événement terminé, avec le motif, les heures de scan et, pour un transfert, le bénéficiaire. « À venir » ne contient plus que les Pass encore utilisables. API : `GET /me/passes?status=history`, champ `history`. |
| 2026-12-02 | **App convoyeur, version web** (`/pro`, PWA installable) : même parcours que l'app mobile, uniquement par l'API pro (connexion 8 chiffres, missions du jour, étapes du trajet, scan caméra ou code saisi, liste d'embarquement, panne, mot de passe). Hors ligne dès la v1 : manifeste téléchargé, contrôle local avec les mêmes règles que le serveur (signature Ed25519, code tournant, couleurs), scans et positions mis en file puis envoyés au retour du réseau. Limites du navigateur : lecture caméra par le détecteur intégré (Chrome Android ; sinon saisie du code), GPS seulement page ouverte (écran gardé allumé), pas de notification push. Réservée aux convoyeurs ; techniciens plus tard. Manifeste : nouveau champ `outbound_mission_id`. |
| 2026-12-02 | **Affectation simplifiée** : chaque bus a son convoyeur et son chauffeur habituels (Flotte, un seul bus par personne). Sur « Bus & affectations », on choisit seulement le bus de chaque départ, ou « Affecter automatiquement » (bus libres de la gamme de l'offre, assez grands) : l'équipage habituel suit le bus. Remplacement ponctuel possible par départ, historisé. Le chauffeur devient facultatif : un départ est prêt avec un bus et un convoyeur. |
| 2026-12-02 | **Retour de paiement FineoPay** (doc devsandbox du 02/12) : `redirectUrl` = `/paiement/retour/PAY-…` avec `autoRedirect`. Le `status` de l'adresse n'est jamais cru : le serveur relit la transaction (`GET /transactions/{reference}`, acceptée seulement si son `syncRef` ou son titre désigne ce paiement, sinon recherche dans la liste). Page d'attente qui passe seule au succès ou à l'échec ; API `GET /orders/{order}/payment-status` (`pending`, `paid`, `failed`, `expired`) ; vérification chez FineoPay au plus toutes les 10 s par paiement, en plus du callback et de la réconciliation. |
| 2026-12-02 | **Commande à plusieurs lignes** : une commande (un événement) peut réunir plusieurs Pass de types, d'offres et de points de montée différents, 10 Pass au total, un seul paiement. Lignes dans `order_items` (prix, frais, commission figés par ligne) ; la commande garde la première ligne dans ses colonnes et le total des Pass dans `quantity`. Capacité vérifiée par offre et par sens sur l'ensemble des lignes, tout ou rien. Un seul bénéficiaire possible par commande (Pass offert). Site : panier « + Ajouter à ma commande ». |
