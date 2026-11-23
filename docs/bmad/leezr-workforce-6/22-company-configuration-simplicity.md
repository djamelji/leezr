# Workforce 6.0 · 22 — Simplicité pour la Company : réglages, menus, fiche unifiée

> **Principe directeur** : « la complexité appartient à l'architecture Leezr, pas aux écrans Company ». Une petite entreprise sans service RH doit pouvoir activer Workforce et travailler le jour même.

## 1. Trois niveaux de réglage

| Niveau | Qui | Ce qui est demandé | Ce que Leezr fait seul |
|---|---|---|---|
| **Simple** (par défaut) | Gérant de TPE | Sites, horaires habituels, qui valide (lui-même). Rien d'autre n'est obligatoire. | Défauts du **Market** (repos, pauses, durées légales) et du **JobDomain** (postes, documents, modèles de travail), via l'assistant existant (ADR-797, ADR-804) ; politique de suivi du temps par défaut ; notifications standard |
| **Intermédiaire** | RH ou gérant qui personnalise | Horaires, sites, congés, postes, politiques de pointage par poste, validations, notifications | Contrôle immédiat de conformité (minimum légal affiché) |
| **Avancé** (bascule « Avancé », jamais affiché d'office) | RH outillée, DSI | Exceptions individuelles, règles conditionnelles, intégrations, automatisations, workflows, contrôles spécifiques | Simulations, aperçus et garde-fous avant application |

**Règles d'interface** :

- Les écrans de travail quotidien (planning, présences, demandes, fiche) ne montrent **aucun** réglage avancé. Un lien « Configurer » mène au bon endroit.
- Chaque réglage affiche son **origine** (« défaut Market », « Company », « poste », « personnalisé ») et propose « Rétablir ».
- Une option sans effet pour la Company (module inactif, plan insuffisant) n'est pas affichée. Si elle est utile, elle apparaît une seule fois, avec la raison.

## 2. Un réglage, un seul éditeur

| Information ou réglage | Éditeur de référence (unique) | Affiché ailleurs, avec un lien |
|---|---|---|
| Règles de temps (repos, durées, pauses) | Réglages RH › Temps de travail (assistant existant) | Planning (alertes), fiche |
| Politique de suivi du temps (défaut) | Réglages RH › Suivi du temps | Postes, fiche |
| Politique d'un poste | Postes & organisation › poste › Suivi du temps | Fiche (« hérité de… ») |
| Exception individuelle | Fiche › Temps › Suivi du temps | Cockpit (alerte si incompatible) |
| Poste, service, responsable, date d'embauche | Fiche › Informations › Emploi | Vue d'ensemble, Personnes, planning |
| Type de contrat, régime, rémunération, convention | Contrats & avenants | Vue d'ensemble, pré-paie, planning |
| Sites et zones | Postes & organisation › Sites | Planning, pointage, géolocalisation |
| Exigences documentaires | Postes & organisation › poste (ADR-817) | Fiche (complétude) |
| Congés (types, acquisition) | Réglages RH › Congés | Fiche, demandes |
| Validations et escalades | Réglages RH › Validations | Centre de demandes |
| Préférences de notification | Mon espace (salarié) ; Réglages › Notifications (défauts) | — |
| Connexions externes | Intégrations › Mes connexions | Cockpit (état) |
| Droits d'accès | Équipe › Rôles (RBAC) | Fiche › Accès |

**Test d'invariant proposé** : une même clé de réglage n'a qu'une seule route d'écriture côté API.

## 3. Menu Company compact (confronté aux manifestes existants)

**Aujourd'hui** :

- les groupes de navigation viennent des manifestes : `home`, `team`, `time`, `documents`, `payroll`, `personal`, `settings`, `modules`… ;
- la barre latérale affiche Accueil, Équipe ›, Planning & temps ›, Documents, Préparation de la paie, Expéditions, Modules, Réglages.

La proposition **réorganise des groupes existants**. Elle n'ajoute aucune page en double et conserve l'interface unique `/company/people` (ADR-864).

| Proposition | Correspond à (existant) | Nature du changement |
|---|---|---|
| **ÉQUIPE** › Personnes | `/company/people` (ADR-864) | Aucun |
| ÉQUIPE › Postes & organisation | `workforce-organization` (groupe `settings`) + exigences par poste | **Déplacement** de Réglages vers Équipe : c'est une donnée de travail courante, et elle porte désormais la politique de suivi du temps |
| **WORKFORCE** › Vue RH | Cockpit (moteur de widgets, accueil) | Disposition dédiée du cockpit pour les profils RH et managers ; **pas** de second tableau de bord : l'accueil devient la Vue RH quand Workforce est actif |
| WORKFORCE › Planning | `company-workforce-planning` | Aucun |
| WORKFORCE › Temps & présences | `company-workforce-time` | Renommage |
| WORKFORCE › Congés & absences | Module `workforce_leave` | Regroupement |
| WORKFORCE › Demandes & validations | Centre de demandes (F3) | **Nouvelle entrée unique** ; elle remplace les files dispersées, sans les dupliquer |
| **ADMINISTRATION RH** › Contrats & avenants | `workforce-contracts` (registre des contrats, ADR-822) | Ajout des avenants dans la même page |
| ADMINISTRATION RH › Documents & signatures | Documents (registre RH en onglet, ADR-766) + signatures | Regroupement |
| ADMINISTRATION RH › Préparation de la paie | Groupe `payroll` existant | Aucun |
| **INTÉGRATIONS** › Mes connexions · Catalogue · API & webhooks | Module `integrations` (F5) | Une seule entrée de premier niveau, avec ses onglets ; pas trois entrées dans la barre |
| **MON ESPACE** › Mon planning · Mon pointage · Mes congés · Mes documents · Mes demandes | Groupe `personal` (`workforce-me`, `/profile/space`, ADR-769) | Onglets d'une même page « Mon espace », pas cinq entrées latérales |

**Règles de compacité** :

- une entrée n'apparaît que si son module est actif, son plan suffisant et son droit présent (manifestes et `NavBuilder` existants) ;
- un groupe qui ne contient qu'une entrée est affiché à plat ;
- **Mon pointage** est absent si la politique effective est le mode C ([21](21-time-attendance-policies.md)) ;
- Expéditions, Modules et Réglages restent à leur place (hors Workforce).

## 4. Wireframe : fiche collaborateur unifiée

```text
┌ Karim Mansour · Livreur · DPD ─────────────── ● En direct · Hugo consulte cette fiche ┐
│ [Vue d'ensemble] [Informations] [Contrat] [Documents] [Temps] [Accès]                    │
├──────────────────────────────────────────────────────────────────────────────────────────┤
│ VUE D'ENSEMBLE (synthèse, aucun champ éditable)                                          │
│  Poste       Livreur · DPD · resp. Nadia Amrani                  → Modifier (Informations)│
│  Contrat     CDI · horaire 35 h · depuis le 01/01/2026 · actif   → Contrats & avenants   │
│  Rémunération 3 800 €/mois (depuis 01/01/2026)                   → Contrats & avenants   │
│  Suivi du temps  Pointage horaire — hérité du poste              → Temps                 │
│  Dossier     86 % · 1 pièce manquante (permis)                   → Documents             │
│  Aujourd'hui Arrivée 06:58 (App) · planning 07:00–14:00                                  │
├──────────────────────────────────────────────────────────────────────────────────────────┤
│ INFORMATIONS                                                                             │
│  Identité        Nom · e-mail pro · téléphone pro                       [Modifier]        │
│  Données perso   Adresse · naissance · NIR ••• · IBAN •••  (droit sensible)  [Modifier]   │
│  Emploi          Matricule M-042 · Poste [Livreur ▾] · Service [DPD ▾] · Responsable ▾     │
│                  Date d'embauche 01/01/2026 · Site habituel Lyon                           │
│  ⓘ Type de contrat, régime et rémunération sont gérés dans Contrat (une seule source).   │
│  ✗ Plus de champs « Intitulé de poste / Type de contrat / Date d'embauche » à ressaisir.  │
├──────────────────────────────────────────────────────────────────────────────────────────┤
│ CONTRAT → voir le wireframe de [20 §4](20-contracts-amendments.md)                       │
│ TEMPS   → planning, pointages, congés + Suivi du temps ([21 §8](21-time-attendance-policies.md)) │
└──────────────────────────────────────────────────────────────────────────────────────────┘
```

## 5. Simplicité vérifiable

| Mesure | Cible |
|---|---|
| De l'activation de Workforce au premier planning publié (TPE, 5 salariés, sans service RH) | Moins de 15 minutes, sans réglage avancé |
| Écrans à visiter pour embaucher un salarié (fiche, contrat, politique, documents) | Un parcours guidé (embauche existante, ADR-818), zéro ressaisie |
| Nombre d'éditeurs pour une même information | 1 (test d'invariant) |
| Réglages avancés visibles par défaut | 0 |
