<?php

// ADR-910 R0 — who a payroll period must cover, and why a person is not prepared. Shown to the person.
return [
    'not_salaried' => 'Indépendant : ses prestations sont réglées à part, jamais en ligne de paie.',
    'not_prepared' => 'Aucune donnée préparée pour cette personne : recalculez la période.',
    'nobody' => 'Aucun salarié attendu sur cette période : vérifiez les dates d\'embauche et de départ.',
    'incomplete' => ':transition impossible : la période n\'est pas complète (:expected attendus — :calculated calculés, :excluded exclus sur preuve, :missing manquants ou en attente, :blocked bloqués). :detail Une note ne remplace pas ces décisions : complétez les données, qualifiez les heures, ou excluez sur un motif vérifiable.',
    'missing_list' => 'Manquants : :names.',
    'blocked_list' => 'Bloqués : :names.',
    'transitions' => ['validate' => 'Validation', 'export' => 'Export'],
    'timesheet_missing' => 'Temps non verrouillé sur toute la période : :ranges.',
    'timesheet_missing_action' => 'Faites approuver puis verrouiller les feuilles de ces jours (ou générez-les depuis la pré-paie).',
    'no_compensation' => 'Aucune rémunération active au contrat à la fin de la période.',
    'week_across_periods' => 'Une feuille déborde sur une autre période : ses jours sont répartis jour par jour ; ses heures hebdomadaires sont rattachées à la période où la feuille se termine.',
    'exclusion_reasons' => [
        'unpaid_suspension' => 'Suspension sans rémunération (absences non payées approuvées sur toute la période)',
        'other_payroll_circuit' => 'Rémunéré par un autre circuit de paie documenté',
        // former free-text reasons, kept to read the history — no longer accepted
        'left_before_period' => 'Sorti avant la période (ancien motif)',
        'paid_elsewhere' => 'Rémunéré par une autre entité (ancien motif)',
        'no_activity' => 'Aucune activité rémunérée (ancien motif, non recevable)',
        'other' => 'Autre motif (ancien motif, non recevable)',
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
    'pending_exclusion_list' => 'Exclusions en attente d\'approbation : :names.',
    'exclusion' => [
        'unpaid_not_covered' => 'Exclusion non démontrée : :days jour(s) d\'emploi de la période ne sont couverts par aucune absence non payée approuvée.',
        'reference_required' => 'Une référence vérifiable est exigée (convention, détachement, paie d\'une autre entité).',
        'time_recorded' => 'Exclusion contradictoire : Leezr enregistre du temps de travail pour cette personne sur la période. Préparez sa ligne, ou corrigez les données.',
        'awaiting_approval' => 'En attente de l\'approbation d\'une autre personne habilitée à valider la paie.',
        'legacy' => 'Exclusion sans preuve (ancien motif libre) : elle n\'est plus recevable. Préparez la ligne ou excluez sur un motif vérifiable.',
        'nothing_to_approve' => 'Aucune exclusion déclarée à approuver pour cette personne.',
        'self_approval' => 'Une exclusion déclarée est approuvée par une autre personne que son auteur.',
        'out_of_employment_hint' => 'Hors période d\'emploi : corrigez la date d\'entrée ou de sortie dans la fiche ; la personne quittera d\'elle-même la population.',
    ],
    'hours' => [
        'invalid' => 'Décision inconnue, ou précision trop courte (5 caractères au moins).',
        'nothing' => 'Aucune heure non valorisée sur cette ligne.',
    ],
    'export_acknowledge' => 'Export : ce fichier couvre :lines personne(s) sur :expected attendue(s) ; :excluded sont exclues. Confirmez ces conséquences avant d\'exporter.',
    'partial' => [
        'status' => 'Un export partiel se fait sur une période calculée, avant sa validation.',
        'only_calculated' => 'Un export partiel ne contient que des lignes calculées sans blocage (:count refusée(s)).',
    ],
];
