# ADR-937 — Cycle de vie collaborateur & conventions : audit et plan

Audit du code local (`dev` @ a2b52286), reproduction en lecture seule sur DEV (transaction annulée) et sur le clone `leezr_recipe935`. Aucun développement produit.

---

## 1. P0 — Conventions : cause exacte de « Métallurgie » pour une Company Logistique

### Reproduction (DEV, lecture seule)
| Élément | Valeur constatée |
|---|---|
| Catalogue `convention_collectives` | **1 seule ligne** : IDCC 3248 Métallurgie, `is_active=1`, `verified_at=null`, aucun critère d'activité, 3 règles `to_review` (mutuelle, prévoyance, prime d'ancienneté) |
| JobDomain `logistique` | `convention_refs = null`, `activity_codes = null` |
| Companies Logistique #2 à #5 (dont la Company de recette créée le 03/12) | `candidates = []`, `suggested = []`, `single_match = null`, **`available = [Métallurgie]`** |
| Companies / contrats / établissements portant une convention | **0** (personne ne l'a confirmée) |

Clone local (catalogue officiel KALI synchronisé, ADR-932) : `framework()` d'une Company Logistique → `candidates = []`, `available = [Métallurgie]` (même résultat). 287 conventions, **IDCC 16 présente mais `is_active=0`** ; son article 1er cite 49.41B (stocké dans `activity_criteria.official.codes`) mais `activity_criteria.codes` (critères publiés) est vide. Actives : Métallurgie + « CC Beta » (9999, marqueur exclu). Logistique a `activity_codes FR = [49.41B]`, aucune convention curée.

### Chaîne et cause
1. **`database/seeders/ConventionCollectiveSeeder.php`** — appelé par `SystemSeeder` → `system:sync` à **chaque déploiement DEV et PROD** (ADR-832, donnée « possédée par le code ») — installe la Métallurgie *de test* (« ⚠️ INDICATIF — NON EXHAUSTIF ») comme **convention active** du marché FR. C'est la seule convention présente sur DEV et (même code, même étape de déploiement) sur PROD.
2. **`ConventionDiscovery::forCompany`** ne propose que des conventions **actives** liées au JobDomain (`convention_refs`, `activity_codes` ∩ `activity_criteria.codes`) ou au NAF de la Company. Sur DEV : rien de curé, aucun code → **aucune candidate**. Elle ignore `activity_criteria.official.codes` (champ d'application officiel extrait du texte, ADR-932) : IDCC 16 ne peut pas être trouvée même là où le catalogue existe.
3. **`WorkingTimeSetupService::framework()`** renvoie `available` = **toutes** les conventions actives du marché, sans lien avec le métier ; **`_WorkingTimeSetup.vue`** les présente dans un unique sélecteur « Convention » → la Métallurgie est **la seule option affichée** à un owner Logistique (libellée « non vérifiée », non présélectionnée).
4. Même liste globale ailleurs : établissements (`EstablishmentService:32`), formulaire de contrat (`RegulatoryContext:234`, exception justifiée exigée), Platform (`JobdomainModernizationController:48`).

**Nature :** une valeur de référence globale (donnée de test installée comme catalogue), présentée comme choix ; **ni candidate, ni défaut, ni affectation**.

### Risque réel
- Aucune règle Métallurgie n'est appliquée aujourd'hui : `PayrollRuleResolver` / `ConventionCollectiveRule::isApplicable()` n'appliquent qu'une règle **validée** (C1) ; les 3 règles sont `to_review`.
- Mais un owner qui confirme la **seule option proposée** enregistre IDCC 3248 sur la Company (`confirmConvention`) → `ApplicableConvention::resolve` la rend applicable à tous ses contrats (préavis `NoticeControl`/`ConventionalParameters`, comptage `CountingRules`, contrats, futures règles validées, libellés). Erreur réglementaire probable dès qu'une règle serait validée.
- Pas de fuite entre Companies (catalogue global, affectation par `company_id`).
- Company sans convention confirmée : `origin = company_unconfirmed`, aucune règle conventionnelle ; une convention historique non confirmée reste **lue** par le moteur (`unconfirmed_legacy`) — signalée, à neutraliser.

---

## 2. Cycle de vie : diagnostic factuel

| Sujet | Existant (référence) | Constat |
|---|---|---|
| Statuts salarié | `Employee::STATUSES` active / inactive / on_leave / suspended / terminated + `preparatory_at` (recrue) ; `TRANSITIONS` | `terminated → []` : **réembauche impossible** sur la même fiche |
| Statuts contrat | draft / active / suspended / terminated / cancelled (ADR-773) ; avenants ADR-867 | ✔ séparé du statut salarié |
| Compte | `Membership.suspended_at` + `POST /company/members/{id}/suspend` | **non relié** à la sortie |
| Intégration | `OnboardingInvitation` + `HiringFileReadModel` (ADR-796/934) | ✔ |
| Sortie | `TerminateEmployeeUseCase` (`POST /workforce/employees/{id}/terminate`, `workforce.manage`) ; dialogue « Fin de collaboration » `_PersonFile.vue` ; préavis `NoticeControl` (ADR-928) | **effet immédiat** : statut `terminated` et contrat terminé **à la saisie**, même si la date de fin est future ; motif réduit à resignation / dismissal / other |
| Effets de la sortie | aucun listener de `employee.terminated` | plannings futurs **conservés**, compte **actif**, demandes de congé / feuilles de temps ouvertes **non traitées**, aucune annulation de départ |
| Liste Collaborateurs | `PeopleListReadModel::list` : tous les employés, filtre `employment_status` optionnel | **les sortis restent dans la liste principale** ; idem recherche globale (ADR-935), même source |
| Effectif | `EmployeeReadModel::countByStatus` ; résumé « actifs » de l'annuaire | correct par statut, mais un départ futur est déjà compté sorti |
| Pré-paie | `PayrollPopulation` inclut le salarié sur le mois de sortie (dates) ; `PrePayrollVariables` (absences) ; heures et HS (`TimeCountingEngine`, `OvertimeQuota`) ; moteur brut→net (`PayrollCalculationEngine`, règles à revoir) | aucun décompte de sortie |
| Documents | moteur `GenerateDocumentUseCase` + modèles (contrats) | aucun modèle de sortie |
| Tests existants | `Adr928OperationalControlsTest`, `WorkforceContractIntegrityTest`, `Adr818HiringTest`, `M7Lot3SelfServiceTest`, `Adr915/916/918`, `Adr799` | ne couvrent ni sortie différée ni liste des anciens |

---

## 3. Cycle cible (aucune table de statuts supplémentaire : situation DÉRIVÉE de faits datés)

```
 À intégrer ──activation──▶ À venir ──date d'entrée──▶ Actif ◀──retour──▶ Absent / suspendu
 (preparatory_at)          (contrat actif,            (contrat actif)     (on_leave / suspended :
                            début > aujourd'hui)                            jamais une sortie)
                                                         │ « Préparer le départ » (date effective future)
                                                         ▼
                                                  Départ en cours ──annulation / correction──▶ Actif
                                                  (departure planifié,
                                                   préavis, solde en préparation)
                                                         │ date effective atteinte (tâche quotidienne)
                                                         ▼
                                                       Sorti ──clôture du solde──▶ Ancien collaborateur
                                                         │                         (historique, lecture selon droits)
                                                         └── réembauche : nouveau contrat sur la MÊME fiche ──▶ À venir / Actif
```
Effets à la **date effective** (pas à la saisie) : contrat `terminated`, salarié `terminated` + `termination_date`, compte suspendu (ou maintenu en libre-service selon décision D4), créneaux futurs retirés après revue, demandes de congé futures annulées, feuilles de temps : à valider avant clôture. Tout est réversible jusqu'à la date effective ; après, une correction passe par une nouvelle décision tracée.

---

## 4. Maquette fonctionnelle (Company, Vuexy existant)

**Collaborateurs** — un sélecteur compact (pas d'onglets imbriqués) : `En poste (48)` · `Arrivées (3)` · `Départs (2)` · `Anciens (17)`. Défaut = En poste. Chaque ligne : nom, fonction, situation (badge), prochaine date utile (« arrive le 12/01 », « part le 31/01 »), action principale.

**Fiche** — bandeau de situation (« En poste depuis le 03/02/2025 · CDI · Chauffeur-livreur ») ; actions selon droits : Modifier, Avenant, **Préparer le départ** (si actif / absent), Annuler le départ (si en cours), Réembaucher (si ancien) ; onglet Historique : contrats successifs et événements.

**Préparer le départ** (dialogue en étapes, ≤ 4 écrans, champs selon le cas) :
1. Motif (démission, licenciement, rupture conventionnelle, fin de CDD — présélectionnée si CDD arrivant à terme —, fin de période d'essai, retraite, autre) ;
2. Dates : notification, fin de préavis calculée (`NoticeControl`), date de sortie (jamais la date du jour par défaut), dispense éventuelle ;
3. Points ouverts (lecture seule, liens) : créneaux après la sortie, congés posés, feuilles de temps à valider, paie non clôturée, documents attendus ;
4. Récapitulatif : décompte de sortie préparé (lignes et statuts), documents à produire → « Programmer le départ ».

**Décompte de sortie** (dans la fiche, droits rémunération) : lignes avec statut `Calculé` · `À vérifier` · `Non calculable (donnée/règle manquante)` · `Validé pour la paie` ; aucune ligne inventée ; mention « préparation — le bulletin et le net restent produits par votre paie ».

---

## 5. Matrice des calculs de départ

| Élément | Moteur existant | État | Données / règle nécessaires | Contrôle |
|---|---|---|---|---|
| Salaire restant dû (prorata) | pré-paie, `PayrollPopulation` (période) | partiel : population OK, **pas de prorata entrée/sortie** | salaire contrat, jours travaillés | à valider RH |
| Heures sup. / complémentaires | `TimeCountingEngine`, `OvertimeQuota`, `PayrollCarriedHours` | **heures qualifiées : oui ; montants : non** (pas de taux dans le résolveur) | taux légaux/conventionnels validés | feuilles de temps validées |
| Nuit / dimanche / férié | `PlanningComplianceEngine`, `PublicHolidays` | **détectés, non valorisés** | majorations validées | idem |
| Primes / variables | `PrePayrollVariables`, actes (`acts_cents`) | transmis comme variables | — | décision RH |
| Congés non pris / ICCP | soldes de congés (ledger) | **solde : oui ; indemnité : non** | règle 1/10e vs maintien (Market), salaire de référence | calcul comparé, validation |
| Préavis non effectué | `NoticeControl` (durée) | **durée : oui ; indemnité : non** | salaire de référence | décision (dispense) |
| Indemnité de licenciement | — | **absente** | règle légale + conventionnelle validée, ancienneté, salaire de référence | arbitrage si faute |
| Indemnité de fin de CDD | — | **absente** | 10 % (légal) / exceptions | cas d'exclusion à confirmer |
| Repos compensateurs | `OvertimeQuota` (contingent) | partiel | règle validée | — |
| Avances / retenues | moteur brut→net (déductions) | hors périmètre de la sortie | justificatif | décision RH |
| Dispositions conventionnelles | `ConventionalParameters` (validées seulement) | dépend de la convention **confirmée** | règles validées | P0 obligatoire avant |
| Net à payer / cotisations | `PayrollCalculationEngine` (règles non certifiées) | **non revendiqué** | — | jamais présenté comme net légal |

---

## 6. Documents de fin de contrat

| Document | Existant | Plan |
|---|---|---|
| Certificat de travail | — | modèle du marché (moteur de documents existant, `legal_status` à valider), prérempli, versionné, archivé dans le dossier |
| Reçu pour solde de tout compte | — | généré **à partir des sommes validées/versées** (jamais d'une simulation), suivi remise / signature non bloquante |
| Attestation France Travail | — | **préparation seulement** : récapitulatif des données utiles + rappel de l'obligation ; aucune transmission revendiquée |
| Dernier bulletin | hors périmètre (pré-paie) | lien vers la paie |
| Documents de rupture (convention de rupture, lettre) | modèles de documents génériques | modèles optionnels du JobDomain, statut juridique affiché |

---

## 7. Droits (côté serveur, réutilisation des permissions existantes)

| Action | Permission existante | Écart |
|---|---|---|
| Consulter salariés / anciens | `workforce.view` + périmètre `WorkforceAccess` (ADR-767) | anciens = même périmètre |
| Créer une embauche | `workforce.manage` | — |
| Préparer / annuler un départ | `workforce.manage` | aujourd'hui même droit pour tout |
| Voir / préparer les montants | `workforce.compensation_read` / `workforce.payroll_prepare` (`PayrollConfidentiality`) | à appliquer au décompte |
| Valider le décompte pour la paie | `workforce.payroll_validate` | — |
| Documents de sortie | `workforce_documents.generate` | — |
| Accès compte | `members.manage` (suspension existante) | appliqué automatiquement à la date |

Aucune nouvelle permission proposée (décision D6 si séparation « valider un départ » souhaitée).

---

## 8. Plan d'implémentation (lots ordonnés)

| Lot | Contenu | Dépend de | Risques | Tests / validation | Complexité |
|---|---|---|---|---|---|
| **P0 — Associations intelligentes JobDomain / NAF / Conventions** (remplace P0-A/P0-B, ADR-938) | voir §8 bis | — | Companies ayant déjà confirmé : conservées, signalées si leur convention n'est plus candidate | `Adr938ConventionAssociationsTest` + recette clone | élevée |
| **P1-A Situation & listes** | read-model de **situation** dérivée (§3) ; Collaborateurs : sélecteur En poste / Arrivées / Départs / Anciens, défaut En poste ; recherche globale : anciens marqués et hors « En poste » ; effectifs | — | compteurs existants (widgets) à aligner | listes, compteurs, recherche, périmètres | moyenne |
| **P1-B Départ daté & effets** | `TerminateEmployeeUseCase` scindé : **programmer** (départ en cours, réversible) / **appliquer à la date** (commande quotidienne idempotente) ; effets : contrat, statut, suspension du compte (D4), créneaux futurs, congés futurs ; annulation / correction ; **réembauche** (`terminated → active` par nouveau contrat, même fiche) | P1-A | tâche planifiée (scheduler PROD absent historiquement à vérifier) | dates futures/passées, annulation, réembauche, accès | élevée |
| **P2-A Assistant « Préparer le départ »** | dialogue 4 étapes (§4), motifs, préavis, points ouverts (lecture des modules actifs seulement) | P1-B | — | E2E bureau + mobile | moyenne |
| **P2-B Décompte de sortie** | service `ExitStatement` réutilisant soldes de congés, heures qualifiées, `NoticeControl`, règles Market/convention **validées** ; lignes à statut (calculé / à vérifier / non calculable / validé) ; export vers la pré-paie (variables existantes) ; masqué sans `compensation_read` | P0, P1-B, **D5** | règles légales non validées → lignes « non calculables » | cas CDI démission, CDD, licenciement, congés restants, HS | élevée |
| **P3-A Documents de sortie** | modèles certificat de travail et reçu STC (moteur existant, statut juridique), préparation France Travail, suivi de remise | P2-B, **D6** | validation juridique des modèles | génération, archivage, droits | moyenne |
| **P3-B Entrée & ergonomie** | assistant d'embauche : fonction → contrat → infos → documents → date → intégration (ADR-934 conservé) ; suppression des doubles saisies relevées ; moment d'activation explicite (« devient actif le … ») | P1-A | — | parcours A et F | moyenne |

---

## 8 bis. P0 — Associations intelligentes JobDomain / NAF / Conventions (ADR-938)

**Pourquoi l'existant ne marche pas de bout en bout.** Deux moteurs divergents : Platform (`JobdomainActivities`, ADR-929/932/933) calcule par activité les conventions citées par le champ d'application officiel, observées (DSN) et référencées ; la Company (`ConventionDiscovery`) ne lit que les critères « publiés » (`activity_criteria.codes`, vides après la synchronisation KALI), les observations et `convention_refs` (globales au métier, sans justification), **et seulement les conventions `is_active`** (les conventions importées du catalogue officiel sont créées inactives) ; puis l'écran offre la liste globale des actives. Aucune décision Platform par activité (retenir / exclure, justification, conditions) n'existe.

**Modèle (minimal)**
- table `jobdomain_convention_associations` : métier, marché, activité (ou tout le métier), convention, décision `include` / `exclude`, justification (obligatoire), conditions (activité réelle, sous-secteur, établissement, territoire, population), empreinte de la preuve officielle au moment de la décision (→ « à revoir » si la source change), auteur, date ; les `convention_refs` existantes y sont reprises (inclusions « tout le métier »).
- Companies : `convention_justification`, `convention_basis` (preuve au moment de la confirmation) ; une convention hors propositions exige une justification.
- États distincts : **catalogue** (en vigueur / terminée, source officielle ou non), **association** (officielle, observée, administrée, exclue, ambiguë, à revoir), **règles** (validées / partiellement / à revoir / aucune). `is_active` ne filtre plus les propositions.

**Moteur unique** `ConventionCandidates` (lu par Platform ET Company) — valeur probante décroissante : déclarée par la Company elle-même (registre officiel) › citée par le champ d'application officiel (mention partielle ou conditionnelle → « à examiner ») › associée par Platform (justifiée) › observée (indice statistique). Une exclusion Platform retire la convention (sauf déclaration de la Company, signalée). L'absence d'observation DSN ne vide jamais la proposition. Recalcul à la lecture : toute évolution du catalogue officiel est prise en compte sans action.

**API** Platform : activités enrichies (décisions, exclues, à revoir) ; `POST/DELETE /jobdomains/{id}/conventions/associations`. Company : cadre = propositions justifiées ; `GET …/conventions/search` (« Autre convention », catalogue officiel en vigueur) ; confirmation avec justification hors propositions. Établissements et contrats : mêmes propositions + recherche justifiée.

**Écrans** Platform › JobDomain › Règles de travail : le tableau d'activités existant montre pour chaque convention sa preuve et deux actions « Retenir » / « Exclure » (dialogue court : justification + conditions), une section « Exclues » réversible, « Ajouter une convention » (catalogue), puis l'aperçu de configuration existant. Company : sélecteur des propositions avec leur explication, lien « Autre convention… » (recherche + justification), message clair sans proposition.

**Sécurité réglementaire** convention non confirmée jamais appliquée (`ApplicableConvention`) ; seeder de test retiré de `system:sync`, convention 3248 conservée (référentiel officiel), désactivée de la liste générique et ses 3 règles de test (jamais validées) retirées ; choix déjà confirmés intacts.

## 9. Recette (clone fidèle, scénarios exécutables)

A. CDI : embauche → activation → démission avec préavis → départ en cours → date → décompte → ancien.
B. CDD : fin programmée, indemnité de fin de CDD (si règle validée, sinon « non calculable »), certificat, sortie.
C. Licenciement : préavis, indemnité (non calculable sans règle validée → arbitrage).
D. Départ avec congés restants, HS non validées, paie ouverte : blocages explicites, jamais de montant inventé.
E. Arrêt maladie / suspension : jamais « sorti », reste « En poste / absent ».
F. Réembauche d'un ancien : nouveau contrat, historique intact.
G. Manager sans `compensation_read` : décompte sans montants (serveur).
H. Deux Companies : aucun salarié, document ni montant croisé.
I. Logistique (IDCC 16 candidate) vs autre métier : aucune Métallurgie proposée.
P0 (ADR-938) : Logistique / 49.41B → IDCC 16 (et 7004, citée aussi : à départager) ; entreposage 52.10B → plusieurs candidates dont une conditionnelle ; métier non logistique (restauration 56.10C → 1501) ; convention non confirmée jamais appliquée ; champ d'application ambigu (partiel / conditionnel) signalé ; convention absente des observations DSN proposée par le champ officiel ; exclusion / inclusion justifiées ; preuve officielle modifiée → association « à revoir ».
J. Bureau + téléphone : listes, fiche, assistant, documents.

---

## 10. Décisions métier indispensables

- **D1** Retirer la Métallurgie de test du catalogue système et la désactiver là où elle n'est utilisée par personne (DEV/PROD : personne). → recommandé : oui.
- **D2** Charger le catalogue officiel (archive KALI DILA) sur DEV puis PROD et rattacher IDCC 16 à Logistique dans Platform (source : article 1er de la CCN du 21/12/1950). → recommandé : oui (opération Platform, pas de code).
- **D3** La sortie prend effet **à la date effective** (fin de journée), réversible avant. → recommandé.
- **D4** Accès au compte d'un ancien salarié : suspendu à la date de sortie, ou maintenu N jours en lecture seule pour récupérer bulletins/documents ? → proposé : maintenu 90 jours en lecture seule, puis suspendu.
- **D5** Périmètre v1 du décompte : ICCP (comparaison 1/10e / maintien), indemnité de fin de CDD, indemnité légale de licenciement, indemnité compensatrice de préavis — **calculées seulement avec des règles Market validées** ; sinon « non calculable ».
- **D6** Documents v1 : certificat de travail + reçu STC ; France Travail en préparation seulement. Une permission distincte « valider un départ » est-elle nécessaire, ou `workforce.manage` + `workforce.payroll_validate` suffisent ? → proposé : réutiliser.
