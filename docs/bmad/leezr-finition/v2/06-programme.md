# v2 / 6 — Programme de développement ordonné

## 6.0 Règles d'exécution (valables pour toutes les phases)
- **Une phase démarre sur votre GO, et seulement elle.** Chaque phase se découpe en lots livrés et recettés un par un.
- **Une phase est terminée quand ses parcours complets fonctionnent dans le navigateur**, sur un clone neuf, avec un
  résultat métier contrôlé : état en base, document produit, notification reçue, refus du serveur. Une page développée
  ou un test vert ne suffisent pas.
- **Chaque lot commence par des captures de la référence** et finit par une comparaison : bureau et téléphone, thème
  clair et sombre, sur `3c6f217a`.
  - Toute différence visuelle doit être voulue et décrite.
  - Aucun élément rejeté n'est réintroduit.
- **Chaque lot préserve l'existant** : protections de la paie, des absences et des permissions ; validation groupée ;
  source unique des décisions ; alias des anciennes adresses.
  - Mesure : 0 nouvelle réponse 403 au crawl des profils ;
  - PHPUnit complet vert, une seule fois, en fin de lot ;
  - build propre.
- **Interdits sans GO distinct** : push, déploiement, migration sur leezr / DEV / PROD, `system:sync`, scheduler global,
  données réelles.
- **La branche `wip/adr913-wave2` reste isolée.** On n'en reprend que les éléments marqués « à reprendre » (v1, § 6.5),
  réécrits sur `dev`, chacun avec sa recette visuelle.

## 6.1 Ordre et dépendances
```
0  Sécurité et base saine (ADR-900/901) ─── prérequis INDÉPENDANT : bloque tout push, déploiement et la vente,
                                             pas le développement local
A  Architecture ergonomique (navigation, permissions, vocabulaire, dette de tests)
└─> B  Parcours Company ─> C  Espace Employee ─> D  Platform
E  Automatismes, antivirus, intégrations : l'infrastructure démarre dès 0 (vos actions), la preuve se fait après B/C
F  Fiabilité et sécurité : continu, puis un lot dédié avant H
G  Conformité et périmètre commercial : décisions et relecture juridique en parallèle, clôture avant H
H  Recette générale de bout en bout, puis GO / NO-GO
```
L'ordre suit vos priorités (1 à 8).
- E et G dépendent de prérequis externes : serveurs, fournisseurs, relecteur. Ces prérequis sont **lancés** tôt, mais leur
  **validation** suit l'ordre.
- D peut avancer en parallèle de C si une seconde capacité de travail existe. Par défaut, D vient après C.

---

## Phase 0 — Sécurité critique et base saine
| Rubrique | Contenu |
|---|---|
| Fonctionnalités à terminer | rotation du secret SSH exposé (ADR-901, étapes R0 à R9) ; barrière de déploiement (ADR-900 : preflight, aucun mot de passe public) ; mise à niveau de leezr.test (lots 866 à 912) ; synchronisation de `dev` distant jusqu'à la référence ; sauvegarde restaurée à blanc |
| Pages | aucune |
| Parcours complets | « un déploiement DEV refusé si le preflight échoue » ; « l'ancien secret refusé partout » ; « une restauration de sauvegarde vérifiée » |
| Frontend | aucun |
| Backend | aucun nouveau code : exécution des procédures déjà livrées |
| Autorisations à vérifier | accès SSH : nouveau secret seulement, et accès séparés par environnement ; compte Platform n° 1 sans mot de passe public |
| Intégrations | GitHub Actions, VPS (web3), base DEV |
| Tests de validation | ancien secret refusé (tentative tracée) ; preflight vert ; `migrate:status` à jour sur leezr.test ; restauration à blanc comparée |
| Critères de sortie | C1 et C2 (pour DEV) verts |
| Dépendances bloquantes | **vos actions** : rotation des accès, GO de migration et de push. La phase **ne bloque pas** A en local. Elle bloque tout déploiement et la commercialisation. |
| Impacts visuels | aucun |

## Phase A — Architecture ergonomique validée
| Rubrique | Contenu |
|---|---|
| Fonctionnalités à terminer | **A1** navigation v2 (§ 1.8) : groupes Travail, Personnes, Administration ; Vue RH et « À décider » retirés du menu (alias) ; barre d'espace supprimée ; « Paie » à part · **A2** permissions de navigation : Contrats derrière le droit contrat, Annonces derrière `announcements_manage`, Organisation du travail selon **DP-4**, « Personnaliser » derrière le catalogue de widgets (pas le drapeau administratif), salarié hors des pages de gestion (FA-06, FA-07, FA-14, FA-23) · **A3** vocabulaire : glossaire Company, invariant « aucun terme interne » sur les textes affichés **et** sur les messages du serveur (FA-15, **FA-31**) ; bandeau d'antivirus formulé en conséquence métier · **A4** groupe Administration (§ 1.7) : un emplacement canonique par réglage ; Fonctionnalités en familles disjointes (FA-21) ; Configuration avancée selon DP-16 · **A5** widget des décisions : seul accès à la liste ; badge selon DP-10 · **A-T** dette de recette : 3 specs obsolètes mises à jour (`adr799` A et B, `lot3-complement` A) ; fixtures autonomes (exigence de poste, société et comptes de `m10`/`m5`) ; serveur de recette avec le mode d'antivirus choisi par la spec ; garde « build plus récent que le dernier commit frontal » (FA-34, FA-35) |
| Pages | menu (manifestes et `NavGroupRegistry`) ; Accueil (widget seulement) ; `workforce/cockpit` (alias) ; `workforce/requests` (sans menu) ; hub `settings` devenu le groupe Administration ; `modules` ; `workforce/settings/[tab]` ; textes fr/en |
| Parcours complets | 2, 3 ; le menu de chacun des 12 profils ; le salarié dirigé vers son espace ; la décision prise depuis le widget, aller et retour |
| Frontend | manifestes de navigation (`tags`, groupes) ; alias de routes ; `HomePrioritiesSection` (lien et compteur) ; garde de route du salarié ; nettoyage des textes ; bandeau d'antivirus |
| Backend | `NavBuilder` et manifestes (permissions de l'action principale) ; refus serveur alignés (salarié sur l'API de gestion du temps) ; messages de règles avec libellé et non clé (`WorkforceRuleResolver`) ; invariant de vocabulaire (test) |
| Autorisations à vérifier | 12 profils Company : menu, adresses directes, API, compteurs, recherche, notifications ; propriétaire (exception explicite) ; aucun profil sans entrée ne garde l'accès par l'URL |
| Intégrations | aucune |
| Tests de validation | crawl comparatif avant / après sur 12 profils ; specs E2E adaptées en même temps que l'interface ; les 8 échecs du relevé repassent **sans adaptation temporaire** ; test d'invariant de vocabulaire ; `PageLayoutMetaTest` ; PHPUnit complet |
| Critères de sortie | 0 nouvelle réponse 403 ; 0 page de gestion atteignable sans permission (URL et API) ; 0 entrée en double ; 0 barre qui répète le menu ; 0 terme interne visible (crawl des textes) ; aucune régression visuelle non voulue ; C4 vert |
| Dépendances bloquantes | **DP-2, DP-4, DP-10, DP-16** à trancher avant A1, A2 et A4 ; votre validation de la navigation v2 |
| Impacts visuels | **menu latéral** (groupes et entrées) ; plus de barre d'espace sous l'en-tête des pages Planning et Temps ; libellés. **Aucune page redessinée.** L'Accueil est inchangé, sauf le lien du widget. |

> **Phase A complement — onboarding foundations (ADR-914.4, `12-onboarding-jobdomain.md`)** : O-1 inventory of Platform pages duplicating the JobDomain ; O-2 read-only configuration proposal resolver (parity signup = Platform) ; O-3 territory overlay level (**migration, separate GO**) ; O-4 convention candidates with criteria and validation status (model) ; O-5 vocabulary invariant extended to signup and onboarding. Exit : parity test green, resolver writes nothing on existing companies, 0 technical term on signup.

## Phase B — Parcours Company complets
| Rubrique | Contenu |
|---|---|
| Fonctionnalités à terminer | **B1 Planning, espace de gestion du travail** (§ 1.3) : vue Aujourd'hui (blocs `DayBoard` et `WorkCenter` déplacés) ; calques Disponibilités et Couverture ; panneau de l'absence (créneaux impactés, remplacer, couverture, présence, état de la feuille, lien profond) ; alerte « à couvrir » reprise du WIP ; préparation de la semaine pré-remplie · **B2 Absences RH** : file des dossiers en première vue ; calendrier collectif = même projection que le calque ; prolongation vérifiée jusqu'au Planning ; **DP-11** (confirmation des politiques dans l'assistant et dans les décisions) · **B3 Personnes** : en-tête de situation de la fiche (chaque information une seule fois, FA-16) ; activités déduites des fonctions (reprise du WIP) ; Embaucher sur place (FA-18) ; complétude ramenée aux champs exigés (FA-17) · **B4 Temps et Paie** : lien de chaque cause de la période vers **la** feuille ou **le** pointage ; page Paie restaurée, sans stepper · **B5 Indépendant (RH)** : statut qui propose le suivi « prestations » (DP-15) · **B6 Documents** : « À vérifier » en tête ; Annonces séparées · **B7 Assistant de mise en service** : temps de travail, politiques d'absence, fonctionnalités · **B8 Logistique** : expéditions inchangées ; Flotte, Suivi et Analytique selon **DP-6** |
| Pages | Planning ; Absences ; Personnes et fiche ; Embauches ; Contrats ; Temps ; Paie ; Documents ; Accueil (assistant) ; Organisation du travail (types d'absence, prestations) |
| Parcours complets | 1, 4 à 19, T2, T4 (§ 2.1) |
| Frontend | composition du Planning avec les blocs existants (aucun nouveau composant hors du stock Vuexy ; un manque est consigné dans `06-ui-policy.md`) ; panneau d'absence ; reprise du WIP `FunctionActivity`, alerte « à couvrir », RGPD replié dans l'embauche |
| Backend | projection disponibilités et couverture (lecture) ; liens profonds période → feuille ; étape « politiques d'absence » et famille de décision (`DecisionProvider`) ; statut indépendant → proposition de politique ; aucune modification des use cases de la paie et des absences, au-delà des liens |
| Autorisations à vérifier | Planning › Aujourd'hui selon le périmètre ; panneau d'absence **sans motif** pour qui n'a pas le droit santé ; liens profonds refusés hors périmètre ; paie : préparer, valider et exporter séparés ; Contrats réservés au droit contrat |
| Intégrations | aucune nouvelle (antivirus et planificateur : phase E) |
| Tests de validation | scénarios 1, 4 à 19 rejoués dans le navigateur avec mesure des gestes ; E2E migrés ; charge de l'Accueil et du Planning à 100 personnes ; test de non-régression de la paie (staleness, quatre yeux) et des absences (chevauchement, rétroactivité) |
| Critères de sortie | les 19 parcours Company **vérifiés** (✔, hors prérequis de E et G, notés « local ») ; C5 vert, sous réserve de E ; chaque gain annoncé est mesuré |
| Dépendances bloquantes | A terminée ; DP-6, DP-11, DP-15 |
| Impacts visuels | **Planning** : nouvelle vue Aujourd'hui et calques, avec revue visuelle dédiée ; **Absences** : ordre des onglets ; **fiche** : en-tête de situation ; **Embauche** : assistant sur place. Les autres pages sont inchangées. |

> **Phase B — onboarding by activity (ADR-914.4)** : O-6 signup in 4 steps with « Ce que Leezr a préparé » and merged offer ; O-7 « Démarrage » checklist and « convention à confirmer » decision ; O-8 difference report for existing companies (explicit, per item, audited ; clones until GO) ; O-10 Platform JobDomain page restructured. Depends on O-2, O-4, DP-ONB-1..4. Acceptance criteria : `12-onboarding-jobdomain.md` § 8. O-9 (company register lookup) goes to phase E.

## Phase C — Espace personnel Employee
| Rubrique | Contenu |
|---|---|
| Fonctionnalités à terminer | espace personnel § 1.9 : Aujourd'hui (action selon le mode), Planning, Absences, Documents, Moi ; « Mes feuilles de temps » (reprise du WIP) ; navigation basse refaite au style Vuexy (D-UX-3) ; bascule gestion ↔ personnel ; déclaration de prestation de l'indépendant ; fusion de `my-space` et `profile` dans « Moi » |
| Pages | `workforce/me`, `my-space/[tab]`, `profile/[tab]`, Documents (vue personnelle), Absences (vue personnelle) |
| Parcours complets | E1 à E9 (§ 2.2) |
| Frontend | navigation basse ; mise en page téléphone ; redirections |
| Backend | `/workforce/me/timesheets` (reprise du WIP) ; refus de l'API de gestion pour soi-même déjà en place, à étendre aux nouvelles routes |
| Autorisations à vérifier | un salarié n'atteint aucune page ni API de gestion (URL, API, recherche) ; un indépendant n'a ni Absences ni bulletin ; le salarié qui gère aussi voit les deux espaces, sans fusion |
| Intégrations | notifications ; antivirus pour transmettre une pièce (E) |
| Tests de validation | 4 profils (pointage, déclaration, forfait, indépendant) sur téléphone, en thème clair et sombre ; action principale visible sans défilement ; crawl « salarié » |
| Critères de sortie | C6 vert |
| Dépendances bloquantes | A, B (politiques d'absence, statut indépendant) |
| Impacts visuels | **nouvelle navigation basse** sur téléphone ; pages personnelles regroupées. L'espace de gestion est inchangé. |

## Phase D — Administration Platform selon les permissions effectives
| Rubrique | Contenu |
|---|---|
| Fonctionnalités à terminer | navigation par domaines (v1, § 6.4) ; tableau de bord par opérateur, avec une boîte « À traiter » Platform (même contrat `DecisionProvider`) ; Réglementation en premier niveau ; clés techniques réservées au super-admin ; **découpage de `manage_companies` selon DP-5** (migration des rôles : GO distinct) |
| Pages | `platform/*` (navigation, cockpit) ; fiche entreprise (actions par permission) |
| Parcours complets | P1 à P7 (§ 2.3), dont la suspension (T5) |
| Frontend | navigation Platform ; tableaux de bord |
| Backend | permissions découpées et middleware de route (si DP-5 = a) ; migration de rôles sans perte, préparée et simulée sur un clone |
| Autorisations à vérifier | 6 profils (gouvernance, support, finance, relecteur juridique, opérateur clients, super-admin) : 0 action hors droit (bouton absent et réponse 403) ; le relecteur est détenu explicitement, jamais par contournement |
| Intégrations | aucune |
| Tests de validation | `platform-rbac-workflow`, `m5` (autonome) ; crawl des 6 profils ; simulation de la migration des rôles sur un clone |
| Critères de sortie | C7 vert ; chaque opérateur a un tableau de bord non vide ; un marché s'ouvre en 2 clics |
| Dépendances bloquantes | A (composants communs) ; **DP-5** |
| Impacts visuels | menu Platform et cockpit ; fiches inchangées |

## Phase E — Automatisations, antivirus et intégrations
| Rubrique | Contenu |
|---|---|
| Fonctionnalités à terminer | **planificateur** par environnement (détection, échéances, relances, acquisition des congés **seulement après G**) ; workers séparés par environnement ; **santé des tâches** dans Platform › Système ; **ClamAV** sur les serveurs ; signature réelle (DP-13) ; Stripe sandbox puis production ; **exports vers les logiciels de paie** (DP-12), déclarés prêts seulement après un test avec le logiciel ; automatisations et intégrations : un cas réel prouvé, sinon masquées (DP-16) |
| Pages | Platform › Système › Tâches ; Administration › Abonnement ; Paie › Export ; Configuration avancée (si DP-16 = b ou après preuve) |
| Parcours complets | 8 et 12 en production DEV ; T1 payé ; T2 avec relances ; contrat signé chez le fournisseur ; export lu par le logiciel cible |
| Frontend | tableau de santé (Platform) ; choix du format d'export |
| Backend | configuration du planificateur et des workers (aucun scheduler global) ; adapteurs d'export ; adaptateur de signature existant (contrat déjà en place) |
| Autorisations à vérifier | santé visible seulement avec `view_system_health` ; exports avec `payroll_export` ; jamais d'information technique côté Company |
| Intégrations | **ClamAV, Stripe, fournisseur de signature, logiciels de paie** |
| Tests de validation | pièce EICAR mise en quarantaine et pièce saine acceptée, sur DEV ; dernière exécution de moins de 24 h pour chaque tâche ; paiement sandbox de bout en bout ; signature chez le fournisseur ; export importé dans le logiciel (preuve écrite) |
| Critères de sortie | C8, C9, C10, C11 et **C17** (exports) verts ; sinon, la fonctionnalité concernée reste NO-GO (matrice § 8) |
| Dépendances bloquantes | phase 0 ; **vos contrats fournisseurs et accès** (ClamAV sur le VPS, clés Stripe, fournisseur de signature, accès de test aux logiciels de paie) |
| Impacts visuels | bandeaux « inactif » remplacés par un état réel ; aucun changement de mise en page |

## Phase F — Fiabilité et sécurité
| Rubrique | Contenu |
|---|---|
| Fonctionnalités à terminer | audit RBAC par entrée et par API après A, B, C et D ; isolation de toute nouvelle route ; concurrence (décisions, lots, prolongations) ; performance ; sauvegarde et restauration ; SEC-09, SEC-10 et SEC-12 (ADR-838) ; changement de société en cours de session (FA-28) |
| Pages | toutes, en lecture |
| Parcours complets | T4 ; scénarios rejoués sous charge |
| Frontend | rechargement du badge et des compteurs au changement de société |
| Backend | corrections révélées ; jeux de charge isolés (`workforce:planning-loadtest`) |
| Autorisations à vérifier | 12 profils Company et 6 Platform ; 2 sociétés |
| Intégrations | — |
| Tests de validation | crawl RBAC ; `security-cross-tenant` étendu ; tests de concurrence MySQL ; mesure de l'Accueil et du Planning à 100 personnes, et de la paie à 500 lignes |
| Critères de sortie | C3, C15 et C16 verts ; 0 fuite |
| Dépendances bloquantes | A à D pour le lot final |
| Impacts visuels | aucun |

## Phase G — Conformité et préparation commerciale
| Rubrique | Contenu |
|---|---|
| Fonctionnalités à terminer | relecture juridique des 37 règles FR (DP-14) ; règles de congés **validées** (DP-3) appliquées ; planchers de politique d'absence validés, le cas échéant ; offre écrite : périmètre (§ 7), limites (« montants indicatifs », DSN exclue, exports listés), conditions générales ; catalogue commercial selon DP-6 ; facturation des clients différée (DP-9) |
| Pages | Platform › Réglementation (publication des règles) ; textes d'offre et catalogue |
| Parcours complets | P5 (relire et publier) ; une société dont la conformité du planning et des congés devient opposable |
| Frontend | mentions de limite dans Paie ; catalogue |
| Backend | aucun nouveau moteur : publication de versions de règles (outillage existant) |
| Autorisations à vérifier | relecteur détenu explicitement ; aucune règle publiée sans relecture |
| Intégrations | — |
| Tests de validation | règles publiées puis rejouées sur le planning et les congés d'un clone ; grille de l'offre relue |
| Critères de sortie | C12 vert ; grille « vendable / non vendable / limite » signée par vous |
| Dépendances bloquantes | **DP-6, DP-12, DP-13, DP-14** ; relecteur externe |
| Impacts visuels | mentions de limite ; aucun autre |

## Phase H — Recette générale de bout en bout
| Rubrique | Contenu |
|---|---|
| Fonctionnalités à terminer | aucune nouvelle |
| Pages | toutes |
| Parcours complets | les 20 scénarios, E1 à E9, P1 à P7 et T1 à T6, rejoués **à la main** dans le navigateur ; campagne E2E complète (572 tests ou plus) sur un clone neuf ; recette multi-sociétés (2 activités, 2 établissements) |
| Frontend / Backend | corrections seulement |
| Autorisations à vérifier | matrice complète (12 profils Company, 6 Platform, 2 sociétés) |
| Intégrations | toutes celles retenues dans le périmètre |
| Tests de validation | E2E complet ; PHPUnit ; build ; axe (0 violation critique) ; captures en 4 modes de chaque écran clé comparées à la référence |
| Critères de sortie | C1 à C17 verts, ou chaque écart accepté par écrit avec la limite annoncée au client |
| Dépendances bloquantes | 0 à G |
| Impacts visuels | aucun (contrôle seulement) |
