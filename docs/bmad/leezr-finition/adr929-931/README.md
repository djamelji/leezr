# ADR-929 / 930 / 931 — Lots 6, 7 et 8 de l'audit 923 : un seul écran JobDomain, une seule vue Company

## Avant / après
| | Avant | Après |
|---|---|---|
| JobDomain (Platform) | 3 vues (Vue d'ensemble, Configuration automatique, Exceptions) + 7 sections techniques en puces, 2 aperçus « nouvelle société », carte de découverte des conventions | **un écran** : Activités (NAF) → Pour qui ? (convention, catégorie, personnel, emploi de conduite, sous-secteur, territoire, clause de nuit — seulement s'ils changent quelque chose) → configuration complète résolue + ce que la société reçoit à l'ouverture ; comparaison d'une seconde convention ; réglages et exceptions dans un tiroir à la demande |
| Company › Paramètres RH › Convention | 2 listes des mêmes règles (« configuration de conformité » + « Vos règles et leur origine ») | **« Votre configuration »** : une liste ; le réglage propre (conforme ou non, version en vérification, revenir à la recommandation) sur la même ligne |

## Doublons supprimés
`_JobdomainOverview.vue`, `_JobdomainAutomatic.vue`, `_JobdomainStartPreview.vue`, `_JobdomainReferenceConfig.vue`,
`_ConventionRuleSources.vue`, la carte « découverte » (remplacée par les Activités), la couche d'onglets ; « Conventions » → « Conventions de référence » (liens manuels + référentiel juridique complet). Toutes les anciennes adresses (`/1`, `/overview`, `/automatic`, `/conventions`) mènent au configurateur ; les sections gardent la leur.

## Parcours
1. **Configurer** : `/platform/jobdomains/1/conventions` → 52.10B (ambigu, IDCC 16 à 62 %, conventions minoritaires) → IDCC 16 → Ouvriers → Roulant → Courte distance : seuil des heures supplémentaires 39 h (équivalence), 8 familles de paramètres (valeur, référence, date, origine, état juridique, contrôle), modules / fonctions / congés / documents / champs / modèles de contrat.
2. **Comparer** : « Comparer avec » IDCC 1090 → deux colonnes.
3. **Relire** (relecteur juridique) : « Vérifier » sur la ligne → disposition de la convention focalisée (tiroir) ou règle du pays (Marchés › Règles filtré sur l'article).
4. **Exceptions / réglages** : boutons de l'en-tête → tiroir.
5. **Company** : Paramètres RH › Convention → « Votre configuration », filtre catégorie / établissement, réglages propres sur leurs lignes.

## Tests
- `Adr929JobdomainActivitiesTest` (2), `Adr930JobdomainConfiguratorTest` (4 : 16 / 2216 / 1090 / 2683, roulant / sédentaire, catégories, relecteur, page unique), `Adr931CompanyConfigurationTest` (3).
- Recette navigateur sur le clone : gestionnaire (ordinateur, téléphone), lecteur métier, relecteur juridique, Company (ordinateur, téléphone) — `captures/`.
- Spécifications E2E ADR-799 / ADR-921 et test ADR-920 alignés sur l'écran unique.

## Limites
- Les correspondances NAF restent des **observations** (DSN) ; l'annuaire officiel est désactivé sur leezr.test (bouton « Observer à nouveau » grisé et expliqué).
- Durées d'équivalence : valeurs de recette sur le clone (source officielle à saisir par le juriste).
- La structure de démarrage n'est pas visible du relecteur juridique seul (droit métier requis).
- Pas de libellés NAF (codes seuls).
