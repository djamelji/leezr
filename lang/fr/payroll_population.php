<?php

// ADR-910 R0 — who a payroll period must cover, and why a person is not prepared. Shown to the person.
return [
    'not_salaried' => 'Indépendant : ses prestations sont réglées à part, jamais en ligne de paie.',
    'not_prepared' => 'Aucune donnée préparée pour cette personne : recalculez la période.',
    'nobody' => 'Aucun salarié attendu sur cette période : vérifiez les dates d\'embauche et de départ.',
    'incomplete' => ':transition impossible : la période n\'est pas complète (:expected attendus — :calculated calculés, :excluded exclus avec motif, :missing manquants, :blocked bloqués). :detail Une note ne remplace pas ces décisions : complétez les données ou excluez nominativement, avec un motif.',
    'missing_list' => 'Manquants : :names.',
    'blocked_list' => 'Bloqués : :names.',
    'transitions' => ['validate' => 'Validation', 'export' => 'Export'],
    'timesheet_missing' => 'Temps non verrouillé sur toute la période : :ranges.',
    'timesheet_missing_action' => 'Faites approuver puis verrouiller les feuilles de ces jours (ou générez-les depuis la pré-paie).',
    'no_compensation' => 'Aucune rémunération active au contrat à la fin de la période.',
    'week_across_periods' => 'Une feuille déborde sur une autre période : ses jours sont répartis jour par jour ; ses heures hebdomadaires sont rattachées à la période où la feuille se termine.',
    'exclusion_reasons' => [
        'left_before_period' => 'Sorti avant la période',
        'unpaid_suspension' => 'Contrat suspendu sans rémunération',
        'paid_elsewhere' => 'Rémunéré par une autre entité',
        'no_activity' => 'Aucune activité rémunérée sur la période',
        'other' => 'Autre motif',
    ],
    'exclusion_only_missing' => 'Seule une personne sans ligne préparée peut être exclue ; une ligne bloquée se corrige là où vit la décision.',
    'exclusion_status' => 'Les exclusions se décident tant que la période n\'est ni validée ni exportée.',
    'exclusion_unknown' => 'Cette personne n\'est pas attendue sur cette période.',
    'export_stale' => 'Export impossible : des données ont changé depuis le calcul (:list). Rouvrez puis recalculez la période.',
    'stale_timesheet' => 'feuille rouverte',
    'stale_population' => 'personne attendue non couverte',
    'stale_exclusion' => 'exclusion retirée',
    'generated' => ':count feuille(s) générée(s) pour les jours non couverts ; faites-les approuver puis verrouiller.',
    'locked' => ':count feuille(s) approuvée(s) verrouillée(s) pour la paie.',
];
