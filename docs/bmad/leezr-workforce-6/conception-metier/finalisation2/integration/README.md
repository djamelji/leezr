# Migration 000012 sur la base locale `leezr` (GO du 2026-11-26)

**Préconditions** :
- aucun processus de tests, file ou planificateur ;
- cible : MySQL local `leezr` ;
- une seule migration en attente (`2026_12_31_000012_wf_absence_policies`) ;
- SQL (`--pretend`) additif : 18 colonnes nullables ou à valeur par défaut, 2 tables dont les clés pointent vers des tables existantes.

**Sauvegarde** :
- `leezr-pre-wf909-*.sql.gz` (avec `--set-gtid-purged=OFF`), gzip vérifié, sha256 noté ;
- restaurée sur `leezr_restore_c23v` : CHECKSUM identique sur **244/244** tables.

**Répétition sur la restauration** :
- montée, descente, remontée ;
- 238 autres tables identiques ;
- empreinte des colonnes d'origine identique ;
- aucune demande réécrite (aucun statut rempli rétroactivement).

**Application** : DONE, 0 migration en attente.
- Toutes les autres tables sont identiques ; seules les 2 nouvelles tables apparaissent, vides.
- Les colonnes d'origine de `workforce_leave_types` et `workforce_leave_requests` sont identiques à la sauvegarde.

**Contrôle d'écrans en lecture seule sur leezr.test** (`lt-readonly.mjs`, toute requête non-GET est bloquée dans le navigateur) :
- Absences, Types, politique visible dans le panneau, Pré-paie (liste et détail), Mes absences (mobile) : 200 ;
- API types, modèles, absences, dossier d'absence, historique de pré-paie : 200 ;
- 0 erreur JS, 0 réponse 5xx ;
- compteurs métier inchangés (demandes, types, documents, événements, pré-paies, registre) ;
- seules nouvelles lignes : 2 audits `auth.login` (les connexions du contrôle) ;
- 2 POST de lecture de widgets bloqués par le contrôle.

**Effet produit** : un type **à compteur** décompté en jours refuse désormais une demande à l'heure. Avant, elle était enregistrée sans débit. Les absences existantes n'ont aucun statut de dossier : rien n'est inventé rétroactivement.
