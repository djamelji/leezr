# 3 — Cartographie des utilisateurs : besoins, moments, permissions, périmètres

Le **rôle** n'est qu'un ensemble de permissions administré par la société (`company_roles`). L'interface se règle sur
les **permissions effectives** (`hasCompanyPermission`, `WorkforceAccess`) et sur les **périmètres** : soi, ses rapports
directs, ou toute la société selon le domaine. Le propriétaire garde son exception explicite (toutes permissions,
`HomeContext` / `isOwnerOf`) ; aucun autre profil n'en hérite. Le drapeau « administratif » d'un rôle sert à la
**politique de délégation** (qui peut recevoir des permissions sensibles), **jamais** à ouvrir un écran ; deux usages
résiduels sont relevés au registre (E-xx).

## 3.1 Personas Company (définies par leurs permissions, pas par un titre)
| Persona | Travail réel | Moment | Permissions minimales | Périmètre |
|---|---|---|---|---|
| **Dirigeant** (souvent le propriétaire) | savoir ce qui bloque, décider l'exceptionnel, payer l'abonnement | quotidien, 5 min ; mensuel (facture) | propriétaire, ou permissions explicites | société |
| **Responsable d'exploitation / chef d'équipe** | voir qui est là, couvrir un trou, planifier la semaine, valider les absences et feuilles de son équipe | plusieurs fois par jour ; hebdomadaire | `planning_view`, `planning_manage`, `planning_publish_team`, `leave_approve`, `timesheet_approve_team`, `presence_qualify` | ses rapports directs |
| **RH / administration du personnel** | dossiers, embauches, contrats et avenants, justificatifs, soldes, documents | quotidien | `workforce.view`, `manage`, `view_all`, `contracts`, `leave_manage`, `leave_view_all`, `documents.manage` | société |
| **Gestionnaire de paie** (interne ou cabinet) | clôturer le mois : temps complet, heures à décider, export | mensuel, 2 à 3 jours | `timesheet_view`, `timesheet_approve`, `payroll_prepare`, `payroll_validate`, `payroll_export`, éventuellement `compensation_read` | société |
| **Administrateur des accès** | inviter, attribuer des rôles, confirmer des droits | ponctuel | `members.*`, `roles.*` | société |
| **Administrateur des fonctionnalités** | activer un module, régler une fonctionnalité | rare | `modules.manage`, `settings.*` | société |
| **Opérateur métier** (expéditions) | traiter l'activité propre au métier | quotidien | `shipments.*` | selon le module |
| **Salarié** | voir son planning, pointer ou déclarer, demander une absence, transmettre une pièce, signer, lire ses bulletins | quotidien sur téléphone | `leave_request`, `timesheet_view` / `timesheet_submit` (soi), documents personnels | soi |
| **Salarié qui gère aussi** | les deux espaces, sans fusion | quotidien | union des deux | soi et son équipe |
| **Indépendant** | déclarer ses prestations, fournir ses documents | à la mission | statut « indépendant », relevés d'actes | soi |

## 3.2 Personas Platform
| Persona | Travail | Permissions observées (rôles existants) |
|---|---|---|
| Super-admin | tout | rôle `super_admin` (seul bypass) |
| Gouvernance (offre et réglementation) | catalogue, plans, activités, marchés, préréglages | `gov_mgr` : 10 permissions |
| Support | tickets, messages | `support_only` : `manage_support` |
| Finance | encaissements, factures | `finance_reader` : `view_billing`, `view_dashboard` |
| Relecteur juridique | relire et publier les règles d'un marché | `review_market_rules_legal`, détenue **explicitement** (`holdsExplicitly`, jamais par bypass) |
| Opérateur clients | créer et suivre des entreprises | `view_companies`, `create_companies` ; aujourd'hui `manage_companies` est trop large (§ 9, U9) |

## 3.3 Matrice besoins × domaines (qui a besoin de quoi, et quand)
| Domaine | Dirigeant | Exploitation | RH | Paie | Salarié | Indépendant |
|---|---|---|---|---|---|---|
| Décisions en attente | ✔ (exception) | ✔ quotidien | ✔ quotidien | ✔ (heures à décider) | — | — |
| Journée de l'équipe (présents, retards, trous) | lecture | ✔ cœur du métier | lecture | — | — | — |
| Planning de la semaine | lecture | ✔ | lecture | — | ✔ (le sien) | ✔ (ses missions) |
| Absences : demandes et décision | — | ✔ (son équipe) | ✔ | lecture | ✔ (les siennes) | — |
| Absences : dossiers, justificatifs, soldes | — | — | ✔ | lecture des soldes | ✔ (transmettre) | — |
| Pointages et corrections | — | ✔ | lecture | lecture | ✔ (pointer) | — |
| Feuilles de temps | — | ✔ approuver l'équipe | — | ✔ approuver, verrouiller | ✔ envoyer | — |
| Pré-paie | — | — | — | ✔ | ✔ (bulletins) | — |
| Personnes, embauche, contrats | lecture | lecture (son équipe) | ✔ | lecture des contrats | ✔ (son dossier) | ✔ (son dossier) |
| Documents | — | — | ✔ | — | ✔ | ✔ |
| Activité métier (expéditions) | lecture | ✔ | — | — | ✔ (chauffeur) | — |
| Réglages, fonctionnalités, abonnement | ✔ | — | partiel (RH) | partiel (paie) | — | — |

**Conséquence de conception.** Le travail **quotidien** d'un responsable tient en trois questions :
1. Qui est là, et quoi couvrir ?
2. Que dois-je décider ?
3. Que dois-je préparer pour la suite ?

Le travail **de fond** relève de la RH (personnes, dossiers, documents) et de la paie (le mois). Aujourd'hui, ces trois
questions quotidiennes sont dispersées entre l'Accueil, la Vue RH, « À décider », Temps & pointages et le Planning.
