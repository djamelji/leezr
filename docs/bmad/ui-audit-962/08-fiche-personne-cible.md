# 08 — Fiche personne (C-024) : architecture fonctionnelle cible

> Proposition à éprouver (ADR-962, lot H3). **Aucun code** n'est écrit à ce stade. Base factuelle : l'inventaire
> `07-fiche-personne-inventaire.md` (50 fichiers, 14 038 lignes, 5 rubriques, ≈ 118 actions, 17 constats). Les références
> `O8`, `T8`, `C3`… renvoient aux éléments de cet inventaire. Presets : uniquement des composants existants (en-tête de
> page, cartes, `AppCardList`, `AppResponsiveDataView`, `AppSectionNavigation`, dialogues `AppDialog`, tiroirs existants).

## 1. Ce que la fiche doit permettre en quelques secondes

La fiche répond d'abord à quatre questions, **dans le premier écran, sans changer de rubrique** :

| Question du responsable | Aujourd'hui (inventaire §4) | Cible |
|---|---|---|
| Q1 — Qui est-ce, quelle est sa situation ? | en-tête + Vue d'ensemble, mais l'emploi est répété 5 fois (constat 2) | en-tête unique + bloc « Situation » ; l'emploi est dit **une fois** |
| Q2 — Travaille-t-il aujourd'hui, où, selon quel planning ? | jamais « aujourd'hui » : prochain créneau et dernier pointage, sans lieu (constat 9) | bloc « Aujourd'hui » : créneau du jour **avec son lieu**, état de pointage du jour, absence du jour |
| Q3 — Quelque chose demande-t-il mon intervention ? | dispersé sur 4 rubriques + bandeau ; congés comptés mais non décidables dans la fiche (constat 10) | bloc « À traiter » : **une** liste, chaque ligne avec son action (Valider / Refuser un congé, valider une pièce…) |
| Q4 — Accès rapide au contrat, aux documents, aux absences | 1 clic + défilement ; congés en 7ᵉ zone de la rubrique Temps (constat 7) | trois raccourcis du premier écran, qui ouvrent la zone **sur cette personne** |

Règle : **la fiche signale et permet d'agir sur la personne ; elle ne configure pas l'entreprise** (constat 13).

## 2. Structure cible

```
┌ En-tête (toujours visible) ─────────────────────────────────────────────┐
│ Photo · Nom · Poste · Statut daté (en poste / départ le … / ancien)     │
│ 2-3 actions contextuelles + menu « Plus » (actions rares)               │
└─────────────────────────────────────────────────────────────────────────┘
┌ Vue d'ensemble (rubrique par défaut) ───────────────────────────────────┐
│ [Aujourd'hui]        Q2  créneau du jour + lieu · pointage · absence    │
│ [À traiter (n)]      Q3  liste unique, action sur chaque ligne          │
│ [Situation]          Q1  contrat en cours, ancienneté, établissement    │
│ [Accès rapide]       Q4  Contrat · Documents · Absences                 │
└─────────────────────────────────────────────────────────────────────────┘
Rubriques (à la demande, selon les droits) :
  Emploi & contrat · Temps & absences · Documents · Accès · Historique
```

Ce ne sont **pas** quatre onglets géants : la vue d'ensemble est faite de blocs courts, chacun renvoyant à sa rubrique
pour le détail. Les rubriques existantes sont conservées, réordonnées et allégées (§3).

### 2.1 En-tête
- **Une seule** présentation de l'emploi (poste, service, responsable, contrat en cours) — supprime les répétitions O3 / P3 / T1 / C1 (constat 2) ; **un seul** bouton « Modifier l'emploi ».
- Actions contextuelles (au plus 3, choisies par l'état de la personne et les droits) : en poste → « Demander un document », « Déclarer une absence », « Modifier » ; arrivée → « Terminer l'intégration » ; départ → « Assistant de départ ». Le reste dans « Plus » (aujourd'hui 14 entrées, constat 1).

### 2.2 Bloc « Aujourd'hui » (Q2)
- Créneau(x) du jour avec **lieu** (établissement / site du créneau), état de pointage du jour (en travail, en pause, terminé, non pointé), absence du jour. Sans planning : « Pas de créneau aujourd'hui » + prochain créneau.
- Données existantes : planning de la personne, `clock_live`, congés ; lien « Voir son planning » **filtré sur la personne** (constat 8).

### 2.3 Bloc « À traiter » (Q3)
- Une liste unique, triée par urgence : congés à décider, pièces à valider, prestations à valider, avenants à faire avancer, intégration / départ, invitation échouée (O1, O2, B6, D2, D5, T5, C6, A1).
- **Décision sur place** pour les congés et les pièces, par les mêmes fournisseurs de décisions que « À décider » (`WorkforceDecisions`, ADR-912) : pas de second moteur, mêmes droits, même périmètre.
- Bloc absent s'il n'y a rien (pas de carte vide).

### 2.4 Bloc « Situation » (Q1)
- Contrat en cours (type, temps de travail, date de début, fin éventuelle), ancienneté, établissement, convention applicable en une ligne. La rémunération n'apparaît qu'avec `compensation_read` (§5 de l'inventaire, inchangé).

### 2.5 Bloc « Accès rapide » (Q4)
- Contrat → rubrique Emploi & contrat ; Documents → rubrique Documents ; Absences → rubrique Temps & absences **ouverte sur les absences**.

## 3. Rubriques (détail à la demande)

| Rubrique cible | Contenu | Changement par rapport à aujourd'hui |
|---|---|---|
| Emploi & contrat | identité RH, emploi (seul lieu d'édition), contrat, avenants, cadre de travail | fusionne « Informations & emploi » et la partie contrat de « Documents & contrats » ; contrat et avenants restent les **mêmes composants** que le registre C-042 (pas de double implémentation, constat 5) ; une seule entrée « Nouveau contrat » (au lieu de 4) |
| Temps & absences | **Absences en premier**, puis planning, pointages, suivi du temps, prestations | la section « Pointage » est séparée en panneaux nommés (constat 3) ; le bloc Emploi répété en tête disparaît |
| Documents | pièces demandées, documents générés, bulletins, signatures | inchangé sur le fond ; tableaux en `AppResponsiveDataView` (constat 15) |
| Accès | compte, rôle, cycle de vie de l'accès | **une** interface du cycle de vie (suspendre / rétablir / révoquer) au lieu de deux (constat 4) ; le changement de rôle renvoie à Réglages › Accès |
| Historique | journal de la personne | **une** entrée (au lieu de 3, constat 6) ; codes d'action traduits |

## 4. Exigences transverses

- **Adaptée aux permissions (exigence A)** : chaque bloc et chaque rubrique est décidé par les capacités serveur déjà calculées (`PersonFileReadModel` : `view_hr`, `edit_hr`, `view_compensation`, `view_access`…). Les boutons d'édition suivent `edit_hr` (qui inclut le périmètre), pas le seul `workforce.manage` (constat 11). Un responsable d'exploitation ne voit ni la rémunération ni ses sections.
- **Modules qui enrichissent sans déstructurer (exigence B)** : un module apporte ses éléments dans des **zones fixes** de la fiche (champ de situation, ligne « À traiter », panneau d'une rubrique existante, action de « Plus »), déclarées dans son manifeste — comme la première utilisation d'H2 (`setup.first_use`). Il ne crée pas de rubrique libre ; le Core ne nomme aucun métier (ADR-562).
- **Configuration d'entreprise hors de la fiche** : création d'établissement, de type de document, réglage du pointage, rôles → liens vers Réglages (constat 13). La fiche peut proposer « Créer un établissement » seulement comme renvoi, pas comme formulaire.
- **Liens qui gardent la personne** : tout « Voir tout » transmet `?employee=` (constat 8).
- **Vocabulaire** : suppression de « migration C2.3 », « le marché n'autorise pas », « relecteur juridique », « Catégorie normalisée », clés techniques ; un seul mot par notion (Service / Département ; Collaborateur) (§6).
- **Téléphone** : tous les tableaux en variante mobile ; en-tête et blocs de la vue d'ensemble lisibles à 390 px.
- **Adresses** : `/company/people/:personRef/:tab?` inchangé ; les anciens noms de rubrique redirigent vers la nouvelle ; `?legacy=1` retiré après vérification qu'aucune fonction n'y est seule (constat 14).

## 5. Plan de migration par étapes livrables

| Étape | Contenu | Risque | Mesure de réussite |
|---|---|---|---|
| P1 — corrections sûres | « Voir tout » filtrés ; boutons d'édition sur `edit_hr` ; clic sans effet supprimé (constat 12) ; jargon ; codes d'historique traduits | faible (affichage) | 0 action exposée sans droit ; liens gardent la personne |
| P2 — Aujourd'hui + À traiter | blocs Q2 / Q3 avec décision sur place (fournisseurs existants) | moyen (droits de décision : mêmes endpoints, même périmètre) | Q2 et Q3 répondues sans clic ; décider un congé depuis la fiche en 1 clic |
| P3 — emploi une fois | en-tête unique, rubrique Emploi & contrat, une entrée « Nouveau contrat » | moyen (formulaires d'édition, URL de rubrique) | emploi affiché 1 fois ; 1 bouton d'édition |
| P4 — Temps & absences | absences en premier, panneaux nommés, plus de bloc Emploi répété | faible | absences à 1 clic depuis l'ouverture |
| P5 — hors fiche | configuration d'entreprise sortie (renvois), cycle de vie de l'accès unifié | moyen (parcours d'intégration qui créaient un établissement) | aucune configuration d'entreprise modifiable depuis la fiche |
| P6 — fin | tableaux mobiles, `?legacy=1` retiré après vérification | moyen (adresses historiques) | 0 tableau sans variante mobile ; legacy absent |

Chaque étape : recette ordinateur + téléphone sur les 6 profils (spec `ui962-h3-baseline` et `ui962-h3-journeys` étendus aux parcours de la fiche), suite complète verte, ADR.

## 6. Questions ouvertes (pour relecture)

1. Décider un congé dans la fiche : la ligne « À traiter » suffit-elle, ou faut-il aussi la liste des congés de la personne avec actions dans Temps & absences ?
2. « Situation » : faut-il y montrer la convention applicable (utile au RH) ou la réserver à la rubrique Emploi & contrat (plus calme pour l'exploitation) ?
3. Intégration / départ : bandeau en haut (actuel) ou ligne prioritaire de « À traiter » ? Proposition : ligne de « À traiter » + statut daté dans l'en-tête, plus de bandeau séparé.
