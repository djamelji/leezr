# Workforce — Conception métier de référence (dossier indépendant)

> **Exigence non négociable (2026-11-25) : Workforce est un moteur RH UNIVERSEL pour tous les JobDomains et tous
> les Markets.** France, transport, logistique, 125 % / 150 % et conducteurs sont des **cas d'épreuve**, jamais
> l'architecture — voir [13](13-architecture-universelle.md), [14](14-matrice-portabilite.md), [15](15-audit-universalite-scenarios.md).
>
> **Statut : PROPOSÉ (ADR-907), conception uniquement.** Aucun code, aucune migration, aucune écriture hors clone.
> Établi le 2026-11-25 à partir : du code (`app/`, `resources/js/`, `database/`), des ADR 561→906, des audits
> (`../audit-produit-reel/`, `../p0-presence/`, `../p1/`, `../stabilisation-e2e/`), des documents Workforce 6
> (`../01…44`), d'observations navigateur sur clones marqués, et de sources juridiques publiques citées.

## Légende — chaque affirmation porte son niveau de preuve
| Marque | Sens |
|---|---|
| **[C]** | confirmé par le code (fichier cité) |
| **[O]** | observé dans le navigateur sur un clone (capture dans `observations/` ou dans les dossiers P0/P1) |
| **[P]** | proposé par cette conception (n'existe pas encore) |
| **[J]** | règle juridique **non validée** : source publique citée, à faire valider par un juriste avant implémentation |
| **[D]** | décision produit ou juridique requise (doc 11) |

## Sommaire
1. [Cahier des charges consolidé](01-cahier-des-charges.md)
2. [Cartographie des domaines métier](02-cartographie-domaines.md)
3. [Architecture du moteur de règles](03-architecture-moteur-regles.md)
4. [Modèle canonique temps / présence / absence](04-modele-canonique-temps.md)
5. [Catalogue des règles et conventions à étudier](05-catalogue-regles-conventions.md)
6. [Matrice de 146 scénarios métier](06-matrice-scenarios.md)
7. [Analyse des écarts Leezr / conception (moteurs)](07-analyse-ecarts.md)
8. [Parcours UX/UI cibles et wireframes](08-parcours-ux-wireframes.md)
9. [Évolutions Platform / Company / Employee](09-evolutions-platform-company-employee.md)
10. [Roadmap par dépendances métier](10-roadmap.md)
11. [Décisions produit et validations juridiques](11-decisions-a-prendre.md)
12. [Critères de recette de bout en bout](12-criteres-recette.md)
13. [Architecture universelle : six couches, articulation, stratégies, extensions](13-architecture-universelle.md)
14. [Matrice de portabilité : logistique FR, restauration FR, coiffure FR, Royaume-Uni](14-matrice-portabilite.md)
15. [Audit d'universalité des 146 scénarios (+ 8 scénarios de portabilité)](15-audit-universalite-scenarios.md)

`observations/` : captures et journal (`observations-log.json`) de l'exploration du 2026-11-25 (clone `leezr_audit_p1h`,
rôles : responsable / propriétaire, salarié mobile, administrateur Platform). Script : `../p1/scenarios/obs-conception.mjs`.
Limites de l'exploration : le formulaire de demande d'absence **mobile** n'a pas été ouvert par le script (`o6` montre
le portail) et l'onglet « conventions » du JobDomain Logistique n'a pas été atteint (`o7-jobdomain` montre la liste) ;
ces deux points sont donc marqués **[C]** (lus dans le code) et non **[O]** dans les documents. Les observations des
recettes P0 / P1 / stabilisation (rôles responsable, RH, salarié mobile clair et sombre) complètent ce corpus.

## Les cinq constats qui fondent la refonte
1. **Le temps n'a pas de modèle canonique** [C] : une feuille de temps porte `worked`, `planned`, `leave_minutes`,
   `daily_overtime_minutes` et des métadonnées (`weekly_overtime_minutes`, nuit, dimanche, férié). Le « temps manquant »,
   l'« absence partielle », l'« interruption », le « temps validé » et les « compensations » n'existent pas comme notions.
   D'où les contradictions : un départ anticipé ne peut pas devenir une absence partielle (seulement « justifié / non
   justifié ») ; l'absence justifiée créée depuis un incident est toujours d'une journée entière.
2. **Les heures supplémentaires sont calculées à la journée et payées à un taux unique** [C] : `total_overtime_minutes`
   = somme des dépassements **journaliers** (seuil = horaire hebdo / 5) ; le dépassement hebdomadaire n'est jamais payé ;
   le seuil de la tranche 25 % est la constante `8.0` dans `ComputePayrollUseCase` et les deux tranches sont multipliées
   par le **même** `overtime_rate_bps`. Le droit français décompte à la **semaine** (L3121-28) avec des tranches
   (L3121-36 supplétif : +25 % 8 h, +50 % au-delà) [J].
3. **Le moteur de règles est bon dans son principe mais presque vide** [C] : `WorkforceRuleResolver` sait résoudre
   Market → convention → Company → contrat avec nature `legal_min/legal_max/config` et refuse qu'une Company affaiblisse un
   minimum légal. Mais : 8 règles Market FR, **une** convention (Métallurgie, 3 règles de paie), aucune règle de
   majoration, de contingent, de nuit, de temps partiel, de forfait, de dimanche ou de jour férié ; aucune dimension
   « catégorie professionnelle » ni « régime de décompte ».
4. **Le contrat ne porte pas ce qui détermine les règles** [C][O] : type, modèle (`horaire / forfait_jours /
   forfait_heures`), heures hebdomadaires, convention, salaire. Ni catégorie (cadre / ETAM / ouvrier / personnel roulant),
   ni coefficient, ni régime de décompte (hebdomadaire, modulé, cycle, équivalence), ni établissement d'affectation.
5. **Les actions ne sont pas là où naît la situation** [O] : le menu d'un créneau propose « Détail, Modifier, Dupliquer,
   Copier, Annuler » — aucune action « absent / parti plus tôt / remplacer / absence partielle ». L'absence partielle
   existe (formulaire Absences, « Quelques heures seulement ») mais n'est reliée ni au planning ni aux incidents.

## Ce qui est conservé (fonctionne et doit rester)
Résolution normative et datée (`WorkforceRuleResolver`), gouvernance Market à deux opérateurs [O], moteur de présence
et incidents (P0) [C], pointage multicanal, ledger de congés idempotent [C], feuilles de temps avec empreinte et verrou,
garde « pas de saisie déductible », isolation multi-tenant, RBAC par domaine/périmètre, avenants datés.
