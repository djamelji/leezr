# 9 — Fonctionnalités : statut réel et prérequis

> **Révision v2 (2026-11-27)** : ce document est complété ou remplacé par `v2/` (arbitrage ADR-914). En cas de différence, la v2 fait foi.

## Légende
- **Complète** : le parcours a été vérifié de bout en bout dans le navigateur (recette ou E2E), avec un résultat
  métier contrôlé.
- **Partielle** : elle fonctionne, mais une partie du parcours manque ou n'est pas opposable.
- **Bloquée** : elle dépend d'un prérequis absent (infrastructure, décision juridique, fournisseur).
- **Hors périmètre de commercialisation** : coquille ou fonction non vendable en l'état.
- **Non testée** : aucune preuve rejouée dans ce cycle.

Les preuves citées sont rejouables :
- les specs `tests/e2e/*` sur le clone `leezr_audit_fa1` (résultats : `04-parcours-actuels.md`) ;
- les recettes `docs/bmad/leezr-workforce-6/audit-global/refonte/*`, `../leezr-ux-simplification/*`.

## 9.1 Company — socle
| Fonction | Statut | Preuve / limite |
|---|---|---|
| Inscription et création de l'entreprise (public, activité Logistique) | Complète | E2E `audit842-m10` (entonnoir), ADR-809 |
| Création d'entreprise par Platform (assistant, mise en service) | Complète | ADR-834 ; `platform-crud` |
| Membres, invitations, rôles, permissions effectives | Complète | `adr786-rbac-recette`, matrice ADR-912 (12 profils) |
| Isolation entre sociétés | Complète | `security-cross-tenant`, `workforce-two-company-isolation`, ADR-771 |
| Catalogue de modules et dépendances | Complète, avec un défaut d'UX | `company-module-toggle`, `module-dependency` ; compteurs incohérents (UX-19, corrigé dans la branche WIP, non repris) |
| Abonnement et factures Company (consultation) | Partielle | paiement en ligne bloqué tant que Stripe n'a pas de clés (sandbox absente, ADR-737) ; `company-billing-pay` |
| Documents (coffre, demandes, échéances, campagnes) | Complète | DMS M0 à M5, `ux3-documents` |
| Import de bulletins | Complète, sans OCR des scans | DMS M5.2 ; les scans réels restent à traiter |
| Signature électronique | **Bloquée en production** | fournisseur en mode développement seulement, aucune signature qualifiée eIDAS sans fournisseur certifié (ADR-765) |
| Automatisations (workflows) | Non testée en usage réel | 0 règle configurée ; écrans présents |
| Intégrations (comptes de service, webhooks) | Non testée en usage réel | 0 connexion |
| Journal d'audit Company | Complète | ADR-771 |

## 9.2 Company — Workforce
| Fonction | Statut | Preuve / limite |
|---|---|---|
| Fiche collaborateur (avec ou sans compte), champs, fonctions datées | Complète | L5, Lot 2, `workforce-employee-file` |
| Embauche (assistant, dossier d'intégration recrue) | Partielle | `audit842-files859`, `adr796` ; dépôt de pièces **bloqué sans antivirus** (quarantaine fail-closed, ClamAV absent) |
| Contrats, avenants, génération PDF | Complète | `workforce-contract`, `workforce-lot4-contracts` ; la signature dépend du fournisseur |
| Planning (création, modèles, semaine type, publication, couverture) | Complète | M6, `workforce-m3-week-templates`, `lot1-drawers-publish` |
| Conformité du planning (règles FR) | **Bloquée (juridique)** | 37 règles « à revoir », 0 validée : rien n'est opposable (GA-15) |
| Remplacement | Complète | `workforce-lot3-complement` ; titulaire exclu (ADR-912) |
| Pointage (web, file, géolocalisation proportionnée) | Complète | `workforce-clock-workflow` |
| Détection de présence (retards, absences présumées) | **Bloquée en exploitation** | la commande est correcte et isolée, mais il **n'y a pas de planificateur** actif hors du poste local (l'écran le signale) |
| Absences : demande, décision, déclaration, dossiers, justificatifs | Partielle | la chaîne marche (GA-09 à 12 corrigés) ; justificatifs **bloqués sans ClamAV** ; échéances **bloquées sans planificateur** |
| Congés : acquisition, soldes, clôture | **Bloquée (décision)** | choix des règles de congés applicables non tranché ; décompte calendaire / ouvrable (D-?) ; clôture `--apply` interdite sur leezr |
| Feuilles de temps, approbation (unitaire et groupée) | Complète | `workforce-timesheet-workflow`, `eb3`, recette ADR-912 (20 validées en 2 clics) |
| Pré-paie (population, heures à décider, export, export partiel) | Partielle | `workforce-payroll-workflow`, R1.1 ; **montants indicatifs** ; aucun barème de cotisations validé |
| Exports de paie spécialisés (logiciels de paie) | **Absente** | seul l'export générique et le CSV existent |
| DSN | **Bloquée** | tables et écran présents ; non opérationnelle (pas de dépôt, pas de norme validée) |
| Mode forfait jours | Partielle | éligibilité « non vérifiable » sans règle de marché validée |
| Prestations à l'acte (indépendants) | Non testée en usage réel | tests `WfLot1Acts` verts ; 0 type configuré dans le clone |
| Statut indépendant | Complète | GA-19 : « statut à confirmer » bloque la paie salariale |
| Parrainage | Complète, usage marginal | ADR-819 |
| Départ (fin de collaboration, export, documents) | Complète | `adr772-document-cycles`, `workforce-eb4-lifecycle` |
| Notifications d'absence et de décision | Complète | GA-06 corrigé |

## 9.3 Activité Logistique
| Fonction | Statut | Preuve / limite |
|---|---|---|
| Expéditions, affectation, livraison chauffeur | Complète | ADR-809 (inscription à livraison) |
| Flotte, suivi temps réel, analytique | **Hors périmètre** | modules « preview » sans permission ni écran ; ADR-566 interdit de vendre une coquille |
| Second vertical (`beta-services`) | Partielle | activité déclarée ; la composition sans code (ADR-564) n'est pas prouvée par un parcours |

## 9.4 Platform
| Fonction | Statut | Preuve / limite |
|---|---|---|
| Tableau de bord, MRR, facturation, rapprochement | Complète pour super-admin | M4, `platform-billing-*` |
| Opérateurs à permissions limitées | Partielle | menus filtrés et refus serveur (ADR-912) ; **pas de tableau de bord** hors `view_dashboard` ; `manage_companies` trop large |
| Marchés, règles, relecture juridique | Partielle | outillage présent ; 0 règle relue (décision externe) |
| Activités (JobDomains), préréglages | Complète | ADR-797 à 799 |
| Messagerie (Email Hub) | Complète | `platform-email-*` |
| Santé, alertes, automatisations Platform | Partielle | aucune vue de santé des **tâches planifiées Workforce** hors détection |
| Facturation V2 | **Bloquée en production** | drapeaux OFF, Stripe sandbox absente, NO-GO PROD (ADR-632, ADR-737) |

## 9.5 Exploitation et sécurité (prérequis transverses)
| Prérequis | État | Référence |
|---|---|---|
| Antivirus (ClamAV) sur les serveurs | absent | D-8, GA-11 |
| Planificateur (scheduler) et workers par environnement | absent en production ; workers non séparés par environnement | prod-deploy 2026-11-08 |
| Rotation du secret SSH exposé | préparée, non exécutée | ADR-901 |
| Barrière de déploiement (preflight, aucun mot de passe public) | livrée localement, non déployée | ADR-900 |
| Synchronisations et migrations locales (leezr.test) | en attente | ADR-866 à 910 non migrés sur leezr.test |
| Migrations et synchronisation DEV / PROD des lots récents | non faites | rien n'est poussé |
