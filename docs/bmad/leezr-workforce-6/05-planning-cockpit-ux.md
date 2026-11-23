# Workforce 6.0 · 05 — Planning collaboratif et cockpit RH

> **Référence visuelle** : la mission cite une capture TramitApp, mais **aucune image n'était jointe au message**. La proposition se fonde sur les éléments décrits dans la mission : grille salariés × jours, créneaux colorés, totaux, congés, repos. La capture reste à fournir pour une validation fine (point ouvert Q-1).
> **Prototype** : `/company/design-lab/planning`, en développement uniquement, avec des données fictives (voir [README](README.md#prototypes)).

## 1. Planning collaboratif

### 1.1 Ce qui existe et que l'on garde

- Quatre vues : Semaine, Jour, Postes, Mois (ADR-735), avec un état partagé.
- Brouillon, puis publication explicite ; annuler et rétablir côté serveur.
- Remplacements.
- Modèles de semaine.
- Couverture par catégorie.
- Contrôles légaux déterministes (`ShiftRuleValidator`).
- Repli automatique au-delà de 60 collaborateurs.

### 1.2 Ce que 6.0 ajoute à la vue Semaine (sans nouveau moteur)

```text
┌──────────────────────────────────────────────────────────────────────────────────────┐
│ Planning · Semaine 48  ◀ ▶   [Semaine|Jour|Postes|Mois]   ● Nadia édite aussi   Publier (12) │
├──────────────┬────────┬────────┬────────┬────────┬────────┬────────┬────────┬────────┤
│ Collaborateur│ Lun 24 │ Mar 25 │ Mer 26 │ Jeu 27 │ Ven 28 │ Sam 29 │ Dim 30 │ Total  │
├──────────────┼────────┼────────┼────────┼────────┼────────┼────────┼────────┼────────┤
│ Karim M.     │▓06–14▓ │▓06–14▓ │ Repos  │▓06–14▓ │▓14–22▓ │        │ Repos  │ 32h/35 │
│ Chauffeur    │ Tournée│ Tournée│        │ Tournée│ ⚠ 11h  │        │        │ ▂▃▅    │
│ Léa R.       │ Congé ─────────────────► │▓08–16▓ │▓08–16▓ │        │        │ 16h/35 │
│ Jules P.     │▒07–15▒ │▒07–15▒ │▒07–15▒ │ ⇄ échange demandé │       │        │ 24h/35 │
├──────────────┼────────┼────────┼────────┼────────┼────────┼────────┼────────┼────────┤
│ Couverture   │ 4/4 ✓  │ 3/4 ⚠  │ 4/4 ✓  │ 2/4 ✗  │ 4/4 ✓  │ 1/1 ✓  │  –     │        │
└──────────────┴────────┴────────┴────────┴────────┴────────┴────────┴────────┴────────┘
 ▓ publié  ▒ brouillon  ⚠ contrôle légal (repos 11 h non respecté)  ⇄ demande d'échange
 Suggestions IA (2) ▸ « Jeudi : proposer Antoine (disponible, compétent Tournée) »
```

| Élément | Source | Nouveau ? |
|---|---|---|
| Couleur des créneaux par activité ou poste | `ScheduledActivity`, `JobRole` | Couleur portée par le poste (donnée existante) |
| Hachures de brouillon, aplat une fois publié | `Shift.status` | Rendu seulement |
| Bandeau congé ou repos sur plusieurs jours | `LeaveRequest` approuvée, repos issu des règles | Rendu seulement |
| Total hebdomadaire et écart au contrat | `EmploymentContract` + `ShiftRuleValidator` | Calcul existant, nouvel affichage |
| Ligne de couverture | `CoverageRequirement` | Existante (Postes), ramenée dans la vue Semaine |
| Glisser-déposer | `move_shift` (`PlanningOperation::TYPE_MOVE`) | Existant ; ajout de `expected_version` |
| Présence « Nadia édite aussi » | Reverb (D-5) | **Nouveau** (lot 1) |
| Badge de conflit, puis écran de résolution | 409 ([04](04-collaboration-realtime.md)) | **Nouveau** (lot 1) |
| Échanges de shifts entre pairs | — | **Nouveau** (lot 4, D-1) |
| Panneau « Suggestions IA » | Passerelle IA + `CoverageRequirement` | **Nouveau** (lot 11) ; propositions uniquement |
| Bouton « Publier (12) », avec le nombre de changements | Publication existante + version de la semaine | Contrôle de version ajouté |

### 1.3 Règles d'interaction

- **Contrôle légal bloquant ou avertissant** : il est calculé par le serveur, et le client se contente d'afficher la règle et le motif.
- **Publication** : affiche un aperçu des notifications (« 7 salariés seront prévenus »), puis la confirmation.
- **Échange entre pairs** :
  1. le salarié A propose ;
  2. le salarié B accepte ;
  3. le contrôle légal s'applique aux deux ;
  4. le manager valide si la politique l'exige ;
  5. le planning et les notifications sont mis à jour.
- **Mobile** : la vue Jour par défaut, sans glisser-déposer ; les actions passent par une feuille d'actions.

## 2. Cockpit RH unifié

### 2.1 Principe : aucun nouveau moteur

Le cockpit est une **disposition recommandée** du moteur de widgets existant : Dashboard, surface-engine, `batchResolve`, ADR-741, 856 et 857. Chaque widget :

- déclare son module et son droit, et disparaît quand l'un des deux manque ;
- lit un read-model existant ;
- s'actualise par un événement temps réel (lot 1) ou par polling.

### 2.2 Widgets (ordre d'affichage pour un profil RH)

| Widget | Données | Module et droit | État |
|---|---|---|---|
| Planning de la semaine (mini-grille, trous de couverture) | `PlanningBoardReadModel` | `workforce_planning` / `workforce.view` | Read-model existant |
| Équipe présente maintenant | `TimeEntry` ouverts + shifts du jour | `workforce` / `workforce.timesheet_view` | Existant (cockpit pointage E3-B2) |
| Demandes en attente (congés, échanges, documents, corrections de pointage) | Centre de demandes (lot 4) | Plusieurs modules | Agrégat à créer, read-model seulement |
| Signatures en cours | `SignatureRequest` | `workforce_signature` | Existant |
| Préparation de la paie (variables manquantes à J-x) | Pré-paie (lot 9) | `workforce_payroll` | À créer, en lecture |
| Notes de frais | — | Futur module (D-1) | Masqué tant qu'il n'existe pas |
| Connecteurs : état et erreurs | `sync_runs` (lot 6) | `integrations` / `integrations.view` | À créer |
| Anomalies (pointage, temps, légal) | Anomalies du moteur de temps existant | `workforce` | Existant |
| Suggestions IA | Passerelle IA | Option premium | Lot 11 |
| Notifications | Centre existant | — | Existant |

### 2.3 Centre de demandes et validations (lot 4)

C'est **une seule boîte de réception** pour toutes les validations, alimentée par les modules existants. Elle ne crée pas de nouvelle table de demandes : un read-model agrège les sources, et chaque action appelle le cas d'usage du module concerné.

| Source | Action | Cas d'usage existant |
|---|---|---|
| Congé | Approuver ou refuser | `ApproveLeaveData` et le flux du module congés |
| Correction de pointage | Valider | Corrections fiabilisées (E3-B2) |
| Feuille de temps | Valider | `timesheet_approve_team` |
| Document transmis | Approuver ou refuser | Revue documentaire (ADR-176) |
| Échange de shift | Valider | Nouveau (lot 4) |
| Conflit de synchronisation | Résoudre | Nouveau (lot 6) |

Chaque ligne affiche le demandeur, l'objet, l'échéance, l'impact (« laisse jeudi à 2/4 ») et deux boutons. La validation groupée n'est permise que lorsque le cas d'usage la supporte et que le droit est identique pour toutes les lignes.
