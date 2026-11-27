# Leezr — audit de simplification UI/UX (ADR-911, 2026-11-27)

**Audit et conception uniquement.** Aucun code produit, aucune migration, aucune écriture sur leezr.test, aucun push.
Toutes les mesures viennent du clone marqué `leezr_audit_ux1` (copie de l'état actuel de leezr + fixtures de recette),
servi sur 127.0.0.1:8885.

## Réponse courte

> Comment faire de Leezr un SaaS qu'un responsable prend en main vite et utilise chaque jour sans se perdre ?

Leezr a aujourd'hui les bonnes capacités et des contrôles serveur solides, mais **l'interface montre son
architecture**. Chaque module a ajouté son espace, ses onglets, son point de réglage et sa liste « à traiter ». Le
responsable doit donc savoir quel module détient l'information avant de pouvoir agir.

La transformation tient en cinq décisions :

1. **Une seule boîte « À décider »** avec un seul compteur, utilisée par l'Accueil et le menu. Aujourd'hui, il y a
   5 listes « à traiter » avec 5 compteurs différents (31, 11, 11, 61, 4).
2. **Un menu par métier, un seul niveau de choix par écran.** On supprime la barre d'espace qui répète le menu ;
   Vue RH, Embauches et Contrats rejoignent l'Accueil et Personnes ; les réglages quittent les espaces opérationnels.
3. **Des actions en lot et en contexte là où le volume est réel** : approbation groupée des feuilles (aujourd'hui
   environ 200 clics par semaine pour 55 personnes), correction et remplacement dans un panneau, liens profonds.
4. **Des parcours guidés pour les moments rares mais critiques** : embauche en un assistant, pré-paie en 5 étapes
   où « Exclure » n'est plus jamais le premier bouton.
5. **Un espace salarié selon son mode de suivi**, mobile d'abord. Aujourd'hui, le salarié voit une page de manager
   (« Les pointages apparaîtront quand vos employés commenceront à pointer »).

## Contenu du dossier

| Livrable | Fichier |
|---|---|
| A — Inventaire UI/UX actuel | [A-inventaire.md](A-inventaire.md) |
| B — Carte des parcours (13, mesurés) | [B-parcours.md](B-parcours.md) |
| C — Nouvelle architecture des menus | [C-navigation.md](C-navigation.md) |
| D — Écrans clés (wireframes) | [D-ecrans-cles.md](D-ecrans-cles.md) |
| E — Registre des problèmes (28) | [E-registre.md](E-registre.md) |
| F — Plan de refonte (U0 → U9) | [F-plan.md](F-plan.md) |
| G — Avant / Après (10 parcours) | [G-avant-apres.md](G-avant-apres.md) |
| Scripts de mesure | `scenarios/` (crawl, textes, parcours) |
| Traces | `traces/` |
| Captures | `captures/` (97) |

## Profils audités dans le navigateur

| Profil | Compte de recette |
|---|---|
| Propriétaire Company | owner@leezr.test |
| Responsable RH | rh-nopay@leezr.test |
| Gestionnaire de paie | pay@leezr.test |
| Manager | manager@leezr.test |
| Salarié (mode déclaration) | salarie@leezr.test |
| Indépendant | ilyes.l1@leezr-test.invalid |
| Opérateur Platform gouvernance | gov-mgr@leezr.com |
| Support Platform | support-only@leezr.com |
| Super-admin Platform | admin@leezr.com |

Les contrôles d'accès restent serveur : toutes les propositions filtrent l'affichage sans élargir aucun droit.

## Limites de l'audit
- Le parcours 1 (embauche) est mesuré jusqu'à l'envoi du dossier. La suite (complétion par la recrue, vérification,
  contrat, signature) est décrite d'après la fiche et la checklist d'intégration, pas rejouée de bout en bout.
- Le parcours 12 (activation d'un module) : aucun module inclus n'était activable pour la société 1 dans le clone.
  L'enchaînement est décrit d'après l'écran et le code (`modules/index.vue`, ADR-803 / ADR-807).
- Les cibles chiffrées sont des estimations de conception, à prouver en recette lot par lot.
- Mesure de l'expérience réelle d'un utilisateur novice : non faite (pas de test utilisateur). Recommandé avant U3.

## Défaut produit trouvé pendant l'audit (non corrigé : audit seulement)
- **UX-01 (P1)** : la liste des remplaçants propose le titulaire absent comme premier candidat « Disponible » ; le
  serveur refuse ensuite (`captures/j05-end.jpg`).
- **UX-12** : clé brute `presence.history` dans le panneau d'incident.
- **UX-11** : permissions effectives en anglais.
- **UX-20** : arabe proposé mais traduit à 4 %.

Ces défauts sont dans le lot U0.
