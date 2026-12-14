# MF-2 — Libre-service salarié : livraison

Directive : `MF-2-directive.md` (GO ChatGPT). Lot unique, sans moteur nouveau, sans refonte RBAC, sans changement commercial, sans PROD.

## J-02 — Profil
- Un champ tenu par l'employeur (propriété EMPLOYMENT) n'est jamais requis dans le formulaire personnel (`FieldValidationService::rules(requiredOwner:)`), affiché en lecture seule « Géré par votre entreprise », jamais envoyé.
- Un champ verrouillé par le contrat (ADR-787, ex. permis) : jamais requis pour la personne qui ne peut pas le remplir ; une modification reste refusée par le verrou.
- Ces champs, vides et obligatoires, sont listés « à compléter par votre entreprise » (`employer_missing`) et sortent de la complétude personnelle. Les contrôles RH et serveur sont inchangés.

## J-09 — Mes heures (Mon espace)
- `GET /workforce/me/hours/history?from&to` (62 jours max, propriété seule) — `PersonalTimeHistoryReadModel` : planifié, travaillé, pointages, pauses, écart, absence, statut de validation, jour par jour. Chiffres de la feuille quand elle existe.
- Heures supplémentaires : seulement celles établies (feuille validée ou clôturée, ou paie calculée). Complémentaires : moteur C4 uniquement. Aucune estimation. « Pas encore établies » est dit, jamais « 0 h ». Les jours non validés sont signalés « provisoires ».
- Envoi d'une feuille : bouton existant, seulement pour une feuille envoyable (avec ses lignes). Toute feuille terminée à envoyer est listée, quelle que soit la période affichée.
- Une personne qui ne suit que son propre temps (capacité `team_time` de `/profile/space` = « voir tout » temps ou rapports directs) est renvoyée de la page équipe vers Mes heures. Un salarié manager garde la page équipe.

## J-03 — Congés et absences
- Reprise des droits d'un contrat antidaté (`LeaveRightsTakeOver`) :
  - mois non vus par les runs mensuels, signalés ;
  - jamais crédités automatiquement ;
  - décision RH explicite et unique (jours par type ou « rien à reprendre », motif, audit) dans Congés › Soldes ;
  - alerte sur la fiche personne ;
  - le salarié est informé, sans montant.
- Aucune action impossible :
  - « Demander un congé » n'apparaît qu'avec des jours utilisables, sur le bloc comme sur l'accueil ;
  - sinon, explication dans les mots du salarié ;
  - messages serveur dédiés au salarié.
- Le raccourci ouvre le formulaire (corrige la fermeture immédiate du tiroir au nettoyage de l'URL).
- Mes absences distingue :
  - les justificatifs à fournir ;
  - les demandes de congés ;
  - les autres absences.
- Soldes au format local ; mention « repris ou ajusté par les RH ». Aucune projection « en cours d'acquisition » sans contrat (read model seulement ; moteur d'acquisition inchangé).

## J-04 — Demandes
- « N demandes vous attendent » a sa destination (action « Voir mes demandes »).
- « Feuilles à envoyer » mène à Mes heures et ne compte que les feuilles envoyables.

## CI
- Le timeout du job MariaDB passe à 120 min (GO ChatGPT) ; SQLite reste à 90.

## Preuves
- PHP :
  - `MF2SelfProfileRequiredOwnershipTest` (6) ;
  - `MF2MyHoursHistoryTest` (7) ;
  - `MF2LeaveRightsTakeOverTest` (6) ;
  - suite complète : 6610 passés, 8 ignorés.
- Navigateur, clone marqué md1, `mf2-self-service-recipe.spec.js`, 7/7. Profils couverts :
  - CDI antidaté sans solde, puis reprise RH, puis avec solde ;
  - sans contrat ;
  - temps partiel ;
  - champ RH obligatoire manquant ;
  - salarié manager ;
  - isolation ;
  - mobile.
- Specs E2E existantes :
  - smoke MF-1 10/10 ;
  - workflow congés 3/3 ;
  - parcours salarié 12/12 ;
  - tiroirs 2/2 ;
  - parcours H3 2/2 ;
  - envoi de feuille depuis Mes heures (`ui962-h3-submit`, adapté).
