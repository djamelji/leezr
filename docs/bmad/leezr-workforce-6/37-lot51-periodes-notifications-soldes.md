# Workforce 6.0 · 37 — Lot 5.1 : plusieurs périodes par jour, prérequis notifications, soldes hors année courante

> 2026-11-24 · ADR-896 · local, non poussé, non déployé. Base : lot 5 (`4863f1b9`). Écritures sur le clone
> `leezr_recipe_lot0` uniquement ; `leezr` lue seulement (aucune donnée modifiée). Navigateurs de recette en Europe/Paris.

## 1. Plusieurs périodes de pointage dans une journée

### Audit
| Point | Constat |
|---|---|
| Moteur | `ClockInUseCase` refusait seulement un pointage **ouvert** : plusieurs pointages terminés le même jour étaient déjà possibles. |
| Portail | `selfClockState` ne renvoyait que le **dernier** pointage : une fois « Terminé », plus aucun bouton ; heures du jour = celles de la dernière période seulement (8 h 30 + 0 min affichait « 0 min »). |
| Chevauchements | **Aucune garde** : une correction (`UpdateTimeEntryUseCase`) ou une saisie manuelle pouvait recouvrir une autre période ; deux pointages simultanés (double appui, deux appareils) n'étaient pas sérialisés. Sur le clone, la recette du lot 5 avait justement produit une correction recouvrant un pointage QR. |
| Minuit | Une période de nuit encore en cours après minuit était présentée comme un **oubli de sortie** (bandeau, pas de bouton « sortie »). |
| Fuseaux | Une correction envoyée avec un décalage (`+01:00`) était enregistrée à l'**heure murale** au lieu de l'instant UTC ; l'en-tête « Au travail depuis » affichait les chiffres UTC. |
| Récapitulatifs | Feuilles de temps, contrôle des repos/maxima (premier pointage → dernier pointage de la journée), compteurs `me/hours`, exports : **déjà** par somme des pointages → compatibles. |

### Règles retenues
- Une **période** = un pointage (arrivée → sortie) avec ses propres pauses. Plusieurs périodes par jour ; **jamais deux en même temps** : une période (ouverte = jusqu'à maintenant et au-delà) ne peut recouper aucune autre période de la personne — à l'arrivée, à la correction, à la saisie manuelle (422, message traduit nommant la période en conflit). Comparaison en instants UTC.
- Les arrivées d'une même personne sont **sérialisées** (verrou de la fiche salarié dans la transaction).
- **Interruption** entre deux périodes = temps hors travail : ni travail, ni pause ; affichée à part, jamais comptée.
- La journée est la journée locale de la société (ADR-893). Une période commencée la veille et encore ouverte depuis **moins de 24 h** est la période en cours (nuit) ; au-delà, c'est un oubli de sortie qui bloque une nouvelle période jusqu'à correction par le manager (règle existante).
- « Recommencer une période » n'apparaît que si : mode A (pointage horaire, politique effective), toutes les périodes du jour closes, aucune ne se terminant dans le futur, aucun pointage oublié — décidé par le serveur (`day.can_start_period`), affiché dans l'espace salarié, l'accueil et le widget de la barre.
- Les durées sont des minutes entières **tronquées** (comme les pauses et les lignes de feuille de temps ; avant : arrondi implicite de la colonne → écart d'une minute avec la feuille de temps). Seuls les nouveaux calculs sont concernés.
- Repos, maxima, planning, contrat, règles Market : inchangés et appliqués par les moteurs existants (contrôle de conformité, feuilles de temps) ; une nouvelle période n'est pas bloquée par le repos quotidien (règle existante : signalée par le contrôle, pas bloquée au pointage).

### Interface salarié
Bouton « Recommencer une période » ; « Terminer la période » (au lieu de « Terminer la journée ») ; carte « Ma journée en périodes » (périodes, heures travaillées et pauses de chacune, interruptions) dès 2 périodes ; « Heures travaillées » et « Temps de pause » = toute la journée ; « Arrivée » = première période ; « Période terminée » / « N périodes terminées aujourd'hui ». Accueil personnel : carte de pointage masquée hors mode A (elle proposait « Pointer » à un salarié en mode B/C).

## 2. Sujets de notification

- Inventaire : chaque sujet envoyé par le code Workforce (littéral ou dynamique : `request_reminded`/`request_escalated` par étape, `planning_published`/`planning_changed`) est **déclaré** dans `NotificationTopicRegistry` ; `system:sync` (étape `SystemSeeder` → `NotificationTopicSeeder`) les installe par clé unique (ADR-832 : catégorie/portée = code, réglages Platform préservés).
- `workforce.referral_received` n'avait **aucune traduction** (repli sur le libellé anglais pour tout le monde) : traduit fr/en.
- **Prérequis de déploiement** : `php artisan notifications:check-topics` (lecture seule) — échoue si un sujet déclaré manque en base ou si sa catégorie/portée diffère ; signale les sujets non traduits et ceux retirés (jamais supprimés). Ajouté à `deploy/deploy_release.sh` juste après `system:sync` (étapes 5.5b / 5.6b), **avant** l'activation de la release : un échec arrête le déploiement, l'ancienne release reste servie.
- Mesure en lecture sur `leezr` : 47 déclarés / 46 installés — `workforce.request_decided` (lot 5) manque tant que `system:sync` n'y est pas lancé (normal, attendu au déploiement) ; non traduits hors Workforce : `documents.request_cancelled`, `documents.ai_analyzed`, `platform.scheduler_task_failed` (repli sur le libellé, non bloquant).

## 3. Soldes de congés : traitement existant (documenté, non modifié)

| Mécanisme | Comportement réel |
|---|---|
| Registre | `workforce_leave_ledger_entries`, écritures immuables : `accrual`, `grant`, `carry_over`, `reservation`, `release`, `consumption`, `adjustment`, `storno`. Chaque écriture porte un `period_key` `AAAA-MM` (mois du mouvement). |
| Vue annuelle | Les soldes affichés (portail, Absences › Soldes, équipe) lisent le cache `LeaveBalanceCache` **par année** = mouvements dont le `period_key` commence par l'année. |
| Contrôle des demandes | Demande et validation contrôlent le solde **cumulé toutes années** (`computeBalance` sans année) : ce qui reste d'une année **reste utilisable** l'année suivante, sans écriture de report. Le « report » est donc implicite. |
| `carry_over_hundredths` / `carry_over_deadline_month` | Paramétrés par type (CP : 5 j, mars) mais **aucun traitement** ne les applique : ni écriture `carry_over`, ni expiration. Configuration inerte. |
| Congés posés l'année suivante | Une réservation pour une absence de l'année N+1 est datée N+1 : la vue N+1 peut être négative alors que le cumul est positif (mesuré sur `leezr` : 5 réservations 2027, aucun acquis 2027). |
| Ajustement RH (lot 5) | Écriture `adjustment` datée du mois courant ; **aligné au lot 5.1 sur le même contrôle que les demandes** (solde cumulé, jamais négatif) ; la réponse renvoie la vue de l'année et le cumul. Un ajustement « pour l'an dernier » apparaît dans l'année courante de la vue annuelle. |

Aucune seconde comptabilité, aucune donnée historique modifiée. **Décision à prendre (hors 5.1)** : appliquer ou non le plafond / l'échéance de report paramétrés, et choisir ce que la vue annuelle doit afficher (année seule ou cumul utilisable).

## 4. Recette (clone, navigateurs Europe/Paris)

| Parcours | Résultat |
|---|---|
| Deux périodes (Bob, téléphone, appuis réels) | « Recommencer une période » visible après la 1ʳᵉ ; nouvelle période créée, la 1ʳᵉ intacte ; 2ᵉ arrivée simultanée **422** |
| Pause / reprise | début de pause → `on_break` ; reprise → `working` ; sortie → journée en 2 périodes |
| Interruption | 25 min puis, après correction, 30 min affichées « hors travail (ni travail ni pause) », non comptées |
| Total journalier | 2 h + 1 h 56 = **3 h 56** (portail, carte des périodes) ; semaine 11 h 56 (dont la nuit) ; feuille de temps générée : 22/11 2 h, 23/11 6 h, 24/11 3 h 55 (troncature, voir §1) |
| Modification autorisée | manager : période 1 → 08:00-10:00, période 2 → 10:30 (motif) **200** |
| Chevauchement refusé | correction 10:00 → 11:00 : **422** « Cette période chevauche une autre période déjà pointée (10:30 – 12:25, le 24 novembre 2026)… » ; saisie manuelle chevauchante **422** |
| Nuit traversant minuit | saisie 22:00 → 06:00 : 480 min, rattachée au 22/11, répartie 2 h / 6 h dans la feuille de temps ; période ouverte depuis la veille (Alice) affichée « Au travail depuis 17:52 » avec « Terminer la période », sans bandeau d'oubli ; changement d'heure : test serveur (nuit du 25/10, 9 h réelles) |
| Employee mobile | clair et sombre, 0 débordement, 0 erreur JS ; accueil et widget de barre proposent la même action |
| Manager | liste des pointages : les 3 périodes ; export « pointages » : 3 lignes (nuit 22:00 → 06:00) ; export « journalier » : 3 jours |
| Périmètre | un salarié ne peut pas corriger (**403**) |
| Isolation | autre société : refusée (402 sur le clone, module non souscrit ; 404 prouvé par le test serveur) |

Captures : `captures/lot51/`. Données historiques : le pointage n° 27 n'a pas été touché ; sur `leezr`, un seul chevauchement historique (pointages 1243 et 1258, salarié 1339, deux pointages restés ouverts de démonstration) — **non modifié** ; un manager peut les clore l'un après l'autre (la garde ne bloque pas leur correction).

## 5. Tests

`Adr896MultiPeriodDayTest` (5) : deux périodes + pause + interruption + totaux ; corrections et saisies manuelles sans chevauchement ; nuit à travers minuit et changement d'heure ; mode B sans nouvelle période + isolation (404) ; tous les sujets Workforce déclarés, installés, traduits, prérequis en échec si un sujet manque. `LeaveLifecycleTest::test_an_adjustment_uses_the_cumulative_balance_like_a_leave_request`. Suite complète **5 040 réussis, 0 échec, 13 ignorés** (après borne société du verrou, garde ADR-733.2). E2E (clone) : pointage, pauses, compteur, premier jour A→Z, droits, isolation deux sociétés, réglages, ux4, libre-service, congés, portail — **26 réussis, 1 ignoré, 0 échec** ; `hrux4-first-day` réaligné sur l'activation du brouillon depuis sa carte (dérive du lot 4, ADR-894) et sur « Terminer la période ». Build vert.

## 6. Risques résiduels

1. Plafond et échéance de report paramétrés mais inertes ; vue annuelle ≠ solde utilisable (décision §3).
2. Le repos quotidien entre deux journées n'empêche pas une nouvelle période (signalé par le contrôle de conformité, comme avant).
3. Une période ouverte depuis plus de 24 h est traitée comme un oubli (seuil fixe, documenté).
4. Le prérequis notifications n'a pas été exécuté sur DEV/PROD (aucun déploiement) ; sur `leezr` il échoue tant que `system:sync` n'y est pas lancé.
