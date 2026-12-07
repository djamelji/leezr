<?php

// ADR-942 — end-of-contract settlement
return [
    'no_departure' => 'Aucun départ programmé.',
    'no_settlement' => 'Aucun décompte pour ce départ.',
    'reason_required' => 'Indiquez le motif (5 caractères au moins).',
    'amount_invalid' => 'Montant invalide.',
    'not_validatable' => 'Cet élément ne peut pas être validé : montant absent ou données manquantes.',
    'manual_check_required' => 'Vérification manuelle requise : la méthode de calcul n’est fixée par aucune règle validée. Confirmez l’avoir vérifiée avant de valider.',
    'not_validated' => 'Cet élément n\'est pas validé.',
    'locked_in_payroll' => 'Cet élément est dans une période de paie validée ou exportée : il ne peut plus être modifié.',
    'nothing_to_transmit' => 'Aucun élément validé à transmettre.',
    'no_open_period' => 'Aucune période de pré-paie ouverte couvrant ou suivant la date de sortie : créez la période, puis transmettez.',
];
