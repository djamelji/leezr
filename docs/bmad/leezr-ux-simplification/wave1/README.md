# ADR-912 — Vague 1 de la refonte UI/UX : U0, U1, U4, U5 (2026-11-27)

Périmètre exact de `../F-plan.md`. Les lots U2, U3, U6, U7, U8 et U9 ne sont pas commencés.
- **Recette** : clone marqué `leezr_audit_ux2`, reconstruit depuis l'état courant et servi sur 127.0.0.1:8885.
- **Interdits respectés** : aucune écriture sur leezr.test, aucune migration, aucun `system:sync` sur leezr, aucun
  push, aucun scheduler global.

## 1. Ce qui est livré

| Lot | Livré | Écart avec le plan |
|---|---|---|
| U0 | Remplaçant ≠ titulaire (lecture) ; liens profonds pointage (`?date&employee&entry` → correction de CE pointage) et justificatif (`?file=`) ; 55 libellés de permissions fr/en ; 26 clés brutes corrigées (dont `presence.history`) ; « Proposé par votre configuration « Paie » » ; arabe retiré du choix (préférence existante conservée), langues en langue native ; invariant i18n | « Finalité / Base juridique » de l'embauche : reporté en U3 (assistant d'embauche) |
| U1 | Read-model Core `DecisionInboxBuilder` + contrat `DecisionProvider` (même modèle que les priorités d'accueil ADR-776) ; fournisseurs Workforce, Documents, Rôles ; `GET /api/decisions` ; entrée « À décider » avec badge ; bloc Accueil décidable sur place ; phrase d'accueil sur le même total ; page, cockpit et widget sur le même store ; « À traiter » de l'Accueil → « À surveiller » (échéances seulement) ; bandeau de détection une fois | **Vue RH non transformée en alias** : elle porte la journée de l'équipe en direct (planning du jour, présents, retards), qu'un alias aurait supprimée. Elle ne recompte plus rien : son « centre de travail » est remplacé par le bloc partagé. L'entrée de menu reste là jusqu'à U2 |
| U4 | `POST /api/workforce/timesheets/approve-batch` (aperçu `dry_run` puis validation) ; bouton « Valider les feuilles prêtes » ; un seul bouton « Absence » selon les droits ; une ligne par pointage et motif standard pré-rempli dans l'incident | Le panneau de journée avec correction reste le dialogue existant, ouvert directement par le lien profond |
| U5 | Pré-paie en 5 étapes (`AppStepper` du stock) : Effectif, Temps, Heures à décider, Contrôle, Export ; une correction par cause ; « Exclure » en dernier derrière ⋯, avec justificatif ; état « à recalculer » lu à l'affichage (`PayrollStaleness`) dans la page et la liste ; `?step=` | — |

## 2. Architecture de navigation obtenue

- **Espaces d'intention** (`NavGroupRegistry`) : Accueil, **À décider** (nouveau), Équipe, Planning & temps, Documents, Paie,
  Activité, Modules, Réglages, Personnel.
- **Entrée « À décider »** : déclarée par le manifeste Workforce. Elle exige `workforce.view` et au moins un droit de
  décision : congés, feuilles (société ou équipe), pointages, notes de frais, publication du planning (société ou
  équipe), contrats, documents ou rôles.
- **Badge** : tag `decisions`. Il affiche le total du store `decisions`, la même valeur que l'Accueil, la page et l'API.
- **Page `/company/workforce/requests`** : protégée par le même `anyPermission` (403 sans droit de décision). Le serveur
  filtre toujours chaque ligne.
- **Moteur** : aucun nouveau moteur de navigation ni de permissions. NavBuilder, `hasCompanyPermission` et `WorkforceAccess`
  restent les seules autorités.

## 3. Matrice permissions UI / API (rejouée dans le navigateur)

Toutes les personas sont construites à partir de **permissions explicites** (fixture `scenarios/u-fixture.php`), jamais
à partir d'un nom de rôle. La trace complète est dans `traces/w1-matrix.json`.

| Persona | Permissions | « À décider » menu / Accueil / page / API | URL `/requests` | Aperçu lot feuilles | Liste paie | Autre |
|---|---|---|---|---|---|---|
| Propriétaire | toutes (bypass propriétaire existant) | 11 / 11 / 11 / 11 | ouverte | 200 | 200 | — |
| Admin toutes permissions | 85 permissions, rôle non propriétaire | 21 / 21 / 21 / 21 | ouverte | 200 | 200 | — |
| Admin planning seul | view, planning_view, planning_manage | absent / absent / — / 0 | 403 | 403 | 403 | `/time/timesheets` → planning (défaut 403 API corrigé) |
| RH sans rémunération | view, manage, view_all, congés, contrats, documents | 1 / 1 / 1 / 1 | ouverte | 403 | 403 | — |
| Pré-paie lecture | view, payroll_prepare, timesheet_view | absent / — / — / 0 | 403 | 403 | 200 | **valider → 403** |
| Manager (compte de recette) | rôle manager existant | 5 / 5 / 5 / 5 | ouverte | 200 | 403 | — |
| RH absences sans confidentiel | view, congés, documents.view | 1 / 1 / 1 / 1 | ouverte | 403 | 403 | — |
| Salarié | rôle salarié | absent / — / — / 0 | 403 | 403 | 403 | menu inchangé (U2 / U8) |
| Salarié + gestion d'équipe | leave_approve, timesheet_approve_team + fiche, 2 rapports | entrée servie, 0 décision | ouverte (vide) | 200 | 403 | ne voit jamais sa propre demande |
| Indépendant | rôle existant | absent / — / — / 0 | 403 | 403 | 403 | — |
| Platform « Companies » | 7 permissions `*compan*` | arrive sur Entreprises, 2 entrées | — | — | — | modules 403, factures 403, marchés 403 |
| Platform « Modules » | manage_modules, view_modules | arrive sur Catalogue, 2 entrées | — | — | — | entreprises 403, factures 403, marchés 403 |
| Super-admin Platform | super_admin | tableau de bord, 17 entrées | — | — | — | tout 200 |

**Lecture des écarts.** À un instant donné, propriétaire et admin voient le même total : la relecture a donné 20 et 20.
L'écart 11 / 21 relevé pendant la matrice vient de la détection de présence, qui a créé 10 incidents entre les deux
passages (lecture paresseuse). Ce n'est pas un défaut de périmètre.

**Refus côté serveur, prouvés par PHPUnit.**
- `Adr912DecisionInboxTest` :
  - le manager ne voit que son équipe, jamais sa propre demande ;
  - un lecteur sans droit de décision a une boîte vide ;
  - les compteurs de l'Accueil restent dans le périmètre (fuite corrigée) ;
  - aucun double compte.
- `Adr912TimesheetBatchTest` :
  - le contrôle se fait feuille par feuille ;
  - une feuille hors périmètre est refusée sans révéler le nom ;
  - on ne valide jamais sa propre feuille ;
  - une anomalie n'est jamais acquittée par le lot ;
  - l'aperçu n'approuve rien ;
  - l'isolation entre tenants tient ;
  - le simple droit de lecture reçoit 403.

## 4–5. Parcours avant / après et métriques (mesurés)

| Parcours | Avant (ADR-911, mesuré) | Après (mesuré sur le clone) |
|---|---|---|
| Approuver les feuilles soumises | 4 clics par feuille, sans sélection (environ 200 pour 55 personnes) | **2 clics** pour 57 feuilles soumises : 20 validées en 8 s, 37 laissées avec leur motif (30 présences à qualifier, 6 périodes non terminées, 1 propre feuille), 20 lignes d'audit |
| Décider en début de journée | 4 écrans, 4 compteurs contradictoires (31 / 11 / 11 / 61) | **1 écran, 1 compteur** (badge = Accueil = page = API pour les 10 personas) ; un congé décidé en 1 clic depuis l'Accueil (21 → 20) |
| Corriger un pointage signalé | Demandes › Ouvrir › liste du jour › retrouver la personne › Corriger (2 écrans + une recherche) | **2 clics** : le dialogue de correction de CE pointage s'ouvre |
| Remplacer un absent | titulaire proposé en premier comme « Disponible », puis refusé | titulaire **jamais** proposé (55 candidats, titulaire absent de la liste) |
| Corriger un manque de pré-paie | seule action de ligne : « Exclure » | 56 boutons de correction par cause, **0** « Exclure » visible en ligne ; « Corriger le temps » ouvre l'étape ② ; bandeau « à recalculer » sur la période obsolète |
| Déclarer une absence | 2 boutons côte à côte | 1 bouton « Absence » (menu si plusieurs choix) |
| Traiter un incident | clé brute `presence.history`, pointages concaténés | 0 clé brute, 1 ligne par pointage (3), motif pré-rempli |
| Permissions sur la fiche | libellés anglais | 0 libellé anglais |
| Langues | English / French / Arabic (4 %) | Français / English (une préférence arabe existante est conservée) |

**Non mesuré** : la modification des fonctions d'un collaborateur (lot U3, pas dans cette vague).

## 6. Écrans
`captures/` contient 47 captures. On y trouve :
- l'Accueil par persona ;
- l'aperçu et le résultat du lot de feuilles ;
- la page de paie par étape, et la page après correction ;
- l'incident ;
- l'accès sur la fiche ;
- Accueil, À décider, Feuilles et Paie en mobile clair, mobile sombre et bureau sombre.

Mesure de débordement horizontal : **0 px sur les 12 combinaisons**.

## 7. Anomalies corrigées pendant la vague
1. **Remplacement** : le titulaire figurait parmi les candidats.
2. **Liens profonds** : les liens menaient à des listes au lieu de l'élément.
3. **Traductions** :
   - 55 permissions sans libellé fr/en ;
   - 26 clés i18n brutes ou défauts français affichés en anglais, dont 5 dans Platform › codes promo ;
   - collision de clé `planning.posts.empty`.
4. **Arabe** : proposé à la sélection alors que la couverture est insuffisante.
5. **Fuite de périmètre** : `onboarding_incomplete` et `active_employees` comptaient toute la société pour un manager.
6. **Avenants « à signer »** : listés hors périmètre et pour soi-même dans la boîte.
7. **Comptes Accueil / Documents** : deux sources différentes (conformité ≠ demandes soumises) pour les documents à
   vérifier.
8. **Trois implémentations des mêmes lignes de décision** (page, centre de travail du cockpit, widget) remplacées par une
   seule.
9. **Cache statique `PendingModuleAccess`** : il survivait d'un test à l'autre et, dans un worker long, d'une requête à
   l'autre.
10. **Page Temps** : appelait les API de feuilles sans le droit (403) lors d'un accès direct.
11. **Libellés en dur** : `aria-label` « Langue », « Plus d'outils » et « Fermer ».

## 8. Anomalies restantes (non traitées dans cette vague)
- **Menu du salarié** : il garde « Temps & pointages » (page de gestion) et « Mon espace » / « Mon activité » (U2 / U8).
- **Vue RH** : toujours une entrée de menu à part (U2).
- **`GET /api/workforce/requests`** : renvoie 200 avec une liste vide à qui n'a aucun droit de décision. Rien n'est
  révélé ; l'adresse front, elle, renvoie 403.
- **Propriétaire** : le bypass « toutes permissions » est l'exception explicite de l'architecture existante, inchangée.
  Un rôle « administratif » ne donne, lui, aucun droit implicite (vérifié).
- **« Personnaliser » l'Accueil** : encore conditionné à `auth.isAdministrative`, et non à une permission. À trancher
  (U7).
- **Détection de présence à la lecture** : les nombres peuvent évoluer entre deux chargements (comportement existant,
  ADR-905).
- **Message serveur** « … planifié le 27 nov.. » : double point (formatage de date existant).
- **Embauche** : « Finalité / Base juridique » toujours affichée (U3).
- **Lint** : la dette de style ESLint préexiste (camelCase des champs API). Le build est propre.
- **Platform** : le rôle de recette « Companies » contient aussi création et conditions commerciales, car le catalogue
  ne sépare pas finement ces droits (U9).

## 9. Résultats de tests
Voir le rapport final (section du message de livraison) et l'ADR-912.

## 10. Migrations / synchronisations
**Aucune migration. Aucun `system:sync` nécessaire.** Les nouveaux contrats (`decisionProviders`) sont du code ; les
libellés sont dans les fichiers de langue.

## 11. Impacts anticipés sur U9 (Platform)
- **Cockpit par permissions** : le contrat `DecisionProvider` (Core, déclaré par manifeste) se transpose tel quel à une
  boîte « À traiter » Platform pour un opérateur non super-admin. Exemples : relecture des règles juridiques par le
  relecteur désigné (`holdsExplicitly`), impayés pour la finance, tickets pour le support.
- **Badge de menu** : le mécanisme est générique (`tags` d'item + store), et Platform a déjà son badge de messagerie
  (ADR-610).
- **Arrivée des opérateurs** : un opérateur « Companies » arrive sur Entreprises et un opérateur « Modules » sur
  Catalogue, avec 2 entrées chacun. Le serveur refuse le reste (403 mesurés). Il leur manque un tableau de bord
  (UX-17).
- **Catalogue de permissions Platform** : trop grossier pour « voir les entreprises sans les modifier », car `*compan*`
  couvre aussi la création et les conditions commerciales. Un découpage est à concevoir avant U9, avec un GO distinct
  s'il touche des données.
