# Audit UI/UX global Leezr — synthèse, architecture cible, plans de refonte (ADR-962, 2026-12-09)

> Demande du propriétaire (confirmée le 2026-12-09) : reprendre **toutes** les pages de Leezr pour une interface réellement ergonomique.
> Audit **en lecture seule du code** (aucune recette navigateur à ce stade). Rien n'est implémenté avant le choix de la direction.
> Règle produit (ChatGPT, alignée ADR-561 / PP1-PP6) : **Leezr est un outil de gestion, pas un portail de conformité** — la complexité
> juridique (sources, versions, validations) appartient à Platform et aux moteurs ; la Company choisit son activité, reçoit des réglages
> pertinents, personnalise ce qui est permis et travaille.

## 1. Inventaire (Livrable 1)

| Espace | Pages routées | Sous-composants | Fichier |
|---|---|---|---|
| Platform | 37 (P-001→P-037) | 137 (dont 17 orphelins, 2 659 l. mortes) | [01-platform-inventory.md](01-platform-inventory.md) |
| Company (gestion) | 66 (C-001→C-066) | 141 (+7 `_My*` servant le salarié, 1 orphelin) | [02-company-inventory.md](02-company-inventory.md) |
| Salarié + public | 25 (E-001→E-007, X-001→X-020) | 17 (+7 `_My*` en annexe, 1 orphelin) | [03-employee-public-inventory.md](03-employee-public-inventory.md) |
| **Total** | **130 identifiants = 128 pages = 126 fichiers** (X-009/X-010 renvois ; `/home` et `/dashboard` vus gérant + salarié) | **≈ 295** | contrôle d'exhaustivité en fin de chaque fichier ; devenir de chaque identifiant : [04-devenir.md](04-devenir.md) |

Conformité BMAD-UI-001 (layouts) : respectée partout.

## 2. Diagnostic transversal (ce qui revient dans les trois espaces)

1. **Pas de point d'entrée unique** — 4 parcours de démarrage concurrents (Company), 7 boîtes « à décider », 3 endroits de pointage (salarié), 4 entrées « presets » (Platform).
2. **Réglages éparpillés et mêlés au travail quotidien** — exigences d'une personne réglées à 4 endroits, contrats à 5, signature à 4 ; types / modèles / rôles au milieu des écrans de travail (Absences, Documents, Planning, Personnes).
3. **Vocabulaire interne exposé** — Company : « marché », « profil sectoriel », « Core / Extension », « nouveau moteur / bascule », « Articulation : ordre public / supplétif », statuts de revue, `market_key`, numéros d'ADR ; Platform : anglais (Presets, Feature Flags, Templates, Logs, Slug…), clé i18n brute ; salarié : « Démarrer le transit », bulletins « Brouillon ».
4. **Doublons d'écrans** — 3 fiches personne livrées, Rôles à 3 adresses, « Aujourd'hui » ×2 dans le même groupe, achat d'une fonctionnalité à 2 endroits, 4 vues d'audit et 3 « Notifications » côté Platform, facturation refaite dans la fiche entreprise.
5. **Monolithes** — Planning 3 685 l. (≈ 11 100 composite), Absences 1 963, Fonctionnalités 1 805, Temps 1 588, fiche personne ≈ 10 200 l. / 27 fichiers ; Platform : fiche module 1 683 (éditeurs JSON bruts), fiche entreprise 1 407, fiche métier 6 495 composite.
6. **Profondeur de navigation** — jusqu'à 4 niveaux d'onglets (Paramètres Platform) ; référentiel légal pays à 4 niveaux.
7. **Mobile** — aucun tableau Platform en mode mobile ; 15 tableaux Company sans adaptation ; salarié (utilisateur au téléphone) : longs défilements, actions irréversibles sans confirmation.
8. **Dette de structure** — 13 souches de redirection, 2 UI legacy, 11 `routeNames` périmés, ~50 libellés de menu morts, pages DEV dans l'arbre Company, 3 composants d'état vide, convention « VDataTableServer + TablePagination » non appliquée (0/25).
9. **Promesses non tenues** — landing (CRM, 6 secteurs) ; modules logistiques vendables sans écran (contraire ADR-566).

### Bloquants « socle commercialisable » (à corriger quelle que soit la direction)
- **B1** Inscription sans acceptation CGU / politique de confidentialité (X-019) ; « Confidentialité » inerte sur la landing.
- **B2** Signature publique : une erreur (OTP faux) efface le document et les boutons (X-020).
- **B3** Landing et catalogue qui vendent ce qui n'existe pas (X-001, modules logistiques sans écran).
- **B4** Désinscription d'audience au simple chargement du lien (X-013) ; lien de parrainage invalide au rechargement (X-018).
- **B5** « Marquer comme livrée » sans confirmation ni annulation (E-002/E-003).
- **B6** Hub Réglages Company sans garde de permission.

## 3. Architecture UX cible (Livrable 2) — **première version, corrigée** : Platform sans entrée « Réglementaire » (ADR-919), salarié = « Mon espace » ADR-947, menu Company dynamique → voir [04-devenir.md](04-devenir.md) §3 et [05-recette-hybride.md](05-recette-hybride.md)

Principes : un menu par **domaine de travail** (pas par module technique) ; **travail quotidien** séparé de la **configuration** ; une **file unique « À traiter »** ; le réglementaire **intégré discrètement** (alertes et valeurs proposées dans l'outil, sources et versions côté Platform) ; profondeur max **2 niveaux** (menu → onglets) ; vocabulaire métier uniquement ; presets Vuexy existants seulement.

### Company — gestionnaire
| Menu | Contenu (pages existantes regroupées) |
|---|---|
| **Accueil** | indicateurs + **« À traiter »** unique (fusion des 7 boîtes : décisions, demandes, documents à vérifier, feuilles à valider, paie) + **mise en service unique** (fusion des 4 parcours, ordre imposé) |
| **Équipe** | Personnes (une seule fiche), Embauches & départs, Organisation (sites, services, postes) |
| **Planning & temps** | Planning, Pointages & feuilles, Absences (demandes, calendrier) — un seul « Aujourd'hui » |
| **Activité** (selon métier) | Expéditions / livraisons, et futurs modules du socle (contacts, facturation…) |
| **Documents** | coffre, à vérifier, signatures |
| **Paie** | préparation, déclarations (sans vocabulaire de moteur ; avertissement réduit à une ligne) |
| **Réglages** (configuration seulement) | Entreprise · Équipe & droits (rôles, une adresse) · Règles RH (types d'absence, exigences documentaires — un seul endroit —, modèles de contrat, convention) · Fonctionnalités & abonnement (un seul endroit d'achat) · Intégrations · Automatisations |

### Salarié (téléphone d'abord)
**Aujourd'hui** (pointage unique + ma journée + mes tâches) · **Mes livraisons** (adresse cliquable, confirmation + annulation) · **Mes demandes** (absences, documents) · **Mes documents** · **Mon profil** (compte fusionné). « Mon espace » vide disparaît.

### Platform
**Cockpit** · **Clients** (entreprises, support) · **Offre** (métiers, modules, plans — un seul point « presets ») · **Réglementaire** (marchés, référentiel légal daté, conventions, exceptions de l'application automatique ADR-960 — remonté au 1er niveau) · **Facturation** (un hub, configuration incluse ; la fiche entreprise lie vers la fiche facture interne) · **Communication** (messagerie, documentation, notifications — un écran) · **Système** (audit unique, IA, journaux, paramètres ≤ 2 niveaux).

### Public / compte
Landing alignée sur ce qui existe ; inscription **3 étapes** (entreprise → activité proposée → compte + CGU), rien de redemandé ; signature robuste aux erreurs ; erreurs réseau toujours affichées.

## 4. Deux plans de refonte (Livrable 3)

| | **A — Conservatrice : réorganiser l'existant** | **B — Ambitieuse : simplifier la composition** |
|---|---|---|
| Idée | Menus par domaine, fusion des points d'entrée, déplacement de la configuration vers Réglages, vocabulaire, suppression des doublons et souches ; écrans gardés tels quels | A + découpage des monolithes en écrans courts (planning, absences, fiche personne, fiche métier, fiche module, facturation), file « À traiter » unique alimentée par les DecisionProviders, mise en service unique pilotée, mobile-first salarié, tableaux en `VDataTableServer + TablePagination` |
| Bénéfices | Gain immédiat de lisibilité, risque faible, livrable par petits lots, sans toucher aux moteurs | Interface réellement simple et cohérente, maintenance réduite (−30 à −40 % de lignes UI visées sur les monolithes), mobile utilisable, base saine pour le 2e vertical (ADR-564) |
| Risques | Les monolithes restent (lenteur, régressions), la complexité est déplacée plutôt que réduite | Volume élevé, régressions possibles sur les écrans critiques (planning, paie), recette navigateur lourde |
| Navigation | Nouveau menu Company (7 entrées), salarié (5), Platform (7) ; redirections conservées | Idem + routes fusionnées (fiche personne unique, rôles une adresse), anciennes adresses redirigées |
| Coût relatif | **1** (≈ 6 lots) | **≈ 3** (≈ 14 lots) |

### Lots — plan A
- **A0** Bloquants B1-B6 (commun aux deux plans).
- **A1** Menus Company / salarié / Platform par domaine ; `routeNames` et libellés morts nettoyés ; souches et UI legacy retirées.
- **A2** Point d'entrée unique : « À traiter » fusionné sur l'accueil ; mise en service unique (l'assistant RH relié, les autres parcours y renvoient).
- **A3** Réglages Company regroupés (configuration sortie des écrans de travail : types d'absence, modèles, rôles, exigences) ; un seul achat de fonctionnalité.
- **A4** Vocabulaire : chasse au jargon (Company, salarié, Platform), clés brutes, ADR visibles, anglais.
- **A5** Platform : Réglementaire au 1er niveau, Facturation unifiée, Communication unifiée, audit unique, onglets ≤ 2 niveaux ; orphelins supprimés.

### Lots — plan B (en plus de A)
- **B1** Salarié mobile-first (Aujourd'hui unique, livraisons au pouce).
- **B2** Fiche personne unique découpée. **B3** Planning découpé. **B4** Absences / Temps découpés.
- **B5** File « À traiter » unique (DecisionProviders, une API, un écran). **B6** Mise en service pilotée.
- **B7** Tableaux en `VDataTableServer + TablePagination`, états vides unifiés (un composant).
- **B8** Platform : fiche métier, fiche module (éditeurs JSON → formulaires), fiche entreprise découpées.

### Recommandation
**Plan A complet, puis B par écrans critiques** (B1 salarié et B5 « À traiter » d'abord), car ils portent le plus de valeur au moindre risque — décision au propriétaire après relecture de ChatGPT. Chaque lot : recette navigateur Platform / Company / salarié (desktop + mobile), captures, ADR.
