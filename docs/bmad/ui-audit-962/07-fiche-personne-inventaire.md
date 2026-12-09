# 07 — Fiche personne (C-024) : inventaire fonctionnel

> Audit UI 962 · lot H3 · écran **C-024** `/company/people/:personRef/:tab?`
> Nature : **inventaire factuel**, base d'une refonte fonctionnelle. **Aucune proposition de refonte ici.**
> Sources : code `dev` au 2026-12-09 (dernier commit `fe4f3a08`). Chaque affirmation cite `fichier:ligne`.
> Contexte : `02-company-inventory.md:52` (C-024), `:46` (C-018), `:74` (C-046), `:54` (C-026) ; `04-devenir.md:108,114,116,136` (C-024 « Recomposé », C-018/C-046 « Fusionné → C-024 »).

Conventions de ce document :
- **Fréquence** = **hypothèse** (aucune donnée d'usage n'existe) : quotidien / hebdomadaire / mensuel / rare.
- **Profil concerné** = déduit du **nom de la permission** ; les rôles réels sont configurables (C-029), donc c'est aussi une déduction. Profils : **Dir.** (dirigeant / propriétaire), **RH**, **Expl.** (exploitation / planning), **Mgr** (manager d'équipe, périmètre restreint), **Paie**.
- **Risque de migration** = ce qui casserait si l'élément changeait de place (données, parcours, droits, URL, effets de bord).
- Chemins abrégés : `people/` = `resources/js/pages/company/people/` ; `emp/` = `resources/js/pages/company/workforce/employees/` ; `RM` = `app/Modules/Core/People/ReadModels/PersonFileReadModel.php` ; `EFRM` = `app/Modules/Workforce/ReadModels/EmployeeFileReadModel.php` ; `routes` = `routes/company.php`.
- Libellés entre « » = valeurs exactes de `resources/js/plugins/i18n/locales/fr.json`.

---

## 1. Périmètre technique

### 1.1 Point d'entrée et garde

| Élément | Valeur | Preuve |
|---|---|---|
| Page routée | `people/[personRef]/[[tab]].vue` (10 l.), monte uniquement `_PersonFile` | `people/[personRef]/[[tab]].vue:1-10` |
| Garde front | `module: 'core.members'`, `anyPermission: ['members.view','workforce.view']`, nom de route `company-people-person-ref` | `people/[personRef]/[[tab]].vue:5` |
| API principale | `GET /company/people/{personRef}` — `use-any-permission members.view\|workforce.view`, `personRef` = `user-N` ou `employee-N` | `routes:281-283` |
| Historique | `GET /company/people/{personRef}/history` — même garde | `routes:284-286` |
| Read model | `PersonFileReadModel::get()` décide sections + capacités `can.*` | `RM:25-192` |
| Rafraîchissement temps réel | événements `contract.amendment`, `employee.updated`, `leave`, `time.` filtrés sur la personne | `people/_PersonFile.vue:498-506` |

### 1.2 Fichiers qui composent l'écran (arbre d'imports `.vue` depuis la page)

**Total : 50 fichiers, 14 038 lignes** (dont **33 fichiers / 11 980 l. propres à l'écran** et 17 fichiers / 2 058 l. génériques partagés). Mesuré par `wc -l` sur l'arbre d'imports (profondeur 0→4). L'audit 02 annonçait ≈ 10 200 l. / 27 fichiers (`02-company-inventory.md:52`) : l'écart vient des composants hors `pages/` (documents, signature, dialogues) inclus ici.

| Niv. | Fichier | Lignes | Rôle dans la fiche |
|---|---|---|---|
| 0 | `people/[personRef]/[[tab]].vue` | 10 | page |
| 1 | `people/_PersonFile.vue` | 1 412 | orchestrateur (en-tête, menu, bandeau, 5 rubriques, dialogues) — 47 mentions « ADR- » |
| 2 | `people/_PersonOverview.vue` | 412 | Vue d'ensemble |
| 2 | `people/_PersonIdentity.vue` | 221 | Informations personnelles |
| 2 | `people/_PersonAccess.vue` | 515 | Accès & autorisations |
| 2 | `people/_PersonPayslips.vue` | 109 | Bulletins |
| 2 | `people/_PersonHrLinkDialog.vue` | 128 | Créer fiche salarié / rattacher compte |
| 2 | `people/_DepartureAssistant.vue` | 604 | Assistant départ / parcours de sortie |
| 2 | `people/_EmploymentAtAGlance.vue` | 167 | Bloc « Emploi » de la rubrique Temps |
| 2 | `emp/_EmployeeProfile.vue` | 429 | Emploi (édition RH) |
| 2 | `emp/_EmployeeFields.vue` | 201 | Informations complémentaires |
| 2 | `emp/_EmployeeFunctionsPanel.vue` | 266 | Fonctions |
| 2 | `emp/_EmployeeContract.vue` | 822 | Contrat |
| 2 | `emp/_EmployeeAmendments.vue` | 734 | Avenants |
| 2 | `emp/_EmployeePlanningSection.vue` | 149 | Planning |
| 2 | `emp/_EmployeeActsPanel.vue` | 364 | Statut, rémunération et prestations |
| 2 | `emp/_EmployeeTrackingPanel.vue` | 561 | Suivi du temps (forfaits, charge) |
| 2 | `emp/_EmployeeTimeSection.vue` | 43 | Pointages récents |
| 2 | `emp/_EmployeeLeaveSection.vue` | 77 | Congés & absences |
| 2 | `emp/_EmployeeDocumentsSection.vue` | 159 | Documents RH générés |
| 2 | `emp/_EmployeeSignaturesSection.vue` | 99 | Signatures |
| 2 | `emp/_EmployeeAccessDialog.vue` | 271 | Dialogue « Accès à l'espace collaborateur » |
| 2 | `emp/_GenerateContractDialog.vue` | 305 | Dialogue « Générer un contrat » |
| 2 | `resources/js/views/pages/company-members/MemberDocumentsWorkflowPanel.vue` | 782 | Documents demandés à la personne |
| 2 | `resources/js/company/views/CreateDocumentTypeDrawer.vue` | 231 | Tiroir « type personnalisé » |
| 2 | `resources/js/company/views/DocumentDepositDialog.vue` | 247 | Dialogue « Déposer un document » |
| 2 | `resources/js/pages/company/workforce/signature/_SignatureWizard.vue` | 302 | Assistant de signature |
| 3 | `people/_ExitSettlementTable.vue` | 667 | Décompte de sortie |
| 3 | `people/_ExitDocumentsPanel.vue` | 619 | Documents de sortie |
| 3 | `emp/_RegulatoryContextCard.vue` | 468 | « Cadre de travail » |
| 3 | `resources/js/company/components/MemberProfileForm.vue` | 286 | formulaire identité (compte) |
| 3 | `resources/js/components/workforce/DeclareAbsenceDialog.vue` | 233 | « Déclarer une absence » |
| 4 | `emp/_ConventionPopulationPanel.vue` | 87 | « Situation pour la convention » |
| — | **génériques** : `AppSectionNavigation` 177, `AppPageHeader` 102, `ErrorState` 54, `MoneyDisplay` 29, `AppAdaptiveDialog` 82, `AppDrawer` 86, `StatusChip` 118, `AppMoneyField` 77, `AppDateField` 91, `AppDialog` 75, `AppStatusChip` 40, `DynamicFormRenderer` 379, `DocumentViewerDialog` 518, `DocumentVersionsTimeline` 122, `DocumentMandatoryChip` 57, `DocumentStateChip` 33, `DocumentConstraintsInline` 18 | 2 058 | |

Non montés par la fiche bien que dans `people/` : `_HireContract.vue`, `_HireWizard.vue`, `_OnboardingReviewDialog.vue`, `_PeopleDirectory.vue`, `_PeopleSpace.vue`, `_PersonAddDrawer.vue`, `_PersonPreview.vue`, `_MemberHealth.vue`, `_PendingAccessReview.vue`, `_RoleCapabilities.vue` (annuaire C-026 / embauche).

### 1.3 Adresses historiques qui aboutissent ici

| Adresse | Comportement | Preuve |
|---|---|---|
| `/company/members/:id` (C-018) | résout `membership_id` → `personRef` via `/company/people/resolve`, `router.replace` ; **`?legacy=1` conserve l'ancienne fiche membre** | `resources/js/pages/company/members/[id].vue:66-78` |
| `/company/workforce/employees/:id` (C-046) | `router.replace('/company/people/employee-:id')` ; **`?legacy=1` conserve l'ancienne fiche RH** | `resources/js/pages/company/workforce/employees/[id].vue:79-86` |
| `/company/members`, `/company/people/hr`, `/company/workforce/employees` | redirigent vers l'annuaire (pas vers la fiche) | `resources/js/plugins/1.router/additional-routes.js:55-57` |
| `?tab=<section>` (ancien format) | réécrit en chemin `/company/people/{ref}/{tab}` au montage | `people/_PersonFile.vue:398-405` |
| `/{ref}/contract`, `/payslips`, … (section) | ouvre la rubrique parente et défile jusqu'à la section | `people/_PersonFile.vue:121-132,418` |
| `?do=deposit\|request\|sign\|add-contract`, `?addContract=1` | déclenche une action du menu après chargement | `people/_PersonFile.vue:374-386,448` |
| `user-N` alors qu'une fiche RH existe | URL réécrite vers `employee-N` (référence canonique) | `RM:52` ; `people/_PersonFile.vue:362-366` |

---

## 2. Structure, profondeur et conditions d'apparition

### 2.1 Rubriques (onglets) et sections

Le serveur renvoie `available_sections` (11 clés possibles) ; le front les range en **5 rubriques** (`people/_PersonFile.vue:92-109`).

| Rubrique (libellé desktop / mobile) | Sections contenues | Condition serveur de chaque section |
|---|---|---|
| « Vue d'ensemble » / « Synthèse » | `overview`, `history` | `overview` toujours (`RM:130`) ; `history` si `audit.view` **et** traces d'audit existantes (`RM:153-155`) |
| « Informations & emploi » / « Infos » | `personal`, `employment` | `personal` toujours (`RM:130`) ; `employment` si fiche RH + module `workforce` + `view_hr` (`RM:122-135`) |
| « Documents & contrats » / « Docs » | `contract`, `documents`, `payslips` | `contract` ajouté côté front dès que `employment` existe (`_PersonFile.vue:96`) ; `documents` si docs RH (module `workforce_documents`) **ou** `core.documents` + `documents.view` (`RM:142-147`) ; `payslips` si `DocumentAccessPolicy` paie (`RM:149-151,195-205`) |
| « Temps & absences » / « Temps » | `planning`, `time`, `leave` | si `employment` et module `workforce_planning` / `workforce` / `workforce_leave` actif (`RM:136-140` ; `EFRM:27-30,59-67`) |
| « Accès & autorisations » / « Accès » | `access` | `view_access` = `members.view` **et** `MembershipSecurityPolicy::canSeeAccountDetails` (`RM:64,131-133`) |

Libellés : `fr.json` `people.groups.*` / `people.groupsShort.*`. Les titres de sections (`h6`) n'apparaissent que si la rubrique contient plus d'une section (`_PersonFile.vue:118`).

### 2.2 Profondeur de navigation

| Niveau | Mécanisme | Exemple le plus profond | Preuve |
|---|---|---|---|
| 1 | 5 rubriques (`AppSectionNavigation` : `VTabs` desktop, barre de boutons mobile avec « Plus » si débordement) | « Documents & contrats » | `_PersonFile.vue:826-830` ; `core/components/AppSectionNavigation.vue:33-41` |
| 2 | sections empilées dans la rubrique (défilement) | Contrat → Documents → Bulletins | `_PersonFile.vue:1002-1145` |
| 3 | sous-panneaux d'une section / filtre | section « Pointage » = 3 panneaux ; section Documents = 4 puces de filtre | `_PersonFile.vue:1196-1200,1047-1065` |
| 4 | carte imbriquée | Contrat › « Cadre de travail » › « Situation pour la convention » | `emp/_EmployeeContract.vue:242-246` ; `emp/_RegulatoryContextCard.vue:185` |
| + | dialogues / tiroirs au-dessus | Menu « Actions » › « Décompte de sortie » › assistant (4 étapes) › tableau › dialogue de correction | `_PersonFile.vue:330-331` ; `_DepartureAssistant.vue:143-170` ; `_ExitSettlementTable.vue:527-630` |

### 2.3 Variantes selon la personne

| Cas | Ce qui change | Preuve |
|---|---|---|
| Compte sans fiche salarié | pas de rubrique Temps ; Infos = identité seule ; carte « Fiche salarié » + « Créer la fiche salarié » (si `create_hr_record`) | `_PersonOverview.vue:308-326` ; `RM:108` |
| Salarié sans compte | pas d'identité compte ; menu « Rattacher à un compte » (si `link_account`) ; accès : « Donner accès » | `RM:109` ; `_PersonAccess.vue:174` |
| Départ programmé (`departing`) | bandeau avertissement + parcours de sortie (3 boutons) + « Actions restantes » ; menu « Modifier le départ », « Annuler le départ », « Décompte de sortie » | `_PersonFile.vue:698-823,326-331` ; `RM:184-189` |
| Ancien collaborateur (`former`) | bandeau info, « Réembaucher », plus d'intégration ni d'alertes, « Contrat terminé (ancien collaborateur) » | `_PersonFile.vue:772-804` ; `EFRM:57-58` ; `_PersonOverview.vue:235` |
| Arrivée (`arriving`) / contrat actif non finalisé | bandeau « Contrat actif depuis le … — embauche à finaliser » + « Finaliser l'embauche » → `/company/workforce/hiring` | `_PersonFile.vue:706-719` |
| Modules inactifs | sections masquées côté serveur (`workforce`, `workforce_planning`, `workforce_leave`, `workforce_documents`, `core.documents`, `workforce_contract`) | `RM:28,105,144,197` ; `EFRM:27-30` |
| Hors périmètre RH | fiche indisponible (« Fiche indisponible ») sauf facette annuaire | `RM:80-82` ; `_PersonFile.vue:535-543` |

---

## 3. Inventaire par zone

Colonnes : **ID** · **Type** (I = information, A = action) · **Élément / libellé** · **Droit / capacité** · **Profil** · **Dépendances** · **Fréq. (hypothèse)** · **Existe aussi ailleurs** · **Risque de migration** · **Preuve**.

### 3.1 En-tête (visible sur toutes les rubriques)

| ID | T | Élément / libellé | Droit / capacité | Profil | Dépendances | Fréq. (hyp.) | Existe aussi ailleurs | Risque de migration | Preuve |
|---|---|---|---|---|---|---|---|---|---|
| H1 | I | Nom affiché, sur-titre « Fiche collaborateur », retour « Équipe » | facette lue (members.view ou workforce.view) | tous | — | quotidien | annuaire `_PeopleDirectory.vue`, aperçu `_PersonPreview.vue` | titre de document (`_PersonFile.vue:475`) | `_PersonFile.vue:557-561` |
| H2 | I | Avatar / initiales | idem | tous | compte | quotidien | annuaire | faible | `:564-579` |
| H3 | I | Puce état d'accès (« Accès actif », « Invitation envoyée », « Accès suspendu », « Aucun accès à Leezr », « Compte lié »…) | détail si `view_access`, sinon seulement « Compte lié »/aucun | Dir., RH | compte | quotidien | Accès (A1), Vue d'ensemble (O10), annuaire | calcul `accountMeta` partagé par 3 composants | `:134-149,580-588` |
| H4 | I | Puce statut de travailleur (si ≠ salarié ; rouge « à confirmer ») avec infobulle | `view_hr` | RH, Paie | fiche RH | rare | section Pointage › prestations (T6) | infobulle cite un chemin d'UI « fiche › Temps & absences › Prestations » | `:589-599` ; `fr.json acts.statusToConfirmHint` |
| H5 | I | Puce « Propriétaire » ou nom du rôle d'accès (orange si administratif) | `view_access` (rôle renvoyé par `account()`) | Dir. | compte | hebdo | Accès (A3) | — | `:600-617` |
| H6 | I | E-mail de connexion, poste (« Poste non défini »), service, responsable, statut d'emploi | e-mail : `view_access` ; poste/service : `view_hr` | tous | fiche RH | quotidien | Vue d'ensemble O3, Infos P3, Temps T1, aperçu annuaire | données **répétées 4 fois** dans l'écran | `:619-640` |
| H7 | A | Bouton principal « Modifier » → ouvre Infos › Emploi en édition (sinon Infos personnelles) | `edit_hr` (workforce.manage + périmètre) ou `edit_identity` (members.manage) | RH, Dir. | fiche RH / compte | hebdo | P3 « Modifier », T1 « Modifier dans Emploi » | déclenche l'édition par signal (`editSignal`) + double `nextTick` | `:154-167,263-264,648-656` |
| H8 | A | Menu « Actions » (jusqu'à **14 entrées**, filtrées) — détail ci-dessous | variable | — | — | — | — | — | `:303-334,657-691` |

Entrées du menu « Actions » (`_PersonFile.vue:303-334`) :

| ID | Libellé | Condition | Profil | Effet | Doublon dans l'écran | Fréq. (hyp.) |
|---|---|---|---|---|---|---|
| M1 | « Ajouter un document » | rubrique documents + `documents.view` + `documents.manage` | RH | `DocumentDepositDialog` | « Téléverser » par pièce (D5) | hebdo |
| M2 | « Demander un document » | idem | RH | ouvre Documents puis le menu de demande (attente ≤ 2,4 s) | D3 « Demander un document » | hebdo |
| M3 | « Générer un contrat » | `generate_contract` (workforce_contract.generate + module `workforce_contract`) | RH | `GenerateContractDialog` | dialogue « Aucun document à faire signer » (G4) | mensuel |
| M4 | « Faire signer » | fiche RH + `view_signatures` + `workforce_signature.request` + `workforce_documents.view` | RH | présélectionne le dernier document non signé → `SignatureWizard` | D10 (avenants « Signature électronique ») | mensuel |
| M5 | « Gérer l'accès » | `manage_access` (members.invite ou members.manage) + fiche RH | Dir., RH | `EmployeeAccessDialog` | A2 « Donner accès », O6 étape « Accès à l'espace collaborateur » | rare |
| M6 | « Créer la fiche salarié » | `create_hr_record` | RH | `PersonHrLinkDialog` (create) | O9 | rare |
| M7 | « Rattacher à un compte » | `link_account` | RH+Dir. | `PersonHrLinkDialog` (link) | — | rare |
| M8 | « Historique » | `view_history` + section history | Dir. | ouvre/défile vers O11 | B4, O11 | rare |
| M9 | « Suspendre l'accès » (rouge) | `suspend_access` | Dir. | bascule sur Accès + ouvre le dialogue | A6 | rare |
| M10 | « Réembaucher » | `rehire` (situation `former`) | RH | dialogue G2 | B5 | rare |
| M11 | « Modifier le départ » | `change_departure` | RH | assistant en mode `correct` | — | rare |
| M12 | « Annuler le départ » | `change_departure` | RH | dialogue G1 (motif obligatoire) | — | rare |
| M13 | « Décompte de sortie » | `open_settlement` | RH, Paie | assistant parcours, étape 1 | B2 | rare |
| M14 | « Préparer le départ » (rouge) | `prepare_departure` (situation active/absente) | RH | assistant 4 étapes | — | rare |

### 3.2 Bandeau de situation (sous l'en-tête, si départ / ancien / arrivée)

| ID | T | Élément / libellé | Droit | Profil | Dépendances | Fréq. (hyp.) | Ailleurs | Risque de migration | Preuve |
|---|---|---|---|---|---|---|---|---|---|
| B1 | I | Texte de situation daté (`people.departure.banner.*`), « Accès à Leezr conservé jusqu'au {date}. » | `view_hr` (situation) | RH, Mgr | statut d'emploi, `metadata.departure` | rare | annuaire (statut) | calcul `EmploymentSituation::of` côté serveur | `_PersonFile.vue:698-726` ; `RM:168-169` |
| B2 | A | « Décompte financier · {état} » | `open_settlement` | RH, Paie | départ daté | rare | M13 | ouvre l'assistant en mode `settlement` | `:733-741` |
| B3 | A | « Documents de sortie · {n}/{total} remis » / « Finaliser la sortie » | `open_settlement` | RH | départ daté | rare | — | idem, modes `documents` / `finalize` | `:742-759` |
| B4 | A | « Historique » | section history | Dir. | audit | rare | M8, O11 | — | `:760-769,782-791` |
| B5 | A | « Réembaucher » | `rehire` | RH | ancien | rare | M10 | — | `:793-803` |
| B6 | I | « Actions restantes » : validations en attente, décompte (non calculable / à vérifier / à valider / à transmettre), documents à remettre, créneaux/congés/feuilles/pointages après la sortie | `edit_hr` (données `departure_impacts`, `exit_*`) | RH, Expl., Paie | modules planning, temps, congés | rare | Temps (planning/pointage/congés) | agrège 4 sources serveur | `:186-226,805-822` ; `RM:171-182` |
| B7 | A | « Finaliser l'embauche » → `/company/workforce/hiring` | aucun contrôle front | RH | contrat actif + embauche non finalisée | rare | page Embauche | lien en dur | `:706-719` |

### 3.3 Rubrique « Vue d'ensemble »

| ID | T | Élément / libellé | Droit | Profil | Dépendances | Fréq. (hyp.) | Ailleurs | Risque de migration | Preuve |
|---|---|---|---|---|---|---|---|---|---|
| O1 | I | Alertes RH (« Aucun contrat actif… », « Un contrat en brouillon est à activer. », « {count} demande(s) de congé en attente. ») | `view_hr` | RH, Mgr | non ancien | quotidien | cockpit / congés | alertes calculées par `EFRM::alerts` | `_PersonOverview.vue:115-124` ; `EFRM:58` |
| O2 | I+A | Carte « Intégration du collaborateur » (n/N) — étapes « Informations du collaborateur », « Contrat de travail », « Signature du contrat », « Accès à l'espace collaborateur », « Programmer le premier créneau » ; bouton « Faire » par étape | chaque étape : `edit_hr` / `manage_contracts` / `workforce_signature.request` / `manage_access` / section planning | RH | non ancien ; modules signature, planning | hebdo (arrivées) | page Embauche `/company/workforce/hiring`, aperçu annuaire (`_PersonPreview.vue:239`) | « Faire » ouvre 5 cibles différentes (section, drawer, dialogue) | `_PersonOverview.vue:60-78,126-182` |
| O3 | I | Carte « Emploi » : « Poste métier », « Service » + responsable, « Contrats » (type · h/semaine · depuis), puce statut contrat | `view_hr` | tous | fiche RH | quotidien | H6, P3, T1, C-042 registre | 4ᵉ affichage du poste | `_PersonOverview.vue:190-249` |
| O4 | I | « Rémunération » (montant / fréquence) | `view_compensation` = `workforce.compensation_read` + `view_hr` | Dir., RH, Paie | contrat | mensuel | Contrat (C3), avenants | **confidentiel** | `_PersonOverview.vue:250-264` ; `RM:73,112` |
| O5 | I+A | « Avenants en cours » (puces) → clic ouvre Contrat | `workforce.view` (API) | RH | contrat | mensuel | Contrat › Avenants (C6) | appel API supplémentaire `/amendments` | `_PersonOverview.vue:37-43,265-283` |
| O6 | I+A | « Suivi du temps » (mode + origine « hérité du poste … ») + « Modifier » → Réglages Workforce › pointage | lecture `workforce.view` ; bouton `can('workforce.manage')` | RH | politique de temps | rare | T1 « Modifier le réglage de pointage », T5 | lien vers réglage **de l'entreprise**, pas de la personne | `_PersonOverview.vue:284-304` |
| O7 | A | « Détails » (carte Emploi) → Infos › Emploi | section employment | RH | — | hebdo | H7 | — | `_PersonOverview.vue:198-205` |
| O8 | I+A | « Au quotidien » : « Planning » (prochain créneau), « Dernier pointage », « Congés » (solde + demandes en attente, badge), « Documents RH » (n) — chaque ligne ouvre la section | sections planning/time/leave/documents | Mgr, Expl., RH | modules | **quotidien** | Temps (T2-T8), Documents (D) | chaque ligne = lien interne | `_PersonOverview.vue:87-108,334-375` |
| O9 | I+A | Carte « Fiche salarié » + « Créer la fiche salarié » (compte sans fiche) | `create_hr_record` | RH | module workforce | rare | M6 | — | `_PersonOverview.vue:308-326` |
| O10 | I+A | Ligne « Accès & autorisations » (état · rôle) → rubrique Accès | lien actif si `view_access` | Dir. | compte | hebdo | H3, A1 | ligne cliquable affichée même sans droit (clic sans effet) | `_PersonOverview.vue:376-406` |
| O11 | I | Panneau repliable « Historique » (frise : action, date, auteur) — chargé à l'ouverture | `audit.view` + traces | Dir. | audit | rare | M8, B4 ; `/company/audit` | libellés `people.history.*` ; repli sur code technique | `_PersonFile.vue:853-901,430-440` |

### 3.4 Rubrique « Informations & emploi »

| ID | T | Élément / libellé | Droit | Profil | Dépendances | Fréq. (hyp.) | Ailleurs | Risque de migration | Preuve |
|---|---|---|---|---|---|---|---|---|---|
| P1 | I+A | « Informations personnelles » : formulaire du compte (`MemberProfileForm`, champs dynamiques par rôle) ou lecture « E-mail de connexion », « E-mail RH (contact) », « Téléphone », « N° collaborateur » ; nom verrouillé si identité partagée | édition `edit_identity` (members.manage) ; nom `edit_global_name` | Dir., RH | compte (membership) | mensuel | Mon profil (`/company/profile`), ancienne fiche membre `?legacy=1` | identité partagée multi-entreprises (`identity_shared`) ; champs masqués quand repris par l'éditeur RH (`hidden-codes`) | `people/_PersonIdentity.vue:111-190` ; `_PersonFile.vue:918-928` ; `RM:94-95` |
| P2 | A | Dialogue « Modifier une information contractuelle » / « Confirmer la modification » | idem | RH | contrat établi | rare | P5 | — | `_PersonIdentity.vue:205-217` |
| P3 | I+A | « Emploi » (`EmployeeProfile`) : Prénom, Nom, Email, Téléphone (si pas de facette accès), « Matricule », « Date d'embauche », « Date de sortie », « Département », « Poste », « Responsable » ; bouton « Modifier » / « Enregistrer » | **front : `can('workforce.manage')`** (sans périmètre) ; API `PUT /workforce/employees/{id}` : `workforce.manage` | RH | fiche RH | hebdo | H6, O3, T1 ; ancienne fiche RH `?legacy=1` | propage le nom vers le compte (`LinkedIdentityService`) | `emp/_EmployeeProfile.vue:23,94-103,107-421` ; `routes:892` |
| P4 | I+A | « Activités exercées par cette personne » : interrupteurs conduite / régulation / encadrement | `edit_hr` | RH, Expl. | fiche RH ; jobdomain (activités) | rare | Postes (activités du poste) | déclenche des exigences de pièces (permis) | `_PersonFile.vue:957-981,458-473` |
| P5 | I+A | « Fonctions » : « Poste principal (contrat) », fonctions complémentaires datées (prime, avenant), heures planifiées par fonction, « Exigences par fonction » ; « Ajouter une fonction », « Suspendre », « Reprendre », « Retirer » | lecture `workforce.view` ; actions `data.rights.manage` (serveur) ; POST `workforce.manage` | RH, Expl. | fiche RH ; postes | mensuel | — | jargon (« affectation opérationnelle », politique de suivi) | `emp/_EmployeeFunctionsPanel.vue:54-127,177-262` ; `routes:814-815` |
| P6 | I+A | « Informations complémentaires » (champs dynamiques entreprise ; « Information sensible masquée » ; « {n} information(s) à vérifier » ; « Anciennes saisies (non utilisées) ») + « Enregistrer » | lecture `workforce.view` + périmètre ; édition `edit_hr` + `field.editable` | RH | config champs entreprise | mensuel | — | confirmation contractuelle (`confirm_contractual`) | `emp/_EmployeeFields.vue:37-38,72,90-180` ; `routes:914-915` |

### 3.5 Rubrique « Documents & contrats »

| ID | T | Élément / libellé | Droit | Profil | Dépendances | Fréq. (hyp.) | Ailleurs | Risque de migration | Preuve |
|---|---|---|---|---|---|---|---|---|---|
| C1 | I | « Cadre de travail » (« Situation au » date) : Poste, Régime de travail, Catégorie et coefficient, Établissement, Convention collective, Métier de l'entreprise, Accès à Leezr ; bandeau « Vérifications réglementaires en cours de validation » ; « Dispositions de la convention (n) » | `workforce.view` + périmètre (API) | RH | contrat en vigueur ; Markets/convention | rare | Réglages convention (entreprise) | chaîne réglementaire (convention, population) | `emp/_RegulatoryContextCard.vue` ; `routes:962` |
| C2 | A | « Confirmer » (régime, catégorie, établissement) ; « Oui, c'est notre lieu de travail » / « Non, définir le lieu réel » ; « Situation pour la convention » › « Confirmer » / « Corriger » ; « Voir le détail » | `canConfirm` = `can('workforce.contracts')` **et** date = aujourd'hui ; établissement : `can('workforce.manage')` | RH | contrat ; établissements | rare | Réglages › Organisation › Établissements | crée un établissement **pour toute l'équipe** depuis une fiche individuelle | `_RegulatoryContextCard.vue:87,202-330,378` ; `_ConventionPopulationPanel.vue:41-82` ; `fr.json c2.headOffice.question` |
| C3 | I | « Contrat en cours » / « Contrat en préparation » : type, dates, heures, modèle de travail, convention, période d'essai ; plans de rémunération | rémunération : `can('workforce.compensation_read')` | RH, Paie | contrat | mensuel | registre `/company/workforce/contracts` (`_ContractSheet.vue` réutilise le même composant) | même composant monté dans 2 écrans | `emp/_EmployeeContract.vue:248-351` ; `workforce/contracts/_ContractSheet.vue:6-7` |
| C4 | A | « Activer », « Abandonner le brouillon » (dialogue motif), « Ajouter un contrat » (tiroir : type, dates, heures, modèle, classification, convention, rémunération ; « Enregistrer en brouillon » / « Créer et activer ») | `workforce.contracts` (v-can) ; champs salaire `workforce.compensation_manage` | RH | fiche RH | mensuel | registre contrats C-042 ; étape d'intégration O2 ; `?do=add-contract` | API `POST contracts` sans middleware de périmètre au niveau route | `emp/_EmployeeContract.vue:229-287,449-467,480-814` ; `routes:972-975` |
| C5 | I | « Autres contrats (brouillons et précédents) » | `workforce.view` | RH | — | rare | registre C-042 | — | `emp/_EmployeeContract.vue:30,401-470` |
| C6 | I+A | « Avenants » / « Vie du contrat » : liste, étapes, « Situation contractuelle au » (tableau avant/après) ; « Nouvel avenant » (tiroir, « Créer le brouillon ») ; par avenant : « Voir le document », « Générer le document »/« Régénérer », « Signature électronique », « Signature papier », « Enregistrer la signature », « Annuler » | tout le bloc d'actions sous `can('workforce.contracts')` ; génération `workforce_contract.generate` ; e-signature `workforce_signature.request` ; salaire masqué sans `compensation_read` | RH | contrat principal ; modules contrat/signature | mensuel | O5 ; registre C-042 (`_ContractSheet`) | « Voir le document » masqué sans droit d'écriture | `emp/_EmployeeAmendments.vue:30-44,236-262,294-314,394-465,492-717` ; `routes:964-971` |
| D1 | I+A | Filtre « Tous » / « Demandés à la personne » / « Contrats & avenants » / « Signatures » | — | RH | — | hebdo | — | filtre purement front | `_PersonFile.vue:70-79,1047-1065` |
| D2 | I+A | « Documents demandés à la personne » + « Demander les pièces manquantes » | `documents.view` ; bouton `documents.manage` | RH, Mgr | `core.documents` | hebdo | Documents › Demandes / Campagnes (`pages/company/documents/_DocumentsRequests.vue`, `_DocumentsCampaigns.vue`) | crée des demandes (effet de bord e-mail) | `_PersonFile.vue:1067-1091,485-495` ; `routes:391` |
| D3 | A | « Créer un type personnalisé » (tiroir), « Demander un document » (menu des types) | `canEdit` = `documents.manage` | RH | `core.documents` | rare / hebdo | M2 ; Documents › Réglages | crée un **type de document entreprise** depuis une fiche | `views/pages/company-members/MemberDocumentsWorkflowPanel.vue:334-366` |
| D4 | I | Tableau des pièces : titre, « Obligatoire », état, échéance « Expire le » | `documents.view` | RH, Mgr | — | hebdo | Documents › Coffre / Conformité | — | `MemberDocumentsWorkflowPanel.vue:403-460` |
| D5 | A | Par pièce : « Approuver », « Téléverser »/« Remplacer le fichier », menu : « Aperçu du document », « Télécharger », « Prolonger », « Rejeter », « Supprimer » | `documents.manage` + `doc.can_review` ; téléchargement `doc.can_download` | RH | — | hebdo | Documents › À traiter (`_DocumentsTodo.vue`) | revue par personRef (`routes:403`) | `MemberDocumentsWorkflowPanel.vue:463-560` |
| D6 | I+A | « Documents RH générés par l'entreprise » : Document, Date, Signature, « Télécharger l'original », « Version signée », « Accès restreint (rémunération) » ; « Tout afficher ({n}) » ; « Voir tout » → `/company/documents/hr` | `workforce_documents.view` | RH | module `workforce_documents` | mensuel | Documents › RH (`workforce/documents/_HrDocumentsView.vue`) | « Voir tout » quitte la fiche sans filtre personne | `emp/_EmployeeDocumentsSection.vue:63-155` ; `_PersonFile.vue:1100-1113` |
| D7 | I | « Signatures » : document, signataire(s), « signé le », « Télécharger le document signé » | `view_signatures` | RH | module signature | mensuel | Documents › Signatures (`workforce/signature/_SignaturesView.vue`) | — | `emp/_EmployeeSignaturesSection.vue:64-99` ; `_PersonFile.vue:1114-1118` |
| D8 | I+A | « Bulletins de paie » : Période, Provenance (Leezr/Externe), État, téléchargement | `view_payslips` (DocumentAccessPolicy paie) | Paie, Dir. | `core.documents` | mensuel | Documents › import bulletins (`_DocumentsPayslipImport.vue`), Mon espace (salarié) | **confidentiel** ; politique paie distincte de `documents.view` | `people/_PersonPayslips.vue:44-96` ; `routes:487-490` |

### 3.6 Rubrique « Temps & absences »

| ID | T | Élément / libellé | Droit | Profil | Dépendances | Fréq. (hyp.) | Ailleurs | Risque de migration | Preuve |
|---|---|---|---|---|---|---|---|---|---|
| T1 | I+A | Bloc « Emploi » : poste, « Contrat en vigueur » (h/semaine, depuis/jusqu'au), avenants, « Suivi du temps » ; « Modifier dans Emploi », « Voir le contrat et les avenants », « Modifier le réglage de pointage » ; alerte « Réglage à revoir : le marché n'autorise pas la configuration choisie. » | boutons `can('workforce.manage')` | RH | fiche RH | hebdo | O3, O6, P3, C3 (**5ᵉ affichage de l'emploi**) | renvoie vers d'autres rubriques | `people/_EmploymentAtAGlance.vue:65-146` ; `_PersonFile.vue:1152-1158` |
| T2 | I | « Planning » : créneaux à venir (10), marque d'absence couvrant le créneau | `workforce.planning_view` (API) | Expl., Mgr | `workforce_planning` | **quotidien** | Planning `/company/workforce/planning` (`planning/index.vue:44`) | — | `emp/_EmployeePlanningSection.vue:25-36` |
| T3 | A | « Programmer un créneau » (dialogue date, début, fin, « Publier immédiatement (visible par le salarié) ») | `can('workforce.planning_manage')` | Expl. | `workforce_planning` | hebdo | grille Planning | publie au salarié (notification) | `emp/_EmployeePlanningSection.vue:82,118` ; `_PersonFile.vue:1173` |
| T4 | A | « Voir tout » → `/company/workforce/planning` | — | Expl. | — | hebdo | — | **sans filtre de personne** | `emp/_EmployeePlanningSection.vue:114` |
| T5 | I+A | « Statut, rémunération et prestations » : statut de travailleur, total validé, prestations du mois ; « Changer le statut », « Déclarer une prestation », « Valider », « Refuser », « Rectifier », « Annuler » | `rights.*` serveur ; API lecture `workforce.view`, déclaration `workforce.time_manage`, statut `workforce.manage` | RH, Paie, Expl. | prestations suivies (statut / jobdomain) | hebdo | Mes prestations (`workforce/_MyActs.vue`), temps | placé dans la section « **Pointage** » | `emp/_EmployeeActsPanel.vue:115-223` ; `routes:806-808` |
| T6 | I+A | « Suivi du temps » : politique et origine, historique du mode, compteurs forfait jours/heures, « Suivi de la charge de travail » ; « Définir une exception », « Déclarer pour cette personne », « Nouveau suivi » ; message « Mise à niveau en attente … migration C2.3 » | `rights.set_exception` / `declare_for` / `review` ; API `workforce.view` / `workforce.time_manage` | RH | modèle de travail (forfait) ; Markets | mensuel | Temps (`time/[[tab]].vue`), réglages pointage | jargon technique visible | `emp/_EmployeeTrackingPanel.vue:176-339,406-508` ; `routes:795-797` |
| T7 | I+A | Pointages des 30 derniers jours (10 affichés) : date, entrée–sortie, état ; « Voir tout » → `/company/workforce/time` | API temps | Mgr, Expl. | `workforce` | **quotidien** | Temps `/company/workforce/time` (cockpit, feuilles) ; O8 « Dernier pointage » | « Voir tout » sans filtre personne | `emp/_EmployeeTimeSection.vue:12-40` |
| T8 | I+A | « Congés & absences » : demandes (Type, Période, jours, Statut), soldes ; « Déclarer une absence » ; « Voir tout » → `/company/workforce/leave` ; « Calendrier » | déclarer : `can('workforce.leave_approve')` ; soldes API `workforce.leave_request` | Mgr, RH | `workforce_leave` | hebdo | Congés `/company/workforce/leave` (`leave/[[tab]].vue`), Mes absences (`workforce/_MyAbsences.vue`) | **pas de validation/refus des demandes ici** ; « Voir tout » sans filtre | `emp/_EmployeeLeaveSection.vue:16-73` ; `components/workforce/DeclareAbsenceDialog.vue:74` ; `routes:1034` |

### 3.7 Rubrique « Accès & autorisations »

| ID | T | Élément / libellé | Droit | Profil | Dépendances | Fréq. (hyp.) | Ailleurs | Risque de migration | Preuve |
|---|---|---|---|---|---|---|---|---|---|
| A1 | I | État du compte + explication (`people.access.stateHint.*`), invitation (validité, envoi, échec d'e-mail, lien expiré) | `view_access` | Dir. | compte | rare | H3, O10 ; annuaire « Santé des comptes » (`_MemberHealth.vue`) | — | `people/_PersonAccess.vue:154-282` |
| A2 | A | « Donner accès » (salarié sans compte) → `EmployeeAccessDialog` | `can.invite` (members.invite, non ancien) | Dir., RH | fiche RH | rare | M5, O2 étape « Accès » | 3 points d'entrée vers le même dialogue | `_PersonAccess.vue:174` ; `RM:100` |
| A3 | I+A | « Rôle attribué » (liste) + « Enregistrer » ; « Propriétaire » figé | `change_role` (members.manage) | Dir. | compte | rare | Rôles `/company/roles` (C-029), annuaire onglet Rôles (C-026) | droits d'accès modifiés depuis la fiche | `_PersonAccess.vue:283-320` |
| A4 | A | « Relancer l'invitation », « Annuler l'invitation » | `can.invite` / `remove_access` | Dir. | invitation | rare | `EmployeeAccessDialog` (« Relancer l'invitation ») | — | `_PersonAccess.vue:183,215` |
| A5 | A | « Réactiver l'accès » | `suspend_access` | Dir. | suspendu | rare | `EmployeeAccessDialog` « Rétablir l'accès » | — | `_PersonAccess.vue:193` |
| A6 | A | « Suspendre l'accès » (dialogue) | `suspend_access` (members.manage, ni propriétaire, ni soi, ni dernier admin) | Dir. | compte | rare | M9, `EmployeeAccessDialog` « Suspendre » | — | `_PersonAccess.vue:204,477` ; `RM:98` |
| A7 | A | « Retirer l'accès » (confirmation) | `remove_access` | Dir. | compte | rare | `EmployeeAccessDialog` « Révoquer les droits » | retour à l'annuaire après suppression | `_PersonAccess.vue:215` ; `_PersonFile.vue:478` |
| A8 | A | Identifiants : « Envoyer l'e-mail de réinitialisation », « Définir le mot de passe » / « Enregistrer le mot de passe » | `manage_credentials` / `set_password` (members.credentials, ni propriétaire ni soi ; mot de passe : non partagé) | Dir. | compte | rare | — | sécurité (secret saisi par un tiers) | `_PersonAccess.vue:340-425` ; `RM:96-97` |
| A9 | I | « Permissions effectives » groupées par domaine (clé technique en infobulle) | `view_access` | Dir. | rôle | rare | matrice des rôles (C-029) | — | `_PersonAccess.vue:436-476` |

### 3.8 Dialogues globaux de la fiche

| ID | T | Élément / libellé | Droit | Profil | Dépendances | Fréq. (hyp.) | Ailleurs | Risque de migration | Preuve |
|---|---|---|---|---|---|---|---|---|---|
| X1 | A | Assistant « Préparer le départ » : étapes « Motif et dates », « À régulariser », « Préparation financière », « Récapitulatif » (stepper masqué en `xs`, plein écran en `xs`) | `prepare_departure` ; API `workforce.manage` + périmètre | RH | statut actif ; propriétaire → successeur | rare | ancienne fiche RH `?legacy=1` (`POST terminate`, `routes:916`) | programme la sortie, annulation des créneaux futurs, politique d'accès | `people/_DepartureAssistant.vue:25-48,143-170` ; `routes:919-923` |
| X2 | A | Parcours « Sortie du collaborateur » : « Départ », « Éléments financiers », « Documents », « Finalisation » | `open_settlement` | RH, Paie | départ daté | rare | — | même dialogue, 2 modes (préparation / parcours) | `_DepartureAssistant.vue:34-37` ; `fr.json departureAssistant.journey` |
| X3 | I+A | « Décompte de sortie » : tableau Élément / Brut / Origine (masqué < md) / État / Action ; « Recalculer », « Transmettre à la pré-paie ({n}) », saisies et corrections motivées, validation / réouverture par ligne | `can.edit` / `can.validate` / `can.see_amounts` (serveur) ; API `workforce.manage` + périmètre | RH, Paie | règles conventionnelles validées | rare | pré-paie (`/company/workforce/payroll`) | **calcul automatique au premier affichage** (`compute` si absent) | `people/_ExitSettlementTable.vue:53-54,114,134,217-233,435-450,527-630` ; `routes:926-931` |
| X4 | I+A | « Documents de sortie » : par document « Aperçu », menu, « Joindre l'attestation officielle », « Confirmer le paiement », « Générer », « Valider », « Enregistrer la remise » | `can.validate_pay_documents` pour reçu/attestation ; API `workforce.manage` | RH, Paie | décompte | rare | Documents RH | génération de documents réglementaires | `people/_ExitDocumentsPanel.vue:117,277-350,367-600` ; `routes:935-943` |
| G1 | A | « Annuler le départ » (motif obligatoire) | `change_departure` | RH | départ programmé | rare | — | trace dans l'historique | `_PersonFile.vue:1258-1293` |
| G2 | A | « Réembaucher » (« Nouvelle date d'entrée », « Type de contrat » CDI/CDD, « Fin du CDD ») | `rehire` | RH | ancien | rare | Embauche | crée un contrat brouillon | `_PersonFile.vue:1296-1345` |
| G3 | A | « Accès à l'espace collaborateur » : « Donner accès », « Relancer l'invitation », « Cycle de vie de l'accès » (« Suspendre », « Rétablir l'accès », « Révoquer les droits ») | API `members.invite` / `members.manage` | Dir., RH | fiche RH | rare | **doublon complet** d'A2/A4-A7 | deux UI pour le même cycle de vie | `emp/_EmployeeAccessDialog.vue:100` ; `routes:948-954` |
| G4 | A | « Aucun document à faire signer » + « Générer un contrat » | `generate_contract` | RH | — | rare | M3 | — | `_PersonFile.vue:1380-1409` |
| G5 | A | « Générer un contrat » : « Modèle de contrat », « Aperçu », « Générer » ; alertes « Modèle non validé juridiquement… », variables manquantes, « Ouvrir les modèles de contrat » | `generate_contract` | RH | module `workforce_contract`, modèle publié, fonction métier | mensuel | Documents › Modèles ; Documents RH « Générer » (`workforce/documents/_GenerateDocumentDrawer.vue`) | — | `emp/_GenerateContractDialog.vue` ; `RM:105` |
| G6 | A | « Déposer un document » (Type, Fichier) | `documents.manage` | RH | `core.documents` | hebdo | Documents (même dialogue, `company/views/DocumentDepositDialog.vue`) | — | `_PersonFile.vue:1367-1372` |
| G7 | A | `SignatureWizard` (présélection du document) | `canSign` | RH | module signature | mensuel | Documents › Signatures | — | `_PersonFile.vue:1373-1378` |
| G8 | A | « Créer la fiche salarié » / « Rattacher à un compte » (« Compte », date d'embauche, matricule ; « Rattacher ») | `create_hr_record` / `link_account` | RH | module workforce | rare | — | change le `personRef` canonique (URL réécrite) | `people/_PersonHrLinkDialog.vue:70-117` ; `_PersonFile.vue:479` |
| G9 | A | Tiroir « type de document personnalisé » | `documents.manage` | RH | `core.documents` | rare | Documents › Réglages (`_DocumentsSettings.vue`) | crée un type pour toute l'entreprise | `_PersonFile.vue:1366` |

### 3.9 Décompte des actions distinctes

Comptage des **actions distinctes visibles par un utilisateur** (un même libellé dans deux zones compte une fois ; sous-actions de formulaire « Annuler/Enregistrer » non comptées) :

| Zone | Actions distinctes |
|---|---|
| En-tête + menu (H7, M1-M14) | 15 |
| Bandeau (B2-B5, B7 ; hors doublons menu) | 4 |
| Vue d'ensemble (O2 « Faire », O5, O6 « Modifier », O7 « Détails », O8 ×4 liens, O9, O10, O11) | 11 |
| Informations & emploi (P1 éditer, P2, P3, P4 ×3, P5 ×4, P6) | 12 |
| Documents & contrats (C2 ×6, C4 ×4, C6 ×8, D1, D2, D3 ×2, D5 ×7, D6 ×3, D7, D8) | 34 |
| Temps & absences (T1 ×3, T3, T4, T5 ×6, T6 ×3, T7, T8 ×3) | 19 |
| Accès (A2-A8) | 9 |
| Dialogues de sortie (X1-X4 : étapes + Recalculer, Transmettre, saisies/corrections, valider/rouvrir, 7 actions documents) | ≈ 14 |
| **Total** | **≈ 118 actions distinctes** |

---

## 4. Réponse aux questions du manager

Q1 = qui est ce collaborateur / sa situation actuelle · Q2 = travaille-t-il aujourd'hui, où, selon quel planning · Q3 = quelque chose demande-t-il mon intervention · Q4 = accès rapide au contrat / documents / absences.

| Question | Éléments qui y répondent | Rubrique / clics depuis l'ouverture | Ce qui manque ou est dispersé (constat) |
|---|---|---|---|
| Q1 | H1-H6, B1, O3, O4, P1, P3, C1, C3 | En-tête (0 clic) + Vue d'ensemble (0 clic) | l'information d'emploi est répétée en H6/O3/P3/T1 ; la situation datée est un bandeau, pas un bloc |
| Q2 | O8 (prochain créneau, dernier pointage), T2, T7, T8 | Vue d'ensemble (0 clic, une ligne chacune) ; détail = rubrique Temps (1 clic) | **aucun élément ne dit « aujourd'hui »** : O8 donne le *prochain* créneau et le *dernier* pointage (`_PersonOverview.vue:91-95`) ; le **lieu** (établissement/site du créneau) n'est affiché ni en O8 ni en T2 (`_EmployeePlanningSection.vue`) — l'établissement n'apparaît que dans « Cadre de travail » (C1) |
| Q3 | O1 (alertes), O2 (intégration), B6 (actions restantes), O8 badge congés, D2/D5 (pièces à valider), T5 (prestations à valider), C6 (avenants à faire avancer), X3/X4 | dispersé sur 4 rubriques + bandeau | pas de liste unique « à traiter » ; les validations de congés ne se font pas dans la fiche (T8) ; pièces à valider visibles seulement dans Documents (1 clic + défilement) |
| Q4 | Contrat : O3 → C3 (1 clic) ; documents : O8 → D (1 clic) ; absences : O8 → T8 (1 clic + défilement après T1-T7) | 1 clic + défilement | Congés est **la dernière section** de la rubrique Temps, après Emploi, Planning, Prestations, Suivi du temps et Pointages (`_PersonFile.vue:1152-1224`) |

Correspondance élément → question (éléments répondant à au moins une question) :

| Q1 | Q2 | Q3 | Q4 |
|---|---|---|---|
| H1, H2, H3, H4, H5, H6, B1, O3, O4, O10, P1, P3, P4, P5, P6, C1, C3, A1, A9 | O8, T2, T3, T7, (C1 établissement) | O1, O2, B6, O5, O8 (badge), D2, D5, T5, T6, C2, C6, X3, X4, A1 (invitation échouée) | O3, O5, O8, C3, C5, C6, D4, D6, D7, D8, T8 |

Éléments ne répondant à **aucune** des quatre questions (configuration ou actions rares) : A3, A8, D3 (type personnalisé), G9, C2 (création d'établissement pour l'équipe), O6/T1 (réglage de pointage entreprise), M6-M7, G8, M11-M14, X1-X2, G1-G2.

---

## 5. Niveaux de confidentialité

| Donnée | Niveau | Droit qui l'affiche (sinon masqué) | Preuve |
|---|---|---|---|
| Nom, photo | annuaire | `members.view` (ou `view_hr`) | `RM:62-64,80` |
| E-mail de connexion, état du compte, rôle, drapeaux, rattachement | compte (sécurité) | `view_access` = `members.view` + `canSeeAccountDetails` | `RM:64,161,165` ; `_PersonFile.vue:142-149` |
| Téléphone, e-mail de contact RH | personnel RH | `view_hr` (workforce.view + périmètre) | `RM:114-116,224-243` |
| Poste, service, responsable, contrat (type, heures) | RH | `view_hr` | `RM:122-124` |
| Salaire (aperçu, contrat, avenants) | **rémunération** | `view_compensation` = `workforce.compensation_read` + `view_hr` ; avenants « montant non affiché » sans `compensation_read` ; documents générés « Accès restreint (rémunération) » | `RM:73,112` ; `_PersonOverview.vue:251` ; `emp/_EmployeeContract.vue:351` ; `emp/_EmployeeAmendments.vue:44` ; `fr.json employeeFile.restricted` |
| Saisie du salaire | rémunération | `workforce.compensation_manage` | `emp/_EmployeeContract.vue:713-741` ; `RM:103` |
| Champs complémentaires sensibles | personnel sensible | masquage serveur `f.masked` (« Information sensible masquée ») | `emp/_EmployeeFields.vue:72` |
| Pièces confidentielles | document | `doc.can_download === false` → « Confidentiel — vous n'êtes pas autorisé à télécharger ce document. » | `MemberDocumentsWorkflowPanel.vue:518-530` |
| Bulletins de paie | **paie** | `DocumentAccessPolicy` catégorie paie (`view_payslips`), jamais `documents.view` seul | `RM:107,195-205` ; `routes:484-490` |
| Montants du décompte de sortie | **paie** | `can.see_amounts` (serveur) | `_ExitSettlementTable.vue:134` |
| Historique (audit) | audit | `audit.view` | `RM:74,153` |

---

## 6. Jargon et concepts internes visibles

| Texte affiché | Où | Preuve |
|---|---|---|
| « Mise à niveau en attente : … disponibles après la migration C2.3. » | Suivi du temps | `fr.json tracking.schemaPending` ; `emp/_EmployeeTrackingPanel.vue` |
| « Réglage à revoir : le marché n'autorise pas la configuration choisie. » | Temps › Emploi | `fr.json glance.policyToReview` ; `people/_EmploymentAtAGlance.vue` |
| « Une disposition ne s'applique … une fois validée par le relecteur juridique » ; « {v} règle(s) validée(s) · {n} à valider » ; « Catégorie normalisée » ; « population » | Cadre de travail | `fr.json c21.rulesNote`, `c2.conventionRules`, `c21.reference` |
| « Modèle non validé juridiquement — vérifiez le contenu avant génération. » | Générer un contrat | `fr.json generateContract.notValidated` |
| « Le contrat ne correspond pas au statut déclaré … (fiche › Temps & absences › Prestations) » — le chemin cité n'existe pas sous ce nom (la section s'intitule « Pointage » et le panneau « Statut, rémunération et prestations ») | infobulle en-tête | `fr.json acts.statusToConfirmHint` ; `_PersonFile.vue:1189` ; `fr.json acts.panelTitle` |
| « Permissions effectives » avec clé technique en infobulle | Accès | `_PersonAccess.vue:440-470` |
| « Politique « … » — {origin} », « hérité du poste », « affectation opérationnelle » | Suivi du temps, Fonctions | `fr.json tracking.originLine`, `functions.noAmendment` |
| Historique : code d'action non traduit affiché tel quel (« Shift updated ») | Historique | `_PersonFile.vue:430-436` |
| Vocabulaire non uniforme : « Service » (O3) / « Département » (P3) ; « Collaborateur » / « Employé mis à jour » / « Fiche salarié » ; « Contrats » (O3, `employeeFile.tabs.contract`) / « Contrat » (rubrique) | plusieurs | `fr.json personOverview.department`, `employees.fields.department`, `employees.updated`, `people.hrLink.createTitle` |

---

## 7. Constats

1. **Écran surdimensionné** : 50 fichiers / 14 038 lignes (33 fichiers / 11 980 l. propres) ; l'orchestrateur `_PersonFile.vue` fait 1 412 l. et porte 47 références « ADR- » ; ≈ 118 actions distinctes et un menu « Actions » de 14 entrées possibles. Preuves : arbre §1.2 ; `people/_PersonFile.vue:303-334`.
2. **Emploi affiché 5 fois** : en-tête (`_PersonFile.vue:619-640`), carte « Emploi » de la Vue d'ensemble (`_PersonOverview.vue:190-249`), « Emploi » de la rubrique Infos (`emp/_EmployeeProfile.vue:107-230`), bloc « Emploi » en tête de la rubrique Temps (`_PersonFile.vue:1152-1158` ; `_EmploymentAtAGlance.vue`), « Cadre de travail » du contrat (`_RegulatoryContextCard.vue`, ligne « Poste »). Trois boutons distincts ouvrent l'édition de l'emploi (`_PersonFile.vue:648-656`, `_EmployeeProfile.vue:94-103`, `_EmploymentAtAGlance.vue:65`).
3. **Section « Pointage » surchargée et mal nommée** : elle monte 3 panneaux — « Statut, rémunération et prestations », « Suivi du temps » (forfaits, charge de travail) et les pointages (`_PersonFile.vue:1196-1200`) ; le titre de section reste « Pointage » (`fr.json people.tabs.time`).
4. **Cycle de vie de l'accès en double UI** : la rubrique Accès (`_PersonAccess.vue:174-215`) et le dialogue `EmployeeAccessDialog` (« Cycle de vie de l'accès » : Suspendre / Rétablir / Révoquer, `fr.json employeeAccess.lifecycle.*`) exposent les mêmes opérations ; ce dialogue s'ouvre par 3 entrées (menu M5 `_PersonFile.vue:312-313`, A2 `_PersonAccess.vue:174`, étape d'intégration `_PersonOverview.vue:73`).
5. **Contrat et avenants dupliqués avec le registre** : `_EmployeeContract` et `_EmployeeAmendments` sont montés à la fois dans la fiche (`_PersonFile.vue:1013-1024`) et dans la fiche contrat du registre C-042 (`workforce/contracts/_ContractSheet.vue:6-7`) ; la création d'un contrat a 4 entrées dans la fiche (`emp/_EmployeeContract.vue:229,282`, étape O2 `_PersonOverview.vue:68`, `?do=add-contract` / `?addContract=1` `_PersonFile.vue:374-379,448`).
6. **Historique accessible par 3 chemins** : menu (`_PersonFile.vue:318-319`), bandeau (`:760-769`, `:782-791`), panneau repliable en bas de la Vue d'ensemble (`:853-901`).
7. **Actions enfouies** : les congés (« Déclarer une absence ») sont la 7ᵉ et dernière zone de la rubrique Temps, après Emploi, Planning, 3 panneaux de pointage (`_PersonFile.vue:1152-1224`) ; « Situation pour la convention » est au 4ᵉ niveau (rubrique › Contrat › Cadre de travail › panneau, `_RegulatoryContextCard.vue:185`) ; le décompte de sortie est à 3 niveaux sous un dialogue (`_DepartureAssistant.vue` › `_ExitSettlementTable.vue` › dialogues `:527-630`).
8. **« Voir tout » perd la personne** : Planning, Pointages, Congés et Documents RH renvoient vers la liste générale sans filtre de collaborateur (`emp/_EmployeePlanningSection.vue:114`, `emp/_EmployeeTimeSection.vue:40`, `emp/_EmployeeLeaveSection.vue:72`, `emp/_EmployeeDocumentsSection.vue:148-155`) ; seul « Calendrier » transmet une requête (`_EmployeeLeaveSection.vue:73`).
9. **Q2 « travaille-t-il aujourd'hui, où ? » sans réponse directe** : la Vue d'ensemble montre le *prochain* créneau et le *dernier* pointage (`_PersonOverview.vue:91-95`) ; aucun lieu/site n'est affiché dans le planning de la fiche (`emp/_EmployeePlanningSection.vue`).
10. **Q3 « que dois-je traiter ? » dispersé** : alertes (`_PersonOverview.vue:115-124`), intégration (`:126-182`), actions restantes du bandeau (`_PersonFile.vue:805-822`), pièces à valider (`MemberDocumentsWorkflowPanel.vue:463`), prestations à valider (`emp/_EmployeeActsPanel.vue:194-210`), avenants à faire avancer (`emp/_EmployeeAmendments.vue:394-465`) ; les demandes de congé en attente sont comptées (O8) mais **ne peuvent pas être validées dans la fiche** (`emp/_EmployeeLeaveSection.vue`, aucune action de décision).
11. **Gardes front plus larges que la capacité serveur** : `EmployeeProfile` affiche « Modifier » sur `can('workforce.manage')` (`emp/_EmployeeProfile.vue:23,95`) alors que le serveur calcule `edit_hr` avec le périmètre (`RM:72`) ; même chose pour `_EmploymentAtAGlance.vue:65,146` et `_PersonOverview.vue:292`. L'API `PUT /workforce/employees/{id}` n'a que `workforce.manage`, sans `$employeeScope` (`routes:892`), et le contrôleur charge l'employé `withoutGlobalScopes()` sans contrôle de périmètre visible (`app/Modules/Workforce/Employees/Http/EmployeeController.php:196-219`) — **à vérifier** (fait de code, pas de test d'exploitation mené). Idem `POST employees/{id}/contracts` et `/activate` sans `$employeeScope` au niveau route (`routes:972-975`).
12. **Actions présentées sans effet** : la ligne « Accès & autorisations » de la Vue d'ensemble est cliquable même sans la rubrique Accès (clic sans effet, `_PersonOverview.vue:376-379`) ; l'entrée de menu « Suspendre l'accès » appelle `openSection('access')` (`_PersonFile.vue:320-321`) — si l'acteur a `members.manage` sans `canSeeAccountDetails`, la rubrique n'existe pas (`RM:64,98,131`) et le dialogue ne s'ouvre pas (`_PersonAccess.vue:109` n'est jamais monté) — **à vérifier** selon la politique `MembershipSecurityPolicy`.
13. **Configuration d'entreprise depuis une fiche individuelle** : création d'un établissement « pour toute l'équipe » (`fr.json c2.headOffice.question` ; `_RegulatoryContextCard.vue:282-296`), création d'un type de document entreprise (`MemberDocumentsWorkflowPanel.vue:337` ; `_PersonFile.vue:1366`), lien vers le réglage de pointage de l'entreprise (`_PersonOverview.vue:298` ; `_EmploymentAtAGlance.vue:146`), changement de rôle RBAC (`_PersonAccess.vue:283-310`).
14. **Interfaces legacy encore livrées** : `?legacy=1` conserve les anciennes fiches membre et RH (`members/[id].vue:66-67`, `workforce/employees/[id].vue:79-80`), qui montent une partie des mêmes sections (`emp/_EmployeeContract`, `_EmployeeAccessDialog`, etc. — cf. `02-company-inventory.md:161-171`).
15. **Mobile** : la navigation se replie en barre de boutons avec « Plus » (`core/components/AppSectionNavigation.vue:33-41`) — 5 rubriques tiennent en largeur ≥ 320 px (64 px/onglet) ; en revanche plusieurs tableaux n'ont aucune variante mobile : pièces demandées (colonne d'actions fixée à 220 px, `MemberDocumentsWorkflowPanel.vue:403-415`), avenants (`emp/_EmployeeAmendments.vue:294,628`), bulletins (`people/_PersonPayslips.vue:44`), congés (`emp/_EmployeeLeaveSection.vue:60`), documents générés (`emp/_EmployeeDocumentsSection.vue:63`) — 0 occurrence de `smAndDown`/`d-md-none` dans ces fichiers ; le stepper de l'assistant de départ est masqué en `xs` (`_DepartureAssistant.vue:162-169`) ; le décompte masque seulement la colonne « Origine » sous `md` (`_ExitSettlementTable.vue:228`).
16. **Jargon interne visible** : « migration C2.3 », « le marché n'autorise pas », « relecteur juridique », « Catégorie normalisée », clé de permission en infobulle, chemin d'UI erroné dans l'infobulle du statut (§6).
17. **Chargements en cascade** : la fiche charge `/company/people/{ref}` puis `/workforce/employees/{id}` (`_PersonFile.vue:81-86,357-389`), la Vue d'ensemble ajoute `/time-policy` et `/amendments` (`_PersonOverview.vue:37-40`), le décompte de sortie déclenche un **calcul** (POST) au premier affichage (`_ExitSettlementTable.vue:54`) ; « Demander un document » attend la section par boucle de 20 × 100 ms + 400 ms (`_PersonFile.vue:277-282`).
