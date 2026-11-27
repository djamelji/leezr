# v2 / 4 — Relevé des huit échecs E2E et des preuves complétées

**Périmètre de cette vérification** : seulement les points jugés insuffisants dans la v1 (ce n'est pas un nouvel audit).
- les 8 échecs ;
- le portail de la recrue sans champ à remplir ;
- les 3 scénarios sur 20 non exécutés (11, 13, 18) ;
- les fixtures manquantes.

**Conditions**
- Clone marqué `leezr_audit_fa1`, seule base écrite.
- Build reconstruit depuis `HEAD` (`b82201ad` = référence `3c6f217a` plus les documents) avant toute relance.
- Serveurs de recette : 8885 (antivirus simulé, configuration standard de recette) et 8886 (aucun antivirus : comportement de
  production sans ClamAV).
- Les specs adaptées ou temporaires n'ont **pas** été ajoutées à `tests/e2e`. Elles sont archivées dans
  `../traces/verif-914b/specs-temporaires/`, avec les journaux `run1` à `run7` et les captures.

## 4.0 Correction d'un fait de la v1 : le build servi
Le premier passage (v1, 81 réussis sur 89) a servi un `public/build` daté du 27/11 à 08:05 UTC. Ce build est
**antérieur** au commit de référence `3c6f217a` (10:26 UTC). Le code serveur était bien celui de la référence, car PHP
lit l'arbre de travail. En revanche, l'interface jouée était peut-être celle d'avant la restauration visuelle.
- **Toutes les relances ci-dessous** ont été faites sur un build reconstruit depuis `HEAD`.
- Les 81 réussites de la v1 restent valables pour le serveur. Pour l'interface, elles devront être rejouées en phase H, ce
  que le plan prévoyait déjà.
- Une garde est ajoutée en phase A (A-T3) : le serveur de recette refuse un build plus ancien que le dernier commit
  frontal.

## 4.1 Les huit tests en échec : cause démontrée et statut exact
| # | Test (fichier › titre) | Ce qui a échoué | Cause démontrée | Preuve | Relance | Statut exact |
|---|---|---|---|---|---|---|
| 1 | `adr796-onboarding` › parcours complet : invitation, dossier mobile, quarantaine, validation RH | côté RH, le bandeau « pièce bloquante » (`onb-blocking`) est absent | **Environnement de recette** : le serveur 8885 tourne avec l'antivirus *simulé* et une file synchrone, donc la pièce est déjà « analysée » quand la RH ouvre le dossier. La spec suppose une pièce encore en quarantaine. **Le portail de la recrue fonctionnait** (champ Nationalité affiché, rempli, enregistré, puis soumis). La v1 rangeait à tort ce test sous A-04. | instantané de la page : « Analysée, transmise au coffre documentaire · analyse SIMULÉE », bouton « Valider le dossier » actif | 8886 (sans antivirus) : **vert**. La pièce reste en quarantaine et la validation RH est bloquée, comme prévu. | **Produit conforme. Défaut de test** : la spec n'impose pas son mode d'antivirus. |
| 2 | `adr799` › A — JobDomain en six onglets | 4 onglets reçus, 3 attendus | **Spec obsolète** : l'onglet « Champs » a été ajouté volontairement par ADR-835 (`platform/jobdomains/[id]/[tab].vue:34`) | code | adaptée (4 onglets) : **vert**, préréglage publié depuis son onglet | **Spec obsolète, produit conforme.** |
| 3 | `adr799` › B — assistant Company : temps de travail | le texte attendu est « Moins favorable » | **Spec obsolète** (la casse a changé avec les messages traduits d'ADR-910 R7). Elle révèle surtout un **défaut produit réel** : le message affiché à la Company contient la **clé interne** de la règle, « daily_rest_min_hours ». | texte reçu : « « daily_rest_min_hours » (9) est moins favorable que la règle légale applicable (11, Code du travail L3131-1) » ; source `WorkforceRuleResolver.php:549` (`'p1' => $ruleKey`) | adaptée (casse) : **vert**. L'avertissement juridique fonctionne. | **Défaut produit P2 (FA-31)** et spec obsolète. |
| 4 | `audit842-files859` › Dossiers sans et avec compte… exigences selon le poste | aucun Livreur n'a « Nationalité » manquante | **Recette non autonome** : l'exigence « Nationalité pour le poste Livreur » (exigence n° 684, `source = company`, créée le 22/11 par une recette manuelle) n'existe **que** dans l'ancien clone `leezr_audit842`, ni dans leezr ni dans le clone d'audit. Aucune fixture ne la crée, contrairement au principe d'ADR-850. | requête comparée sur les 3 bases | exigence recopiée sur le clone : **vert** | **Produit conforme. Défaut de fixture.** |
| 5 | `audit842-files859` › Embauche complète jusqu'à l'intégration finalisée | le portail n'a pas de bouton « Enregistrer » | **Même cause que n° 4.** Sans champ demandé pour le poste, le portail **masque à juste titre** la carte « Informations » (`onboarding/index.vue:292`, `v-if="file.fields.length"`). Ce n'est pas une régression : c'est l'hypothèse A-04, désormais **levée**. | code et instantané (2 pièces, 0 champ) | même relance : **vert**. Le champ s'affiche, la recrue le remplit, la RH vérifie et l'intégration est finalisée. | **Produit conforme. Défaut de fixture.** |
| 6 | `audit842-m10` › ajouter une personne avec invitation, e-mail reçu | connexion refusée (401) pour `owner.at4f8@audit842.test` | **Recette non autonome** : les 24 comptes `@audit842.test` n'existent que dans `leezr_audit842` | comptage sur les 3 bases | avec le propriétaire de la société 1 : **vert**, e-mail d'invitation reçu dans Mailpit | **Produit conforme. Défaut de fixture.** |
| 7 | `audit842-m5` › Super-admin — Facturation en 5 groupes… (et 4 tests ignorés à sa suite) | la fixture `m1` s'arrête : « fictitious company 106 not found » | **Recette non autonome** : la société fictive 106 n'existe que dans `leezr_audit842` | comptage sur les 3 bases | avec la société fictive 101 du clone : **5 sur 5 verts** (les 4 tests ignorés compris) | **Produit conforme. Défaut de fixture.** |
| 8 | `workforce-lot3-complement` › A — absence partielle | délai dépassé sur le bouton « Nouvelle demande » | **Spec obsolète** : ADR-912 a remplacé ce bouton par le bouton unique « Absence » (menu). Le décompte proportionnel (4 h, soit moins d'un jour) était **déjà vérifié** par l'API avant ce clic. | lignes 35-36 passées, échec ligne 41 | adaptée (`leave-absence-menu`, `leave-new`) : **vert**, les champs d'heures s'affichent | **Spec obsolète, produit conforme.** |

**Bilan des huit échecs**
- **1 défaut produit réel** : FA-31, une clé interne visible côté Company.
- **4 défauts de recette** : 3 fixtures non autonomes (n° 4 et 5 ensemble, n° 6, n° 7) et 1 spec qui n'impose pas son mode
  d'antivirus (n° 1).
- **3 specs obsolètes** : n° 2, n° 3 (en plus du défaut) et n° 8.
- Après correction, **les huit comportements produit sont prouvés dans le navigateur**. Les 4 tests ignorés de `m5` le
  sont aussi.

## 4.2 Les trois scénarios sans preuve (11, 13, 18)
Ils ont été joués par de vrais gestes dans le navigateur, sur le serveur 8885
(`specs-temporaires/s11-13-18.spec.js`).

| # | Scénario | Ce qui a été joué | Résultat | Statut | Limite ou constat |
|---|---|---|---|---|---|
| 11 | Arrêt maladie | Le propriétaire déclare un arrêt (bouton « Absence » puis formulaire) pour Bob, du type « Arrêt maladie (recette) ». Il ouvre ensuite le dossier dans Absences › Justificatifs & dossiers. | absence créée (201) ; dossier affiché avec le justificatif **exigé** et son **échéance** | ✔ (local) | Le dépôt du justificatif, prouvé au scénario 12, est **bloqué en production sans antivirus**. Constat **FA-32** : voir 4.3. |
| 13 | Absence prolongée | Depuis le même dossier : nouvelle date de fin, puis motif, puis « Prolonger » | La prolongation crée une **absence liée** (n° 90 prolonge n° 89, approuvée, justificatif attendu, échéance propre). | ◐ | L'effet sur le planning et la couverture n'a **pas** été contrôlé dans ce passage (à faire en B). |
| 18 | Prestations d'un indépendant | La RH crée un type de prestation dans Paramètres RH (gestes) et un tarif. Elle passe la personne en statut « indépendant » et lui attribue une politique « prestations ». L'indépendant déclare 3 prestations depuis son espace sur téléphone (gestes). La RH valide, puis exporte. | La prestation figure dans l'export « prestations à régler » et **n'apparaît pas** dans l'export paie. | ✔ (local) | Constat **FA-33** : voir 4.3. L'absence de congés pour un indépendant n'a pas été vérifiée. Le premier essai a été refusé à juste titre : une politique ne s'applique jamais rétroactivement. |

**Bilan des 20 scénarios, après cette vérification**
- **12 vérifiés de bout en bout** : 2, 3, 5, 7, 8 (local), 9, 10, 11 (local), 14, 15, 18 (local), 19.
- **8 vérifiés en partie** : 1, 4 (antivirus en production), 6, 12, 13, 16, 17, 20.
- **0 sans preuve.**

## 4.3 Constats nouveaux, ajoutés au registre (§ 8 de la v1)
| Réf. | Gr. | Nature | Constat | Preuve | Phase |
|---|---|---|---|---|---|
| FA-31 | P2 | F | Un message de refus ou d'avertissement des règles affiche la **clé interne** de la règle côté Company | `WorkforceRuleResolver.php:549` ; relevé n° 3 | A |
| FA-32 | **P1** | F | Dans **toutes** les sociétés de leezr, le type « Congé maladie » n'a pas de politique confirmée : **aucun justificatif exigé, pas de prolongation possible** tant que la RH n'a pas confirmé la proposition (ADR-910 R3). La demande de confirmation n'apparaît que dans l'onglet Configuration d'Absences : ni dans les décisions, ni dans l'assistant de mise en service. Sur une société réelle, les scénarios 11 et 13 sont donc **impossibles tant qu'on n'a pas fait cette confirmation**. | `workforce_leave_types` (leezr : `justification_policy` NULL, `extendable` 0 pour les sociétés 1, 31-34, 101, 105) ; `AbsencePolicyReview` ; `leave/[[tab]].vue:424` | B (et G pour les planchers légaux) |
| FA-33 | P2 | F | Déclarer une prestation demande **trois réglages séparés** : le type et son tarif, le statut « indépendant », et une politique de suivi « prestations » attribuée à la personne. Le statut seul n'ouvre pas la déclaration : la section n'apparaît pas dans l'espace de la personne. Cela contredit PP2 (« ne jamais redemander une information connue »). | `TimePolicyResolver.php:148` ; relance `run5` | B, C |
| FA-34 | P2 | F | Trois recettes ne se préparent pas seules (elles dépendent de données de `leezr_audit842`), contrairement à ADR-850. Le serveur de recette n'offre qu'un mode d'antivirus (simulé). | relevé n° 1, 4 à 7 | A (dette de tests) |
| FA-35 | P2 | F | Le premier passage de l'audit a servi un build frontal antérieur au commit de référence | § 4.0 | A (garde de recette) |

**Corrections du registre v1**
- **FA-26** (portail recrue) est **clos** : ce n'est pas un défaut.
- **FA-24 et FA-25** sont confirmés comme specs obsolètes.
- **FA-29** est réduit au seul impact de la prolongation sur le planning.
