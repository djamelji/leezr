# 12 — Registre des décisions (seulement ce qui exige votre arbitrage)

> **Révision v2 (2026-11-27)** : ce document est complété ou remplacé par `v2/` (arbitrage ADR-914). En cas de différence, la v2 fait foi.

Les décisions déjà tranchées par vos missions ne sont pas reprises :
- D-UX-3 : navigation basse ;
- D-UX-4 : activités déduites des fonctions ;
- D-UX-5 : arabe retiré du sélecteur ;
- D-UX-6 : ordre des lots.

| # | Question | Options | Recommandation | Ce qui en dépend |
|---|---|---|---|---|
| **DP-1** (reprend D-UX-1) | Où vivent les décisions ? | a) onglet « À décider » de l'Accueil, avec le badge sur « Accueil » ; b) entrée de menu séparée (état actuel) | **a** : l'Accueil est l'endroit où l'on revient ; on évite d'avoir deux points d'entrée pour la même information | phases A et B |
| **DP-2** (reprend D-UX-2) | Modules, Abonnement, Journal, Automatisations, Intégrations | a) dans Réglages ; b) entrées principales | **a** : ce sont des actions rares | phase A |
| **DP-3** | Congés : quelles règles appliquer ? | a) jours ouvrables (droit commun FR) ; b) jours ouvrés ; c) au choix de la société, avec avertissement | **c**, avec la valeur légale par défaut affichée et validée par le relecteur | phase G, puis B (Absences, paie) |
| **DP-4** | Lire les Paramètres RH avec la seule permission `workforce.view` | a) oui (état actuel, lecture seule) ; b) seulement avec une permission de réglage | **b** : un manager n'a pas à voir la configuration RH | phase A |
| **DP-5** | Découper `manage_companies` (Platform) | a) six permissions, avec migration sans perte ; b) garder | **a** | phase D (migration des rôles : GO distinct) |
| **DP-6** | Modules Flotte, Suivi et Analytique (« preview ») | a) retirés du catalogue commercial ; b) visibles avec « bientôt » | **a** pour la vente, **b** acceptable en vitrine sans achat (ADR-566) | phases B et G |
| **DP-7** | DSN et exports de paie spécialisés | a) construire la DSN ; b) exclure la DSN de l'offre, fournir des exports vers 1 à 2 logiciels de paie ; c) export générique seulement | **b** : la DSN exige une norme et un dépôt certifiés, hors de portée sans validation | phase G |
| **DP-8** | Second vertical (`beta-services`) avant la commercialisation ? | a) oui (doctrine ADR-564 / 565) ; b) non, Logistique seul d'abord | à vous : la doctrine demande (a), le marché peut justifier (b) | ordre des phases B, G et H |
| **DP-9** | Facturation client (module `invoicing`, priorité n° 1 de la doctrine ADR-563) | a) avant la commercialisation ; b) après | à vous : le socle horizontal n'est pas construit ; ce plan porte sur la finition de l'existant | portée de la phase G |
