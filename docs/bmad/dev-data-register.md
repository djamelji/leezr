# Registre des données DEV à régulariser (ADR-972)

> Base de développement `leezr` (sociétés fictives). **Rien n'est modifié ni supprimé par ce registre.** Régulariser une ligne (nettoyer, reconstituer, annoter) est une **décision du propriétaire**. Chaque entrée indique sa preuve et son niveau de certitude.

| # | Donnée | Défaut | Origine / preuve | Certitude | Statut actuel | Régularisation possible (non faite) |
|---|---|---|---|---|---|---|
| R1 | `member_documents` #1, #2 (société 1) | Propriété non prouvée : fichiers factices **partagés** `documents/seed/dummy_*.png`, hors chemin société, hors registre `stored_files` | `DevSeeder` l. 502-522, créés 2026-10-17 (ADR-969.11) | Certaine | Archive société 1 `partial` (justifié) | Reseeder vers un chemin propre à la société, ou retrait de la démo |
| R2 | `member_documents` #6 + `document_versions` #1 (société 1) | Fichier manquant : `documents/1/1/current.pdf` et `v1.pdf` absents du disque | Créés à la même seconde 2026-11-11 19:28:55 (ADR-969.11) ; ligne écrite sans fichier ou fichier retiré | Élevée (cause exacte non prouvée) | Archive `partial` | Ne **jamais** fabriquer un fichier de remplacement ; retrait ou ré-upload réel |
| R3 | `payslip_import_items` #4 à #7 (lot 2, 2026-11-12) | Chemins de fixture `a.pdf`…`d.pdf` absents du disque | Écrits en DEV par un test ou un script (ADR-969.11) | Élevée | Hors archive | Retrait des lignes de fixture |
| R4 | `security_alerts` `01m58taeawd3nwzc0x6w05dwz6`, `01m59qx6t2evw8445r15expsyc`, `01m59s7tbdg9gazc48jxg1g1pd`, `01m59v3t27ymjgt5z791c7q5k2` (`abnormal.module_toggling`, société 1, 2026-10-18 23:52 → 2026-10-19 09:25) | Mauvaise attribution : `actor_id = 1` = **opérateur Platform n° 1** ; l'auteur réel est **l'utilisateur de société n° 1** (propriétaire) | Défaut corrigé par ADR-969.14. Preuve : `company_audit_logs` société 1 dans la fenêtre = 10 `module.enabled` + 10 `module.disabled`, tous `actor_type=user, actor_id=1` ; `platform_audit_logs` = **aucune** action module dans la fenêtre ; `evidence.actor_key = module:logistics_tracking:company:1` | Très élevée (deux journaux concordants) | Conservées en l'état, `open` | Rectification **append-only** (voir ADR-972.3), jamais une réécriture de `actor_id` |
| R5 | 23 factures `open` échues (2026-03-05 → 2026-12-07) | Jamais traitées : le scheduler DEV n'a jamais tourné | ADR-969.5 ; ADR-972.1 (scheduler `never_started`) | Certaine | Aucune action — **ne pas** activer le scheduler sur la base DEV métier | Recette uniquement sur base isolée (horloge contrôlée, mailer de test, Stripe TEST) |

## Règle pour l'avenir

- Toute donnée de démonstration nouvelle vient d'un **seeder dans un fichier isolé** (un fichier par jeu), avec des fichiers physiques **propres à la société** (chemin portant l'identifiant de la société) et enregistrés dans `stored_files`.
- Aucun test ni script ponctuel n'écrit dans la base DEV métier : les recettes utilisent une base isolée (`leezr_recette_*`, `leezr_test_*`).
