# MF-4 — Studio métier (JobDomains) — livraison DEV

Directive : `MF-4-directive.md`. Captures : `captures/mf4/`.

## Platform

- **Index des métiers** (`/platform/catalog/jobdomains`) : une carte par métier — secteur, description, actif,
  proposé à l'inscription, entreprises, progression du studio (calculée par le serveur, la même que la fiche).
  « Créer un métier » : nom → code déduit, secteur, description ; le métier démarre avec le socle universel et
  s'ouvre sur sa vue d'ensemble.
- **Studio** (`/platform/jobdomains/{id}/{section}`) : le rail de sections Leezr remplace les 5 onglets.
  - Vue d'ensemble : étapes prêtes / entreprises / modules au démarrage / points à examiner ; « Mise en route du
    métier » (7 étapes calculées, chacune ouvre la section où la terminer) ; ce que reçoit une nouvelle entreprise
    (aperçu serveur, rien d'enregistré) ; disponibilité ; sources officielles et exceptions (les 3 bandeaux de
    l'ancien en-tête, devenus des états).
  - Identité et offre · Modules · **Activités et populations** (nouveau) · Fonctions et rôles · Dossier salarié ·
    Contrats types · Règles de travail. Chaque section porte son état dans le rail.
  - Toutes les anciennes adresses (sections ADR-919, espaces ADR-934, configurateur ADR-930) mènent à leur section.
- **Activités et populations** : populations de salariés (valeurs, confirmation par contrat, dépendance), activités
  du métier (les activités universelles des modules sont affichées, jamais stockées comme propres au métier), actes
  proposés (nom, unité, jamais de prix). Surcouche Platform sans déploiement ; « Revenir aux valeurs Leezr ».

## Backend

- `JobdomainCapabilities` (Core) : capacités déclaratives par métier = valeurs du code du secteur
  (`app/Modules/Logistics/Jobdomain/logistique.php`) + surcouche `jobdomains.capabilities`.
- C5 : `ActPresets` supprimé ; les actes viennent des capacités.
- C6 : `PopulationSituation::VALUES` supprimé ; les moteurs et validateurs lisent les valeurs déclarées.
- Socle universel à la création (`JobdomainBaseline`) : identité légale (Core), champs universels, pièce d'identité
  proposée, rôles propriétaire et responsable ; secteur enregistré.
- `GET/PUT /platform/jobdomains/{id}/capabilities`, `GET /platform/jobdomains/{id}/studio`.
- Test d'architecture `Mf4SectorLiteralsArchitectureTest` ; instantané Logistique avant/après identique.

## Recette (clone md1, données fictives)

- Créés depuis l'écran Platform : Restauration (fiction), Beauté (fiction), Commerce (fiction).
- Restauration déclare « Zone de service » (Salle / Cuisine), 2 activités, 1 acte ; la vue d'ensemble et la carte
  d'index affichent la même progression.
- Une entreprise fictive par métier, créée par le chemin d'inscription : identité légale (SIRET, TVA, raison
  sociale, adresse de facturation), 24 champs, rôles propriétaire et responsable, 1 document.
- Logistique : populations roulant / sédentaire, grand routier…, classe de véhicule et actes livraison / enlèvement
  inchangés.
- Desktop, mobile (390 px, sans débordement), sombre (sélecteur de thème de l'application).
