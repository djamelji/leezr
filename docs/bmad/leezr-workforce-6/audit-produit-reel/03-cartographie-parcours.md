# 03 — Cartographie des parcours Platform / Company / Employee

> Routes réelles relevées dans le menu et les pages (clone `leezr_audit_produit`).

## Company (propriétaire / RH / manager)
| Parcours | Écrans (routes) | Clics observés | État |
|---|---|---|---|
| Ajouter une personne (rapide) | `/company/people` → Ajouter → Ajout rapide → fiche `/company/people/employee-{id}` | 5 | ✓ |
| Contrat | fiche › Documents & contrats (liste d'intégration « Contrat de travail : Faire ») | — | ✓ (recette lot 4) |
| Politique de pointage | fiche › Temps & absences (« Pointage horaire — réglage par défaut » + « Modifier ») ; `/company/workforce/settings` | 1 | ✓ |
| Planifier | `/company/workforce/planning` → Nouveau créneau | 4 | ✓ (proposition d'un salarié sans contrat → refus serveur, G19) |
| Suivre la journée | `/company/workforce/cockpit` (Vue RH) · `/company/workforce/time` | — | **incohérences** G01, G02, G13 |
| Traiter un retard / absence | Vue RH → clic → fiche (aucune action) ; planning → menu (pas de remplacement) | 3 + | **impasse** G03, G11, G12 |
| Corriger un oubli | `/company/workforce/requests` (« Pointage à corriger » après 12 h) → correction guidée | 2 | ✓ partiel (G15) |
| Valider un congé | `/company/workforce/requests` | 1 | ✓ |
| Feuilles de temps | `/company/workforce/time` › Feuilles → détail `/time/{id}` | — | validation sans garde (G04) |
| Exporter le mois | `/company/workforce/time` → Exporter → Aperçu | 3 | ✓ |
| Reporting | `/company/workforce/communications` › Reporting | 2 | partiel (G26) |
| Paie | `/company/workforce/payroll` | — | préparation ✓ (non réglementaire) |

## Employee (téléphone)
| Parcours | Écran | État |
|---|---|---|
| Accueil, planning du jour, pointage, pauses, périodes | `/home`, `/company/workforce/me` | ✓ ; **aucune information de retard** (G27) |
| Congé et solde utilisable | `/company/workforce/me` | ✓ ; maladie impossible sans solde (G05) |
| Signaler un oubli / justifier / déclarer une absence | — | **absent** (G14) |
| Documents, signatures, bulletins | `/company/my-space/*` | ✓ |
| Frais | `/company/workforce/me` | ✓ (justificatif selon antivirus) |
| Notifications | cloche | décisions ✓ ; incidents ✗ |

## Platform
| Parcours | Écran | État (recette lot 6, comptes limités sur clone) |
|---|---|---|
| Règles Market (proposer / valider à quatre yeux) | `/platform/markets/{key}` › Règles | ✓ |
| Référentiels Workforce, Markets non validés | `/platform/workforce/referentials` | ✓ (GB signalé) |
| Intégrations, quotas | `/platform/operations/integrations` | ✓ |
| Notifications (installation des sujets) | `/platform/settings/notifications` | ✓ |
| Répercussion Platform → Company | règle Market datée | **non vérifié** dans cet audit (effet futur, date d'effet > aujourd'hui) |
