<?php

// ADR-915 — explications des conventions proposées à une entreprise (aucun terme technique interne).
return [
    'other_needs_justification' => 'Cette convention n\'est pas proposée pour votre activité : expliquez pourquoi elle s\'applique à votre entreprise (au moins quelques mots).',
    'explain' => [
        // ADR-938 — the trade's managed candidates
        'official_scope' => 'Le champ d\'application officiel de « :name » cite votre activité (code :code). C\'est probablement votre convention : vérifiez qu\'elle correspond à votre activité réelle, puis confirmez.',
        'trade_official_scope' => 'Le champ d\'application officiel de « :name » cite une activité de votre métier. Indiquez votre code d\'activité pour affiner, ou vérifiez qu\'elle correspond à votre activité réelle.',
        'administered' => 'Leezr associe « :name » à votre métier pour cette activité. Vérifiez qu\'elle correspond à votre activité réelle avant de la confirmer.',
        'official_scope_partial' => 'Le champ d\'application de « :name » ne couvre votre activité (code :code) que partiellement ou sous condition : à examiner avant de la choisir.',
        'declared_by_establishment' => 'Un ou plusieurs de vos établissements déclarent cette convention : vous l\'attribuerez aux établissements concernés.',
        'declared_by_head_office' => 'Votre siège déclare cette convention dans ses déclarations sociales (DSN) : c\'est la convention de votre entreprise par défaut. Vos autres établissements en déclarent d\'autres ; vous les confirmerez établissement par établissement.',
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
        'preset_families' => 'Presets proposés par votre convention',
        'leave_types' => 'Types d\'absence prévus par votre convention',
        'functions' => 'Nouvelles fonctions proposées par votre convention',
        'contracts' => 'Vos contrats en cours',
        'convention_text' => 'Nouvelle version du texte de votre convention',
        'convention_choice' => 'Votre convention à vérifier',
        'candidates' => 'Conventions proposées',
    ],
    'platform' => ['convention_other_market' => 'Cette convention n\'appartient pas à ce marché.', 'texts_unavailable' => 'Les textes officiels ne sont pas disponibles sur cet environnement (archive KALI non configurée).', 'registry_disabled' => 'La consultation de l\'annuaire officiel n\'est pas activée sur cet environnement.', 'link_needs_condition' => 'Une recommandation conditionnelle doit préciser au moins une condition (convention, territoire, catégorie ou date).', 'family_unpublished' => 'Cette famille de presets n\'a aucune version publiée.', 'watch_disabled' => 'La veille des conventions n\'est pas activée sur cet environnement (CONVENTIONS_WATCH_ENABLED).'],
    'setup' => ['confirm_first' => 'Confirmez d\'abord votre convention collective.'],
    'changes' => ['not_decidable' => 'Ce changement ne demande pas votre décision ou a déjà été traité.'],
];
