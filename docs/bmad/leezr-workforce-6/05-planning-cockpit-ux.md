# Workforce 6.0 · 05 — Expériences vivantes : planning, pointage, dossier, cockpit

> **Révision du 2026-11-23** : la référence TramitApp est désormais analysée ([16](16-reference-tramitapp.md)), et les parcours détaillés figurent en [17](17-live-scenarios.md).
> **Prototypes** (développement seulement, données fictives, simulations signalées comme telles) :
> - `/company/design-lab/planning` ;
> - `/company/design-lab/cockpit` ;
> - `/company/design-lab/integrations`.

Toutes les expériences de ce document consomment **le même socle vivant** ([04](04-collaboration-realtime.md)). Aucune ne crée son propre rafraîchissement.

## 1. Planning vivant

### 1.1 Intention

C'est la simplicité de la référence : une grille **collaborateurs × jours**, des créneaux colorés et lisibles d'un coup d'œil, des totaux et la couverture. Elle s'habille du langage premium Leezr V22 (cartes `lzr-card`, typographie, sombre et clair) **sans copier** la charte de TramitApp.

```text
┌ Planning · Semaine 48 · Lyon ▾ · Équipe Livraison ▾ ── ● En direct ── (NA) Nadia consulte ── [✨ Générer] [Publier (3)] ┐
│ Collaborateur        Lun 24   Mar 25   Mer 26   Jeu 27   Ven 28   Sam 29   Dim 30    Heures   │
│ Karim · Chauffeur    [M]      [M]      Repos    [M]      [S]               Repos     40/35 ⚠  │
│ Léa · Chauffeur      [ CP ─────────────────── ]  [M]      [M]                         16/35    │
│ Jules · Chauffeur    ░M░      ░M░      ░Q░      [M]⇄                                  32/35    │
│ Couverture Tournée   2/2 ✓    3/3 ✓    1/2 ⚠    3/4 ⚠    2/2 ✓    1/1 ✓    –                 │
└ ✨ 2 propositions · ⚠ 1 alerte de conformité · ⇄ 1 échange demandé                                   ┘
 [M] publié · ░M░ brouillon · CP congé · ⇄ échange · un clic sur un créneau ouvre ses heures détaillées
```

### 1.2 Comportements

| Comportement | Détail | Socle |
|---|---|---|
| Créneaux colorés | Code court (M, S, N ou abréviation du poste), couleur par poste ou activité ; les heures au survol et au clic (carte de détail : horaires, pause, site, poste, notes, historique) | Données existantes |
| Sites et équipes | Sélecteurs ; la couverture est calculée par site et par poste | `WorkLocation`, `Department` |
| Congés, repos | Bandeaux sur plusieurs jours ; « en attente » en pointillé, « approuvé » en aplat | Événements `leave.*` |
| Totaux | Heures **prévues** et heures **réalisées** (pointages validés, mode A) sur la durée contractuelle **à la date** (`ContractSituation`), avec mini-barre ; dépassement signalé | `ShiftRuleValidator`, temps |
| Remplacements | Remplacement d'un absent par le manager (existant), avec la liste des candidats éligibles (IA niveau 2 en option) | `CreateReplacementShiftUseCase` |
| Présence des autres managers | Avatars en en-tête ; contour de la cellule qu'un collègue consulte ou modifie | Canal de présence |
| Changements instantanés | Une cellule modifiée par un autre clignote brièvement avec « par Paul » | `shift.draft_changed` |
| Glisser-déposer | Déplacement versionné ; une case occupée entre-temps donne une proposition, pas un écrasement | Version par shift |
| Brouillon / publication | Brouillon hachuré ; « Publier (n) » ouvre l'aperçu des salariés prévenus | Instantané de publication |
| Conformité | Alertes calculées par le serveur ; info-bulle « règle + motif + correction possible » | Validateur unique |
| Propositions IA | Panneau « ✨ » avec propositions revalidées ; « Ajouter en brouillon » | IA niveau 2 |
| Validation manuelle | Aucune proposition n'est publiée sans clic humain | — |
| Mode dégradé | Sans « En direct », Publier est désactivé et un bandeau « données possiblement périmées » apparaît | Indicateur honnête |

### 1.3 Appareils

| Appareil | Comportement |
|---|---|
| **Ordinateur** | Grille complète, glisser-déposer, panneau IA latéral, présence |
| **Tablette** (1024) | Grille compacte : code court seulement, heures au toucher ; glisser-déposer par appui long ; panneau IA en tiroir |
| **Mobile manager** | Vue **Jour** par défaut, une ligne par collaborateur ; actions par feuille d'actions ; validation des demandes ; pas de glisser-déposer |
| **Mobile salarié** | « Mon planning » (semaine en cartes) ; « Demander, céder ou échanger » guidé ; notification à la publication |

### 1.4 Échanges et cessions guidés (salarié)

1. Sur un créneau, le salarié choisit « Céder » ou « Échanger ».
2. L'assistant liste **seulement les collègues éligibles** : contrôle légal conforme pour les deux, compétence, disponibilité.
3. Le collègue accepte, puis le manager valide si la politique l'exige.
4. Application versionnée (cas en [17](17-live-scenarios.md) §6).

## 2. Pointage multicanal

### 2.1 Un seul moteur, plusieurs entrées

```mermaid
flowchart LR
  A["App / PWA<br/>(GPS optionnel)"] --> P
  W["Web"] --> P
  K["Borne<br/>PIN · badge · QR employé"] --> P
  Q["QR du site<br/>scanné par le salarié"] --> P
  WA["WhatsApp Business"] --> G["Passerelle messagerie<br/>identité liée · signature · dédup"]
  TG["Telegram (bot)"] --> G
  G --> P["ClockInUseCase / ClockOutUseCase<br/>(existant, moteur unique)"]
  P --> E[("TimeEntry<br/>source · géoposition au pointage")]
  E --> BUS["Bus → présence en direct, écarts, alertes"]
```

| Canal | Identification | Anti-fraude | Statut |
|---|---|---|---|
| Web, app | Session de l'utilisateur | Géozone facultative par site | Existant (`manual`, `mobile`) ; géolocalisation à ajouter |
| Borne | Appareil enregistré par la Company (jeton d'appareil) + PIN ou badge du salarié | PIN limité en essais, photo facultative (décision D-11), borne liée à un site | `kiosk` existe comme valeur ; écran borne à créer |
| QR du site | QR **tournant** affiché sur le site, scanné depuis l'app connectée | Validité courte, lié au site | Nouveau |
| WhatsApp | Numéro **lié et vérifié** au salarié (code à usage unique depuis son espace) | Webhook signé, dédup par identifiant de message, position demandée si la politique l'exige | Nouveau ; fournisseur à qualifier (D-9) |
| Telegram | Compte Telegram lié par lien profond à usage unique | Idem | Nouveau ; option Company (D-9) |

**Règles** :

- La position est relevée **seulement au moment du pointage**, et seulement si la politique du site l'exige. Le salarié est informé ; c'est une décision Market et RGPD (D-11).
- Retards et heures supplémentaires sont calculés **par rapport au créneau planifié**, par le moteur de temps existant.
- Un canal ne crée jamais un pointage par un autre chemin que le cas d'usage. Les canaux sont des **adaptateurs d'entrée**.

## 3. Cockpit RH vivant (fidèle à la référence)

### 3.1 Structure

**En-tête** : « Tableau de bord RH · {site ▾ | Tous les sites} · Aujourd'hui », avec le sous-titre « Ce qui se passe dans votre équipe » et l'**indicateur honnête** (« En direct » ou « Actualisé il y a … »).

| Ligne | Contenu | Interaction sur place | Événements |
|---|---|---|---|
| **Planning · semaine** | Mini-grille, badge « ✨ IA », état « 1 alerte » ou « Conforme à vos règles » | Ouvrir l'alerte → proposition IA → **Valider la proposition** | `shift.*`, `ai.proposal.ready` |
| **Signature électronique** | Derniers contrats « À signer » ou « Signé » | Relancer, ouvrir la preuve | `contract.*` |
| **Congés** | Calendrier compact, jours demandés et validés | **Valider** ou refuser sur place | `leave.*` |
| **Notes de frais** | Dernière note (montant, photo) « À vérifier » ou « Validée » | Valider sur place | `expense.*` |
| **Gestion des temps** | **x/y présents**, avatars, retards ; fil des pointages par canal | Ouvrir le relevé du jour | `time.*` |
| **Paie** | Période, variables prêtes ou manquantes, « n remis » | Ouvrir la pré-paie | `payroll_period.*`, `payslip.*` |
| **Intégrations** | État des connexions, dernière synchronisation, erreurs | Corriger | `integration.*` |
| **Fil d'activité** | Phrases horodatées, origine visible (WhatsApp, IA, Silae…) | Clic vers l'objet | Tous |

**Conclusion du jour** : quand plus rien n'est en attente, le cockpit affiche « Aujourd'hui, tout est à jour · {site} ».

### 3.2 Règles

- **Aucun compteur fictif en production.** Chaque chiffre provient d'une projection serveur ; une ligne sans donnée affiche « — » ou disparaît. Les simulations n'existent que dans les prototypes `devOnly`.
- Le temps réel **n'est pas simulé** dans le produit : seul le socle F1 produit l'affichage « En direct ».

- Chaque ligne **disparaît sans son module ou sans le droit** correspondant : le moteur de widgets existant (ADR-741, 856, 857) s'applique.
- Chaque action sur place appelle **le cas d'usage du module**. Le cockpit n'a pas de logique propre.
- Les projections (présents, complétude, demandes) sont calculées côté serveur et **mises à jour par le bus**. Le client ne les recalcule pas.

## 4. Dossier salarié vivant

- La complétude existante (ADR-858) devient une **projection** recalculée à chaque événement du salarié :
  - `contract.signed` ;
  - `document.validated` ;
  - `payslip.published` ;
  - `leave.approved` ;
  - `expense.approved` ;
  - `communication.delivered`.
- La RH qui consulte la fiche la voit progresser **en direct**.
- Le fil chronologique montre, pour chaque pièce :
  - sa preuve : horodatage qualifié, PDF, ticket photo, remise et ouverture ;
  - son origine : salarié depuis mobile, prestataire de paie, IA, RH.
- Le salarié voit le même dossier, limité à ce qui le concerne, dans son portail.

## 5. Centre de demandes et validations

Il est conservé tel que décrit dans la version précédente : **une boîte unique**, avec les actions des cas d'usage existants. Deux compléments :

- **en direct** : une demande validée par un autre validateur disparaît immédiatement ;
- **escalade** : une demande sans réponse après le délai fixé par la règle passe au niveau suivant ([11](11-notifications-certified-email.md)).
