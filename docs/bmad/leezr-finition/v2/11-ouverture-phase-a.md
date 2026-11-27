# v2 / 11 — Ouverture de la phase A : décisions, navigation finale, prérequis, risques

## 1. Fiche des quatre décisions (texte du registre recopié tel quel ; aucune n'est validée sans votre confirmation)

### DP-2
> | **DP-2** (reprend D-UX-2) | Modules, Abonnement, Journal, Automatisations, Intégrations | a) dans Réglages ; b) entrées principales | **a** : ce sont des actions rares | phase A |

- **Ma recommandation, révisée : b)**, des entrées distinctes regroupées dans le groupe fonctionnel « Administration ».
- **Pourquoi** : ces cinq éléments relèvent de cinq permissions et de personas différents.
  - Fonctionnalités : `modules.manage`.
  - Abonnement : `billing.*`.
  - Journal : `audit.view`.
  - Automatisations et intégrations : module et permission propres.

  Des entrées séparées donnent à chacun **exactement** son menu. Un hub unique redeviendrait le « fourre-tout » que vous
  refusez, et s'afficherait à moitié vide pour la plupart des profils.
- **Conséquences sur la phase A**
  - **Avec b)** :
    - le lot A4 crée les entrées Entreprise, Organisation du travail, Accès et rôles, Fonctionnalités, Abonnement et
      factures, et [Configuration avancée], dans le groupe Administration (registre `NavGroupRegistry`) ;
    - l'entrée « Modules » et la page-hub « Réglages » deviennent des alias ;
    - le Journal passe dans Accès et rôles.
  - **Avec a)** :
    - une seule entrée « Réglages » ouvre un hub à sections ;
    - chaque section reste filtrée par sa permission ;
    - l'entrée n'apparaît que si au moins une section est lisible ;
    - le travail est équivalent, mais il faut un niveau de navigation de plus.

### DP-4
> | **DP-4** | Lire les Paramètres RH avec la seule permission `workforce.view` | a) oui (état actuel, lecture seule) ; b) seulement avec une permission de réglage | **b** : un manager n'a pas à voir la configuration RH | phase A |

- **Ma recommandation : b)**, **sans créer de permission**.
  - L'entrée Organisation du travail apparaît si la personne détient au moins une permission qui **modifie** une de ses
    sections : `settings.manage`, `workforce.manage`, `leave_manage`, `time_manage`, `planning_manage` ou
    `compensation_manage`.
  - Chaque section n'apparaît qu'avec sa propre permission.
- **Conséquences sur la phase A**
  - **Lot A2** :
    - `WorkforceModule.php:59` (Organisation) et `:64` (Paramètres RH) passent de `permission: workforce.view` à
      `anyPermission` sur les permissions de réglage ;
    - les routes de lecture des sections sont alignées, pour qu'un accès direct ne contourne pas le menu.
  - **Effet** : les profils « planning seul » et « paie en lecture » perdent l'entrée de réglage, ce qui est voulu.
  - **À surveiller** : le crawl ne doit montrer **aucun 403 sur un parcours utile**. La lecture des postes et des services
    nécessaire au Planning et à la fiche reste servie par leurs propres routes, déjà gardées par `workforce.view`.
- **Avec a)** : rien ne change dans le menu, et FA-14 reste ouvert.

### DP-10
> | **DP-10** | Badge du nombre de décisions dans le menu | a) badge sur l'entrée « Accueil » ; b) aucun badge (compteur seulement dans le widget) | **a** : on reste informé sans revenir à l'Accueil | phase A (petit) |

- **Ma recommandation : a).**
- **Conséquences sur la phase A**
  - **Lot A5** :
    - le badge actuel quitte l'entrée « À décider », qui disparaît du menu, et passe sur « Accueil » ;
    - il reste alimenté par le même store et le même total que le widget ;
    - il se recharge au changement de société (FA-28).
  - Coût : faible.
- **Avec b)** : le badge disparaît, et le compteur n'existe plus que dans le widget.

### DP-16
> | **DP-16** | Automatisations et intégrations dans le premier périmètre | a) masquées jusqu'à la preuve d'un usage de bout en bout ; b) visibles sans preuve | **a** (ADR-566 : « pas de coquille vendable ») | phases A et G |

- **Ma recommandation : a).**
- **Conséquences sur la phase A**
  - **Lot A4** : les entrées Automatisations (`workflows`) et Intégrations n'apparaissent pas.
  - **Masquer ne veut pas dire supprimer** : les pages restent disponibles par adresse pour Platform et pour la recette.
  - Elles reviennent dans « Configuration avancée » quand un usage réel est prouvé (phase E).
- **Avec b)** : les entrées restent visibles avec leur permission, sans preuve d'usage.

## 2. Navigation finale (Company)
**Règles transverses (vos décisions du 27/11)**
- Une entrée ne s'affiche que si le module est actif et si la personne détient la permission effective de son action
  principale. **Jamais** parce que le rôle est « administratif ».
  - Vérification faite dans le code : la navigation serveur n'utilise pas ce drapeau.
  - Un seul écart reste à corriger en A2 : « Personnaliser » l'Accueil (`CompanyHome.vue:75`, FA-23).
- Aucun terme interne n'apparaît : ni Market, ni JobDomain, ni clé de règle.
- La référence graphique `3c6f217a` est conservée.

| Groupe | Entrée | Visible si | Conditionnel |
|---|---|---|---|
| — | **Accueil** : widget des décisions (lien vers la liste filtrée), situation, équipe aujourd'hui, widgets | toujours | badge : **DP-10** |
| Travail | **Planning** : Aujourd'hui (présences), Semaine, Jour, Mois, Postes ; calques absences opérationnelles, disponibilités, couverture ; remplacer depuis l'alerte | `planning_view` (et périmètre) | — |
| Travail | **Temps** : pointages, feuilles de temps (lien direct vers la Paie) | `time_manage`, `timesheet_approve(_team)` ou `timesheet_view_all` | — |
| Travail | **Absences** : file collective des dossiers et justificatifs, demandes, soldes, calendrier | `leave_manage` ou `leave_view_all`, **quel que soit le titre** | — |
| Personnes | **Personnes** · **Embauches** · **Contrats** · **Annonces** | `members.view` / `workforce.view` · `workforce.manage` · droit contrat · `announcements_manage` | — |
| — | **Paie** : périodes (lien direct vers la feuille ou le pointage en cause) | `payroll_prepare`, `payroll_validate` ou `payroll_export` | — |
| — | **Documents** | `documents.view` | — |
| — | **Expéditions** | module et permission | — |
| Administration | **Entreprise** | `settings.view` / `settings.manage` | forme du groupe : **DP-2** |
| Administration | **Organisation du travail** | permission de réglage (voir DP-4) | **DP-4** |
| Administration | **Accès et rôles** (journal compris) | `members.*`, `roles.*`, `audit.view` | **DP-2** |
| Administration | **Fonctionnalités** | `modules.manage` | **DP-2** ; affichage des modules « preview » : **DP-6** |
| Administration | **Abonnement et factures** | `billing.*` | **DP-2** |
| Administration | **Configuration avancée** | module, permission et preuve d'usage | **DP-16** |
| (avatar) | **Mon espace** | la personne a une fiche | — |

**Retirés du menu (l'adresse reste un alias)** :
- Vue RH : alias vers Planning › Aujourd'hui ;
- À décider : liste atteinte depuis le widget ;
- Communication & reporting : remplacée par Annonces et par l'export de chaque domaine ;
- Modules ;
- Réglages ;
- « Mon activité » dans le menu de gestion ;
- la barre d'espace.

**Platform** : navigation par domaines. Le découpage de `manage_companies` attend **DP-5** (phase D, hors phase A).

## 3. Validation technique : identité du build (fait) et reprise des preuves (planifiée)
**Faite (ADR-914.2, local)** :
- `scripts/recipe/build-identity.mjs` ;
- un appel dans `scripts/audit842-serve.sh`, qui refuse de servir un build périmé ;
- un contrôle dans `tests/e2e/global-setup.js` : toute campagne est **refusée** si le build local est plus ancien que le
  dernier changement des sources frontales (commité ou non), ou si le build **servi** n'est pas le build local
  (empreinte SHA-256 du manifeste). L'identité est écrite au début de chaque campagne.

| Test | Résultat |
|---|---|
| Build à jour | accepté, identité affichée |
| Build vieilli (horodatage antérieur au dernier commit frontal) | refusé par le script et par le serveur de recette |
| Serveur qui sert un autre manifeste | refusé |
| Campagne réelle sur le clone | identité affichée, puis test vert |

**Reprise planifiée** :
- **A0, avant tout changement** :
  - campagne E2E **complète** (572 tests ou plus) sur un clone neuf, avec le build contrôlé ;
  - elle rejoue en particulier les **81 tests** de la v1, dont l'interface n'avait pas été prouvée ;
  - elle sert de **référence** pour mesurer les régressions de la phase A.
- **Les 8 scénarios partiels**, chacun qualifié dans sa phase :

  | Scénario | Phase |
  |---|---|
  | 1 | B7 |
  | 4 | B3, puis E (antivirus) |
  | 6 | B3 |
  | 12 | E |
  | 13 | B2 (effet sur le Planning) |
  | 16 | B4, puis E (exports) et G |
  | 17 | B4 (E2E de bout en bout) |
  | 20 | D |

- **La campagne E2E complète est rejouée en H** : aucune déclaration de finition sans elle (C13).

## 4. Prérequis pour ouvrir la phase A
1. **Vos confirmations** : DP-2, DP-4, DP-10 et DP-16 (§ 1), et la navigation du § 2.
2. **Phase 0** : elle ne bloque pas le développement local. Tout push et tout déploiement de la phase A attendent C1, et
   donc les GO 0.2 à 0.5.
3. **Base de recette** :
   - clone neuf marqué ;
   - build contrôlé (fait) ;
   - fixtures autonomes, à corriger en **premier lot A-T** pour les 3 recettes dépendantes et le mode d'antivirus choisi
     par la spec.
4. **Références capturées avant tout changement** :
   - menus et adresses des 12 profils (crawl) ;
   - captures des écrans touchés en 4 modes sur `3c6f217a` ;
   - campagne E2E complète (A0) ;
   - PHPUnit complet vert.
5. **Périmètre de la phase A figé** : navigation, permissions de navigation, vocabulaire (dont FA-31), groupe
   Administration, widget et badge, dette de recette.
   - **Aucune refonte de page.**
   - **Aucune reprise du WIP** en dehors des éléments marqués pour A (registre des contrats réservé au droit contrat,
     « Personnaliser » par permission, familles de modules, vocabulaire), réécrits sur `dev`.

## 5. Risques et blocages précis
| # | Risque ou blocage | Effet | Parade |
|---|---|---|---|
| K1 | **Secret S1 lisible en clair dans le `HEAD` public**, réutilisé par la messagerie | accès DEV, ISPConfig et à la boîte de messagerie par un tiers | GO-0.2 en premier (rotation par vous) ; GO-0.4 (publication du caviardage) |
| K2 | **Clé CI = root** sur le serveur commun DEV et PROD, sans protection de branche | un push malveillant ou une fuite de la clé compromet DEV et PROD | GO-0.3 (protection) puis GO-0.5 (clés distinctes, `sudo` restreint) |
| K3 | **119 commits locaux** : le premier push de `dev` déploie tout d'un coup | grand lot non recetté sur DEV | aucun push avant C1 et la phase A recettée ; le préflight refuse DEV tant que R8 n'est pas fait |
| K4 | Rotation de la messagerie (R2b) | e-mails et relève interrompus | ordre boîte → `.env` → réglages, fenêtre courte |
| K5 | DP-4 b) | un 403 sur un parcours qui lisait un réglage | crawl des 12 profils avant / après ; lectures utiles servies par leurs routes propres |
| K6 | Changement de navigation (A1) | specs E2E cassées (sélecteurs, adresses) | alias pour toutes les anciennes adresses ; specs migrées dans le même lot ; référence A0 |
| K7 | Recettes non autonomes | faux échecs | lot A-T en premier |
| K8 | Décisions non confirmées (DP-2, 4, 10, 16) | A1, A2, A4 et A5 ne peuvent pas démarrer ; seuls A3 (vocabulaire, FA-31) et A-T le peuvent | votre confirmation |
| K9 | Décisions externes (DP-12, 13, 14 ; Stripe ; ClamAV) | bornent la vente, pas la phase A | à lancer en parallèle |
| K10 | Durée de la campagne A0 (572 tests) | plusieurs heures | exécution par lots, sans test ciblé en parallèle |
