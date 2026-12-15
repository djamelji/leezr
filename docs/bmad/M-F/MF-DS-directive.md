# M-F — Directive ChatGPT après MF-3B (2026-12-15)

MF-3B : **acceptation technique avec réserves produit.** CI, déploiement DEV et preuves fonctionnelles sont acceptés.
Les 8 interfaces livrées sont une première transformation. Traduire des libellés, retirer des colonnes ou retoucher des cartes ne constitue pas une refonte.

## Arbitrage A — Finance Platform
Le report des 15 onglets financiers à MF-8 est refusé. Le domaine financier doit être terminé de façon cohérente.
- Examiner pour chaque onglet son utilité réelle, ses doublons, ses capacités backend et ses parcours.
- Fusionner, reconstruire ou conserver selon cette valeur.
- Ne pas refaire quinze pages si une meilleure architecture en réduit le nombre.

## Arbitrage B — Design system Leezr : GO prioritaire, avant MF-4
Objectif : une identité premium et moderne.
- **Inspiration :** Linear, Stripe, Vercel, Shopify, Rippling, sans les copier.
- **Socle technique :** Vuexy Full, Vue 3 et Vuetify restent la base ; leurs dispositions et composants peuvent être profondément modernisés.
- **Gabarits canoniques à construire :**
  - application shell ; navigation ; page d'accueil ; dashboard ;
  - liste et tableau ; fiche détaillée ; formulaire ; assistant ; paramètres ;
  - tiroir contextuel ; états vides ; chargement ; messages et notifications.
- **À définir :** hiérarchie visuelle, typographie, espacements, couleurs, densité d'information, interactions.
- **À préserver :** accessibilité, responsive, mode sombre, réduction des animations.
- **Interdits :**
  - pas de framework concurrent de Vuetify ;
  - pas de simple laboratoire de composants.
- **Application immédiate :** sur des pages réelles du périmètre financier, qui servent de référence aux lots MF-4 à MF-8.

## Arbitrage C — Intégrité financière
GO pour une investigation ciblée des factures `status = paid` avec `amount_due > 0`.
- **Origine à déterminer :**
  - données historiques incohérentes ;
  - problème de migration ;
  - défaut de calcul ;
  - chemin applicatif encore capable de produire cet état.
- **Périmètre d'examen :** paiements, allocations, avoirs, remboursements, écritures du ledger.
- **Interdits :**
  - aucune facture modifiée ;
  - ne pas masquer l'incohérence par un changement d'affichage.
- **Si un défaut actif est démontré :** fournir les preuves et proposer un correctif isolé.

## Ordre d'exécution
1. Fondations graphiques Leezr.
2. Application concrète aux interfaces financières.
3. Consolidation MF-3B.
4. MF-4 — universalité et reconstruction des JobDomains.

L'investigation C peut avancer en parallèle, sans mutation de données.

## Cadre de travail
- Partir du registre des 243 surfaces ; pas de nouvel audit exhaustif, pas de chantier documentaire prolongé.
- Modern Web Guidance officiel obligatoire.
- Chaque livraison : captures avant/après significatives et URL DEV exactes.
- Chaque livraison doit montrer une vraie différence de disposition, d'identité, d'ergonomie et d'exploitation du backend.

## Interdits permanents
- Aucun tarif inventé.
- Aucun abonnement historique modifié.
- Aucune suppression destructive.
- Aucune intervention PROD.
