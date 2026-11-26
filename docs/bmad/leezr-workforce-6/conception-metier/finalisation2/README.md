# Finalisation 2 de Workforce (ADR-908) — absences, justificatifs, C5, C6

## Étape 1 — intégration locale (GO du 2026-11-26) : faite
- **Préconditions** : aucun processus actif, cible `leezr`, exactement les 3 migrations 000009 à 000011 en attente, SQL additif (`--pretend`) et clés `SchemaGate` séparées par base.
- **Sauvegarde fraîche** : gzip vérifié, sha256, restaurée sur `leezr_restore_c23v` avec `CHECKSUM TABLE` identique sur **240/240** tables. La migration a été rejouée en montée, descente puis remontée sur cette restauration.
- **Application sur leezr** : 3 migrations DONE, 0 en attente.
  - Contrats, avenants, rôles, politiques, règles Market et données métier : empreintes identiques. Seules changent les tables ayant reçu des colonnes, dont les colonnes d'origine sont intactes ; les 4 nouvelles tables sont vides.
  - `system:sync --dry-run` : rien pour la finalisation, donc rien appliqué.
- **leezr.test en lecture seule** : schéma prêt (`acts`, `functions`, `forfaits`) ; 14 API et 28 écrans en 200, 0 écriture, 0 erreur.

## Étape 7 — notifications de présence
- **Constat** : le manager du clone avait `timesheet_approve`, sans `time_manage`, `timesheet_approve_team` ni `presence_qualify`. Il ne pouvait pas décider, donc l'alerte allait à la RH seule.
- **Correction** :
  - le notificateur reconnaît `presence_qualify`, comme la qualification ;
  - un responsable direct qui ne peut pas décider mais voit son équipe est **informé**, et la RH qui peut agir reste destinataire ;
  - un incident est toujours traitable.

## Étape 2 — types d'absence et circuit de justification (migration 000012, sur GO)
Voir la suite de ce document et `scenarios/`.

## Étape 4 — moteur de congés (C5)
- **Acquisition mensuelle** (`LeaveAcquisitionFactor`) : jours calendaires couverts par l'emploi. Une entrée ou une sortie en cours de mois n'acquiert que les jours couverts. Un salarié sorti dans le mois est désormais traité ; avant, il recevait un mois plein ou rien.
- **Suspensions** : elles ne s'appliquent qu'avec une règle validée (`leave_accrual_suspension`, catégories). Sans règle, rien n'est déduit et l'écriture du registre indique « suspension rule: not_evaluated ». Une absence partielle ne suspend jamais un jour.
- **Soldes** : acquis, en attente (réservé), pris et disponible, calculés depuis le registre. Les heures sont décomptées dans l'unité du type (étape 3). L'avance reste possible via `allow_negative`.
- **Clôture de période** (`leave:close-period {année}`, simulation par défaut, garde de base sur `--apply`) :
  - le solde est reporté jusqu'au plafond **configuré par la société**, le reste expire ;
  - une avance passe en dette sur la période suivante ;
  - un montant reporté inutilisé expire une fois le mois limite écoulé ;
  - une demande en attente bloque la clôture de la personne ;
  - le rejeu est idempotent.
- **Plafond à 0** (valeur par défaut de la colonne) : il signifie « non configuré », donc **jamais clôturé**. Rien n'expire par défaut.
- **Corrections rétroactives** : ajustements audités existants (ADR-895).
- **Valeurs légales** : aucune n'est codée. Droits annuels, plafonds et mois limites sont des réglages de la société. Seul le référentiel validé peut définir les suspensions. La période de référence suit les clés du registre (année civile) tant qu'aucun référentiel n'est publié : c'est un **point juridique ouvert** pour la France.
- **Hors périmètre, sans règle publiée** : équivalences légales (« 4 semaines = 1 mois »), fractionnement, temps partiel (aucune réduction appliquée), maintien de salaire.

## Étape 5 — clôture de pré-paie (C6)
- **Déjà en place**, vérifié et non dupliqué :
  - feuilles verrouillées exigées ;
  - indépendants exclus (prestations à régler) ;
  - actes approuvés comptés une fois (`acts_cents`), actes en attente signalés ;
  - heures sup qualifiées par C4 ;
  - décompte en jours ;
  - anomalies de période avec justification écrite ;
  - anomalies de calcul bloquantes ;
  - une seule pré-paie par période ;
  - recalcul sans doublon de ligne ;
  - régularisations ;
  - export ;
  - DSN non opérationnelle (aucune transmission).
- **Défaut corrigé** : une anomalie de **ligne** de niveau erreur (`presence_to_qualify`) ne bloquait pas la validation. Désormais, une journée à qualifier ou une absence sans décision d'autorisation **bloque**. Elles se décident là où elles vivent (présence, dossier d'absence), jamais par une note.
- **Absences** : un justificatif attendu, en retard ou refusé donne un **avertissement**, sans retenue automatique. Chaque absence de la période devient une variable de la ligne (`metadata.variables.absences` : type, heures, effet de paie du type, autorisation, justificatif).
- **Réouverture contrôlée** (`POST payroll/{id}/reopen`, `workforce.payroll_validate`) :
  - réservée à une pré-paie validée, avec un motif ;
  - jamais une période exportée, ni une période dont une DSN a dépassé le brouillon : on corrige alors par une régularisation ;
  - auditée.
- **Historique des décisions** : `GET payroll/{id}/history`, carte « Décisions et historique ».
- **Catalogues de rubriques par destination** : aucune spécification d'éditeur de paie n'est disponible. L'export reste au format existant, et rien n'est annoncé comme compatible.

## Étape 6 — niveaux du mode de suivi
- **Résolution** (`TimePolicyResolver`, datée, origine affichée) : fiche individuelle (exception motivée) > régime du contrat > **poste** (profil) > société > règle intégrée.
- **Démonstration** (`Adr870TimePoliciesTest::test_levels_reach_the_employee_space…`) : chaque niveau change ce que le salarié voit dans `me/tracking` (mode, origine, pointage ou déclaration).
- **Rôle d'accès** : donner au salarié des droits de manager ne change **ni** son suivi **ni** son contrat. Statut, régime, suivi et rémunération restent des données distinctes.

## Étape 8 — preuves
- **PHPUnit complet** : 5185 réussis, 0 échec, 13 ignorés. La 1ʳᵉ passe avait révélé 4 régressions de ce lot, corrigées dans `f68b9c6e` :
  - événement `leave.requested` perdu à la création ;
  - modification d'identité d'un type système ignorée en silence au lieu d'être refusée ;
  - type utilisé désormais archivé (test mis à jour).
- **E2E** : 4 clones **reconstruits à neuf** (migrations 000009 à 000012 sur les clones seulement) ; 195 réussis, 0 échec, 3 ignorés. Une 1ʳᵉ campagne avait tourné sur des clones anciens que `make-clone` refusait d'écraser ; ses 3 échecs ne se reproduisent pas sur un clone neuf.
- **Build** : propre. **Processus** : aucun test, serveur ni Playwright restant ; ports 8885 et 8891 à 8894 libres.
- **Recette navigateur** : voir `scenarios/RESULTATS.md`.
- **`leave:close-period 2026` sur le clone** : 10 soldes, 5 bloqués par des demandes en attente, `rtt` non clôturé (pas de plafond). Le CP de la société 1 a un plafond de 5 jours : appliqué à l'année civile, il ferait expirer 20 jours à 3 personnes. **Ne pas appliquer sur leezr** avant décision sur la période de référence.

## Campagne G (GO du 2026-11-26) — migration 000012, C5 juridique, preuves produit
- **A** : 000012 appliquée sur `leezr` (voir `integration/README.md`).
- **B** : audit FR (`C5-AUDIT-FR.md`). La clôture des congés est **bloquée** tant que la période de référence et la règle de report / expiration ne sont pas validées ; seul l'aperçu des conséquences est montré.
- **C et D** : voir `scenarios/RESULTATS-G.md`.
- **E — E2E ignorés**, 3 lors de la campagne précédente, 2 lors de celle-ci :
  - `audit842-crawl` : réservé à la campagne d'audit 4.2 (`AUDIT_SCOPE`), toujours ignoré ;
  - `lot4b3-copy` et `lot4b3b-undo` : ils s'ignorent eux-mêmes quand la semaine source ne contient **aucun créneau copiable**. Cela dépend de la date du jour et des données du clone, pas du produit ; selon la répartition entre les lots de specs, 0, 1 ou 2 sont ignorés.
- **E — suppression des clones** : `scripts/recipe/drop-clone.sh` exige le motif `leezr_(audit|clone|recipe)_…`, refuse `leezr`, `c1leezr*`, `*dev*` et `*prod*`, un hôte non local, ainsi que toute base sans marqueur `_recipe_clone_identity` à son nom. Refus testés : `leezr`, `c1leezrdev`, `leezr_audit_prod_x`, un nom avec `;`, une base sans marqueur. Le contrôle de restauration supprime un nom **fixe** (`leezr_restore_c23v`), jamais une variable.
- **Tests finaux** :
  - PHPUnit : 5187 réussis, 0 échec, 13 ignorés ;
  - E2E sur 4 clones recréés : 195 réussis, 1 échec, 2 ignorés. L'échec (`workforce-planning-905-2` : tracé d'une plage, champ horaire encore vide) passe seul sur un clone neuf : **instable**, sans lien avec ce lot ;
  - aucun processus restant, ports libres.

## G.1 — stabilisation finale
1. **GB.**
   - Cause : la fixture de recette écrivait une ligne `company_modules` « activée » **sans raison d'activation** quand le produit refusait. Et la garde réglementaire acceptait cette simple ligne comme « déjà active » (`ModuleActivationEngine`, `JobdomainGate`) : c'était un contournement possible du garde-fou.
   - Correctif : « déjà actif » signifie activation **effective** (raison existante).
   - Le catalogue distingue `requested_not_effective`, `active` et `market_not_ready` (nouvel état d'affichage, jamais vendable).
   - La fixture ne force plus rien.
   - Prouvé en navigateur : carte « Indisponible : référentiels du pays non validés », activation 422 `market_not_ready`.
2. **E2E 905-2 (tracé d'une plage).**
   - Cause mesurée : le relâchement du geste était hors de l'écran (y = 951 pour 900 px) quand du contenu s'ajoutait au-dessus.
   - Correctif : plage centrée, et les deux extrémités sont prouvées sur le calendrier.
   - Vrais gestes dans Chrome : panneau prérempli 09:00–12:00.
3. **Copie de semaine.**
   - Candidat choisi sans absence le jour cible, avec applicabilité prouvée par l'aperçu du produit ; sinon le test échoue avec les motifs.
   - Plus aucun « skip » dépendant des données.
   - **M1.b et M2**, même famille : la première cellule libre était refusée à juste titre (repos quotidien insuffisant, sureffectif). Le voile du refus bloquait ensuite chaque clic jusqu'au dépassement de 180 s. Ils visent désormais une cellule prouvée planifiable par le serveur, avec un clic borné à 10 s.
4. **Campagne E2E finale sur 4 clones neufs** : **197 réussis, 0 échec, 1 ignoré** (`audit842-crawl`, réservé à la campagne d'audit 4.2) ; processus et ports libérés.
5. **Clôture des congés** : « Simulation hypothétique… aucun solde n'est modifié ». L'API renvoie `hypothetical: true` et `balances_modified: false`, avec un résultat identique avant et après.
6. **Détection de présence** : avertissement commun (cockpit, Temps & pointages, Absences), affiché seulement aux personnes autorisées. Un salarié n'a plus de 403 : c'était une régression de G.1, trouvée par l'E2E UX4 puis corrigée.
