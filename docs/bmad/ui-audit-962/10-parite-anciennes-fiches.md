# 10 — Parité des anciennes fiches personne avant retrait (C-024, étape P6-B)

> **Mise à jour 2026-12-09 (après l'audit) — état des écarts et preuves.** Vues `?legacy=1` retirées sur DEV après relecture (ADR-962.26) ; adresses et API conservées.
>
> | Écart | État | Preuve |
> |---|---|---|
> | G-1 suppression d'une pièce depuis la fiche | **corrigé** (ADR-962.22 : routes par personRef) | `Adr772AccountlessEmployeeDocumentCycleTest::test_a_person_document_is_deleted_by_person_ref…` ; e2e `ui962-c024-p6b-parity` cas 1 (DELETE → 200) |
> | G-2 « Appliquer les suggestions » | **corrigé** (même contrôleur, écrivain canonique) | même test (sans suggestion → 422) — un cas e2e avec suggestions réelles reste **à prouver** (nécessite une analyse IA) |
> | G-3 motif du retrait d'accès, retour à la liste | **corrigé** : motif facultatif (comme l'ancien) consigné dans l'audit, on reste sur la fiche RH | e2e `ui962-c024-p5` « remove access with a reason » + ligne d'audit vérifiée |
> | G-4 « compte sans rattachement » | **inatteignable par l'application** (3 retraits délient, FK `SET NULL`, rattachement exige l'appartenance ; 0 ligne DEV/clone) | ADR-962.22 addendum |
> | R-1 `GET /company/members/{id}` | **corrigé** : projection « qui est qui » pour `members.view` seul (ADR-816/787) | `CompanyMemberProfileTest` (négatifs + positif) ; e2e parité cas 2 |
> | Liens vivants (cockpit, documents RH) | **corrigés** : ouvrent la fiche sur Temps / Documents | ADR-962.22 |
> | Cas 2, 3, 6, 7, 8, 10 (§6.3) | **prouvés** ordinateur (+ téléphone pour 2, 8, 10) | e2e `ui962-c024-p6b-parity.spec.js` ; le cas 7 a trouvé et fait corriger un défaut (formulaire rouvert après brouillon) |
> | Cas 4, 5, 9 | prouvés ailleurs | G-3 (p5), `adr940-departure-lifecycle.spec.js`, ADR-962.22 |
> | AM-11, AM-15, AM-19, AE-07, AE-19, AE-21, AE-31 (preuves d'effet réel) | **prouvés** (ADR-962.25) ; 5 défauts trouvés et corrigés (IA jamais transmise ni lancée pour une fiche RH, faux « appliqué », relance inopérante, liens `/api` directs en 400) | e2e `ui962-c024-p6b-proofs.spec.js` ; Feature `Adr772AccountlessEmployeeDocumentCycleTest::test_adr962_25_*` |
> | Refus des anciennes adresses (autre Company, hors périmètre) | **prouvé** | e2e `ui962-c024-p6b-parity` « old addresses refused… » |
> | Cas 11 (3 specs `?legacy=1`) | **adaptés** ; vues historiques **retirées** sur DEV, adresses conservées (ADR-962.26) | `e3r-r3`, `m7-lot2-people`, `m7-lot4-recette` ; recette de clôture |
> | Cas 12 (anciens liens en PROD) | **décision propriétaire** (lecture PROD) | — |


> Audit UI 962 · C-024 · étape **P6-B**. Nature : **AUDIT UNIQUEMENT** — aucun code modifié, rien supprimé.
> But : démontrer, action par action, que chaque fonction des **anciennes fiches** (fiche membre `/company/members/:id`, fiche RH `/company/workforce/employees/:id`, accessibles aujourd'hui par `?legacy=1`) a une destination dans la **fiche personne** `/company/people/{personRef}`, ou dire précisément pourquoi elle est abandonnée. **La décision de retrait n'appartient pas à cet audit** (cible `08-fiche-personne-cible.md:78,89` : « `?legacy=1` retiré après vérification qu'aucune fonction n'y est seule »).
> Sources : branche `dev`, dernier commit `887f1805` (ADR-962.20 addendum), 2026-12-09. Chaque affirmation cite `fichier:ligne`. En cas de doute : « à vérifier ».

Abréviations :
- `OM` = `resources/js/pages/company/members/[id].vue` (ancienne fiche membre) ; `OE` = `resources/js/pages/company/workforce/employees/[id].vue` (ancienne fiche RH).
- `PF` = `resources/js/pages/company/people/_PersonFile.vue` ; `PO` = `people/_PersonOverview.vue` ; `PI` = `people/_PersonIdentity.vue` ; `PA` = `people/_PersonAccess.vue` ; `emp/` = `resources/js/pages/company/workforce/employees/` ; `MDW` = `resources/js/views/pages/company-members/MemberDocumentsWorkflowPanel.vue` ; `MPF` = `resources/js/company/components/MemberProfileForm.vue`.
- `RM` = `app/Modules/Core/People/ReadModels/PersonFileReadModel.php` ; `routes` = `routes/company.php` ; `PS` = `resources/js/modules/company/people/person.store.js`.
- IDs `H*, M*, B*, O*, P*, C*, D*, T*, A*, X*, G*` = inventaire `07-fiche-personne-inventaire.md`.
- États de la personne : **CS** compte seul (membre sans fiche RH) · **AC** salarié avec compte · **SC** salarié sans compte · **ACT** en poste · **DEP** départ programmé · **ANC** ancien collaborateur.
- Statut : **Repris** (même fonction, même composant ou même endpoint) · **Fusionné** (fonction conservée, déplacée/regroupée, éventuellement avec une règle d'accès alignée sur le serveur) · **Abandonné** (raison citée) · **ÉCART** (aucune destination fonctionnelle).
- Preuve : spec e2e `tests/e2e/…` ou test Feature `tests/Feature/…` ; « À prouver » = aucune preuve automatisée trouvée pour le parcours dans la nouvelle fiche.

---

## 1. Mécanique actuelle des anciennes adresses

| Élément | Comportement réel | Preuve |
|---|---|---|
| `/company/members/:id` | garde de page `module: core.members`, `permission: members.view` (`OM:2`). Sans `?legacy=1` : `GET /company/people/resolve?membership_id=:id` puis `router.replace('/company/people/{ref}')` en **conservant toute la query sauf `legacy`** ; échec → toast + `company-people` (`OM:67-80,83`). | e2e `m7-lot4-recette.spec.js:59`, `m7-lot2-people.spec.js:202-205` ; Feature `M7Lot2OperationalPersonFileTest::test_legacy_ids_are_resolved_in_their_own_space` |
| Résolution serveur `membership_id` | exige `members.view` (403 sinon) ; renvoie `employee-N` si une fiche RH liée existe **et** que le module `workforce` est actif, sinon `user-N` (`app/Modules/Core/People/Http/PersonController.php:86-96`). Route : `use-any-permission members.view\|workforce.view` (`routes:279-280`). | idem |
| `/company/workforce/employees/:id` | garde `module: workforce`, `permission: workforce.view` (`OE:26`). Sans `?legacy=1` : `router.replace('/company/people/employee-:id')`, query conservée hors `legacy` (`OE:80-87`) — aucun appel serveur, l'id est un id Employee. | e2e `m7-lot4-recette.spec.js:60` (`?tab=contract` → `/contract`) |
| `?tab=` hérité | la nouvelle fiche réécrit `?tab=x` en chemin `/company/people/{ref}/x` (`PF:404-411`) et ouvre la rubrique ou la section (`PF:121-132,375`). Les 8 onglets de `OE` (`OE:90-95` : overview, profile, contract, planning, time, leave, documents, history) ont tous un équivalent (`PF:92-109`). `OM` n'avait pas d'onglet adressable (`OM:27`, état local). | e2e `m7-lot4-recette.spec.js:60` |
| `user-N` alors qu'une fiche RH existe | URL réécrite vers `employee-N` (`RM:53` ; `PF:368-372`). | Feature `PersonFilePhase1Test::test_linked_person_user_ref_resolves_to_canonical_employee` |
| `?legacy=1` — ce qu'il ouvre | **uniquement** l'ancienne interface des deux pages ci-dessus (`OM:67,83` ; `OE:80,83`). Aucune garde de routeur ne le traite : `resources/js/plugins/1.router/guards.js` et `additional-routes.js` n'en parlent pas (le seul « legacy » de `people/` est la redirection `?tab=roles` de `people/index.vue:10-14`, sans rapport). | grep `legacy` |
| `?legacy=1` — qui y renvoie | **aucun lien applicatif** : ni `resources/js`, ni `app/`, ni `resources/views`. Seuls des tests l'utilisent : `tests/e2e/m7-lot2-people.spec.js:196`, `m7-lot4-recette.spec.js:70`, `e3r-r3.spec.js:17,31`. | grep `legacy=1` |

Constat transversal : les sous-composants `emp/_Employee*.vue` sont **partagés** entre `OE` et la nouvelle fiche. Toute évolution récente (ADR-962.14 → 962.20 : établissement déplacé, congés décidables sur place, etc.) s'applique donc aussi à l'ancienne fiche RH ; la parité de ces blocs est structurelle (même composant), seules les **gardes** et le **conteneur** diffèrent.

---

## 2. Ancienne fiche membre (`OM`) — inventaire et destinations

Endpoints de `OM` : `GET /company/members/{id}` et `/fields` (`members.view`, `routes:261-264`) ; `PUT /company/members/{id}` (`members.manage`, `routes:267-268`) ; `POST …/reset-password`, `PUT …/password` (`members.credentials`, `routes:289-292`) ; documents `/company/members/{id}/documents…` (`documents.view` / `documents.manage`, module `core.documents`, `routes:314,372-415`).

| ID | Action ancienne + origine | Destination nouvelle fiche | Droits & modules (front ; serveur) | États | Compat. URL / paramètre | Statut | Preuve |
|---|---|---|---|---|---|---|---|
| AM-01 | Retour à la liste (`OM:195-203`) | Retour d'en-tête `AppPageHeader :back` (`PF:562-566`) et `person-back` pendant le chargement (`PF:517-527`) | aucun | tous | — | Repris | e2e `m7-lot4-recette.spec.js:104` |
| AM-02 | En-tête : avatar, nom, **e-mail**, puce rôle, puce statut actif/invité (`OM:205-243`) | En-tête H1-H6 : avatar, nom, puce état d'accès, puce rôle/propriétaire, e-mail de connexion (`PF:567-645`) | front : affichage selon `RM` ; serveur : e-mail, rôle, état **seulement** avec `view_access` = `members.view` + `MembershipSecurityPolicy::canSeeAccountDetails` (`RM:62-64,224-242,266-273` ; `app/Company/RBAC/MembershipSecurityPolicy.php:182-197`) | CS, AC | — | Fusionné — **e-mail, rôle et statut retirés au lecteur « annuaire »** (`members.view` seul) : choix ADR-816 (`04-decisions.md:29078`, « members.view = qui est qui ») | Feature `Adr816CompanySecurityTest::test_directory_viewers_never_see_account_details`, `::test_access_administrators_keep_the_full_directory` ; e2e `m7-lot2-people.spec.js:85` |
| AM-03 | Onglet « Vue d'ensemble » : `MPF` en lecture (nom, e-mail, rôle, champs dynamiques par catégorie, complétude) (`OM:286-301`) | Infos › « Informations personnelles » : `PI` monte `MPF` si `membershipId && can.view_access` (`PI:32,120-155` ; `PF:912-934`) ; sinon lecture nom / e-mail RH / téléphone / matricule (`PI:157-190`) | front : `has('personal')` toujours (`RM:130`) ; formulaire : `view_access` ; serveur `GET /company/members/{id}` `members.view` | CS, AC (SC : lecture RH seule) | onglet non adressable dans `OM` ; nouvelle adresse `/company/people/{ref}/profile` | Fusionné — lecteur annuaire : **plus de champs dynamiques** (l'ancien endpoint lui servait `job_title`, `phone` : `app/…/CompanyUserProfileReadModel.php:22,33-35`). Abandon volontaire ADR-816 ; voir §4(e) | e2e `m7-lot2-people.spec.js:89-93` (formulaire) ; lecteur annuaire : Feature `Adr816…` (API), UI **À prouver** |
| AM-04 | Modifier prénom/nom + champs dynamiques + « Enregistrer » (`OM:102-112` ; `MPF:273-281`) | Même formulaire `MPF` dans `PI` (`PI:79-95`) ; + confirmation contractuelle (`PI:191-217`) ; nom verrouillé si identité partagée (`PF:929`) ; champs déjà édités par la fiche RH masqués (`PF:931` ; ADR-823) | front : `can.edit_identity` = `members.manage` (`RM:94`) ; serveur `PUT /company/members/{id}` `members.manage` | CS, AC | — | Repris | e2e `m7-lot2-people.spec.js:89-93` ; Feature `M7Lot2OperationalPersonFileTest::test_identity_edit_persists_and_is_read_back_from_the_file`, `::test_shared_global_identity_is_locked_from_this_company` |
| AM-05 | Changer le rôle dans le formulaire + rechargement des champs propres au rôle (`OM:114-139` ; `MPF:216-236`) | Accès › « Rôle attribué » + « Enregistrer » (`PA:291-345`, appel `PUT /company/members/{mid}` `PS:50`) ; `MPF` y est monté `:show-role="false"` (`PI:151` ; ADR-894.1) | front : `can.change_role` = `members.manage` (`RM:71`), section `access` = `view_access` ; serveur `members.manage` + `MembershipSecurityPolicy` | CS, AC | — | Fusionné. Rechargement des champs par rôle : `PI` est remonté à chaque ouverture de la rubrique Infos (`PF:911`), le serveur relit le rôle courant (`MembershipController.php:46-48`) → **à vérifier en recette** | e2e `m7-lot2-people.spec.js:97-101`, `company-member-lifecycle.spec.js` ; Feature `::test_role_change_from_the_file_goes_through_the_security_policy` |
| AM-06 | Onglet « Documents » : liste des pièces, état, obligatoire, échéance (`OM:305-311` → `MDW:403-460`) | Documents & contrats › « Documents demandés à la personne » : **même composant** `MDW` avec `resource-base="/company/people/{ref}"` (`PF:1099-1107`) | front : `has('documents')` (`RM:142-147`) + `can('documents.view')` ; serveur `GET /company/people/{ref}/documents` `documents.view`, module `core.documents` (`routes:389-390`) | CS, AC, SC, ANC | `/company/people/{ref}/documents` | Repris (étendu aux salariés sans compte) | e2e `ux3-documents.spec.js:366` ; Feature `Adr772AccountlessEmployeeDocumentCycleTest` |
| AM-07 | Téléverser / remplacer une pièce (dialogue de confirmation) (`MDW:133-175,487-498`) | Même action, `POST /company/people/{ref}/documents/{code}` | front `canEdit` : ancien = **`members.manage`** (`OM:308`), nouveau = `documents.manage` (`PF:1104`) ; serveur `documents.manage` (`routes:393-394`) | CS, AC, SC | — | Repris — garde front alignée sur le serveur (l'ancienne garde `members.manage` ne correspondait pas à la route) | e2e `ux3-documents.spec.js:104` |
| AM-08 | Approuver (`MDW:476-479`) | Même action, `PUT /company/people/{ref}/documents/{code}/review` (`routes:403-404`) | `documents.manage` (front et serveur) | CS, AC, SC | — | Repris | e2e `ux3-documents.spec.js:116-117` |
| AM-09 | Rejeter (motif) (`MDW:557,623-646`) | Même action, même route review | `documents.manage` | CS, AC, SC | — | Repris | Feature `Adr772AccountlessEmployeeDocumentCycleTest` (API) ; UI **À prouver** |
| AM-10 | Prolonger (date) (`MDW:548-551,586-612`) | Même action (`extend_until`, `PersonDocumentReviewController.php:27`) | `documents.manage` | CS, AC, SC | — | Repris | Feature `Adr772CompanyDocumentRenewalTest` / `Adr772Accountless…` (à vérifier que `extend_until` y est couvert par personRef) ; UI **À prouver** |
| AM-11 | Aperçu (visionneuse) + historique des versions (`MDW:518-520,249-257`) | Même visionneuse ; `GET /company/people/{ref}/documents/{code}/versions[/…/download]` (`routes:397-400`) | `documents.view` | CS, AC, SC | — | Repris | **À prouver** (UI) |
| AM-12 | Télécharger (`MDW:303-325,529`) | `GET /company/people/{ref}/documents/{code}/download` (`routes:395-396`) | `documents.view` | CS, AC, SC | — | Repris | e2e `ux3-documents.spec.js:186` |
| AM-13 | **Supprimer une pièce** (confirmation) (`MDW:182-198,562-567`) | L'entrée « Supprimer » **reste affichée** dans la nouvelle fiche (`MDW:562` : `doc.upload && canEdit`, aucune garde sur `resourceBase`) et appelle `DELETE /company/people/{ref}/documents/{code}` (`MDW:192`) — **cette route n'existe pas** : `php artisan route:list --path=company/people` ne liste aucune méthode DELETE ; seule existe `DELETE /company/members/{id}/documents/{code}` (`routes:384-385`) | serveur `documents.manage` (ancienne route seulement) | CS, AC, SC | — | **ÉCART G-1** : action présente mais sans endpoint (réponse attendue 405, à confirmer en recette) ; aucune autre UI de suppression d'une pièce de personne trouvée (`pages/company/documents/*`) | **À prouver** (seuls tests : `M7Lot4DmsRecetteTest.php:236-237`, `Adr8101DocumentRequestIntegrityTest.php:269`, sur la route **members**) |
| AM-14 | Demander un document (menu des types) (`MDW:76-95,353-361`) | Même menu (`MDW` avec `person_ref`) ; + entrée de menu « Demander un document » M2 (`PF:282-288,312-313`) ; + « Demander les pièces manquantes » D2 (`PF:490-500,1086-1097`) | `documents.manage` (front `PF:312` ; serveur `POST /company/document-requests` `routes:419-420`) | CS, AC, SC | `?do=request` (`PF:386-392`) | Repris. Note : l'ancienne fiche envoyait l'**id de membership** comme `user_id` (`MDW:83` avec `memberId = route.params.id`, `OM:307`), alors que le serveur attend un id utilisateur (`DocumentRequestController.php:33,76`) → anomalie de l'ancien écran (à vérifier), corrigée par `person_ref` | e2e `ux3-documents.spec.js:129` |
| AM-15 | **Appliquer les suggestions IA** à la fiche depuis la visionneuse (`MDW:276-300,755`) | Dans la nouvelle fiche, l'appel part vers `POST /company/people/{ref}/documents/{code}/apply-suggestions` (`MDW:284`) — **route inexistante** (seule existe la route `members`, `routes:415-416`) | serveur `documents.manage` (route members) | CS, AC (suggestions = profil du compte) | — | **ÉCART G-2** dans la fiche. Destination de repli existante : Documents › Demandes (`pages/company/documents/_DocumentsRequests.vue:343,1160`), **limitée aux pièces passées par une demande** | **À prouver** (aucun test `apply-suggestions` trouvé) |
| AM-16 | Créer un type de document personnalisé (tiroir) (`OM:309-310,414-416`) | « Demander un document › Nouveau type de document… — pour toute l'entreprise » (`MDW:362-373`) + tiroir `CreateDocumentTypeDrawer` (`PF:1387-1390`) | `documents.configure` (front `PF:1105` ; serveur `POST /company/document-types/custom`, `routes:363`) | tous | — | Fusionné (ADR-962.20) | e2e `ui962-c024-p5.spec.js` (`person-doc-new-type`) |
| AM-17 | Identifiants : « Envoyer l'e-mail de réinitialisation » (confirmation) (`OM:141-162,319-337`) | Accès › Identifiants (`PA:131-140,347-361`, `POST /company/members/{mid}/reset-password` `PS:68`) | front `can.manage_credentials` = `members.credentials`, ni propriétaire ni soi (`RM:96`) ; section `access` requise ; serveur `members.credentials` (`routes:289-290`) | CS, AC | — | Repris (ancienne garde `!member._isProtected` jamais renseignée dans `OM` → la cible propriétaire n'était pas filtrée côté front ; nouveau filtre aligné) | Feature `Adr838AccountSecurityTest` / `M7Lot4InvitationLifecycleTest` (endpoint) ; UI **À prouver** |
| AM-18 | Identifiants : « Définir le mot de passe » (`OM:164-188,341-405`) | Accès › « Définir le mot de passe » (`PA:142-149,364-440`, `PUT …/password` `PS:69`) ; refusé si identité partagée (`RM:97` ; message `PA:375-379`) | `members.credentials` ; `set_password` exclut l'identité partagée | CS, AC | — | Repris (restriction identité partagée = règle serveur ADR-768) | e2e `audit842-m2-recipe.spec.js` (`person-set-password`) ; Feature `Adr838AccountSecurityTest` |
| AM-19 | Mise à jour temps réel du statut d'analyse IA (`MDW:113-125`) | même composant | — | CS, AC, SC | — | Repris | **À prouver** |
| AM-20 | (technique) redirection + `?legacy=1` (`OM:63-100`) | — | — | — | voir §1 | — | voir §1 |

---

## 3. Ancienne fiche RH (`OE`) — inventaire et destinations

Endpoints de `OE` : `GET /workforce/employees/{id}` + `/file` (`routes:890-891`, module `workforce` `routes:725`) ; les sections réutilisent les endpoints des sous-composants partagés.

| ID | Action ancienne + origine | Destination nouvelle fiche | Droits & modules (front ; serveur) | États | Compat. URL | Statut | Preuve |
|---|---|---|---|---|---|---|---|
| AE-01 | Retour « liste » (`OE:133-140`) | Retour d'en-tête (`PF:562-566`) | — | tous | — | Repris | e2e `m7-lot4-recette.spec.js:104` |
| AE-02 | En-tête : initiales, nom, statut, poste, service, responsable, « depuis » date d'embauche (`OE:164-191`) | En-tête H6 : poste, service, responsable, statut d'emploi (`PF:624-645`) ; puce statut de travailleur (`PF:594-604`) ; la **date d'embauche** est dans Infos › Emploi (`emp/_EmployeeProfile.vue`) | `view_hr` = `workforce.view` + périmètre (`RM:68-69`) | AC, SC | — | Fusionné (ADR-962.17 : l'emploi dit une fois, dans l'en-tête) | e2e `ui962-c024-p3.spec.js` |
| AE-03 | « Modifier » → Profil en édition (`OE:48,54`) | « Modifier l'emploi » → Infos › Emploi en édition (`PF:154-167,269-270`) | ancien : `workforce.manage` seul ; nouveau : `can.edit_hr` = `workforce.manage` + périmètre (`RM:72`) ; serveur `PUT /workforce/employees/{id}` `workforce.manage` + `$employeeScope` (`routes:892`) | AC, SC, ACT, DEP, ANC | — | Fusionné (garde alignée sur le serveur, ADR-962.14/962.17) | e2e `ui962-c024-p3.spec.js` |
| AE-04 | « Générer un contrat » (`OE:55,414-418`) | Menu « Actions › Générer un contrat » M3 (`PF:314-315,1376-1381`) | ancien : `workforce_contract.generate` ; nouveau : `can.generate_contract` = droit + `view_hr` + module `workforce_contract` actif (`RM:105`) ; serveur `POST /workforce/contract/generate` `workforce_contract.generate`, module `workforce_contract` (`routes:1237,1251`) | AC, SC | — | Repris (ADR-950.1 : plus proposé si module inactif) | e2e `workforce-contract.spec.js`, `ux2-team.spec.js`, `ux62-dialogs.spec.js` |
| AE-05 | « Gérer l'accès » — **sans garde front** (`OE:56`) | Menu « Gérer l'accès » M5 → section Accès si compte, sinon dialogue d'octroi (`PF:174-177,318-319`) | nouveau : `can.manage_access` = `members.invite`\|`members.manage` (`RM:70`) + fiche RH ; serveur `employees/{id}/access*` `members.*` (`routes:948-955`) | AC, SC | — | Fusionné (ADR-962.20 : un seul lieu pour le cycle de vie) | e2e `ui962-c024-p5.spec.js:84-123` |
| AE-06 | 8 onglets (`OE:90-103,204-208`) | 5 rubriques (`PF:103-118`) ; `history` toujours visible dans `OE` (placeholder), conditionnel dans la nouvelle fiche (`RM:153-155`) | sections serveur (`RM:130-155`) | tous | `?tab=` conservé et réécrit en chemin (§1) | Fusionné | e2e `m7-lot4-recette.spec.js:60` |
| AE-07 | Alertes RH (`OE:215-224`) | Vue d'ensemble O1 (`PO:123-132`) | `view_hr` | ACT, DEP (pas ANC) | — | Repris | **À prouver** |
| AE-08 | Intégration — étape « Informations » → onglet Profil (`OE:114`) ; bouton visible pour tous | O2 → Infos › Emploi (`PO:69`) ; bouton seulement si `edit_hr` | `edit_hr` | ACT, SC, AC | — | Fusionné (bouton gardé) | e2e `m7-lot2-people.spec.js:155` (carte visible) ; clic **À prouver** |
| AE-09 | Intégration — étape « Contrat » → **dialogue de génération** (`OE:115`) | O2 → **saisie** du contrat (tiroir) (`PO:73` ; `PF:449-451`) ; la génération reste au menu M3 | `can.manage_contracts` (`RM:102`) ; serveur `POST employees/{id}/contracts` `workforce.contracts` + périmètre (`routes:972`) | ACT, AC, SC | `?do=add-contract`, `?addContract=1` (`PF:380-385,453`) | Fusionné (ADR-950.1 B, `04-decisions.md:32391`) | Feature `Adr9501FirstBusinessValueTest` ; e2e `hrux4-first-day.spec.js` (à vérifier qu'il passe par l'étape) |
| AE-10 | Intégration — étape « Signature » → onglet Documents (`OE:117-118`) | O2 → rubrique Documents (`PO:76-77`) | `workforce_signature.request` | ACT | — | Repris | **À prouver** |
| AE-11 | Intégration — étape « Accès » → dialogue (`OE:119`), sans garde | O2 → `manage-access` (`PO:78` ; `PF:856`) | `can.manage_access` | ACT, SC, AC | — | Fusionné (ADR-962.20) | **À prouver** (clic de l'étape) |
| AE-12 | Intégration — étape « Premier créneau » → onglet Planning (`OE:122-123`) | O2 → section planning (`PO:79-80`) | section `planning` | ACT | — | Repris | **À prouver** |
| AE-13 | Carte « Contrat » : type, statut, h/semaine, **convention**, salaire (`OE:280-315`) | Carte « Situation » (`PO:198-300`) : type, h/semaine, depuis, statut, salaire, avenants, règle de temps ; **convention** = Contrat › « Cadre de travail » C1 (`emp/_RegulatoryContextCard.vue`) | salaire : ancien `workforce.compensation_read` (`OE:40,296`) ; nouveau `can.view_compensation` = même droit **+ périmètre** (`RM:73,112` ; `PO:247-262`) | ACT, DEP, ANC | — | Fusionné | Feature `M7Lot2OperationalPersonFileTest::test_compensation_is_absent_from_the_file_without_the_read_permission`, `PersonFilePhase1Test::test_compensation_masked_without_permission` |
| AE-14 | Carte « Situation » : prochain créneau, dernier pointage, congés en attente, nb documents (`OE:321-342`) | « Aujourd'hui » (`people/_PersonToday.vue:73`) + « Au quotidien » (`PO:92-113,332-345`) | sections planning/time/leave/documents ; `can.view_day` (`PersonController.php:60-65`) | ACT | — | Fusionné | e2e `ui962-c024-p2.spec.js` |
| AE-15 | Carte « Accès & compte » : e-mail du compte, état, **alerte « compte sans rattachement »** (`account_without_membership`), « Gérer » (`members.invite`) (`emp/_EmployeeAccessCard.vue:31,40,65-91`) | Ligne « Accès & autorisations » O10 (`PO:374`) + section Accès A1 (`PA:154-282`) ; e-mail dans l'en-tête | `view_access` | AC, SC | — | Fusionné, **sauf l'alerte d'anomalie `account_without_membership`** (`EmployeeAccessService.php:55`) : la nouvelle fiche montre « Aucun accès » + « Donner accès » (`RM:247-259` ; `PA:182-190`) sans signaler l'incohérence → **écart mineur G-4 (à vérifier si l'état est encore atteignable)** : retrait et révocation délient `employee.user_id` (`MembershipController.php:236-239` ; `EmployeeAccessService.php:137-141`) | **À prouver** |
| AE-16 | Onglet Profil : `EmployeeProfile` lecture + Modifier/Enregistrer (`OE:358-365`) | Infos › Emploi, même composant avec `:can-edit="edit_hr"` et identité masquée si facette accès (`PF:951-958`) | `edit_hr` ; serveur `workforce.manage` + périmètre | AC, SC, ACT, DEP, ANC | `/profile` | Repris | e2e `m7-lot2-people.spec.js:161-169`, `ui962-c024-p3.spec.js` |
| AE-17 | Onglet Contrat : consultation (en cours, en préparation, autres, plans de rémunération) (`OE:366-372`) | Documents & contrats › Contrat, même composant `EmployeeContract` (`PF:1019-1025`) | `view_hr` ; rémunération `workforce.compensation_read` | AC, SC, ANC | `/contract` | Repris | e2e `ui962-c024-p3.spec.js`, `workforce-lot4-contracts.spec.js` |
| AE-18 | Ajouter un contrat (tiroir) (`emp/_EmployeeContract.vue:266-269,319-321`) | même composant ; `:can-manage="manage_contracts"` (`PF:1023`) | ancien `can('workforce.contracts')` ; nouveau droit + périmètre ; serveur `routes:972` | AC, SC | `?do=add-contract` | Repris | e2e `m7-lot2-people.spec.js:173-179` |
| AE-19 | Activer un contrat (`emp/_EmployeeContract.vue:300-301,484-490`) | même composant | serveur `workforce.contracts` + périmètre (`routes:973`) | AC, SC | — | Repris | **À prouver** (UI « Activer » d'un brouillon existant) |
| AE-20 | Abandonner un brouillon (motif) (`emp/_EmployeeContract.vue:237,309-310,496-501`) | même composant | `routes:975` | AC, SC | — | Repris | **À prouver** |
| AE-21 | « Cadre de travail » : confirmer régime/catégorie/établissement, situation convention (C2) | même composant (`emp/_RegulatoryContextCard.vue`) ; `POST …/confirm-terms` `workforce.contracts` + périmètre (`routes:963`) | — | AC, SC | — | Repris | **À prouver** |
| AE-22 | Créer un établissement depuis le contrat | Réglages › Organisation (`?create=1&return=`), brouillon conservé (ADR-962.20) — s'applique aussi à `OE` (composant partagé) | `workforce.manage` | AC, SC | `return` = chemin interne | Fusionné (ADR-962.20) | e2e `ui962-c024-p5.spec.js:20-63,124` |
| AE-23 | Planning : créneaux à venir (`OE:373-379` ; `emp/_EmployeePlanningSection.vue:33`) | Temps & absences › Planning (`PF:1178-1199`) | section `planning` (module `workforce_planning`) | ACT, DEP | `/planning` | Repris | e2e `ui962-c024-p4.spec.js` |
| AE-24 | « Programmer un créneau » (`emp/_EmployeePlanningSection.vue:82-83,143`) | même composant, `:can-manage="can('workforce.planning_manage')"` (`PF:1195`) | serveur `POST workforce/planning/shifts` `planning_manage` + périmètre (`routes:1125`) | ACT | — | Repris | e2e `hrux5-dev-rh.spec.js:117-120` (nouvelle fiche) |
| AE-25 | Planning « Voir tout » (`emp/_EmployeePlanningSection.vue:115`) | même composant, filtré sur la personne (`:employee-name`, `PF:1196` ; ADR-962.14) | — | ACT | — | Repris (amélioré) | e2e `ui962-c024-p1.spec.js` |
| AE-26 | Pointages : liste 30 j + « Voir tout » (`OE:380-385` ; `emp/_EmployeeTimeSection.vue:16,40`) | Temps & absences › Pointages (`PF:1200-1219`) ; section retirée par le serveur si la lecture du temps est interdite (`PersonController.php:62-65`) | `workforce.timesheet_view` (`routes:996`) | ACT, DEP | `/time` | Repris | e2e `ui962-c024-p1.spec.js`, `ui962-c024-p4.spec.js` |
| AE-27 | Congés : soldes, liste (`OE:386-391` ; `emp/_EmployeeLeaveSection.vue:25-26,74,100`) | Temps & absences › Absences (en premier, ADR-962.19) (`PF:1161-1173`) ; + « À décider » sur place (`emp/_EmployeeLeaveSection.vue:86`) | lecture : routes `leaves` `use-any-permission …leave_*` + module `workforce_leave` (`routes:1024`) | ACT, DEP | `/leave` | Repris (étendu) | e2e `ui962-c024-p4.spec.js` |
| AE-28 | « Déclarer une absence » (`emp/_EmployeeLeaveSection.vue:21,60-61`) | même composant | front `workforce.leave_approve` ; serveur `POST employees/{employeeId}/workday/absence` (`routes:860`, contrôle dans `WorkDayController`, à vérifier) | ACT | — | Repris | **À prouver** (`person-declare-absence` absent des specs) |
| AE-29 | Congés « Voir tout » + « Calendrier » (`emp/_EmployeeLeaveSection.vue:124-125`) | même composant, personne conservée (`?employee=`) | — | ACT | — | Repris | e2e `ui962-c024-p1.spec.js` |
| AE-30 | Documents RH générés : télécharger original / signé, tout afficher, « Voir tout » (`OE:392-396` ; `emp/_EmployeeDocumentsSection.vue:42,110-154`) | Documents › filtre « Contrats & avenants » (`PF:1108-1121`) | ancien : section `documents` du read-model RH ; nouveau : + `can('workforce_documents.view')` (`PF:1108`) ; serveur `GET workforce/documents/by-employee/{id}` `workforce_documents.view` + périmètre (`routes:1230`) | AC, SC, ANC | `/documents` | Repris | e2e `adr771-generated-documents.spec.js:20-30`, `ux3-documents.spec.js` |
| AE-31 | Signatures : liste + télécharger signé (`OE:397-402` ; `emp/_EmployeeSignaturesSection.vue:27,80`) | Documents › filtre « Signatures » (`PF:1122-1126`) | ancien `can('workforce_signature.view')` ; nouveau `can.view_signatures` = droit + `view_hr` (`RM:106`) ; serveur `routes:1271` | AC, SC | — | Repris | **À prouver** |
| AE-32 | Onglet « Historique » : **texte vide permanent** (`OE:404-408`) | Historique réel (audit) repliable (`PF:858-906`) + M8/B4 | `audit.view` + traces existantes (`RM:74,153-155`) ; serveur `GET /company/people/{ref}/history` (`routes:284-286` + contrôle `audit.view`, `PersonController.php` `history`) | tous | — | Abandonné **(placeholder sans fonction)**, remplacé par l'historique réel | Feature `PersonFilePhase1Test::test_history_hidden_without_audit_shown_with_audit` ; UI **À prouver** |
| AE-33 | Dialogue « Générer un contrat » : modèle, aperçu, générer (`OE:414-418` ; `emp/_GenerateContractDialog.vue:47-99`) | même dialogue (`PF:1376-1381`) | voir AE-04 | AC, SC | — | Repris | e2e `ux62-dialogs.spec.js`, `workforce-contract.spec.js` |
| AE-34 | Dialogue accès : « Donner accès » (e-mail + rôle) (`emp/_EmployeeAccessDialog.vue:39-47,178-207`) | même dialogue, ouvert par M5 / « Donner accès » A2 / étape O2 quand la personne n'a pas de compte (`PF:174-177,1369-1375` ; `PA:182-190`) | front `can.invite` = `members.invite` et **pas ANC** (`RM:101`) ; serveur `POST employees/{id}/access` `members.invite` (`routes:949`) | SC (ACT, DEP) | — | Fusionné — **abandonné pour ANC** (ADR-945, `04-decisions.md:32291` : réembauche d'abord) | e2e `ui962-c024-p5.spec.js:105-123` |
| AE-35 | Dialogue accès : « Relancer l'invitation » (`emp/_EmployeeAccessDialog.vue:48-55,124,173`) | Accès › « Relancer » (`PA:88-105,191-200`) ; pour un salarié : même endpoint `employees/{id}/access/resend` (`PS:66`) | `members.invite` (`routes:950`) | AC invité | — | Fusionné (ADR-962.20) | e2e `ui962-c024-p5.spec.js` ; Feature `::test_invitation_can_be_resent_only_while_it_is_pending` |
| AE-36 | Dialogue accès : « Suspendre » (motif) (`emp/_EmployeeAccessDialog.vue:62-72,216-222`) | Accès › « Suspendre l'accès » (motif) (`PA:107-117,212-222,485-517`) + M9 ; endpoint `POST /company/members/{mid}/suspend` (`PS:62` ; `routes:295-296`) | `members.manage`, ni propriétaire, ni soi, ni dernier admin (`RM:89-90,98`) | AC | — | Fusionné | e2e `m7-lot2-people.spec.js:104-110` (compte seul), `ui962-c024-p5.spec.js` (salarié, absence du cycle dans le dialogue) ; Feature `::test_account_only_access_can_be_suspended_and_restored`, `::test_last_administrator_cannot_lose_access` |
| AE-37 | Dialogue accès : « Rétablir l'accès » (`emp/_EmployeeAccessDialog.vue:74-83,138-145`) | Accès › « Réactiver l'accès » (`PA:68,201-211`) | `members.manage` (`routes:297-298`) | AC suspendu | — | Fusionné | e2e `m7-lot2-people.spec.js:113-116` |
| AE-38 | Dialogue accès : « Révoquer les droits » (**motif**) → supprime le rattachement, délie la fiche RH (`emp/_EmployeeAccessDialog.vue:227-233` ; `EmployeeAccessService.php:129-147`) | Accès › « Retirer l'accès » (confirmation) → `DELETE /company/members/{mid}` (`PA:119-128,223-233` ; `PS:64`), même effet (rattachement supprimé, `employee.user_id` délié, `MembershipController.php:232-244`) | `members.manage` (`routes:269-270`) | AC | — | Fusionné. **Deux différences** : (1) aucun **motif** n'est plus saisi (l'ancien le journalisait dans l'audit `MEMBER_ACCESS_REVOKED`) ; (2) après retrait la fiche renvoie à la liste (`PF:483`) alors que la fiche RH existe toujours → **écart mineur G-3, à arbitrer** | e2e `m7-lot2-people.spec.js:119-124`, `company-member-lifecycle.spec.js` ; Feature `::test_removing_an_access_keeps_the_hr_record` |
| AE-39 | (technique) redirection + `?legacy=1` (`OE:76-87`) | — | — | — | voir §1 | — | voir §1 |

Hors parité (absent des anciennes fiches, présent seulement dans la nouvelle) : avenants, fonctions datées, activités de la personne, informations complémentaires RH, suivi du temps / prestations, « Aujourd'hui », « À traiter », bulletins, parcours de départ (préparer, modifier, annuler, décompte, documents de sortie, finaliser), réembauche, créer la fiche salarié / rattacher un compte, déposer un document, faire signer. Aucune de ces fonctions n'est concernée par le retrait.

---

## 4. Contrôle par situation de personne

### (a) Membre de l'entreprise **sans fiche salarié** (compte seul, `user-{id}`)

Ce que renvoie `RM` pour `user-{id}` : membership obligatoire dans la company, sinon 404 (`RM:32-36`) ; si une fiche RH liée existe (module `workforce` actif), la référence canonique devient `employee-N` (`RM:38,53`) ; sinon `employee = null` → `view_hr` faux, `edit_hr` faux, aucune capacité RH (`RM:68,72,102-106`). Sections : `overview`, `personal` toujours (`RM:130`) ; `access` si `view_access` (`RM:131-133`) ; `documents` si `core.documents` + `documents.view` (`RM:144-147`) ; `payslips` si autorité paie (`RM:149-151,195-204`) ; `history` si `audit.view` + traces `user` (`RM:153-155,298-299`). Aucune rubrique Temps. Le panneau documents reçoit `supports-requests = !!userId` (vrai) (`PF:1103`). Testé : Feature `PersonFilePhase1Test::test_user_only_person_has_no_employment_sections`, `::test_without_workforce_module_user_works_employee_404`.

| Ce que `OM` offrait | Encore offert par la nouvelle fiche ? | Condition (droit) | Preuve |
|---|---|---|---|
| Lire l'identité du compte et ses champs dynamiques | Oui (AM-03) — formulaire complet avec `view_access` ; **nom seul** pour un lecteur annuaire | `members.view` (+ facette accès pour le détail) | e2e `m7-lot2-people.spec.js:89-93` |
| Modifier identité / champs dynamiques | Oui (AM-04) | `members.manage` | idem |
| Changer le rôle | Oui, dans Accès (AM-05) | `members.manage` | e2e `m7-lot2-people.spec.js:97-101` |
| Documents : lister, téléverser, approuver, rejeter, prolonger, aperçu/versions, télécharger, demander | Oui (AM-06 → AM-12, AM-14) | `documents.view` / `documents.manage`, module `core.documents` | e2e `ux3-documents.spec.js` (à vérifier que le `ref` testé couvre un `user-N`) |
| Documents : **supprimer une pièce** | **Non — ÉCART G-1** (AM-13) | — | À prouver |
| Documents : **appliquer les suggestions IA** | **Non dans la fiche — ÉCART G-2** (AM-15) ; repli Documents › Demandes | — | À prouver |
| Créer un type de document | Oui (AM-16) | `documents.configure` | e2e `ui962-c024-p5.spec.js` |
| Réinitialisation / mot de passe | Oui (AM-17, AM-18) | `members.credentials` (+ facette accès) | e2e `audit842-m2-recipe.spec.js` |
| Suspension / réactivation / retrait / relance | **N'existaient pas dans `OM`** ; offerts par Accès (A4-A7) | `members.manage` / `members.invite` | e2e `m7-lot2-people.spec.js:104-124` |
| « Capacités personnelles » (permissions effectives) | `OM` ne les affichait pas ; Accès › « Permissions effectives » (`PA:444-480`) | `roles.view` (`RM:119,284`) | **À prouver** |
| Créer la fiche salarié | n/a dans `OM` ; nouvelle fiche M6/O9 | `create_hr_record` (`RM:108`) | Feature `::test_hr_record_can_be_created_for_an_existing_member` |

Verdict (a) : tout est atteignable **sauf G-1 et G-2** ; l'e-mail / rôle / statut / champs dynamiques ne sont plus montrés au lecteur annuaire (choix ADR-816).

### (b) Salarié **avec compte** (`employee-N` lié à un `user`)

| Ce que `OM` + `OE` offraient | Nouvelle fiche | Condition | Preuve |
|---|---|---|---|
| Identité du compte + champs dynamiques (OM) | Infos › Informations personnelles (AM-03/04), champs repris par la fiche RH masqués (`PF:931`) | `view_access` / `members.manage` | Feature `M7Lot2OperationalPersonFileTest::test_admin_who_is_also_an_employee_has_both_facets_on_one_file` |
| Emploi (OE profil) | Infos › Emploi (AE-16) | `view_hr` / `edit_hr` | e2e `ui962-c024-p3.spec.js` |
| Contrat, génération (OE) | Documents & contrats (AE-17 → AE-21, AE-33) | `view_hr`, `workforce.contracts`, `workforce_contract.generate` | e2e `m7-lot2-people.spec.js`, `workforce-contract.spec.js` |
| Planning / pointages / congés (OE) | Temps & absences (AE-23 → AE-29) | modules + droits temps/congés | e2e `ui962-c024-p4.spec.js` |
| Documents demandés (OM) + générés + signatures (OE) | une section Documents filtrée (AM-06…, AE-30, AE-31) | `documents.*`, `workforce_documents.view`, `view_signatures` | e2e `ux3-documents.spec.js`, `adr771-generated-documents.spec.js` |
| Cycle de vie de l'accès (dialogue OE) + identifiants (OM) | Accès (AE-35 → AE-38, AM-17/18) | `members.*` | e2e `ui962-c024-p5.spec.js` |
| Suppression d'une pièce / suggestions IA (OM) | **ÉCARTS G-1, G-2** | — | À prouver |

Verdict (b) : parité, hors G-1/G-2 et la différence de motif de révocation (G-3).

### (c) Salarié **sans compte** (`employee-N`, `user_id` nul)

`OM` ne pouvait pas l'ouvrir (pas de membership). `RM` : `account.state = 'none'`, `grant_email` = e-mail RH si facette accès (`RM:247,287`) ; `link_account` si `workforce.manage` + `members.manage` + périmètre et non ancien (`RM:109`).

| Ce que `OE` offrait | Nouvelle fiche | Condition | Preuve |
|---|---|---|---|
| Tout le contenu RH (profil, contrat, planning, temps, congés, documents générés, signatures) | identique (§3) | `view_hr` + modules | e2e `m7-lot2-people.spec.js:127-180` (création sans compte → édition RH → contrat) |
| « Gérer l'accès » → donner accès | M5 → dialogue d'octroi (`PF:175-176`), A2 dans Accès | `members.invite`, non ancien | e2e `ui962-c024-p5.spec.js:105-123` |
| Checklist d'intégration (étape accès) | O2 (`PO:78`) | `manage_access` | e2e `m7-lot2-people.spec.js:155` (carte visible) |
| — | **en plus** : documents demandés par `person_ref` sans compte, rattacher un compte | `documents.*` ; `link_account` | e2e `m7-lot2-people.spec.js:212-224` ; Feature `Adr772AccountlessEmployeeDocumentCycleTest` |

Verdict (c) : parité complète ; seul l'avertissement `account_without_membership` (G-4) n'a pas d'équivalent, pour un état probablement inatteignable (à vérifier).

### (d) Ancien collaborateur (sorti, situation `former`)

| Ce que `OE` offrait | Nouvelle fiche | Condition | Preuve |
|---|---|---|---|
| Consulter et modifier profil, contrat, documents, signatures | identique ; bandeau « ancien » + phrase `formerLegacy` (`PF:777-786`) ; carte Situation « Contrat terminé (ancien collaborateur) » (`PO:231`) | `view_hr` / `edit_hr` (pas de blocage par situation) | e2e `adr940-departure-lifecycle.spec.js` |
| « Gérer l'accès » → **donner accès** à un ancien | **Abandonné** : `can.invite` faux pour un salarié `terminated` (`RM:100-101`) — ADR-945 (réembaucher d'abord) | — | **À prouver** (Feature/e2e ciblant `invite` d'un ancien non trouvé) |
| Suspendre / rétablir / révoquer l'accès conservé | Accès (A5-A7) si compte conservé (politique d'accès du départ, `PF:728-731`) | `members.manage` | e2e `adr940-departure-lifecycle.spec.js` (à vérifier) |
| Alertes / checklist d'intégration | non affichées pour un ancien (`07-…inventaire.md` §2.3 ; `EFRM:57-58`) | — | — |
| — | **en plus** : réembaucher, historique, décompte et documents de sortie | `rehire`, `open_settlement` (`RM:184-189`) | e2e `adr940-…`, `adr942-…`, `adr943-exit-cycle.spec.js` |

Verdict (d) : parité, sauf l'octroi d'un nouvel accès à un ancien, **abandonné volontairement** (ADR-945).

### (e) Utilisateur à accès restreint

| Profil | `OM` / `OE` offraient | Nouvelle fiche | Preuve |
|---|---|---|---|
| `members.view` seul (annuaire, ex. chauffeur) | `OM` : en-tête avec **e-mail, rôle, statut**, formulaire en lecture avec champs `job_title`, `phone` (`CompanyUserProfileReadModel.php:22,33-35,61-63`) ; onglet Documents affiché même sans `documents.view` (appel refusé, silencieux `MDW:104`) | nom + photo seulement (`RM:224-242,266-273`) ; pas de rubrique Accès ; pas de documents sans `documents.view` | Feature `Adr816CompanySecurityTest::test_directory_viewers_never_see_account_details` ; UI **À prouver** |
| → conséquence | **Abandon volontaire (ADR-816)** de l'e-mail, du rôle, du statut et des champs `job_title`/`phone` pour ce profil. **Point à arbitrer** : tant que `?legacy=1` et `GET /company/members/{id}` (`routes:261-262`, `members.view`) existent, ce profil peut encore lire ces données par l'ancienne fiche — l'audit RBAC le décrit comme attendu (`app/Console/Commands/RbacDriverRoleAuditCommand.php:26`). Le retrait de l'interface ne ferme pas l'endpoint. | — | — |
| `members.view` + `documents.view`/`manage` | `OM` : documents, actions gardées par `members.manage` (`OM:308`) | documents avec actions gardées par `documents.manage` (`PF:1104`) — plus juste | e2e `ux3-documents.spec.js:260` (profils, à vérifier) |
| Documents seuls (`documents.*` sans `members.view` ni `workforce.view`) | aucune des deux fiches (gardes `OM:2`, `OE:26`) | aucune fiche (garde `people/[personRef]/[[tab]].vue:5`, route `routes:281-283`) ; travail via l'espace Documents | — (inchangé) |
| `workforce.view` + périmètre (manager) | `OE` : fiche de son équipe ; « Gérer l'accès » affiché sans droit (appel 403) ; hors périmètre : erreur de chargement | même contenu, gardes `view_hr`/`edit_hr` par périmètre ; hors périmètre « Fiche indisponible » (`PF:540-548`) ou facette annuaire seule (`RM:80-82`) ; plus d'action d'accès sans droit | e2e `ui962-c024-p2…p5.spec.js` (profil manager, 0 appel refusé) ; Feature `M7Lot2OperationalPersonFileTest::test_manager_is_limited_to_his_team` |
| Exploitation (`workforce.view` + `time_manage`, sans équipe) | `OE` hors périmètre : erreur | fiche indisponible ; suivi d'une personne depuis Temps › Présences (ADR-962.18) | e2e `ui962-ops-focus.spec.js` |
| `members.credentials` (+ `members.view`) | `OM` : onglet Identifiants | Accès › Identifiants (`members.credentials` ouvre la facette accès, `MembershipSecurityPolicy.php:196`) | **À prouver** |

---

## 5. Liens entrants vers les anciennes adresses

| Source | Lien | Redirigé ? | Section / paramètres conservés | Preuve |
|---|---|---|---|---|
| `resources/js/pages/company/workforce/time/_TimeCockpit.vue:468` (bouton « Ouvrir la fiche » du détail de journée, `_DayDetailPanel.vue:275`) | `/company/workforce/employees/${employee_id}` | oui, par la page `OE` (`OE:84-86`) | ouvre la **Vue d'ensemble** (aucun `tab`) | **À prouver** (`day-open-fiche` absent des specs) |
| `resources/js/pages/company/workforce/documents/_HrDocumentsView.vue:615` (tiroir de détail `_DocumentDetailDrawer.vue:110`, monté par `pages/company/documents/[tab].vue:19`) | `/company/workforce/employees/${employee_id}` | oui, par `OE` | Vue d'ensemble (pas `/documents`) | **À prouver** (`detail-open-fiche` absent des specs) |
| `resources/js/pages/company/people/_MemberHealth.vue:64` | `/company/members/${m.id}` | oui, par `OM` (résolution serveur) | Vue d'ensemble | **code mort** : `incomplete` vaut toujours `[]` (`_MemberHealth.vue:19-20`) |
| Recherche globale (`CompanySearchBar.vue:96-113`) | `company-people-person-ref` (`app/Modules/Core/People/Search/PeopleGlobalSearchSource.php:39`, `app/Modules/Workforce/Search/ContractsGlobalSearchSource.php:35`) | déjà la nouvelle fiche | — | — |
| Notifications / décisions (`app/`) | aucun lien vers `/company/members/:id` ni `/company/workforce/employees/:id` ; `WorkforceDecisions.php:135` pointe déjà `/company/people/employee-{id}/documents` | n/a | — | grep `app/` ; base locale : `notification_events.link` 0 occurrence (requête de lecture, DEV seulement — **PROD à vérifier**) |
| Gabarits e-mail `resources/views` | aucune occurrence | n/a | — | grep |
| Liens documentaires | `PersonDocumentsSearchSource.php:78` → `/company/people/{ref}/documents/{code}/download` (API, nouvelle adresse) | n/a | — | — |
| Routes de liste | `/company/members`, `/company/workforce/employees`, `/company/people/hr` → annuaire (`additional-routes.js:55-57`) | oui (statique) | filtres `q,status,dept,role,manager,contract` (`additional-routes.js:2-6`) | e2e `m7-lot4-recette.spec.js:67-69` |
| Appels **API** (pas des écrans) encore sur `/company/members/{id}…` | `PS:50,59-69` (rôle, suspendre, identifiants), `_DocumentsRequests.vue:227,298,343` (revue, téléchargement, suggestions) | sans objet : ce sont des endpoints, à **ne pas** retirer avec les écrans | — | — |
| Tests qui ouvrent `?legacy=1` | `m7-lot2-people.spec.js:196`, `m7-lot4-recette.spec.js:70`, `e3r-r3.spec.js:17,31` | — | — | à adapter si retrait |

Conséquence pour un retrait : les deux liens actifs (`_TimeCockpit.vue:468`, `_HrDocumentsView.vue:615`) et `/company/members/:id` (résolution **serveur** obligatoire, non exprimable comme redirection statique dans `additional-routes.js`) dépendent des pages `OM`/`OE` **en tant que redirecteurs**. Retirer l'interface `?legacy=1` n'impose pas de retirer ces redirections ; supprimer les fichiers `[id].vue` les casserait.

---

## 6. Bilan

### 6.1 Comptes

| | Ancienne fiche membre (AM-01…19) | Ancienne fiche RH (AE-01…38) | Total |
|---|---|---|---|
| Actions fonctionnelles inventoriées | 19 | 38 | **57** |
| Repris (même fonction) | 13 | 18 | **31** |
| Fusionné / déplacé | 4 | 19 | **23** |
| Abandonné avec raison citée | 0 | 1 (AE-32 placeholder) | **1** |
| ÉCART (aucune destination) | 2 (AM-13, AM-15) | 0 | **2** |
| Dont abandons **partiels** volontaires dans une ligne « Fusionné » | AM-02/AM-03 : e-mail, rôle, statut, champs `job_title`/`phone` pour le lecteur annuaire (ADR-816) | AE-34 : octroi d'accès à un ancien (ADR-945) | 2 |
| Dont écarts **mineurs** dans une ligne « Fusionné » | — | AE-38 (motif de révocation, retour à la liste) ; AE-15 (alerte `account_without_membership`) | 2 |
| Preuve automatisée « À prouver » (UI, totale ou partielle) | 8 (AM-03 annuaire, 05 recharge, 09, 10, 11, 13, 15, 17, 19 — AM-09/10/17 ont une preuve API) | 14 (AE-07, 08, 10, 11, 12, 15, 19, 20, 21, 28, 31, 32 UI, + AE-09 et AE-36 à vérifier) | ≈ **22** |

(+ 2 lignes techniques AM-20 / AE-39 non comptées.)

### 6.2 Écarts — capacité ancienne sans destination

| # | Écart | Gravité | Origine | Piste (non décidée) |
|---|---|---|---|---|
| **G-1** | « Supprimer » une pièce de la personne : affiché dans la nouvelle fiche, appelle `DELETE /company/people/{ref}/documents/{code}` qui **n'existe pas** (seule la route `members` existe, `routes:384-385`) ; aucune autre UI de suppression | **bloquant pour le retrait** (fonction seule dans `?legacy=1`) + bouton mort dans la nouvelle fiche | `MDW:182-198,562-567` | route personRef (même use case que `MemberDocumentController::destroy`) **ou** masquer l'entrée quand `resourceBase` est fourni — décision propriétaire |
| **G-2** | « Appliquer les suggestions IA » depuis la visionneuse : `POST /company/people/{ref}/documents/{code}/apply-suggestions` **inexistant** ; repli seulement dans Documents › Demandes | **bloquant pour le retrait** (pour une pièce sans demande) + appel 404 dans la nouvelle fiche | `MDW:276-300` ; `routes:415-416` | idem G-1 |
| G-3 | Révocation d'accès d'un salarié : plus de motif saisi/journalisé ; après retrait, renvoi à la liste alors que la fiche RH subsiste | mineur, à arbitrer | `PA:119-128` ; `PF:483` vs `EmployeeAccessService.php:129-147` | — |
| G-4 | Alerte « compte sans rattachement » (`account_without_membership`) non reprise | mineur ; état probablement inatteignable (à vérifier) | `emp/_EmployeeAccessCard.vue:74` | — |
| (R-1) | Non un écart de la nouvelle fiche mais un **risque résiduel** : l'endpoint `GET /company/members/{id}` sert encore e-mail, statut et `job_title`/`phone` à `members.view` seul, ce que ADR-816 retire de la fiche personne. Retirer l'écran ne ferme pas l'endpoint. | à arbitrer (sécurité/RGPD) | `routes:261-262` ; `CompanyUserProfileReadModel.php:56-65` | — |
| (R-2) | Anomalie de l'**ancien** écran : la demande de document envoie l'id de membership comme `user_id` | sans effet sur la nouvelle fiche | `MDW:83` ; `OM:307` | — |

### 6.3 Cas de recette encore nécessaires avant tout retrait

1. **G-1 / G-2** : sur `user-N` puis `employee-N` (owner), ouvrir Documents › une pièce téléversée › « Supprimer » ; ouvrir la visionneuse d'une pièce avec suggestions › « Appliquer » — constater le code HTTP (405/404 attendus) ; refaire sur `?legacy=1` (succès attendu).
2. **Annuaire seul** (`members.view`) : ouvrir `user-N` et `employee-N` — vérifier nom/photo seuls, aucune rubrique Accès, aucun appel refusé ; comparer avec `/company/members/{mid}?legacy=1` (e-mail, statut visibles) → trancher R-1.
3. **Membre sans fiche RH** (`user-N`) avec `members.manage` + `documents.manage` + `members.credentials` : identité, rôle (puis rubrique Infos : champs propres au nouveau rôle rechargés — AM-05), demande, téléversement, approbation, rejet, prolongation, versions, réinitialisation et mot de passe.
4. **Salarié avec compte** : révocation depuis Accès — vérifier fiche RH conservée, `user_id` délié, entrée d'audit (sans motif), comportement de retour à la liste (G-3).
5. **Ancien collaborateur** : aucun « Donner accès » ; accès conservé suspendable/retirable ; réembauche puis octroi.
6. **Étapes d'intégration** (O2) : chaque bouton « Faire » (informations, contrat → saisie, signature, accès, planning) pour un salarié sans compte, avec et sans les droits.
7. **Contrat** : « Activer » un brouillon existant, « Abandonner le brouillon » (motif), confirmations du Cadre de travail.
8. **Congés** : « Déclarer une absence » depuis la fiche (manager `leave_approve`) ; **Signatures** : téléchargement du signé.
9. **Liens entrants** : Temps › détail de journée « Ouvrir la fiche » et Documents › détail « Ouvrir la fiche » → arrivée sur `employee-N` ; décider s'ils doivent ouvrir directement `/time` ou `/documents` et viser `/company/people/employee-N` sans passer par `OE`.
10. **Anciennes adresses** sans `?legacy=1` : `/company/members/{mid}` (avec et sans fiche RH liée, module `workforce` actif/inactif, profil sans `members.view` → retour annuaire) et `/company/workforce/employees/{id}?tab=…` pour chacun des 8 anciens onglets.
11. **Tests à adapter** si `?legacy=1` disparaît : `m7-lot2-people.spec.js:196-198`, `m7-lot4-recette.spec.js:70`, `e3r-r3.spec.js:8-38` (ils testent l'ancienne interface).
12. **PROD (lecture seule, décision propriétaire)** : compter `notification_events.link` contenant `/company/members/` ou `/workforce/employees/` (0 en DEV).
