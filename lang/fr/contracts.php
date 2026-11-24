<?php

// ADR-783 (UX6.2) — génération de contrat
return [
    'employer_identity_incomplete' => "L'adresse de l'employeur est incomplète dans le profil de l'entreprise (adresse, code postal, ville). Complétez-la avant de générer le contrat.",
    // ADR-894 — contract refusals in the user's language
    'overlap' => "La période de ce contrat chevauche un contrat actif de ce collaborateur : la succession doit être sans chevauchement (terminez d'abord le contrat en cours).",
    'cannot_activate' => "Ce contrat ne peut pas être activé dans son état actuel.",
    'days_package_hourly' => "Un forfait jours ne peut pas être payé à l'heure : choisissez une rémunération mensuelle ou journalière.",
    'unknown_work_model' => "Modèle de travail inconnu « :key ».",
];
