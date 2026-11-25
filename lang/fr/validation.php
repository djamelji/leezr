<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines — French
    |--------------------------------------------------------------------------
    |
    | Only the messages needed by the registration flow.
    | Laravel's Password rule generates its own messages via these keys.
    |
    */

    'required' => 'Le champ :attribute est obligatoire.',
    'string' => 'Le champ :attribute doit être une chaîne de caractères.',
    'email' => 'Le champ :attribute doit être une adresse e-mail valide.',
    'max' => [
        'string' => 'Le champ :attribute ne doit pas dépasser :max caractères.',
        'file' => 'Le fichier ne doit pas dépasser :max kilo-octets.', // ADR-898
    ],
    'min' => [
        'string' => 'Le champ :attribute doit contenir au moins :min caractères.',
    ],
    'confirmed' => 'La confirmation du champ :attribute ne correspond pas.',

    'password' => [
        'letters' => 'Le :attribute doit contenir au moins une lettre.',
        'mixed' => 'Le :attribute doit contenir au moins une majuscule et une minuscule.',
        'numbers' => 'Le :attribute doit contenir au moins un chiffre.',
        'symbols' => 'Le :attribute doit contenir au moins un caractère spécial.',
        'uncompromised' => 'Ce :attribute a été compromis dans une fuite de données. Veuillez en choisir un autre.',
    ],
    'unique' => 'Cette valeur est déjà utilisée.',
    'exists' => 'La valeur sélectionnée est invalide.',
    'in' => 'La valeur sélectionnée est invalide.',
    'boolean' => 'Le champ :attribute doit être vrai ou faux.',
    'array' => 'Le champ :attribute doit être un tableau.',
    'integer' => 'Le champ :attribute doit être un nombre entier.',
    'nullable' => 'Le champ :attribute peut être nul.',
    'date' => 'Le champ :attribute doit être une date valide.',

    'attributes' => [
        'first_name' => 'prénom',
        'last_name' => 'nom',
        'email' => 'e-mail',
        'password' => 'mot de passe',
        'company_name' => 'nom de l\'entreprise',
        'jobdomain_key' => 'secteur d\'activité',
        'plan_key' => 'plan',
        'market_key' => 'marché',
        'billing_interval' => 'fréquence de facturation',
        'coupon_code' => 'code promo',
        // P0 présence — absences, créneaux et pointages (« date from », « start at » apparaissaient tels quels)
        'date_from' => 'date de début',
        'date_to' => 'date de fin',
        'days_count_hundredths' => 'durée à décompter',
        'hours_count_hundredths' => 'nombre d\'heures',
        'leave_type_id' => 'type d\'absence',
        'employee_id' => 'collaborateur',
        'start_at' => 'heure de début',
        'end_at' => 'heure de fin',
        'start_time' => 'heure de début',
        'end_time' => 'heure de fin',
        'date' => 'date',
        'clock_in' => 'heure d\'arrivée',
        'clock_out' => 'heure de sortie',
        'reason' => 'motif',
        'period_start' => 'début de période',
        'period_end' => 'fin de période',
    ],
    // ADR-898 — file uploads (were shown in English)
    'file' => 'Le champ :attribute doit être un fichier.',
    'uploaded' => 'Le fichier n’a pas pu être téléversé.',
    'mimes' => 'Format refusé : formats acceptés :values.',
    'mimetypes' => 'Format refusé : formats acceptés :values.',
    'image' => 'Le fichier doit être une image.',
    // CU (ADR-907)
    'market_currency_missing' => 'La devise du pays de l\'entreprise n\'est pas configurée (Market) : aucune devise n\'est supposée.',
];
