# 10 — Backlog priorisé et feuille de route (proposition, non engagée)

> Chaque item porte un critère d'acceptation **vérifiable dans le navigateur** sur un clone, avec la fixture
> `scenarios/presence-scenarios-fixture.php`. Rien n'est implémenté.

## P0 — fiabilité des données RH / paie (avant toute mise en production Workforce)
| # | Item | Écarts | Dépend. | Effort | Critère navigateur |
|---|---|---|---|---|---|
| P0-1 | Heures prévues en heure locale dans Temps & pointages | G02 | — | S | même heure prévue dans Planning, Vue RH et Temps pour Sal (13:47) |
| P0-2 | Jamais « Terminé » sans pointage | G01 | — | S | Djamel 08:45–17:30 sans pointage → « Absence présumée » après 17:30 |
| P0-3 | Types d'absence sans acquisition enregistrables sans solde ; message FR | G05, G20 | — | S | RH saisit « Congé maladie » d'hier pour Paul → enregistré, visible au planning |
| P0-4 | Moteur d'incidents de présence (entité, états, détecteur, décisions tracées) | G03 | P0-1 | L | les 14 scénarios produisent les états du doc 04 ; décision visible dans l'historique |
| P0-5 | Garde de validation de feuille sur incidents / anomalies ouverts | G04 | P0-4 | M | la feuille de Julie refuse « Valider » tant que la journée n'est pas qualifiée ; après « Maladie », le code apparaît dans la préparation de paie |

## P1 — exploitation quotidienne
| # | Item | Écarts | Dépend. | Effort | Critère navigateur |
|---|---|---|---|---|---|
| P1-1 | Tolérance unique paramétrable | G08, G09 | — | S | régler 5 min → Léa « En retard » à 6 min partout |
| P1-2 | Notifications retard / absence présumée (manager, salarié) + escalade | G10, G27 | P0-4 | M | Sal reçoit un rappel ; le manager une alerte dans la cloche |
| P1-3 | Actions dans Vue RH (R1) + remplacement pour tout incident | G11, G12 | P0-4 | M | depuis la ligne de Sal, « Trouver un remplaçant » → candidat confirmé en ≤ 4 clics |
| P1-4 | Compteurs uniques (Vue RH, Temps, anomalies, reporting) | G13, G26 | P0-4 | M | mêmes nombres sur les trois écrans au même instant |
| P1-5 | Libre-service salarié : oubli, justification, absence | G14 | P0-3, P0-4 | M | demande créée depuis le portail mobile, visible en Demandes |
| P1-6 | Retard / départ anticipé nommés dans Temps | G06, G07 | P0-4 | S | Nadia « Retard 80 min », Thomas « Départ −2 h » |
| P1-7 | Couverture réelle | G21 | P0-4 | M | couverture du jour décroît quand Sal est absente présumée |
| P1-8 | Nuit / dimanche / fériés dans feuille et export | G17 | Markets | M | colonnes présentes dans l'aperçu d'export |
| P1-9 | Reports / plafonds de congés | G24 | décision juridique (doc 41) | L | solde utilisable conforme à la règle validée |

## P2 — confort et traçabilité
G15 (seuil de sortie oubliée), G16 (feuille d'un jour), G18 (travail non planifié), G19 (salarié sans contrat dans le
créneau), G20 (messages), G23 (site de rattachement), G25 (motif à la création manuelle).

## P3
G22 (disponibilités, compétences, éligibilité), rotations par séquence, confirmation de créneau par le salarié.

## Séquence proposée
P0-1, P0-2, P0-3 (indépendants, S) → P0-4 → P0-5 → P1-1 → P1-2/P1-3/P1-6 → P1-4/P1-5/P1-7 → P1-8/P1-9 → P2 → P3.
Hors périmètre de ce backlog : le chantier sécurité ADR-900/901 (GO-A → GO-G), prérequis à tout déploiement.
