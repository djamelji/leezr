# C2.3.1 — Migration C2.3 sur leezr.test et stabilisation (ADR-907)

## 1. Avant migration
- Processus de recette et d'E2E arrêtés (0 processus restant). Campagne C2.3 finale : 196 réussis, 2 ignorés, 0 échec.
- `SchemaGate` : clés distinctes par base (`schema_gate:<md5(base)>:tracking_modes`), prouvées par un test et en réel (leezr = non prêt, clone = prêt).
  - Les serveurs de recette ont leur cache dans le clone (`CACHE_STORE=database`).
  - Les commandes de recette sont lancées avec `CACHE_STORE=array`.
- MySQL local joignable. Une seule migration en attente, `2026_12_31_000008_c23_tracking_modes`, avec un SQL exact (`--pretend`) purement additif.
- Sauvegarde fraîche : `gzip -t` OK et sha256 conservé. Restaurée sur le clone `leezr_restore_c23v`.
  - `CHECKSUM TABLE` identique pour 238 tables sur 239 ; seule `sessions` diffère (trafic du navigateur).
  - Migration répétée sur cette restauration : colonnes d'origine des tables modifiées intactes.

## 2. Mise à niveau
- La migration C2.3 seule a été appliquée sur leezr.
- Contrats, avenants, rôles, politiques et règles Market sont identiques octet pour octet. Seuls changent `migrations`, les deux tables de feuilles de temps (nouvelles colonnes nulles, colonnes d'origine identiques) et la nouvelle table vide `workforce_workload_reviews`.
- `system:sync --dry-run` : rien pour C2.3, seulement les 5 conflits administrés déjà connus. **Aucune synchronisation appliquée.**
- Contrôle en lecture seule de leezr.test (`scenarios/c231-leezr-test-readonly.mjs`) :
  - écrans vérifiés, sur ordinateur et mobile : fiche (Temps, Emploi), contrats, planning, cockpit RH, temps et pointages, une feuille, Mon activité, paie, un lot de paie, réglages ;
  - résultat : tout en 200, schéma prêt, 0 écriture, 0 erreur 500, SQL ou JS.
  - leezr.test n'a aucun contrat au forfait jours : ce parcours est éprouvé sur clone.

## 3. Stabilisation

### A. Forfait jours sans éligibilité publiée par le Market
- **Ce qui a changé** : le contrat *déclare* un forfait jours ; seule la donnée Market `time.days_counting` en *établit* l'éligibilité.
- **Sans cette donnée** :
  - l'éligibilité est « non vérifiable » et le décompte « non vérifiable » ;
  - le régime est conservé et la personne continue de déclarer ses jours ;
  - rien n'est compté en heures.
- **Conséquences** :
  - Feuille de temps : alerte (erreur), aucune heure supplémentaire.
  - Paie : ligne refusée.
  - Planning : publication refusée, comme « référentiel incomplet » ; aucune case ne lève ce refus.
- **Données** : aucun contrat historique modifié.

### B. Compteur du forfait
- La période de référence n'est enregistrée nulle part. Le compteur ne calcule donc plus de solde ni de dépassement sur l'année civile.
- Il affiche les jours déclarés et le plafond du contrat, en disant pourquoi.

### C. Heures au-delà d'un seuil quotidien hérité
- **Provenance** : chaque ligne de feuille enregistre l'origine du seuil (règle, réglage historique de l'entreprise, ou durée hebdomadaire ÷ 5) et `qualified = false`.
- **Paie** : montants inchangés, accompagnés d'un avertissement « à qualifier » (`overtime_qualified = false`).
- **Export DSN** : refusé tant que ces heures ne sont pas qualifiées (C4).
- **Écrans** : la mention « Au-delà du seuil (à qualifier) » est affichée avec la source.

### D. Ancienne « journée confirmée » sans heures
- Elle est conservée, et la feuille de temps la signale (`declaration_without_hours`) au lieu d'afficher 0 en silence.
- La semaine en libre-service affiche « heures à compléter », sans heures inventées.
- La compléter met à jour la même déclaration, qui repasse « déclarée ».
- leezr.test n'en contient aucune.

### E. E2E de glisser-déposer réactivé
- La ligne cible est isolée par la recherche de la grille, et la palette filtrée sur le modèle glissé.
- La cellule est centrée dans la grille, à l'écart des bords d'auto-défilement.
- Le script vérifie l'élément sous le pointeur avant de relâcher.
- La requête de création et le créneau sont exigés ; il n'y a plus de saut conditionnel.
- **Résultats** : 20 sur 20 en `--repeat-each=5` ; preuve dans Google Chrome 158 affiché à l'écran (`scenarios/c231-dnd-chrome.mjs`) : POST 201, créneau visible sans rechargement, persistant après rechargement.

## Recette sur clone `leezr_audit_c231` (fictif)
- Scénarios : `scenarios/c231-recipe.mjs` (phases `with-market` et `without-market`), `c231-fixture.php`, `c231-days-counting.php`, `c231-legacy-reset.php`.
- Profils : owner, manager, salarié, plus Lucie (au forfait jours), sur ordinateur et mobile.
- Captures dans `captures/`.
- Défauts trouvés en recette et corrigés :
  - clé `glance.policyOrigin.work_model` manquante (défaut C2.3) ;
  - mention « ancien mode » tronquée sur mobile ;
  - message de refus affichant `forfait_jours` en clé brute.
