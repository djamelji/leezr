# 13 — Critères de commercialisation (vérifiables)

> **Révision v2 (2026-11-27)** : ce document est complété ou remplacé par `v2/` (arbitrage ADR-914). En cas de différence, la v2 fait foi.

Leezr est « prêt » quand **tous** les critères sont verts, ou quand chaque écart est accepté par écrit, avec la limite
annoncée au client.

| # | Critère | Mesure | État au 2026-11-27 |
|---|---|---|---|
| C1 | Sécurité des accès d'exploitation | ancien secret SSH refusé ; preflight vert ; aucun mot de passe public | ✗ (ADR-901 non exécuté) |
| C2 | Code déployé, migrations et synchronisations appliquées sur DEV puis PROD | journal de déploiement ; `system:sync` sans conflit | ✗ (rien n'est poussé depuis 4.2) |
| C3 | Cloisonnement | 0 fuite sur les 12 profils (menus, compteurs, recherches, notifications, URL, API) et entre 2 sociétés | ✔ partiel : matrice ADR-912 et E2E d'isolation ; à refaire après la phase A |
| C4 | Navigation finale | crawl : 0 nouvelle réponse 403, 1 niveau, ≤ 7 entrées pour le propriétaire, 0 terme interne | ✗ (phase A) |
| C5 | Parcours Company 1 à 19 | chacun vérifié de bout en bout dans le navigateur, avec le résultat métier contrôlé | partiel (§ 4) |
| C6 | Parcours Employee | 4 profils sur téléphone, sans page de gestion | ✗ (phase C) |
| C7 | Platform par permissions | chaque profil a un tableau de bord et 0 action hors droit | ✗ (phase D) |
| C8 | Exécution réelle des automatismes | planificateur actif, et chaque tâche exécutée depuis moins de 24 h, visible | ✗ |
| C9 | Antivirus | une pièce saine est acceptée et une pièce EICAR mise en quarantaine, sur DEV | ✗ |
| C10 | Paiement | Stripe sandbox, puis production : un abonnement payé de bout en bout | ✗ |
| C11 | Signature | un contrat signé chez un fournisseur réel (niveau annoncé, exact) | ✗ |
| C12 | Conformité | règles FR relues ; congés tranchés (DP-3) ; limites (montants indicatifs, DSN) écrites dans l'offre | ✗ |
| C13 | Qualité | PHPUnit, JS et E2E complets verts sur un clone neuf ; build propre ; axe sans violation critique | partiel : PHPUnit 5 234 verts ; E2E complet non terminé |
| C14 | Qualité visuelle | captures 4 modes de chaque écran clé conformes à la référence `3c6f217a` | ✔ pour la référence ; à refaire à chaque phase |
| C15 | Performance | Accueil et Planning < 1 s au 95ᵉ centile à 100 personnes ; pré-paie à 500 lignes | partiel (Planning mesuré en M6.E) |
| C16 | Restauration | sauvegarde de production restaurée à blanc et vérifiée | ✗ |
