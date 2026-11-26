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
