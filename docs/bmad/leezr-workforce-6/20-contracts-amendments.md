# Workforce 6.0 · 20 — Contrat principal, avenants, documents et historique

> Consolidation du 2026-11-23. Ce document s'appuie sur l'existant vérifié dans le code. Il ne crée qu'**un seul nouvel objet**, l'avenant, parce qu'aucune entité existante ne peut le porter sans détourner son sens.

## 1. Ce qui existe déjà

| Élément | Preuve | Suffisant ? |
|---|---|---|
| Contrat de travail | `EmploymentContract` : `contract_type` (cdi, cdd, stage, alternance, freelance), `work_model_key` (horaire, forfait_jours, forfait_heures), `weekly_hours`, `start_date`, `end_date`, `probation_end_date`, `convention_collective_id`, `custom_compliance_rules`, `metadata` | Oui, pour le **contrat principal** |
| États et transitions | `draft → active / cancelled`, `active → suspended / terminated`, `suspended → active / terminated` | Oui |
| Un seul contrat courant | `is_current`, unicité **côté application** seulement (commentaire de migration : index partiel impossible) | **À renforcer** (§5) |
| Pas de chevauchement | `CreateContractUseCase` refuse deux contrats non terminés couvrant une même date ; la succession contiguë (CDD puis CDI) est permise | Oui |
| Rémunération datée | `CompensationPlan` (`contract_id`, `base_salary_cents`, taux, `effective_from`) | Oui : un avenant de salaire **crée un nouveau plan daté**, jamais une réécriture |
| Renouvellement de CDD | `extend_until` (ADR-773) | Oui |
| Document et signature | Génération depuis un modèle (`GenerateContractDialog`), signature (ADR-765, 772 : état réel des signatures), coffre documentaire versionné | Oui |
| **Avenant** | Explicitement **reporté** : `CreateContractUseCase` l. 49 renvoie à ADR-574 (« amendment versioning remains a deferred product arbitration ») | **Manquant** |

## 2. Modèle proposé

```text
Collaborateur (Employee)
 └── Relation d'emploi (hire_date, ancienneté)
      ├── Contrat principal n°1 — CDD 01/01/2025 → 31/12/2025 — terminé
      └── Contrat principal n°2 — CDI depuis 01/01/2026 — actif (is_current)
           ├── Rémunération (CompensationPlan, datée)
           │    ├── 3 800 €/mois depuis 01/01/2026
           │    └── 4 000 €/mois depuis 01/04/2026  ← créée par l'avenant A1
           ├── Avenant A1 — rémunération — effet 01/04/2026 — signé
           ├── Avenant A2 — durée du travail 35 h → 28 h — effet 01/09/2026 — à signer
           ├── Documents (contrat signé, avenants signés, preuves de signature)
           └── Historique (événements horodatés, auteurs)
```

### Nouvel objet : `EmploymentContractAmendment` (proposition, **aucune migration exécutée**)

| Champ | Rôle |
|---|---|
| `contract_id` | Contrat principal modifié (jamais un autre salarié) |
| `type` | `compensation`, `working_time`, `position`, `classification`, `work_location`, `conditions`, `dates`, `mixed` |
| `effective_date` | Date d'effet (≥ date de début du contrat, ≤ date de fin s'il en a une) |
| `status` | `draft → to_sign → signed → effective` ; `draft → cancelled` ; `signed → cancelled` seulement avant la date d'effet, avec motif |
| `changes` | Liste typée `{field, before, after}`. `before` est **figé à la création**, puis revérifié à la signature. |
| `document_id`, `signature_request_id` | Document généré et circuit de signature (moteurs existants) |
| `lock_version` | Concurrence ([04](04-collaboration-realtime.md)) |
| `created_by`, `signed_at`, `applied_at` | Historique |

**Ce que l'avenant ne fait pas** : il ne réécrit **jamais** le contrat initial. Le contrat garde ses conditions d'origine, et les avenants s'empilent par date d'effet.

### Situation contractuelle à une date

Le service `ContractSituation::at(employee, date)` est **le seul lecteur** utilisé par la fiche, le planning, la politique de pointage et la pré-paie :

1. Il prend le contrat principal dont la période couvre la date.
2. Il applique, dans l'ordre de leur date d'effet, les avenants **`effective`** dont la date d'effet est antérieure ou égale à la date demandée.
3. Il ajoute le `CompensationPlan` en vigueur à cette date.
4. Il renvoie une situation **datée et sourcée** : chaque valeur indique son origine, « contrat du 01/01/2026 » ou « avenant A1 du 01/04/2026 ».

On peut donc reconstruire la situation de n'importe quel salarié à n'importe quelle date.

### Application à la date d'effet

- Un avenant signé dont la date d'effet est dans le futur reste `signed`.
- Une tâche planifiée existante (`ScheduledTaskRegistry`) le passe `effective` le jour venu, dans une transaction, avec un événement `contract.amendment_effective`.
- **Effets de cet événement** :
  - le planning revalide les shifts futurs (nouvelle durée) ;
  - la politique de pointage est réévaluée ([21](21-time-attendance-policies.md) §6) ;
  - la pré-paie de la période reçoit le changement au prorata ;
  - la fiche et le cockpit sont actualisés.
- **Une date d'effet passée** (régularisation) est permise seulement avec le droit dédié et un motif. Si la période de paie est gelée, cela produit une **régularisation** sur la période suivante, jamais une réécriture ([09](09-payroll-and-leave-funds.md)).

## 3. Exemple : avenant modifiant le temps de travail

**Situation** : Karim, CDI horaire 35 h depuis le 01/01/2026, poste Livreur, politique de pointage « horaire » héritée du poste.

1. La RH ouvre Contrats & avenants, puis « Nouvel avenant » de type **Durée du travail** : 35 h → 28 h, effet au 01/09/2026, répartition lun.-jeu. Rémunération proposée au prorata, 3 040 €. La RH peut l'ajuster ; le changement de salaire est inclus dans **le même avenant**, de type `mixed`.
2. **Contrôles déterministes** :
   - la date d'effet est dans la période du contrat ;
   - aucun autre avenant `to_sign` ou `signed` ne modifie le même champ à une date qui se chevaucherait (§5) ;
   - la convention et les règles de temps partiel du Market sont respectées (`MarketRuleSet`, règles existantes ; « à vérifier par le juriste » si une règle manque).
3. **Document** : l'avenant est généré à partir du modèle, puis signé par le salarié et l'employeur avec le moteur existant. L'état passe à `signed` ; le contrat initial reste inchangé.
4. **Au 01/09/2026, l'avenant devient `effective`**. Le temps réel le diffuse à toutes les vues ouvertes, avec ces effets :
   - **Planning** : les shifts publiés après le 01/09 qui dépassent 28 h sont **signalés** au manager, et non supprimés.
   - **Pointage** : la politique reste « horaire », compatible. Si l'avenant avait fait passer Karim au **forfait jours**, la politique héritée « horaire » serait jugée **incompatible**, et la fiche afficherait « politique à revoir — suggestion : suivi journalier » ([21](21-time-attendance-policies.md)).
   - **Pré-paie de septembre** : base 28 h, nouveau salaire à partir du 01/09.
   - **Historique** : « Avenant A2 — durée du travail 35 h → 28 h — signé le 12/08 — effectif le 01/09 ».

## 4. Wireframe : contrat principal, avenants et historique

```text
┌ Karim Mansour · Contrats & avenants ──────────────────────────────────── ● En direct ┐
│ CONTRAT EN VIGUEUR                                                                      │
│ ┌───────────────────────────────────────────────────────────────────────────────────┐ │
│ │ CDI · Livreur · Horaire 35 h → 28 h au 01/09 (avenant A2)       ✔ Actif depuis 01/01/2026 │
│ │ Rémunération 4 000 €/mois (avenant A1, 01/04)  · Convention Transports routiers      │ │
│ │ [Voir le contrat signé]  [Nouvel avenant ▾]  [Situation à une date…]                 │ │
│ └───────────────────────────────────────────────────────────────────────────────────┘ │
│ AVENANTS                                                                                 │
│  A2  Durée du travail   35 h → 28 h · 4 000 → 3 200 €   effet 01/09/2026   ✍ À signer (1/2) │
│  A1  Rémunération       3 800 → 4 000 €                  effet 01/04/2026   ✔ Effectif     │
│ HISTORIQUE                                                                               │
│  12/08  A2 envoyé en signature par Emma · 01/04  A1 effectif · 20/03  A1 signé (2/2)     │
│  01/01/2026  Contrat CDI signé · 31/12/2025  CDD terminé (successeur : CDI)              │
│ CONTRATS PRÉCÉDENTS  ▸ CDD 01/01/2025 → 31/12/2025 · terminé                             │
└──────────────────────────────────────────────────────────────────────────────────────────┘
 « Situation à une date… » → 15/05/2026 : CDI · 35 h · 4 000 € (source : contrat + avenant A1)
```

## 5. Intégrité : contraintes et protections

| Risque | Protection |
|---|---|
| Deux contrats principaux actifs incompatibles | Règle existante de non-chevauchement, **plus** une unicité en base : colonne générée `current_employee_key = IF(is_current, employee_id, NULL)` avec index unique. MySQL et MariaDB acceptent les colonnes générées indexées, **à vérifier sur la MariaDB de DEV** avant la migration. |
| Chevauchement de périodes | Vérification dans la transaction, avec verrou sur les contrats du salarié (`lockForUpdate`), pour fermer la course entre deux créations simultanées |
| Deux avenants contradictoires validés en même temps | À la signature ou à l'application, verrou sur le contrat ; refus si un autre avenant `signed` ou `effective` modifie **le même champ à une date d'effet postérieure ou égale** sans tenir compte du premier ; `before` revérifié contre la situation à la date → 409 « la situation a changé, régénérez l'avenant » |
| Modification silencieuse d'un contrat signé | Un contrat `active` signé est **immuable** sur ses champs contractuels : toute modification passe par un avenant. Une modification directe est refusée (422) et seule une **correction administrative** tracée reste possible (faute de frappe, avec motif, sans effet sur la paie). |
| Changement rétroactif des données de paie | Date d'effet passée réservée à un droit dédié ; période gelée → régularisation, jamais de réécriture |
| Avenant appliqué à une mauvaise période | `effective_date` bornée par la période du contrat ; un avenant n'est jamais rattaché à un autre contrat ; à la fin d'un contrat, les avenants `to_sign` sont **annulés avec motif** |
| Statut incohérent | Le statut du salarié est **dérivé** (contrat actif, suspension, sortie), jamais saisi |

## 6. Documents

- Chaque document est rattaché à **un** objet : le salarié, le contrat ou l'avenant. Le coffre existant supporte déjà les sujets (`DocumentSubject`).
- Un avenant signé produit **deux pièces** : le PDF signé et la preuve de signature. Elles sont rangées sous l'avenant, et visibles dans le dossier du salarié.
- Le portail salarié montre le contrat en vigueur, les avenants signés et ceux à signer.

## 7. Tests d'acceptation

- `ContractSituation::at` renvoie la bonne situation sur 10 dates d'un scénario CDD → CDI → A1 → A2.
- Deux créations de contrat simultanées : une seule réussit (MySQL, test parallèle).
- Deux avenants simultanés sur la durée du travail : le second reçoit 409.
- La modification directe d'un contrat signé est refusée.
- Une date d'effet antérieure à une période gelée produit une régularisation, pas une réécriture.
- La fin du contrat annule les avenants non signés, avec motif.
