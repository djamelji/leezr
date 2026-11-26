# Finalisation Workforce — Lot 3 : absences totales, partielles et incidents (ADR-907)

## Constat (code réel)
C3 et C3.1 apportaient la journée canonique, l'absence partielle par qualification d'un incident, la déclaration d'un jour depuis le panneau « Journée » (planning, Vue RH, Temps & pointages), le remplacement, les régularisations, la détection et les notifications. Il manquait :
- la déclaration depuis la **fiche** et depuis **Absences** pour un collègue ;
- l'absence sur **plusieurs jours** ;
- le **justificatif** joint par la RH ;
- un **vocabulaire unique** de l'absence.

Un défaut de calcul est aussi apparu en recette : une absence à heures marquait toute la journée « congé », avec 0 minute.

## Construit
- **Plusieurs jours** : `WorkDayService::declareAbsence(…, date_to)` ne déclare que des journées entières, 62 au plus. Il refuse si un jour de la plage contient du temps travaillé ; ce jour se déclare alors à part, en absence partielle.
- **Justificatif** (`/workforce/absences/{id}/justification`) suit la même politique antivirus « fail-closed » que tout envoi (ADR-796.1) :
  - le fichier passe en quarantaine et n'est conservé que s'il est déclaré sain ;
  - sans moteur antivirus, la fonction se dit indisponible ;
  - il est accessible à la personne ou à un lecteur des congés dans son périmètre ;
  - le dépôt est journalisé.
- **Vocabulaire unique** (`AbsenceState`) : demande de congé, congé, **signalée** (annoncée par la personne, en attente), **constatée** (déclarée ou qualifiée par une personne habilitée), **justifiée**. L'absence présumée et l'absence non justifiée après décision restent des **incidents de présence** : un oubli de badgeage ne devient jamais automatiquement une absence injustifiée.
- **Feuille de temps** : une absence à heures compte ses minutes réelles, et la journée reste travaillée.
- **Journée** : les secondes entre une absence saisie à la minute et un pointage ne sont pas du temps à qualifier.
- **Route du remplacement** : `whereNumber`, pour qu'un identifiant non numérique renvoie 404 et plus jamais 500.

## UI
- Une seule boîte de dialogue « Déclarer une absence » (journée, plusieurs jours ou heures ; type sans solde ; motif ; justificatif). Elle est proposée :
  - dans **Fiche › Temps & absences** ;
  - dans **Absences**, avec un bouton pour un collègue.
- Le panneau « Journée » liste les absences du jour avec leur **état** et **Joindre un justificatif** / **Justificatif**.
- Le planning, la Vue RH et Temps & pointages passent toujours par ce même panneau.

## Recette sur clone (données fictives, horloge réelle) — `scenarios/l3-recipe.mjs`
La détection est lancée par la **commande isolée du produit** `workforce:presence-local-check --apply --notify`, jamais par le planificateur global.

| Étape | Résultat |
|---|---|
| Bob attendu à 08:00, sans pointage | incident « arrivée non constatée » ; notifications internes « Bob Dupont : Arrivée non constatée » (RH, propriétaire) et rappel à Bob |
| Lucie (forfait jours) et Sal (déclaration d'heures) attendus sans pointage | **0 incident** |
| Bob pointe sur son téléphone, détection rejouée | l'incident devient « retard » |
| La RH qualifie en **absence partielle** (Maladie) | fenêtre exacte 08:00 → arrivée ; l'incident est clos |
| Vue RH › Journée › **Joindre un justificatif** | « Congé maladie · justifiée · Justificatif » (antivirus simulé du serveur de recette) |
| Absences › Déclarer pour Collab Interne, **2 jours** | absence constatée sur 2 jours |
| Remplacement de son créneau de l'après-midi | accepté (201) ; planning, couverture et journée à jour |
| Feuille de temps de Bob | 81 min d'absence comptées ; aucune retenue calculée |

## Tests
`WfLot3AbsencesTest` (3 tests) :
- plusieurs jours, refus d'une plage avec temps travaillé ou mêlée à des heures, vocabulaire ;
- justificatif : sans antivirus, avec antivirus, fichier refusé, autre société en 404 ;
- chaîne retard → absence partielle → aucune absence injustifiée automatique → feuille 120 min, jour non marqué congé.

Non-régression C3, C3.1, présence, congés, feuilles et paie : verte.
