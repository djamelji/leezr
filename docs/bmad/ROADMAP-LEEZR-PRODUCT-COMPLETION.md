# ROADMAP — LEEZR PRODUCT COMPLETION (document canonique)

- **Statut** : roadmap commune ChatGPT + CC1 + équipe LEEZR Intelligence. Ce document est la seule référence de pilotage
  à ce niveau. Il ne remplace pas les identifiants existants (M-F, ADR, BMAD, OD, B1–B6, CM-xx, J-xx, U-xx) : il les
  regroupe.
- **Date** : 2026-12-16.
- **Sources** :
  - arbitrage ChatGPT « ARBITRAGE — PRODUCT COMPLETION » du 2026-12-16 ;
  - rapport d'équipe `docs/bmad/PRODUCT-COMPLETION-CC1-2026-12-16.md` ;
  - matrice M-E `docs/bmad/M-E-audit/10-feature-maturity.md` ;
  - dossier PROD `docs/bmad/prod/PROD-DOSSIER-consolide.md` ;
  - timeline M-F `docs/bmad/M-F/`.
- **Règles** :
  - aucune durée et aucun pourcentage d'avancement global ;
  - un lot n'est autorisé que par un GO explicite de ChatGPT, ou du propriétaire pour ce qui relève de lui ;
  - ce document n'autorise rien.

## 1. Arbitrages retenus (ChatGPT, 2026-12-16)

| # | Sujet | Décision |
|---|---|---|
| 1 | Conformité 1.0 | Chantier prioritaire, bloquant pour la commercialisation, mené **en parallèle** de la conception graphique. |
| 2 | Écrans signature | 3 pour valider l'identité (inscription, catalogue des modules, Accueil Company). Puis 3 pour l'adaptation métier (fiche collaborateur, planning, Accueil Employee). |
| 3 | Corrections fonctionnelles | Indépendantes des validations esthétiques. |
| 4 | Modules dans la navigation | Entrée principale Company, **validée par le propriétaire**. L'ADR remplaçant ADR-914 A est à rédiger. |
| 5 | IA | Ollama prioritaire. Aucune donnée sensible envoyée à un fournisseur externe sans qualification et autorisation. |
| 6 | Surveillance des collaborateurs | Cadrage juridique et AIPD avant toute fonctionnalité nominative. |
| 7 | Règles juridiques non relues | Jamais présentées comme validées. Relecteurs compétents à désigner par marché et par domaine. |
| 8 | Design Guardian | Activé après qualification (ES-1 §10). |
| 9 | Emplacements commerciaux | Registre transverse sans limite architecturale. Pression commerciale limitée opérationnellement (catalogue, contexte, accueil, limites atteintes). |
| 10 | Mobile | PWA d'abord. L'ambition native est conservée. |
| 11 | P500 | Gelé comme chantier dédié. Ses principes s'imposent à tout nouveau développement. |
| 12 | Automatisations | Pas de validation humaine imposée aux automatisations déterministes déjà autorisées et encadrées. L'IA n'a aucun droit d'exécution implicite. |
| 13 | Registre de valeur | Retenu. Il repose uniquement sur des événements vérifiables, jamais sur une estimation. |

## 2. Lots

### LEEZR 1.0 — Commercialisable

Objectif : une entreprise s'inscrit, achète, configure et utilise Leezr sans intervention quotidienne de notre équipe.
Rappel : publier en PROD n'autorise pas encore à vendre.

| Lot | Contenu (références existantes) | Critères de réception | Décisions propriétaire |
|---|---|---|---|
| **R0** Publication et stabilisation | RELEASE-FIX-01 (logo typographique, upload retiré), B1 Stripe test DEV, B2 requête de fuite PROD en lecture seule, B5 audit shipments + migration 000050, B6 répétition sur copie de sauvegarde PROD, B4 fenêtre et GO, recette post-déploiement (`docs/bmad/prod/RUNBOOK-PROD-RELEASE.md`) | CI verte sur le candidat ; recette navigateur sur clone ; runbook déroulé ; smoke PROD | B1, B2, B5, B6, B4, couleurs d'état accessibles |
| **R1** Confiance et conformité | rétention et purge par catégorie (`config/company_lifecycle.php` « to be decided ») ; acceptation horodatée et versionnée des CGU, de la confidentialité et du DPA à l'inscription ; liste des sous-traitants ; export de l'audit Company ; J-02 (rectification) ; restauration chronométrée (RPO/RTO) ; registre des traitements ; procédure de violation sous 72 h ; choix du pilote IA ; relecteurs juridiques | purge d'une société résiliée démontrée ; acceptation tracée ; restauration chronométrée ; aucune règle non relue présentée comme validée | durées de rétention sourcées, textes CGU/DPA, relecteurs, pilote IA |
| **R2** Identité graphique 2027 | MF-DS ; 3 écrans signature (inscription, catalogue, Accueil Company) puis 3 (fiche collaborateur, planning, Accueil Employee) ; mot-symbole dessiné ; chrome engagé ; ADR « Modules en entrée principale » ; suppression de « Réglages › Fonctionnalités » ; pied de page Vuexy retiré ; chaînes anglaises dans les écrans français (dont la description du métier logistique, donnée en base) | méthode et critères mesurables de `PRODUCT-COMPLETION-CC1` §E ; ES-1 §10 contrôle 11 ; iPhone réel du propriétaire | validation visuelle des écrans signature |
| **R3** Expérience commerciale | catalogue vendeur (fusion MF-6 catalogue + Growth 1.0) ; CM-02, CM-07 ; OD-01/OD-02 ; upsell à la limite atteinte ; add-ons de capacité (stockage, sièges) par `CompanyEntitlements` ; demande commerciale en ligne (ticket Support) ; ADR Offer/Placement (CommercialOffer, OfferEvent, PlacementRegistry) | facture = affichage ; aucune fonction non qualifiée achetable ; aucun dark pattern ; prix issus de PricingEngine / ModuleQuoteCalculator uniquement | OD-01, OD-02, prix des capacités |
| **R4** Expérience métier complète | MF-6 (généralisation par archétype), MF-7 (paramètres, assistants), MF-8 (surfaces restantes) ; doublons de réglages R-026 ; U-29 (métier créé vide) | un seul chemin par réglage ; critères graphiques sur chaque domaine refait | — |
| **R5** Qualification commerciale finale | parcours réels de bout en bout en PROD ; temps réel qualifié (Reverb, broadcasting) ; supervision ; sécurité ; assistance | inscription → paiement → usage → facture → résiliation → purge, en PROD réelle | autorisation de vendre |

### LEEZR 2.0 — Intelligent et autonome

| Lot | Contenu | Prérequis | Réception |
|---|---|---|---|
| **R6** Intelligence transverse | ADR « Pipeline de proposition » unifiant AutomationRule, WorkflowRule, StandingOrder et AiDraft ; d'abord des signaux en lecture seule, puis des propositions validées ; workflows Company réintroduits ; Ollama qualifié ; registre de valeur | R1 (garde-fous, IA), règles relues | chaque action proposée est motivée, validée et auditée ; aucun appel IA sans `company_id` ; invariants Tenant (AiCallRequiresCompanyId, AutonomousActionAudited) |
| **R7** Growth Engine | campagnes et recommandations sur CommercialOffer ; fidélisation ; analytics de conversion | R3, R6 | aucune agrégation inter-sociétés (NoCrossTenantAggregationInGrowth) |
| **R8** Leezr Connect | cadre connecteur (manifeste, coffre OAuth, une seule tâche de synchronisation, modèle canonique Flotte avec rétention et finalité géoloc) ; Mobilic, puis un télématicien, Samsara, DKV / TotalEnergies, AMZL / Mentor (qualification technique et juridique de chacun) | OAuth2 (R11 partiel), quotas par société, cadre de consentement géoloc | un connecteur réel synchronisé et rapproché ; OutboundCallsUseUrlGuard |
| **R9** Expérience mobile | PWA, service worker, web push, terrain, puis applications natives selon les besoins | R2 (Accueil Employee) | iPhone réel ; données hors ligne chiffrées et effaçables |
| **R10** Performance et échelle | P500 (p95 ≤ 500 ms), quotas, résilience, charge | dégel par décision | p95 mesuré sur les parcours courants |

Prérequis structurant de 2.0 : sortir `app/Core/Workforce` (148 entrées) de Core, conformément à ADR-562.

### LEEZR 3.0 — Écosystème

| Lot | Contenu |
|---|---|
| **R11** Developer Center | OAuth2, SDK généré depuis OpenAPI, bac à sable, applications privées Company (manifeste réutilisant ApiScopes) |
| **R12** Marketplace | applications publiques, certification, modèle économique partenaires, isolation des tiers |
| **R13** Expansion | marque blanche, domaines personnalisés (DNS, cookies, TLS), nouveaux métiers et marchés |

## 3. Graphe de dépendances

```mermaid
graph LR
  R0[R0 Publication] --> R5[R5 Qualification commerciale]
  R1[R1 Conformité] --> R5
  R2[R2 Identité 2027] --> R3[R3 Expérience commerciale]
  R2 --> R4[R4 Expérience métier]
  R3 --> R5
  R4 --> R5
  R1 --> R6[R6 Intelligence]
  R3 --> R7[R7 Growth]
  R6 --> R7
  R1 --> R8[R8 Connect]
  R11a[OAuth2 / coffre] --> R8
  R2 --> R9[R9 Mobile]
  R1 --> R9
  R5 --> R10[R10 P500 / échelle]
  R8 --> R11[R11 Developer Center]
  R11 --> R12[R12 Marketplace]
  R12 --> R13[R13 Expansion]
```

**Parallélisable :**
- R0 et R1, ainsi que la partie technique de R2, sans attendre le juridique ;
- les corrections fonctionnelles de R3 et R4 (CM-02, J-02, R-026) ne dépendent pas de la validation esthétique.

**Séquentiel :**
- l'identité doit être validée sur les 3 premiers écrans avant toute généralisation (R4) ;
- l'ADR Offer/Placement passe avant R3 ;
- l'ADR « Pipeline de proposition » passe avant R6.

## 4. Décisions réservées au propriétaire

Le propriétaire tranche : push main et PROD (B4) ; Stripe (B1) ; requêtes PROD (B2) ; migration 000050 (B5) ; copie de sauvegarde (B6) ; couleurs d'état accessibles ; OD-01/OD-02 ; durées de rétention et textes CGU/DPA (avec juriste) ; relecteurs juridiques ; pilote IA externe ; surveillance nominative ; validation visuelle des écrans signature ; autorisation de vendre ; dégel de P500.
