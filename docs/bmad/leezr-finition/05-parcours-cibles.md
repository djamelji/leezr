# 5 — Parcours cibles (20 scénarios)

Chaque cible part de l'architecture § 6. Les nombres de gestes cibles sont des **objectifs à mesurer** en phase B, C ou D,
jamais des résultats. Le parcours actuel mesuré se trouve au § 4.

| # | Scénario | Utilisateur (permissions) | Point d'entrée cible | Parcours cible | Autres acteurs, conséquences et automatismes | Refus attendus |
|---|---|---|---|---|---|---|
| 1 | Inscription et configuration de l'activité | visiteur, puis propriétaire | page publique | inscription (activité, pays, SIRET) → assistant de mise en service sur l'Accueil (temps de travail, convention) | mise en service (Platform) ; les modules par défaut de l'activité s'activent | SIRET manquant |
| 2 | Activer des fonctionnalités | `modules.manage` | Réglages › Fonctionnalités | choisir → dépendances affichées → activer → « où régler » | facturation si option payante ; droits dormants à confirmer | sans `modules.manage` : la section n'existe pas |
| 3 | Créer un administrateur limité | `roles.manage`, `members.invite` | Réglages › Accès & rôles | créer un rôle par capacités → inviter → le menu de la personne se compose seul | politique de délégation : pas de permission sensible sans droit | s'attribuer une permission : refus |
| 4 | Recruter | `workforce.manage` | Personnes › Embaucher | assistant 4 étapes (§ 7.6) → dossier envoyé à la recrue → pièces → vérification RH → contrat → signature | antivirus, signature, « À décider » (pièces à vérifier) | sans `contracts` : pas d'étape contrat |
| 5 | Contrat et mode de suivi | `workforce.contracts` | fiche › Contrat & documents | contrat pré-rempli par le poste ; mode de suivi hérité, exception possible et tracée | pré-paie et feuilles selon le mode | — |
| 6 | Plusieurs fonctions | `workforce.manage` | fiche › en-tête « Fonctions » | ajouter une fonction datée → activités et exigences déduites | planning (compatibilité de poste), documents exigés | — |
| 7 | Planning de la semaine | `planning_manage` (+ `publish`) | Planning | « Préparer la semaine » pré-remplie → ajuster → Publier | notifications aux salariés, conformité (non opposable tant que G n'est pas fait) | publier sans droit : bouton absent, 403 |
| 8 | Retard | détection (automatisme), puis manager | Accueil › Aujourd'hui (retard signalé) | ouvrir l'incident → qualifier (motif proposé) | **planificateur requis** (E) ; la feuille reste bloquée tant que non qualifié | hors équipe : invisible |
| 9 | Absence | salarié, puis manager | salarié : Absences ; manager : À décider | demande → décision sur place → calque du Planning → « à couvrir » | soldes, feuille, pré-paie | — |
| 10 | Remplacement | `planning_publish(_team)` | alerte « à couvrir » (Accueil ou Planning) | Remplacer → candidat valide → confirmer | notification du remplaçant ; la couverture se met à jour | titulaire jamais candidat (livré) |
| 11 | Arrêt maladie | RH ou salarié | Absences › Déclarer, ou fiche | déclarer → justificatif exigé par la politique du type | **antivirus** (E), échéance (**planificateur**), confidentialité santé | sans habilitation santé : pièce masquée |
| 12 | Justificatif transmis et vérifié | salarié, puis RH | salarié : notification → Documents ; RH : À décider ou Absences › Dossiers | transmettre → vérifier ou refuser avec motif | notification de la décision | — |
| 13 | Absence prolongée | RH | dossier d'absence | Prolonger (date, pièce) → impact sur le planning et la couverture | nouvelle échéance, « à couvrir » | — |
| 14 | Erreur de pointage | manager (`time_manage`) | À décider → lien profond | correction de **ce** pointage (motif) | feuille à régénérer si elle était déjà générée | pour soi-même : refus (GA-13) |
| 15 | Feuilles approuvées | paie ou manager | Temps & paie › Feuilles | « Valider les feuilles prêtes » → les refus, motivés, se traitent un par un | verrouillage pour la paie | hors équipe : refus nominatif sans nom |
| 16 | Pré-paie préparée et exportée | `payroll_prepare` ; `validate` et `export` séparés | Temps & paie › Périodes | calculer → corriger chaque cause → heures à décider → valider (quatre yeux) → exporter avec ses conséquences | exports spécialisés (G) ; bulletins importés ensuite | préparer sans valider : bouton absent, 403 |
| 17 | Contrat modifié en cours de période | `workforce.contracts` | fiche › Contrat | avenant daté → signature → la période bascule « à recalculer » | pré-paie (livré : bandeau) | — |
| 18 | Prestations d'un indépendant | indépendant ; RH | indépendant : Aujourd'hui › Déclarer une prestation | déclarer → validation → export « prestations à régler », séparé de la paie salariale | jamais de congés, jamais de bulletin | statut à confirmer : paie bloquée (GA-19) |
| 19 | Départ | RH | fiche › Fin de collaboration | date, motif → documents de fin → accès coupés → export | planning futur retiré, soldes, pré-paie | — |
| 20 | Opérateur Platform limité | permissions précises | tableau de bord Platform | voir sa file → agir dans son domaine | journal d'audit | toute action hors permission : bouton absent, 403 |

**Scénarios transversaux ajoutés** (domaines hors Workforce présents dans le code) :

| # | Scénario | Point d'entrée cible |
|---|---|---|
| T1 | Payer l'abonnement (Stripe) et lire ses factures | Réglages › Abonnement |
| T2 | Campagne documentaire (demander une pièce à tous) | Documents |
| T3 | Expédition créée, affectée, livrée par un chauffeur | Activité › Expéditions ; chauffeur : Aujourd'hui |
| T4 | Changement de société d'un utilisateur multi-sociétés | sélecteur de société ; le badge et les compteurs se rechargent |
| T5 | Suspension d'une société (Platform) et accès en lecture seule | Platform › Entreprises |
| T6 | Export complet de fin de relation | Réglages › Entreprise |
