# LEAVE-LOCK-ORDER-01 — décision de reprise des droits à congés : verrou employé d'abord

Branche `fix/leave-lock-order-01` (depuis `fix/doc-sign-cancel-01` @ dab3a30d). Correctif : 2fadf712.

**Cause** : `LeaveRightsTakeOver::decide` verrouillait le contrat puis insérait des lignes du compteur de congés, dont la
clé étrangère prend un verrou partagé sur la ligne employé ; une sortie concurrente (employé → contrats, `WorkforceLockOrder`)
prenait l'ordre inverse. **Correctif** : employé verrouillé d'abord (`WorkforceLockOrder::lockEmployee`), puis le contrat
(filtré par société). Test : `MF2LeaveRightsTakeOverTest::test_the_decision_locks_the_employee_before_the_contract`
(SQLite et MySQL ; rouge avant, trace `C,L,C` ; vert après).

## Recette concurrente MySQL (scripts : `repro/`, `repro/run.sh`)

| Clone neuf marqué | Scénario | Résultat |
|---|---|---|
| `leezr_recipe_ll1`, code avant correctif | décision (verrou contrat, pause 3 s) puis fin de collaboration | fin de collaboration **1213 Deadlock** |
| `leezr_recipe_ll1`, après correctif | même scénario | décision OK, fin de collaboration OK, 0 × 1213 |
| `leezr_recipe_ll2`, après correctif | départ programmé (date passée, appliqué à l'instant) — décision d'abord (#4) | décision OK ; départ OK (`terminated`) |
| | départ programmé — départ d'abord (#5, pause 3 s en tenant employé + périmètre de sortie + séquence) | départ OK ; décision attend puis refus métier « No rights take-over is pending » (contrat terminé) |
| | correction de départ (programmé au 2027-06-30 → 2027-01-10) — décision d'abord (#7) | décision OK ; correction OK (`terminated`) |
| | correction de départ — départ d'abord (#2) | correction OK ; décision : même refus métier |

**0 occurrence de 1213** sur les quatre scénarios (sortie complète conservée hors dépôt). Clones `leezr_recipe_ll1` et
`leezr_recipe_ll2` supprimés. Horodatages des scripts : relatifs à la première ligne affichée par chaque processus.
