# Workforce 6.0 · 41 — Fiche de décision : reports, plafonds et échéances des congés

> 2026-11-24 · préparation RC · **aucun traitement activé**, aucune donnée modifiée. Faits mesurés dans le code et
> en lecture sur `leezr`. Les points marqués ⚖️ exigent une **validation juridique** (droit français et convention
> collective applicable) avant toute mise en œuvre.

## 1. Règles actuellement configurées (types de référence FR, 7 sociétés sur `leezr`)

| Type | Acquisition | Droit annuel | Plafond de solde | Report paramétré | Échéance du report |
|---|---|---|---|---|---|
| Congés payés (`annual_leave`) | mensuelle | 25 j ouvrés | 30 j | 5 j | mois 3 (mars) |
| RTT | mensuelle | 12 j | 12 j | 0 | — |
| Maladie, maternité, paternité, sans solde | aucune | — | — | — | — |

## 2. Calcul réellement appliqué

| Élément | Comportement réel |
|---|---|
| Acquisition | commande `leave:accrue` le 1ᵉʳ de chaque mois à 02:00 : `floor(droit annuel / 12)` par mois **civil** (CP : 2,08 j/mois, soit 24,96 j/an, perte d'arrondi 0,04 j), écriture `accrual` idempotente par salarié, type et mois |
| Période | **année civile** (`period_key` = AAAA-MM). La période de référence légale des CP (1ᵉʳ juin → 31 mai, ⚖️ sauf accord) **n'est pas modélisée** |
| Plafond de solde (`max_balance`) | **stocké, jamais appliqué** |
| Report (`carry_over_hundredths`) et échéance (`carry_over_deadline_month`) | **stockés, jamais appliqués** : aucune écriture `carry_over`, aucune expiration |
| Solde annuel (affiché « droits {année} ») | mouvements dont le `period_key` est dans l'année (cache `LeaveBalanceCache`) |
| Solde cumulé (affiché « utilisable », lot 6) | toutes années ; c'est ce que contrôlent la demande, la validation et l'ajustement RH |
| Report (affiché, lot 6) | utilisable − solde de l'année = reste des années précédentes, **sans limite ni échéance** |

## 3. Conséquences actuelles

- Un reste de CP n'expire **jamais** et n'est **jamais plafonné** : le solde utilisable peut dépasser ce que la règle paramétrée (5 j, mars) autoriserait.
- Le salarié voit « droits de l'année / report / utilisable » (lot 6) : l'affichage est exact par rapport au calcul réel, pas par rapport à la règle paramétrée.
- La paie (fichier de variables) exporte les jours d'absence **pris** ; aucune indemnité de CP non pris n'est calculée ; la DSN n'est pas concernée.

## 4. Cas d'expiration à arbitrer

| Cas | Question | ⚖️ |
|---|---|---|
| Reste de CP à la fin de la période | perte, report plafonné (5 j) jusqu'à mars, ou report illimité ? | oui — principe légal et accord d'entreprise |
| Salarié empêché de prendre ses congés (maladie, maternité, accident) | report obligatoire et durée (jurisprudence européenne, loi du 22/04/2024 : report jusqu'à 15 mois pour les congés acquis pendant la maladie) | **oui** |
| Employeur n'ayant pas mis le salarié en mesure de prendre ses congés | perte impossible | oui |
| RTT | perte en fin d'année ou report selon l'accord | oui (accord collectif) |
| Fin de contrat | solde → indemnité compensatrice (paie, hors Leezr) | oui |
| Changement de période (civile → juin-mai) | transition des soldes existants | oui |

## 5. Impacts sur les droits historiques

- Les écritures du registre sont immuables (ajout seulement). Toute expiration future = **nouvelle écriture datée** (`expiry` ou `adjustment`), jamais une réécriture.
- Appliquer une échéance **rétroactivement** retirerait des jours déjà affichés comme utilisables : **interdit sans décision écrite** et information des salariés.
- Les réservations déjà posées sur l'année suivante (5 en 2027 sur `leezr`) doivent rester couvertes.

## 6. Comportement par défaut sûr proposé (non activé)

1. **Rien n'expire automatiquement** tant qu'une politique n'est pas validée par la société (et ⚖️).
2. Quand une politique est validée : **simulation d'abord** (« X salariés perdraient Y jours le 31/03 »), communiquée au RH, **jamais rétroactive** (première échéance = prochaine date à venir).
3. Exceptions protégées par défaut : absence pour maladie, maternité, paternité, accident pendant la période → **pas d'expiration** (report conservé) sauf décision explicite.
4. Expiration = écriture datée `expiry` dans le registre existant (aucune seconde comptabilité), auditée, réversible par un ajustement motivé.
5. Plafond de solde : alerte RH d'abord (pas de blocage de l'acquisition) ; blocage seulement si la politique le prévoit.
6. Portail salarié : afficher « X j expirent le JJ/MM » **avant** l'échéance (30 jours) dès qu'une politique est active ; rien sinon.

## 7. Ce qui nécessite une validation juridique ⚖️

Période de référence, sort du reste en fin de période, durée et plafond du report, exceptions (maladie, maternité, accident, empêchement imputable à l'employeur), règles des RTT par accord, transition des soldes existants, information préalable des salariés. **Leezr ne décide pas ces règles** : il applique celles qu'une société valide, à partir d'une date future.
