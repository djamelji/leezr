# v2 / 9 — FA-32 : politiques d'absence non confirmées (prérequis fonctionnel, non développé)

**Statut** : spécification préparée. Elle sera développée en phase B (lot B2 / B7), après votre GO.
- C'est un **prérequis fonctionnel** des parcours 11 (arrêt maladie) et 13 (prolongation), et du périmètre commercial.
- La forme exacte (assistant et décisions, ou configuration seule) dépend de **DP-11** (ouverte).

## 9.1 Constat (prouvé, v2 § 4.3)
- Dans **toutes** les sociétés de leezr, le type « Congé maladie » n'a pas de politique confirmée :
  - `justification_policy` est nul et `extendable` vaut 0 ;
  - aucun justificatif n'est exigé et aucune prolongation n'est possible.
- Les autres types historiques (congés payés, RTT, maternité, paternité, sans solde) sont dans le même cas : état
  `absent` ou `proposed` d'`AbsencePolicyReview`.
- La seule indication est un compteur dans l'onglet Configuration d'Absences (`leave/[[tab]].vue:424`).

## 9.2 Règles imposées par votre arbitrage
1. **Aucune règle juridique inventée.**
   - Une obligation de justificatif ou un délai ne vient que de deux sources : la décision de la société, ou un
     **plancher de marché validé** juridiquement (DP-3, DP-14).
   - Une proposition calculée depuis la nature du type (catégorie, unité, durées, prolongeable) reste une
     **proposition**, affichée comme telle.
2. **Aucun type historique modifié silencieusement.**
   - Rien n'est écrit sans une confirmation explicite, avec son auteur, sa date et l'audit. C'est la règle d'ADR-910 R3,
     reprise ici.
   - Les absences déjà déclarées ne changent pas de politique rétroactivement.
3. **L'avertissement est clair** et vu par les personnes qui peuvent agir. Les autres en voient seulement la
   conséquence, si nécessaire.
4. **Après confirmation**, justificatifs, prolongations et délais fonctionnent selon la politique confirmée, avec le
   moteur existant (`AbsenceFileService`) et sans second moteur.

## 9.3 Qui voit quoi (selon les permissions effectives)
| Personne | Ce qu'elle voit | Ce qu'elle peut faire |
|---|---|---|
| Détient le droit de **régler les absences** (`leave_manage` ou la permission de réglage RH, selon DP-4) | l'avertissement « N types d'absence sans politique confirmée » : dans l'assistant de mise en service, dans le widget des décisions (famille « à confirmer ») et en tête d'Organisation du travail › Absences | ouvrir l'assistant, confirmer ou ajuster chaque type |
| Gère les dossiers sans droit de réglage (`leave_view_all`) | dans Absences › Dossiers, une mention sur le type concerné : « politique non confirmée : aucun justificatif exigé » | aucune modification |
| Manager, salarié | rien de technique | ils déclarent ou demandent normalement. Le formulaire n'exige pas de pièce tant que rien n'est confirmé : c'est l'état actuel, dit et non caché |
| Propriétaire | comme le premier profil (exception explicite) | idem |

Le drapeau « administratif » d'un rôle n'ouvre **rien** ici.

## 9.4 Assistant de confirmation (une étape par type à confirmer)
Pour chaque type, l'assistant présente quatre éléments :
- **Nature proposée** : catégorie, unité, durées admises, prolongeable ou non. Elle est calculée et étiquetée
  « proposition ».
- **Justificatif** :
  - « exigé » ou « non exigé » ;
  - si exigé, le **délai de transmission** ;
  - si un plancher de marché validé existe, il s'affiche avec son origine et **ne peut pas être abaissé**. Sinon, le
    texte dit : « aucune règle légale validée n'est appliquée par Leezr : décision de votre entreprise ».
- **Prolongation** : autorisée ou non ; justificatif de prolongation ; nouvelle échéance.
- **Confidentialité** : qui voit la pièce. On reprend l'habilitation santé existante.

L'assistant propose trois actions :
- **« Confirmer tel quel »** (proposition acceptée) ;
- **« Ajuster puis confirmer »** ;
- **« Plus tard »** : le type reste non confirmé, l'avertissement demeure.

Le récapitulatif final indique, pour chaque type, ce qui change pour les **prochaines** absences seulement.

## 9.5 Ce que le développement devra contenir (phase B)
- **Données** : aucune migration nouvelle n'est attendue. Les colonnes et `metadata.policy` (statut, auteur, date)
  existent depuis ADR-910 R3. Ce point est à confirmer à l'ouverture du lot.
- **Lecture** : `AbsencePolicyReview::state` sert de source unique pour l'avertissement. Il faut ajouter une famille
  `absence_policy_to_confirm` au `DecisionInboxBuilder` (contrat `DecisionProvider`), visible seulement avec le droit de
  réglage.
- **Écriture** : il faut un use case de confirmation qui :
  - **refuse** une valeur inférieure à un plancher validé ;
  - n'écrit qu'après une confirmation explicite ;
  - laisse une trace dans l'audit ;
  - n'a aucun effet rétroactif sur les absences existantes.
- **Assistant de mise en service** (B7) : étape « Absences » placée après le temps de travail.
- **Interface** : composants du stock Vuexy. Un manque éventuel est consigné dans `06-ui-policy.md`.
- **Tests**, tous à écrire :
  - PHP : pas d'écriture sans confirmation ; plancher validé non abaissable ; pas de rétroactivité ; visibilité par
    permission ;
  - E2E : une société neuve confirme « Congé maladie », puis l'arrêt maladie exige la pièce et la prolongation
    fonctionne (scénarios 11 et 13) ; un profil sans droit ne voit pas l'assistant.

## 9.6 Critère de sortie
- Sur un clone neuf, une société dont les types ne sont pas confirmés **voit l'avertissement**. Elle confirme « Congé
  maladie » par l'assistant.
- L'arrêt maladie exige ensuite le justificatif et son délai, la prolongation fonctionne, et l'effet sur le Planning est
  vérifié.
- Aucun type n'a changé sans confirmation, ce que prouvent les empreintes avant et après sur les autres types.
