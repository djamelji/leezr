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

## Arbitrages du 2026-12-17 (ChatGPT, points ouverts de l'implémentation)

- **D1 — accepté.** À l'inscription, le prix par salarié est un **zéro déterminé**. Le contrat par salarié est enregistré à l'activation. Le supplément devient facturable dès que les inclus sont dépassés. Fleet (métrique non comptée) reste non proposé.
- **I1 — accepté.** Un salarié est compté à partir de sa date d'embauche effective (règle canonique `EmploymentSituation`).
- **I2 — modifié.** Un salarié au statut « à confirmer » n'est compté **que si sa fiche est une relation d'emploi effective**, c'est-à-dire si son contrat courant est un contrat de travail (CDI, CDD, stage, alternance). Le statut seul ne suffit pas.
- **I3 — accepté.** Le tarif contractuel est conservé pendant la période de grâce et pendant une suspension pour impayé, tant que le contrat tarifaire subsiste.
- **I4 — accepté.** L'accès personnel réutilise `DepartureAccess`, sans élargissement implicite des permissions.
- **C1 — trancher par le libellé.** Le libellé du mode coupon « aucun » est corrigé pour décrire le comportement réel des coupons historiques : remise sur l'abonnement **et tous les modules**. Leurs conditions ne sont pas modifiées en silence. Les modes « inclure » et « exclure » respectent `applicable_addon_keys`.
- **C2 — accepté.** En cas d'impayé, l'accès personnel en lecture aux documents communicables est maintenu. Les fonctionnalités suspendues ne sont **pas** réactivées.

## Arbitrages du 2026-12-17 (ChatGPT, réception intermédiaire positive)

- **I4 — confirmé.** Pendant une suspension pour impayé, les lectures personnelles des incidents et des sanctions restent ouvertes. Elles ne donnent accès ni aux opérations métier ni aux informations internes.
- **Grâce après résiliation — point clos.** Aucune facturation sans consentement n'est introduite. La période contractuelle, encore facturable, reste distincte de la grâce post-contractuelle :
  - Jusqu'à la prise d'effet de la résiliation, les places de la période contractuelle sont facturées comme d'habitude (recomptage quotidien, au prorata).
  - La résiliation prend effet quand le client résilie le module. La ligne add-on porte alors sa date de fin (`deactivated_at`), égale à la fin de la période payée.
  - Les places utilisées pendant la grâce post-contractuelle, de la prise d'effet de la résiliation à la fin de l'accès, ne sont **pas** facturées. Le renouvellement suivant ne facture rien pour ce module.
  - Une réactivation pendant la grâce reprend le recomptage depuis la marque (constat 6, test r6).
- **Annuel et essai.** Les deux portent un risque financier. Ils doivent être testés sur MySQL avant la réception finale (IMPLEMENTATION-PLAN §8.2).

## Arbitrage du 2026-12-17 (ChatGPT, jour de la résiliation)

- Une place ajoutée pendant la période contractuelle facturable est facturée selon les conditions acceptées.
- Une place ajoutée après la prise d'effet de la résiliation, pendant la grâce non facturable, n'entraîne aucun supplément.
- Le jour calendaire seul n'est **pas** le critère. Avant ce correctif, une place ajoutée le jour même, avant la résiliation, n'était jamais facturée : le recomptage quotidien suivant ne sélectionne plus une ligne en grâce.

**Mise en œuvre retenue : un recomptage final au moment où la résiliation est enregistrée, avant le début de la grâce** (`SeatBilling::settleBeforeGrace`).
- Où : il est appelé par `AddonCreditListener`, pour une résiliation en fin de période, avant de poser `deactivated_at`. Il est aussi appelé par `ModuleLifecycle::schedule`, pour une désactivation programmée, avant sa transaction.
- Ce qu'il facture : les places présentes à cet instant, au prorata jusqu'à la fin de la période contractuelle. Une place ajoutée ensuite ne l'est pas, puisque la ligne n'est plus recomptée.
- Pourquoi plutôt que comparer un horodatage par place : la métrique compte des situations datées au **jour** (date d'embauche, `EmploymentSituation`) et ne porte aucun horodatage d'entrée fiable. Comparer des horodatages aurait demandé une nouvelle source de vérité et un nouveau modèle de données. Le recomptage final réutilise tel quel le mécanisme existant : verrou de dépense, verrou de ligne, idempotence, prorata, annexe et prélèvement hors transaction.
- Un échec du recomptage final est journalisé. Il ne bloque jamais la résiliation.
- Test : `BillSeat01QualificationTest::test_c2_…`, rouge avant le correctif (1 ligne au lieu de 2).
- Échec du recomptage final : le journal critique est accompagné d'une alerte Platform `billing_seat` / `seat_final_recount_failed`, sur le même canal que `seat_unanchored`. Les places concernées peuvent rester non facturées et sont à régulariser à la main. La résiliation n'est jamais bloquée.
- Tests :
  - `test_c3_…` : désactivation programmée par `ModuleLifecycle::schedule`.
  - `test_c4_…` : échec forcé du recomptage final ; l'alerte est créée et la résiliation aboutit.
  - Retirer l'appel dans `schedule` fait échouer les deux tests.

## Recomptage final en échec : reprise idempotente (ChatGPT, 2026-12-17)

- **Marqueur durable.** Il est posé sur la ligne add-on, dans deux colonnes ajoutées par une migration additive et nullable :
  - `seat_settlement_due_at` : l'instant de la résiliation ;
  - `seat_settlement_quantity` : l'effectif compté à cet instant, avant la tentative.
- Pourquoi pas l'alerte seule : son empreinte est unique tous statuts confondus. Une alerte résolue empêcherait d'en ouvrir une nouvelle, et rien ne garantit qu'elle reste. L'alerte est donc un signal (une par ligne add-on, rouverte si l'échec se reproduit), pas la source de vérité.
- **Reprise.** `billing:seat-recount` règle d'abord les marqueurs (`SeatBilling::settlePending`) :
  - Il facture l'effectif de l'instant de la résiliation au-delà de la marque, au prorata **depuis le jour de la résiliation** jusqu'à la fin de la période. Une place ajoutée ensuite n'est jamais facturée.
  - Il le fait sous les mêmes verrous (dépense, ligne). Le marqueur est effacé dans la transaction qui écrit la facture et déplace la marque : une relance ne facture rien.
  - Le prélèvement a lieu hors transaction. L'alerte passe ensuite à `resolved`.
- **Pas de facturation automatique**, le marqueur et l'alerte restant pour une décision manuelle, dans deux cas :
  - la période de la résiliation est terminée (renouvelée depuis) ;
  - l'effectif de l'instant est inconnu.
  Jamais de facture sans consentement.
- Le marqueur figure dans l'export des données de facturation (`billing/addons.csv`).
- Test `test_c5_…`, rouge avant l'implémentation : un échec forcé, puis la reprise facture une seule fois la place T1 (1 × 174, du 14 décembre au 1er janvier). La place T3 n'est pas facturée, l'alerte est résolue, la relance donne 0.
