# C3.1 — Mise à niveau de `leezr.test` (appliquée sur GO, 2026-11-25) et deux diagnostics

## Mise à niveau
- Cible : `.env` `DB_HOST=localhost` (socket `/tmp/mysql.sock`, datadir Homebrew `/opt/homebrew/var/mysql`,
  `root@localhost`), base `leezr`. Une seule migration en attente : `2026_12_31_000005_c31_regularization_processing`.
- Différentiel de schéma (table `workforce_time_regularizations`, 0 ligne sur leezr) : ajout de `status` varchar(20)
  NOT NULL défaut `to_process` (une ligne existante l'aurait reçu : « à traiter »), `payroll_run_id` (FK périodes de
  paie, ON DELETE SET NULL), `processed_by` (FK users, ON DELETE SET NULL), `processed_at`, `processing_note`
  varchar(500), index `wf_time_reg_company_status`. Aucune autre table touchée.
- Sauvegarde `~/leezr-backups/leezr-avant-c31-20261125T185543.sql.gz` (+ sha256), restaurée sur clone : 238 tables identiques à leezr. Un premier dump
  contenait `SET GTID_PURGED` (restauration refusée) : refait avec `--set-gtid-purged=OFF`, l'autre supprimé.
- Après : empreinte complète → seules `migrations` 370→371 et `company_permissions` 83→84
  (`workforce.presence_qualify`, id 85, **0 rôle**). Rôles (51), attributions (881), mots de passe (36) : empreintes
  identiques. `system:sync` : 1 création, 5 conflits (valeurs administrées conservées, inchangés depuis C3).
- Navigateur (leezr.test, propriétaire) : pré-paie, onglet Régularisations (vide), Vue RH (alerte détection), « Ma
  journée », panneau « Journée » depuis le planning : toutes les requêtes en 200, aucune erreur console, aucune erreur
  SQL dans `laravel.log` depuis la migration. Aucune donnée métier créée.
- **Défaut C3.1 constaté** : les filtres de l'onglet Régularisations (`VBtnToggle` divided) se chevauchent et tronquent
  leurs libellés (« À traiter (0)ntégrée… ») — visible aussi sur la capture de recette 08, non relevé alors. Non corrigé.

## Diagnostic : sélecteurs de date du formulaire « Nouvelle période » (non corrigé)
Observé sur leezr.test (sans soumettre) : le calendrier s'ouvre et un clic sur un jour remplit bien le champ.
Mais :
1. **Saisie clavier impossible** : `AppDateTimePicker` (@core Vuexy, flatpickr) rend un input `readonly` ; sans
   `allowInput`, taper « 2026-12-31 » ne fait rien et le champ reste vide. C'est aussi pourquoi l'automatisation
   (`fill`) échoue.
2. **Calendrier en anglais, semaine commençant le dimanche** : aucune locale flatpickr n'est chargée (ni globalement ni
   dans le formulaire) alors que l'interface est en français.
3. **Format brut** : la date s'affiche `2026-12-01` (`dateFormat: 'Y-m-d'`, pas d'`altInput` lisible).
4. **Aucun garde-fou de saisie** : rien n'empêche une fin antérieure au début (pas de `minDate`), et le `VForm` est
   soumis sans `validate()` → les règles « requis » s'affichent mais l'envoi part quand même, le serveur répond 422.
Cause commune : le composant @core est utilisé avec sa configuration par défaut (seul `dateFormat`) ; le défaut est
**transverse** (15 écrans Company/Platform utilisent `AppDateTimePicker`). Correction proposée (sur GO) : passer la
configuration (locale selon la langue, `allowInput`, `altInput` + `altFormat` lisible, `minDate` de la fin =
début) depuis les écrans, sans modifier `@core`, et valider le formulaire avant envoi.

## Diagnostic : activer le planificateur local sur leezr
Simulé sur clone neuf de leezr (`leezr_audit_sched31`, e-mail neutralisé, tâches à appel externe non exécutées).
- **Détection de présence : pas de rattrapage historique.** Premier passage = activation au jour même (`since` =
  aujourd'hui) pour les 11 sociétés actives avec Workforce : 1 incident (aujourd'hui, société 1), 2 notifications.
  Le rattrapage ne remonte jamais avant `since`.
- **Mais `schedule:run` déclenche 38 tâches, pas seulement la détection.** Effets mesurés au premier passage :
  - `leave:consume-due` : 6 congés approuvés consommés → **12 écritures au registre des soldes** (interdit sur leezr
    sans GO) ;
  - `documents:check-expiration` / `auto-remind` : **57 relances documentaires** (234 notifications) ;
  - `workforce:escalate-requests` : 1 relance + 1 escalade ;
  - `onboarding:expire` : 1 dossier d'intégration expiré, 4 sessions OTP expirées supprimées ;
  - en dry-run : `billing:renew` renouvellerait **6 abonnements** échus (jusqu'à mai 2026), `billing:expire-trials`
    1 essai ;
  - non exécutées (appel externe) : `email:fetch-inbox` (IMAP toutes les 15 s), `integrations:deliver-webhooks`,
    `fx:rates-sync`, `billing:process-dunning` / `recover-*` / `check-*`, `assistant:run-orders` ;
    `leave:accrue` le 1er du mois (acquisition des soldes).
- Conclusion : ne pas activer `schedule:run` tel quel sur leezr. Option sûre à décider : un planificateur local
  restreint (heartbeat + détection seulement), ou exécution manuelle de la détection.
