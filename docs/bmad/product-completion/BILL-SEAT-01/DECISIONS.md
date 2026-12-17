# BILL-SEAT-01 — Décisions (arbitrages Q1 → Q13)

- Source : ChatGPT (architecte et pilote produit), conversation « Discussion des modules futurs ». Rappel officiel reposté le 2026-12-17.
- Cadrage de référence : `4920e57e` (FRAMING.md, à côté de ce fichier).
- Branche : `fix/bill-seat-01`.
- Statut : **GO IMPLÉMENTATION confirmé**. Aucun nouvel arbitrage technique n'est nécessaire.
- Règle de continuité : tout nouvel arbitrage est ajouté ici, daté et référencé, au moment où il est rendu. L'historique de conversation ne fait pas foi.

## Décisions

| # | Décision |
|---|---|
| Q1 | Facturation par collaborateur réelle confirmée. La protection commerciale et le moteur tarifaire sont livrés ensemble. |
| Q2 | Les prestataires et les indépendants sont exclus de la métrique « salariés ». |
| Q3 | Une embauche future n'est facturable qu'à la prise d'effet réelle de l'emploi. |
| Q4 | Rupture conventionnelle en attente d'homologation : le salarié reste facturable jusqu'à la fin effective du contrat. |
| Q5 | Un administrateur n'est facturable que s'il appartient effectivement à la population couverte par le module. |
| Q6 | Fleet : aucune métrique inventée. Le prix reste indéterminé tant que sa métrique commerciale n'est pas qualifiée. |
| Q7 | Recomptage quotidien. Supplément au prorata lorsque l'effectif dépasse la quantité déjà facturée pour la période. |
| Q8 | Une diminution d'effectif est prise en compte au renouvellement (mensuel ou annuel selon le contrat). Aucun remboursement automatique intermédiaire. |
| Q9 | Réactivation au tarif contractuel si le droit tarifaire subsiste, sinon au tarif courant. |
| Q10 | Workforce et Paie sont deux produits distincts, facturables indépendamment par collaborateur. Des bundles et des remises combinées restent possibles plus tard. |
| Q11 | L'accès personnel autorisé aux documents communicables est préservé, même en cas de suspension commerciale pour impayé. |
| Q12 | Entreprises historiques : audit en lecture seule uniquement. Aucune régularisation, facturation rétroactive, création de dette, suspension ni bascule tarifaire automatique. **Décision du propriétaire, à venir.** |
| Q13 | Le périmètre `applicable_addon_keys` des coupons est appliqué effectivement, sans double application des remises. |

## Règle de calcul

```
Montant mensuel HT = max(0, population couverte − unités incluses) × prix unitaire contractuel
```

- Une souscription add-on est créée même lorsque le supplément est légitimement nul.
- Trois cas sont à distinguer impérativement :
  - prix déterminé positif ;
  - prix déterminé nul légitime ;
  - prix indéterminé.
- Un prix indéterminé n'est **jamais** interprété comme gratuit.

## Architecture

- Registre générique de métriques métier. Chaque métrique déclare sa source canonique, sa définition, son périmètre tenant et sa date de référence.
- `MemberQuota` n'est pas utilisé pour compter les salariés.
- Aucun compteur Fleet arbitraire.
- Les conditions tarifaires contractuelles sont conservées.
- Seuls les mécanismes canoniques existants sont utilisés : Billing V1, `PricingEngine`, devis, consentement, facturation, portefeuille, ledger, prorata et renouvellement.
- Concurrence, idempotence et reprise après interruption sont garanties.
- Les protections P1 à P14 s'appliquent.
- La facturation d'un prérequis payant ne dépend jamais du succès de l'activation accessoire d'un module aperçu.

## Réception (méthode multi-agents)

1. Cadrage collectif : Architect, Tenant Guardian et spécialiste Billing.
2. Cas limites et tests de réception écrits avant l'implémentation.
3. Implémentation.
4. Revue contradictoire à mi-parcours.
5. Recette fonctionnelle et financière complète.
6. Release Guardian indépendant.
7. CI complète et recette de référence sur le SHA final.

Les interactions avec COM-FIX-01 et EMP-FIX-01 sont vérifiées en particulier.

## Interdits maintenus

- Aucune modification des tarifs commerciaux existants.
- Aucune opération sur les données réelles.
- Aucune régularisation automatique.
- Aucun merge DEV, aucun push MAIN, aucune PROD, aucun P500.
- R2.2 LEEZR ONE reste la priorité principale.
