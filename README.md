# Atelier du Web — MEC API (plugin WordPress)

Plugin qui expose les informations de **M.E. Calendar** via l'API REST pour l'application de gestion des membres de l'Atelier du Web ([dépôt app](https://github.com/D0cm4c/Gestion-Membres-Inscriptions-de-l-Atelier-du-web)).

⚠️ Conçu pour un **site en production** : lecture seule, aucune écriture en base, hooks REST uniquement, rollback = désactiver le plugin.

## Installation

1. Télécharger le zip (bouton *Code → Download ZIP* ou release) ou zipper ce dossier.
2. WP Admin → **Extensions → Ajouter → Téléverser une extension** → choisir le zip → **Installer** → **Activer**.
3. **Réglages → ADW MEC API** : les modules publics (organisateur, lieu, tarif, places) sont actifs par défaut ; l'endpoint inscriptions est **désactivé** par défaut.

## Modules

| Module | Champ / endpoint | Par défaut | Description |
|---|---|---|---|
| 1 — Organisateur | `mec_organizer` (wp/v2/mec-events) | ✅ actif | Nom, email, tél, site de l'organisateur (postmeta `mec_organizer_id`). |
| 2 — Lieu | `mec_location` (wp/v2/mec-events) | ✅ actif | Nom, adresse, site du lieu (postmeta `mec_location_id`). |
| Tarif | `mec_price` (wp/v2/mec-events) | ✅ actif | Coût brut (`mec_cost`), montant numérique, devise MEC. |
| 3 — Places restantes | `mec_availability` (wp/v2/mec-events) | ✅ actif | Limite lue dans la postmeta **`mec_booking`** (`bookings_limit` + `bookings_limit_unlimited` — vérifié sur le site ; `mec_total_bookings_limit` en repli), vendues, restantes, « Complet ». |
| 4 — Pré-remplissage | script wp_footer | ✅ actif | Pré-remplit le formulaire de réservation MEC à partir de paramètres d'URL `adw_*` (voir ci-dessous). |
| 5 — Inscriptions | `GET /wp-json/adw-mec/v1/inscriptions` | ❌ inactif | Bookings MEC avec **n° de membre** (libellé « membre » ou champ `reg` réglé, défaut **26**). **Server-to-server uniquement**, secret header `X-ADW-Secret`. |
| 6 — Étiquettes | `GET /wp-json/adw-mec/v1/labels` | ✅ actif | Map `event_id` → `{labels, price, location, organizer}` (endpoint public consommé par Gimaweb). |
| 7 — Push Gimaweb | cron 15 min + bouton admin | ❌ inactif | Pousse les bookings modifiés vers `POST /api/bookings/upsert` du serveur Gimaweb (`Authorization: Bearer <secret>`). |

### Module 4 — Pré-remplissage de la modale de réservation

L'application ouvre une page d'événement avec des paramètres `adw_*` :

```
https://atelierduweb.be/formation/xxx/?adw_prenom=Jean&adw_nom=Dupont&adw_email=jean@exemple.be&adw_tel=0470%2000%2000%2000&adw_membre=ADW-1234
```

- Paramètres prédéfinis (mappés sur les champs MEC réels du site, par `data-field-id`) : `adw_prenom`, `adw_nom`, `adw_email`, `adw_membre` (n° de membre, champ 26), `adw_date_naissance` (champ 2, format AAAA-MM-JJ), `adw_adresse` (champ 3), `adw_code_postal` (champ 4), `adw_tel` (champ 5), `adw_genre` (champ 6 : F/M/X/Divers), `adw_statut` (champ 7 : Travailleur.se/Interim/Actiris/Mutuelle/CPAS/Pensionné/Enfant/Etudiant) — et **tout paramètre `adw_<clef>` libre** en repli par libellé.
- Le champ « Nom et Prénom » de MEC est rempli avec « Prénom Nom » fusionnés.
- Si l'URL ne contient pas encore `method=mec-booking-modal`, le plugin l'ajoute par redirection : la **modale s'ouvre directement**, pré-remplie.
- Reconnaissance basée sur le HTML réel du formulaire MEC : nom (`.mec-book-reg-field-name`), e-mail (`.mec-book-reg-field-mec_email`), puis champs personnalisés par libellé (tél, n° de membre, genre, statut, adresse, âge...), sans accents, en mot entier.
- Prend en charge les champs texte, listes déroulantes, boutons radio et cases à cocher (ex. `adw_genre=F` coche l'option « Femme », `adw_statut=Etudiant` sélectionne l'option correspondante).
- L'étape « Participants » est rendue en AJAX : couverte par `MutationObserver` sur `#mec_booking*` + poll de repli (12 s).
- Ne remplit que les champs vides ; jamais le décompte de billets ni les champs système ; déclenche `input` + `change` pour la validation MEC.
- Aucun script chargé si l'URL ne contient pas de paramètres `adw_*` → zéro impact pour les visiteurs normaux.

Test d'acceptation : ouvrir l'URL ci-dessus sur une formation existante, la modale doit s'ouvrir et les champs « Participants » se remplir seuls.

### Endpoint inscriptions

```
curl -H "X-ADW-Secret: VOTRE_SECRET" \
  "https://atelierduweb.be/wp-json/adw-mec/v1/inscriptions?per_page=100"
```

Paramètres : `event_id=<id>`, `since=<AAAA-MM-JJ ou ISO>` (créés/modifiés depuis), `per_page` (défaut 100, max 500), `page` (défaut 1 — pagination réelle, sinon chaque page renvoyait les `per_page` premiers).

Réponse : `{ version, count, items: [ { id, event_id, event_title, first_name, last_name, name, email, count, booked_at, created, modified, status, wp_status, confirmed, verified, member_no, fields } ] }`.

- `status` normalisé en majuscules (contrat miroir Gimaweb) : `CONFIRMED` (`mec_confirmed=1`), `PENDING` (`0`), `CANCELED` (`-1`), `TRASH` (post trash).
- `member_no` : champ `reg` dont l'ID est réglé (défaut 26), ou libellé contenant « membre ».

### Module 5 — Endpoint inscriptions (pull Gimaweb)

Aucun push : le site est hébergé publiquement et Gimaweb est local (aucun port ouvert). C'est **Gimaweb qui tire** : `GET /wp-json/adw-mec/v1/inscriptions?since=…` avec le header `X-ADW-Secret` (même secret que la carte « Secret du plugin ADW MEC API » de Gimaweb, via `POST /api/bookings/sync-pull`).

## Garanties production

- **Lecture seule** : aucune requête `INSERT/UPDATE/DELETE`, aucune table créée (seule l'option `adw_mecapi_settings` est écrite, via les réglages).
- Accroche **`rest_api_init`** uniquement : si un module échoue, seul l'appel API concerné renvoie une erreur ; le front et l'admin restent intacts.
- Toute donnée manquante → `null` propre (jamais d'exception PHP, jamais de `wp_die`).
- Erreur de syntaxe fatale → WordPress désactive le plugin automatiquement (récupération native) — le site reste joignable.
- Fonctions préfixées `adw_mecapi_*` — aucune collision possible.
- Secret comparé en **temps constant** (`hash_equals`).

## Test d'acceptation (après activation)

```
https://atelierduweb.be/wp-json/wp/v2/mec-events?per_page=1&_fields=id,title,mec_organizer,mec_location,mec_price,mec_availability
```

Les 4 objets doivent apparaître dans la réponse JSON.

0.6.3 — nouveau champ REST `mec_dates` sur `mec-events` (occurrences réelles MEC : `mec_start_date` + `mec_in_days` + répétition daily/weekly déroulée, plafond 200). Gimaweb v1.6.12 le prend en priorité sur le texte de l'extrait pour classer les formations.
## Version

0.6.2 — `/inscriptions` : paramètre `page` + `paged` dans la requête WP_Query (pagination réelle ; avant, au-delà de `per_page` résultats, chaque page renvoyait les mêmes). Testé avec les 201 vrais `mec-books` de l'export du 03/12/2026 (Gimaweb v1.6.8 : 3 pages → 201 réservations reçues). `member_no` : détecté par libellé contenant « membre » (ex. « Numéro de membre (Optionnel) »), et la valeur n'est retenue que si elle ressemble à un n° (`^(?:ADW[\s-]*)?\d{3,}$`) — un texte libre (adresse) ne part jamais en `member_no`.
0.6.1 — suppression du module 7 (push vers Gimaweb) : pas de LAN, le site est hébergé ailleurs, Gimaweb ne doit jamais être exposé. La synchro passe exclusivement en pull (endpoint `/inscriptions` + `X-ADW-Secret`).
0.6.0 — réécriture sur la base des exports WXR réels du 03/12/2026 : module 3 lit la limite dans `mec_booking` (et non `mec_total_bookings_limit`, absente du site), module 5 ajoute `first_name`/`last_name`/`confirmed`/`verified` + statut normalisé + n° de membre par champ 26, nouveau module 7 (push cron vers Gimaweb `/api/bookings/upsert`), test de diagnostic 5 des données MEC dans les réglages.
