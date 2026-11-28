<?php

// ADR-783 (UX6.2) — génération de contrat
return [
    'employer_identity_incomplete' => "L'adresse de l'employeur est incomplète dans le profil de l'entreprise (adresse, code postal, ville). Complétez-la avant de générer le contrat.",
    // ADR-894 — contract refusals in the user's language
    'overlap' => "La période de ce contrat chevauche un contrat actif de ce collaborateur : la succession doit être sans chevauchement (terminez d'abord le contrat en cours).",
    'cannot_activate' => "Ce contrat ne peut pas être activé dans son état actuel.",
    'days_package_hourly' => "Un forfait jours ne peut pas être payé à l'heure : choisissez une rémunération mensuelle ou journalière.",
    'unknown_work_model' => "Modèle de travail inconnu « :key ».",
    'unknown_time_basis' => "Base de temps inconnue : temps plein ou temps partiel.",
    'unknown_establishment' => "Cet établissement n'existe pas (ou est archivé) dans votre entreprise.",
    'confirm_closed' => "Ce contrat est clos ou annulé : rien à confirmer.",
    'already_set_use_amendment' => "Cette valeur est déjà portée par le contrat : pour la changer, établissez un avenant.",
    'nothing_to_confirm' => "Rien à confirmer.",
    'unknown_category' => "Cette catégorie normalisée n'est pas publiée pour votre pays.",
    // ADR-922
    'trial_above_convention' => "La période d'essai dépasse le maximum prévu par votre convention (fin au plus tard le :date — :reference).",
    'below_conventional_minimum' => "La rémunération est inférieure au minimum de votre convention pour le coefficient :coefficient (:minimum par heure — :reference).",
];
