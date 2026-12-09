<?php

return [
    // ADR-960 — rule versions that pass every machine-checked proof are validated by the system and apply at their date.
    // Off in production until the owner turns it on (REGULATORY_AUTO_APPLY=true) ; on elsewhere (DEV, clones, staging).
    'auto_apply' => (bool) env('REGULATORY_AUTO_APPLY', env('APP_ENV') !== 'production'),

    // ADR-960.1 — machine-readable official social parameters, per Market (data : the source, the rule read, the Leezr rule fed).
    // FR : the open social model published by Urssaf / beta.gouv (the rules of mon-entreprise.urssaf.fr), MIT licence.
    'social_model' => [
        'FR' => [
            'publisher' => 'Urssaf / beta.gouv.fr (modele-social)',
            'url' => env('REGULATORY_SOCIAL_MODEL_FR_URL', 'https://raw.githubusercontent.com/betagouv/mon-entreprise/master/modele-social/r%C3%A8gles/base.publicodes'),
            'rules' => [
                ['domain' => 'workforce', 'rule_key' => 'min_wage_hourly_cents', 'rule' => 'SMIC . horaire', 'branch' => 'sinon', 'unit' => '€/heure', 'value' => ['currency' => 'EUR']],
                ['domain' => 'workforce_payroll', 'rule_key' => 'smic_horaire_cents', 'rule' => 'SMIC . horaire', 'branch' => 'sinon', 'unit' => '€/heure', 'value' => ['label' => 'SMIC horaire brut', 'currency' => 'EUR']],
                ['domain' => 'workforce_payroll', 'rule_key' => 'plafond_ss_monthly_cents', 'rule' => 'plafond sécurité sociale', 'child' => 'cas général', 'unit' => '€/mois', 'value' => ['label' => 'Plafond mensuel de la Sécurité sociale', 'currency' => 'EUR']],
            ],
            'since' => '2024-01-01', // versions older than this are history the engines do not need
        ],
    ],
];
