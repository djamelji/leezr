# Refonte corrective ADR-910 — phase R0, R2, R3, R1 (2026-11-26, local)

**Périmètre du GO** :
- R0 : contenir les P0 de la pré-paie ;
- R2 : périmètres et autorisations ;
- R3 : absences, justificatifs, présence, nuit et fuseaux, traçabilité ;
- R1 : pré-paie fiable.

**Garde-fous** :
- R4 à R7 ne sont pas commencés ;
- aucune migration, aucune écriture sur leezr.test ;
- aucun push, aucun déploiement, aucun planificateur global.

**Recette** : sur le clone marqué `leezr_audit_r910` (copie de leezr + fixtures de recette + `r910-fixture.php`).

Statut détaillé par anomalie : `STATUTS.md`. Preuves : `scenarios/`, `traces/`, `captures/`.

## Corrections par cause racine

### R0 + R1 — la pré-paie ne se finalise jamais sur une base incomplète ou non qualifiée
- **Population attendue** (`PayrollPopulation`) :
  - périmètre : contrat couvrant la période (embauche et départ datés) ; les sortants du mois sont attendus ;
  - états : calculé, bloqué (ligne en anomalie bloquante), exclu (décision nominative : motif dans une liste fermée, précision écrite, auteur, date, journal), manquant (motif exact et action) ;
  - recontrôle **à la validation et à l'export**, à partir des données courantes. Une note ne remplace jamais une décision : le contournement par note est supprimé.
- **Temps de la période** (`PayrollTimeSource`) :
  - toutes les feuilles verrouillées qui la couvrent, jour par jour, y compris hebdomadaires ou à cheval sur deux mois ;
  - une feuille entièrement incluse garde ses totaux (résultat identique pour une feuille mensuelle) ;
  - les jours non couverts sont nommés, avec les feuilles à finir ;
  - les heures hebdomadaires d'une semaine à cheval vont à la période où elle se termine, ce que la ligne signale.
- **Compléter sans 220 manipulations** : depuis la pré-paie, « Générer les feuilles manquantes » (jours couverts par aucune feuille) et « Verrouiller les feuilles approuvées » (droit de verrouillage). L'approbation reste celle du manager.
- **Export** : refusé si une feuille lue a été rouverte, ou si une personne attendue n'est plus couverte.
- **Heures au-delà du seuil hérité** (non qualifiées) : conservées en heures (« à qualifier »), **jamais valorisées**. Seules les tranches C4 à taux validé le sont.
- **Feuilles de temps** :
  - un retard ou un départ anticipé non qualifié bloque l'approbation, sans déduction automatique ;
  - approbation et verrouillage seulement une fois la période terminée, ou s'il ne reste aucun créneau publié à venir ;
  - les brouillons ne sont jamais du « prévu ».

### R2 — périmètres réels
- `leave_approve` est une **action**, plus un périmètre : seul « voir toutes les absences » ouvre la société. La file d'approbation est bornée au périmètre. L'annulation est désormais contrôlée (elle était ouverte à tout identifiant).
- Jamais sa propre absence, sauf pour le propriétaire. « Qui valide » et « qui déclare » du type sont appliqués par le serveur. Une déclaration par quelqu'un qui ne valide pas ce type attend son validateur.
- `workforce.planning_publish_team` : la variante d'équipe pour publier, remplacer et décider des échanges, bornée au périmètre. La publication contrôle chaque créneau, et il n'y a jamais de publication partielle.
- Le regroupement « Responsable d'équipe » n'utilise plus que des variantes d'équipe ; un regroupement « Planning de mon équipe » est créé.
- Les rôles déjà configurés ne sont **jamais modifiés** : la société les ajuste dans l'éditeur de rôles. Démontré sur le clone ; sur leezr.test, rien n'a été touché.
- La permission de verrouillage est renommée « Verrouiller les feuilles pour la paie ». Les permissions de périmètre sont traduites.
- L'onglet « Reporting RH » est masqué sans le droit.

### R3 — absences, justificatifs, présence
- **Notifications** : un sujet du registre non encore synchronisé garde sa définition (cloche et e-mail historique), journalisé. Nouveau sujet neutre « absence enregistrée ». Une décision ne nomme jamais une nature de santé.
- **File « Justificatifs & dossiers »** : à examiner, en retard, attendus, refusés, sans décision. Le dossier s'ouvre depuis la file et depuis chaque demande, sans passer par la Journée. Le lien de la notification RH mène à la file.
- **Échéances des justificatifs** : la tâche planifiée `workforce:sweep-absence-justifications` tourne toutes les heures, surveillée par le cockpit Automatisations. Acquisition et consommation des congés sont instrumentées. Sans planificateur ni antivirus, l'écran le dit.
- **Catalogue** : état de politique par type (à définir, proposition, confirmée, imposée par le Market).
  - La proposition se déduit de la nature du type et n'invente jamais d'obligation de justificatif.
  - Rien n'est écrit sans la confirmation de la société, qui est tracée.
  - Le vocabulaire « absence » remplace « congé » sur ces écrans.
- **Une absence = un intervalle d'instants** (`LeaveRequest::absentInterval`), utilisé par la journée, la détection, le remplacement, la feuille et la disponibilité :
  - une absence de nuit traversant minuit est comptée une seule fois sur son poste ;
  - au changement d'heure, la durée réelle est comptée.
- **Disponibilité** : comparaison d'instants. L'heure UTC du calendrier et l'heure locale de la vue Postes donnent la même réponse (Paris, Casablanca, La Réunion).
- **Saisie manuelle de temps** :
  - motif obligatoire, auteur, horodatage et journal ;
  - jamais pour soi-même (sauf le propriétaire) ;
  - jamais dans une feuille approuvée ou verrouillée ;
  - une heure sans fuseau est l'heure du lieu (GA-37, trouvé pendant la refonte : un décalage d'une heure en France).
- **Soldes** : un type sans compteur n'apparaît plus comme un solde (fini les −2 et −3).
- **Feuille de temps** : une journée d'absence vaut le temps prévu ce jour-là.
- **Fiche** : un créneau couvert par une absence porte un badge.
- **Dialogue de déclaration** : boutons lisibles, libellé du justificatif conforme au type, suggestions limitées aux types en heures ou en minutes, avertissement pour une absence hors planning.

## Migrations
Aucune. Ce qui a été stocké l'est sans nouvelle colonne :
- les exclusions de pré-paie dans `payroll_runs.metadata` ;
- la trace de saisie manuelle dans `time_entries.metadata` ;
- l'état de politique dans `leave_types.metadata`.

La nouvelle permission et les nouveaux sujets de notification sont créés par la **synchronisation normale** (`system:sync`), qui préserve les valeurs administrées. Sur leezr.test, cette synchronisation reste à faire, sur GO.

## Résultats

**PHPUnit** : 5 208 réussis, 0 échec, 13 ignorés.

**Build** : OK.

**E2E** : 197 réussis, 0 échec, 1 ignoré (exploration de l'audit, par conception), sur 4 clones neufs construits à partir du dump de 17:32.
- Trois specs ont été adaptées à la nouvelle règle, sans affaiblir leur intention :
  - **paie** : le spec prouve désormais le refus d'une période incomplète, puis la complète par des exclusions nominatives ;
  - **EB3** : le spec qualifie les retards renvoyés par le refus, puis approuve ;
  - **WG4B** : il n'a pas été modifié, c'est le code qui a été corrigé.

**Recette navigateur** sur `leezr_audit_r910`, société de 54 personnes, octobre 2026, feuilles hebdomadaires et pré-paie mensuelle :
- **Refus avant complétude**, à l'écran (bouton désactivé, effectifs, motifs) comme par l'API : validation avec « ok » en 422 nominatif, export en 422.
- **Manager d'équipe** :
  - 403 sur Bob et sur Karim, hors équipe ;
  - il qualifie le retard de Yanis et le départ anticipé de Fatou ;
  - il approuve les feuilles de son équipe.
- **RH** : elle ouvre le dossier de Hugo depuis la file « Justificatifs & dossiers », dépose le certificat et l'accepte.
- **Absences** :
  - nuit de Marc : 180 min sur le poste et 0 le lendemain, dans la journée comme dans la feuille ;
  - Léa : 15 min ;
  - Hugo : indisponible pendant son arrêt ;
  - Sophie : remplaçante de Hugo.
- **Complétude** :
  - « Générer les feuilles manquantes » ;
  - circuit normal pour les feuilles en attente : qualification, rejet, réouverture, régénération, soumission, approbation ;
  - « Verrouiller les feuilles approuvées » ;
  - exclusions nominatives.
- **Validation sans note, puis export** : 9 lignes, 45 exclusions motivées. Les heures de Karim restent à 0 € (25 h « à qualifier »). La réouverture après export est refusée.
- **Autres métiers et populations** :
  - Restauration et Coiffure : revue des politiques, 15 min déclarées (signalées hors planning) ;
  - société GB (Market sans référentiel) : 403 ;
  - indépendant : toujours traité en salarié (GA-19, R6 hors phase).

**Synchronisation normale sur le clone** : `system:sync` a créé 7 éléments (6 sujets d'absence et la permission d'équipe). Les 5 conflits connus sont préservés et les droits administrés restent intacts.

## Restant et décisions
Voir `STATUTS.md`.
- **Hors phase** : R4 (GA-15, GA-39), R5 (GA-17, GA-18), R6 (GA-19), R7 (GA-29 restant, GA-30, GA-33, GA-35).
- **Décisions** :
  - D-1 relecture juridique ;
  - D-2 décompte des congés ;
  - D-7 statut freelance ;
  - D-8 ClamAV et planificateur en exploitation.
- **leezr.test** :
  - la synchronisation `system:sync` (permission d'équipe et sujets de notification) attend un **GO distinct** ;
  - les rôles existants (dont « Manager equipe » de la société 1) restent à ajuster par la société dans l'éditeur.
