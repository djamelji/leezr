# v2 / 3 — Décisions produit

## 3.1 Décisions tranchées par votre arbitrage du 27/11 (texte repris tel quel)
| # | Votre décision | Effet sur le plan |
|---|---|---|
| DP-1 | « conserver le widget de décisions sur l'Accueil ; pas d'entrée de menu ni d'onglet imposé. » | navigation § 1.2 ; phase A |
| DP-3 | « aucune règle de décompte des congés n'est validée par simple décision UX. Utiliser les règles juridiquement validées applicables au contexte concerné. » | Le décompte des congés suit les règles **validées** du marché et du contexte (convention). Tant qu'aucune règle n'est validée, l'acquisition et la clôture des congés restent **non commercialisables** (matrice § 8). Le choix ouvrables ou ouvrés n'est **pas** exposé comme réglage UX. |
| DP-7 | « DSN exclue du périmètre initial de commercialisation. Prévoir des exports vers un ou deux logiciels de paie, mais ne pas les déclarer prêts sans intégration testée. » | Écrans DSN hors navigation. Exports spécialisés en phase E, déclarés prêts seulement après un test avec le logiciel cible (critère C17). |
| DP-8 | « priorité au premier vertical logistique. Les autres activités doivent rester compatibles avec l'architecture sans devenir des prérequis obligatoires du premier lancement. » | `beta-services` ne conditionne pas H. La compatibilité est vérifiée par l'invariant « aucun `if` d'activité », pas par un parcours. |
| DP-9 | « distinguer facturation des abonnements Leezr et facturation des clients de la Company. La seconde peut être différée si elle n'est pas indispensable au périmètre initial. » | La facturation des abonnements Leezr est **requise** (Stripe, C10). La facturation des clients de la Company (module `invoicing`) est **différée**, hors du premier périmètre. |

## 3.2 Décisions encore ouvertes : restitution exacte (registre v1, `12-decisions.md`)
Les formulations et les options ci-dessous sont **recopiées sans modification**. Aucune n'est tranchée par ce plan.

| # | Question | Options | Recommandation (v1) | Ce qui en dépend |
|---|---|---|---|---|
| **DP-2** (reprend D-UX-2) | Modules, Abonnement, Journal, Automatisations, Intégrations | a) dans Réglages ; b) entrées principales | **a** : ce sont des actions rares | phase A |
| **DP-4** | Lire les Paramètres RH avec la seule permission `workforce.view` | a) oui (état actuel, lecture seule) ; b) seulement avec une permission de réglage | **b** : un manager n'a pas à voir la configuration RH | phase A |
| **DP-5** | Découper `manage_companies` (Platform) | a) six permissions, avec migration sans perte ; b) garder | **a** | phase D (migration des rôles : GO distinct) |
| **DP-6** | Modules Flotte, Suivi et Analytique (« preview ») | a) retirés du catalogue commercial ; b) visibles avec « bientôt » | **a** pour la vente, **b** acceptable en vitrine sans achat (ADR-566) | phases B et G |

**Remarque sur DP-2 (sans la trancher).** Votre cadrage du § 1 refuse un Réglages « fourre-tout ». La navigation v2
(§ 1.7) propose donc un groupe « Administration », avec des entrées distinctes et ouvertes par permission. Cette
structure ne correspond exactement ni à l'option a) ni à l'option b).
- Si vous retenez **a)**, le groupe Administration devient la page-hub « Réglages », avec les mêmes sections distinctes.
  La différence est surtout visuelle : une entrée de menu et un hub, au lieu de six entrées.
- Si vous retenez **b)**, la structure du § 1.7 s'applique telle quelle.

## 3.3 Questions nouvelles apparues dans cette révision (formulées pour décision)
| # | Question | Options | Ma recommandation | Ce qui en dépend |
|---|---|---|---|---|
| **DP-10** | Badge du nombre de décisions dans le menu | a) badge sur l'entrée « Accueil » ; b) aucun badge (compteur seulement dans le widget) | **a** : on reste informé sans revenir à l'Accueil | phase A (petit) |
| **DP-11** | Politiques d'absence non confirmées (FA-32 : « Congé maladie » sans justificatif ni prolongation dans toutes les sociétés) | a) étape obligatoire de l'assistant de mise en service, puis famille « à confirmer » dans les décisions ; b) signal dans la Configuration seulement (état actuel) | **a**. Le **contenu** de la politique (justificatif, délai) reste une décision de la société ou un plancher de marché **validé** (DP-3) : on ne l'impose jamais par défaut. | phase B |
| **DP-12** | Logiciels de paie cibles des exports (DP-7) | à nommer : 1 ou 2 logiciels, selon vos clients et le format accessible | à vous : il faut un accès de test pour chacun | phase E (intégration) et G |
| **DP-13** | Fournisseur de signature électronique, et niveau annoncé (simple, avancé, qualifié) | à choisir ; ou bien exclure la signature électronique du premier périmètre et garder le PDF à signer | exclure tant qu'aucun contrat fournisseur n'est signé ; sinon, une signature **avancée** annoncée comme telle | phases E et G |
| **DP-14** | Relecteur juridique des 37 règles FR | personne ou cabinet à désigner (permission `review_market_rules_legal` détenue explicitement) | à vous | phase G. **Bloque** la conformité du planning, le forfait jours et les congés. |
| **DP-15** | Indépendant : le statut propose-t-il directement le suivi « prestations » ? (FA-33) | a) oui, avec confirmation de la RH ; b) non, trois réglages séparés (état actuel) | **a** | phases B et C |
| **DP-16** | Automatisations et intégrations dans le premier périmètre | a) masquées jusqu'à la preuve d'un usage de bout en bout ; b) visibles sans preuve | **a** (ADR-566 : « pas de coquille vendable ») | phases A et G |

## 3.4 Décisions antérieures toujours valables (rappel)
- **D-UX-3** : navigation basse de l'espace personnel.
- **D-UX-4** : activités déduites des fonctions datées.
- **D-UX-5** : arabe retiré du sélecteur de langue.
- **D-UX-6** : ordre des lots.
- **Stepper de pré-paie** : rejeté.
- **Barre de vues Personnes** : abandonnée.
