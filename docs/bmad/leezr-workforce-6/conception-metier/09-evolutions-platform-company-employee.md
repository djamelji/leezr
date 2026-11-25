# 09 — Évolutions Platform, Company, Employee [P]

## Platform (gouverne, ne configure pas les entreprises)
| Évolution | Pourquoi | Contraintes |
|---|---|---|
| Catalogue des **définitions de règles** (typées, modes d'articulation, consommateurs) | supprimer les taux et seuils des composants | versionné avec le code ; lecture dans « Référentiels » [O] |
| **Conventions collectives** : versions, champ d'application, classifications (grilles), règles de temps | IDCC 0016 et candidates logistique | proposition → validation à deux opérateurs → **revue juridique** obligatoire pour `validated` |
| **Calendriers** (fériés nationaux / locaux) par Market | P1 national seulement | données sourcées, insert-or-ignore (existe [C]) |
| JobDomain : **conventions suggérées**, régimes typiques (ex. « roulant », « nuit »), modèles de postes | aider sans déduire | jamais imposé (ADR-799 [C]) |
| Tableau de **couverture juridique** par Market (règles validées / à compléter) | ne pas vendre une conformité inexistante | affiché aux Companies (« contrôles non vérifiables ») |

## Company (comprend et choisit, sans architecture)
| Évolution | Pourquoi |
|---|---|
| Confirmer sa convention (existe [O]) **et** ses établissements, puis voir « Mes règles » (W5) | lisibilité et origine |
| Déposer un **accord d'entreprise** (document + thème + date) qui active des versions de règles permises | seule voie pour déroger quand la loi le permet |
| Choisir dans des **bornes** (nuit, tolérances, jours fériés chômés, délai de prévenance) | pas de contournement |
| Contrats avec **régime et classification** (W6) ; plusieurs régimes dans la même entreprise | A01–A06 |
| Clôture mensuelle (W7) et régularisations | J01, L06 |

## Employee (mobile)
| Évolution | Pourquoi |
|---|---|
| Actions sur son créneau : prévenir d'un retard / d'une absence, partir plus tôt, sortie temporaire (W4) | D05, N01, N02, C03 |
| Justificatifs déposés dans le coffre (antivirus existant) | E04, N06 |
| Semaine et compteurs (HS par tranche, HC, COR, récupération) | N04, N05 |
| Recours sur une décision | N08 |

## Contraintes transverses (rappel)
Un JobDomain par Company ; modules et dépendances automatiques ; RBAC par domaine et périmètre (nouvelles permissions
éventuelles : `rules.agreements_manage`, `payroll.period_close` — à décider D44) ; versions datées partout ; aucune
double saisie ; isolation multi-tenant (les règles de convention sont des **référentiels Platform**, lus par
toutes les Companies qui les confirment, jamais copiés).
