# C5 — Audit des règles de congés, Market FR (ADR-909, B)

> **Statut de ce document : pistes pour un relecteur juridique.** Rien ici n'est validé et rien n'est appliqué par le produit. Les références citées sont des **points à vérifier** (texte en vigueur, accord d'entreprise ou de branche, jurisprudence récente), pas des règles certaines.

**État réel du référentiel `leezr`** (relevé le 2026-11-26) :
- une seule règle de congés FR : `annual_leave_days`, `{amount: 25, unit: days, basis: working_days}`, référence « Code du travail L3141-3 », statut **`to_review`** ;
- aucune règle de convention collective sur les congés.

| Sujet | Ce que le relecteur doit trancher (références à vérifier) | Dans le référentiel | Comportement du produit |
|---|---|---|---|
| **Période d'acquisition** | Période de référence légale par défaut, ou fixée par accord (L3141-10 et suivants à vérifier) | **absente** (`leave_reference_period`) | Le registre groupe par année civile. **Clôture bloquée** (`reference_period_unknown`). Une période validée différente de l'année civile reste bloquée (`reference_period_not_calendar_year`) : le moteur ne la sait pas découper |
| **Période de prise** | Période de prise du congé principal, ordre des départs, fractionnement (L3141-13 et suivants, L3141-19 et suivants à vérifier) | **absente** | Aucun contrôle de période de prise. Aucun jour de fractionnement calculé |
| **Ouvrables ou ouvrés** | Base légale en jours ouvrables (2,5 j par mois, 30 j par an) ou équivalent en ouvrés par accord (L3141-3 à vérifier) | `to_review` : 25 jours **ouvrés** | Le droit annuel est un **réglage de la société** (`annual_entitlement_hundredths`), crédité mois par mois au prorata des jours couverts. Il n'est jamais présenté comme le droit légal |
| **Report** | Conditions du report : accord, impossibilité de prendre du fait de l'employeur, maladie… ; durée du report | **absente** (`leave_carry_over`) | **Report bloqué**. Seul l'aperçu des conséquences est montré |
| **Maladie, maternité, AT et autres suspensions** | Périodes assimilées à du travail effectif, acquisition pendant la maladie non professionnelle, durées propres à l'AT et à la maternité (L3141-5 et la réforme de 2024 à vérifier) | **absente** (`leave_accrual_suspension`) | Aucune suspension appliquée. Le registre indique « suspension rule: not_evaluated ». **Point d'attention** : dans le doute, rien n'est déduit, mais rien n'est non plus garanti conforme |
| **Expiration des droits** | Expiration subordonnée à l'information préalable du salarié par l'employeur et à la possibilité effective de prendre ses congés (jurisprudence et dispositions sur le report à vérifier) | **absente** | **Expiration bloquée**. Même une règle validée reste bloquée tant que `expiry_requires_information` n'est pas explicitement `false`, car l'information de l'employeur **n'est pas tracée** dans Leezr |

## Ce qui est garanti
- **Aucune** clôture, aucun report, aucune expiration, aucune suppression de droits n'ont été exécutés sur `leezr`. La commande et le service **refusent** l'application tant que les règles ne sont pas validées : test `WfLeaveEngineC5Test`.
- Les conséquences sont **montrées avant** toute opération : carte « Clôture de période — aperçu des conséquences » (Absences › Soldes, `workforce.leave_manage`), et `leave:close-period` en simulation.
- La société 1 a un plafond de report de 5 jours, configuré par elle. Sur l'année civile, l'aperçu montre que **3 personnes perdraient 20 jours chacune**. L'opération est bloquée.

## Décisions attendues du relecteur juridique
1. La période de référence FR, ou l'accord applicable par société.
2. Ouvrables ou ouvrés : confirmer ou corriger `annual_leave_days`.
3. Les conditions de report et d'expiration, et la manière de **prouver l'information préalable** du salarié. Cela demande une fonctionnalité de traçage, non construite.
4. Les catégories qui suspendent ou non l'acquisition, avec leurs plafonds.
5. Les règles de fractionnement et de période de prise.
