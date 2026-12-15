# M-F — Rectification stratégique du propriétaire (2026-12-15, via ChatGPT)

Source : ChatGPT, onglet projet, à la suite de « j'ai demandé une refonte de toutes les pages, de façon intelligente ».

- M-F devient une reconstruction de l'expérience (Platform, Company, Employee, public), pas une suite de petits correctifs.
- Référentiel : les 243 surfaces de M-E (`docs/bmad/M-E-audit/02-surface-inventory.md`). Pas de nouvel audit global, pas de phase de planification interminable.
- Pour chaque page : objectif métier, utilisateur, informations utiles, doublons, parcours repensé, interface reconstruite si insatisfaisante, vérifiée dans le navigateur. Inutile → supprimée (dépendances vérifiées) ; redondante → fusionnée ; mal conçue → repensée ; cohérente → conservée et harmonisée.
- Principes : simplicité, hiérarchie claire, une action principale, essentiel visible, paramètres contextuels, moins de cartes/onglets/boutons, navigation selon les responsabilités, niveau SaaS premium, responsive, accessible, cohérence des 3 scopes. Vuexy Full (composants, layouts, presets) obligatoire ; Modern Web Guidance ; pas de nouveau framework UI.
- Roadmap : chaque lot refond les interfaces de son périmètre.
  - MF-3 : commercialisation, catalogue, inscription, interfaces commerciales.
  - MF-4 : JobDomains (universalité + refonte complète).
  - MF-5 : rôles Company.
  - MF-6 : navigation et espaces de travail.
  - MF-7 : paramètres et assistants.
  - MF-8 : surfaces restantes, harmonisation.
- Traçabilité : registre des 243 surfaces (décision conserver/refondre/fusionner/déplacer/supprimer, destination, état, preuve navigateur, captures avant/après). Aucune surface oubliée. À chaque livraison : URL DEV exactes et différences visibles pour le propriétaire.
- Exécution : terminer MF-3A, puis appliquer à tout M-F. Sécurité, RBAC, données, moteurs, invariants préservés. Aucun changement tarifaire ni migration destructive non autorisés. Aucune intervention PROD.

## Renforcement « Product rebuild — conversion, activation, expérience » (2026-12-15, ChatGPT)
- Site public refondu en entier : hero, proposition de valeur, capacités, présentation par secteur, aperçus du produit, navigation, tarifs, appels à l'action, FAQ, réassurance, mobile, accessibilité, SEO, performance, animations légères (prefers-reduced-motion respecté). Positionnement : plateforme B2B universelle et modulaire. Ne pas garder la disposition actuelle par défaut. Aucune fausse promesse, aucun faux témoignage, aucune statistique inventée ; les offres viennent des autorités commerciales canoniques.
- Funnel d'inscription reconstruit : métier, taille si utile, besoins, capacités recommandées, modules et dépendances, offre recommandée, récapitulatif tarifaire transparent, compte, vérifications et paiement si nécessaire, mise en service. Une information n'est jamais demandée deux fois ; les questions non nécessaires restent facultatives ; rien n'est perdu au retour en arrière. Garanties MF-3A intactes.
- Onboarding et activation : premières actions utiles, aucun doublon entre inscription, assistant et Réglages (consolidé avec MF-4 et MF-7).
- Pages index et dashboards repensés dans leurs lots respectifs (Platform : cockpit ; Company : espace selon les responsabilités ; Employee : mobile).
- Design system Leezr : Vuexy et Vuetify comme fondations, sans rester prisonnier des layouts de démonstration.
- Mesure du funnel avec les mécanismes existants (entrée, étapes, abandons, erreurs, inscription, activation, première action) ; pas de tracking intrusif, pas de résultats inventés.
- Exécution : public et commercial tout de suite dans MF-3B ; pas de nouvel audit ; pas de nouvelle série de missions.

## Directive permanente « Best-in-class SaaS » (2026-12-15, ChatGPT)
- Avant chaque refonte d'un domaine : benchmark court et ciblé des meilleures références (Rippling, Factorial, Personio, Deel, PayFit, Skello, Stripe, Shopify, Odoo, Linear, Vercel, Notion, Monday, Framer ; plus les références du JobDomain ou du module concerné).
  - Sources : sites officiels, démos publiques, documentation. Aucune observation inventée sur une interface inaccessible.
- Points analysés : architecture de l'information, disposition, hiérarchie, navigation, parcours, nombre d'étapes, actions principales, données, automatisations, états vides, mobile, accessibilité, forces, faiblesses, opportunités.
- Faire mieux sans copier :
  - moins de clics, de doubles saisies et de paramètres ;
  - plus d'automatisation utile ;
  - meilleure exploitation du backend et adaptation aux responsabilités et au JobDomain ;
  - mobile.
  - Ne jamais déclarer Leezr supérieur sans preuve.
- Conversion sans dark patterns ni promesses trompeuses.
- Vuexy est une fondation, pas une limite. Identité Leezr premium. Modern Web Guidance.
- Chaque livraison présente : références et sources, pratiques retenues, apports propres à Leezr, captures avant/après, URL DEV, gains de parcours mesurables. Une CI verte ne suffit pas.
- Pas de nouvel audit, pas de recherche interminable : le benchmark est directement suivi de l'implémentation.
