<?php

// ADR-915 — explications des conventions proposées à une entreprise (aucun terme technique interne).
return [
    'explain' => [
        'activity_code_matches' => 'Votre code d\'activité :code fait partie du champ d\'application publié de « :name ». C\'est probablement votre convention : confirmez-la.',
        'activity_code_differs' => 'Proposée pour votre activité, mais votre code d\'activité :code n\'est pas dans son champ d\'application publié. À vérifier avant de la choisir.',
        'no_criteria' => 'Proposée pour votre activité. Son champ d\'application n\'est pas encore référencé : vérifiez qu\'elle correspond bien à votre entreprise.',
    ],
];
