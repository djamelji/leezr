# Finalisation Workforce — Lot 2 : fonctions complémentaires (ADR-907)

## Business
Un chauffeur-livreur devient formateur interne sans perdre son poste. Le planning distingue la livraison du matin et la formation de l'après-midi. La fonction de formateur prend fin à une date future.

## Domain
- **Une personne, une fiche.** Le poste principal reste celui du contrat (`job_role_id`, daté par les avenants). Les fonctions complémentaires sont des affectations datées (`workforce_employee_functions`) : permanentes ou temporaires, suspendables, retirables à une date future, avec prime éventuelle et références à un avenant ou à un document.
- **Un avenant n'est pas imposé.** Il n'est requis que si le contrat change ; une affectation opérationnelle suffit sinon.
- **Créneau.** `workforce_shifts.job_role_id` indique la fonction exercée. Le serveur refuse une fonction non détenue ce jour-là : non attribuée, suspendue ou retirée. Les heures sont celles du créneau, **comptées une fois**.
- **Plusieurs fonctions :**
  - les exigences sont listées **par fonction** (union explicite) ;
  - le **poste principal décide du profil de suivi** ;
  - un profil différent d'une fonction complémentaire est signalé, jamais appliqué en silence.
- **Historique.** Chaque action est datée dans `history` et journalisée (`workforce.function_*`).

## UI (aucune nouvelle page)
- **Fiche › Informations & emploi** : carte « Fonctions ». Elle montre le poste principal et les fonctions avec leur état (en cours, à venir, retrait programmé, suspendue, terminée). Les actions Ajouter, Suspendre, Reprendre et Retirer (date future possible) sont proposées. Elle affiche aussi les heures planifiées par fonction et les exigences par fonction.
- **Planning** : le panneau du créneau propose « Fonction exercée », seulement quand la personne détient plusieurs fonctions ce jour-là. La grille affiche la fonction sur le créneau.

## Recette (clone, données fictives) — `scenarios/l2-recipe.mjs`
| Étape | Résultat |
|---|---|
| Fiche de Collab Interne (poste « Livreur ») | « Formateur interne » ajouté, permanent, prime de 80 € ; le poste principal est conservé |
| Planning, samedi | 07:00–12:00 en tant que Livreur, 13:00–16:00 en tant que Formateur interne : grille « 07:00–12:00 · Livreur », « 13:00–16:00 · Formateur interne » |
| Heures par fonction | Livreur 45 h, Formateur interne 3 h (chaque créneau compté une fois) |
| Retrait | programmé à J+10 (« retrait programmé ») ; un créneau de formation à J+12 est **refusé** |

## Tests
`WfLot2FunctionsTest` (3 tests) :
- poste conservé, une seule fiche, refus de reprendre le poste principal comme fonction ou de créer un chevauchement ;
- créneaux matin et après-midi, fonction non détenue refusée ;
- heures par fonction ; exigences par fonction ;
- retrait futur, suspension, reprise, historique ;
- profil différent signalé, le poste principal décidant du suivi ;
- droits (403) et isolation entre sociétés (404).
