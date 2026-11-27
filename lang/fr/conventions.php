<?php

// ADR-915 — explications des conventions proposées à une entreprise (aucun terme technique interne).
return [
    'explain' => [
        'declared_by_company_several' => 'Votre entreprise déclare plusieurs conventions dans ses déclarations sociales (DSN), dont celle-ci : choisissez celle de l\'entreprise, puis celle de chaque établissement concerné.',
        'declared_by_company' => 'Votre entreprise déclare déjà cette convention dans ses déclarations sociales (DSN). Confirmez-la.',
        'activity_code_observed' => ':share % des entreprises de votre activité (code :code, échantillon de :sample) déclarent « :name ». Vérifiez qu\'elle s\'applique à vous, puis confirmez.',
        'activity_code_matches' => 'Votre code d\'activité :code fait partie du champ d\'application publié de « :name ». C\'est probablement votre convention : confirmez-la.',
        'activity_code_differs' => 'Proposée pour votre activité, mais votre code d\'activité :code n\'est pas dans son champ d\'application publié. À vérifier avant de la choisir.',
        'no_criteria' => 'Proposée pour votre activité. Son champ d\'application n\'est pas encore référencé : vérifiez qu\'elle correspond bien à votre entreprise.',
    ],
    'items' => [
        'notice_period' => 'Préavis',
        'trial_period' => 'Période d\'essai',
        'exceptional_leave' => 'Congés pour événements familiaux',
        'annual_leave' => 'Congés payés',
        'overtime_premium' => 'Majoration des heures supplémentaires',
        'daily_rest_min_hours' => 'Repos quotidien',
        'weekly_rest_min_hours' => 'Repos hebdomadaire',
        'salary_minimum' => 'Salaires minimaux',
        'classification' => 'Classification et emplois',
        'break_min_minutes' => 'Pause minimale',
        'overtime_daily_threshold_hours' => 'Seuil quotidien d\'heures supplémentaires',
        'other' => 'Disposition de votre convention',
    ],
    'kinds' => [
        'functions' => 'Nouvelles fonctions proposées par votre convention',
        'contracts' => 'Vos contrats en cours',
        'convention_text' => 'Nouvelle version du texte de votre convention',
        'convention_choice' => 'Votre convention à vérifier',
        'candidates' => 'Conventions proposées',
    ],
    'changes' => ['not_decidable' => 'Ce changement ne demande pas votre décision ou a déjà été traité.'],
];
