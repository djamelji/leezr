<?php

use App\Core\Fields\TagDictionary;

/*
 * MF-4 — the Logistique trade's sector capabilities (sector data lives with the sector, never in a universal engine).
 * Loaded by JobdomainRegistry (discovery of app/Modules/* /Jobdomain/{key}.php) as the code defaults of the trade ;
 * Platform may override each block through jobdomains.capabilities (administered overlay).
 *
 *  population.dimensions : who a person is for the trade — values the company confirms per contract (`confirm`: a
 *    deduction is only a suggestion ; a provision targeting it applies to a confirmed answer only), what a function
 *    title SUGGESTS (`title_hints` value → pattern) and when a dimension is asked at all (`depends_on`).
 *  population.activity_evidence : what a module's evidence suggests (activity tag → dimension value).
 *  act_presets : act types the trade SUGGESTS (names and units, never a price).
 */
return [
    'population' => [
        'dimensions' => [
            ['key' => 'staff_group', 'label' => 'Personnel', 'order' => 10, 'confirm' => true, 'depends_on' => null,
                'values' => [['key' => 'roulant', 'label' => 'Roulant'], ['key' => 'sedentaire', 'label' => 'Sédentaire']],
                'title_hints' => ['roulant' => '/\b(conducteurs?|chauffeurs?|routiers?|ambulanciers?|convoyeurs?|livreurs?[- ]chauffeurs?)\b/iu']],
            ['key' => 'driving_job', 'label' => 'Emploi de conduite', 'order' => 20, 'confirm' => true, 'depends_on' => ['staff_group' => 'roulant'],
                'values' => [['key' => 'grand_routier', 'label' => 'Grand routier / longue distance'], ['key' => 'courte_distance', 'label' => 'Courte distance'],
                    ['key' => 'messagerie', 'label' => 'Messagerie / livraison de colis'], ['key' => 'autre', 'label' => 'Autre conduite']],
                'title_hints' => ['grand_routier' => '/grands? routiers?|longue distance/iu', 'courte_distance' => '/courtes? distances?|régional|livraison/iu']],
            ['key' => 'vehicle_class', 'label' => 'Véhicule conduit', 'order' => 40, 'confirm' => true, 'depends_on' => ['staff_group' => 'roulant'],
                'values' => [['key' => 'light', 'label' => 'Véhicule léger (3,5 t maximum)'], ['key' => 'heavy', 'label' => 'Poids lourd (plus de 3,5 t)']],
                'title_hints' => []],
        ],
        'activity_evidence' => [TagDictionary::DRIVING => ['staff_group' => 'roulant']],
    ],
    'act_presets' => [
        ['key' => 'delivery', 'name' => 'Livraison', 'unit' => 'livraison'],
        ['key' => 'pickup', 'name' => 'Enlèvement', 'unit' => 'enlèvement'],
    ],
    'activities' => [],
];
