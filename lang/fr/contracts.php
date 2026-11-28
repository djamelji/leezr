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
    'unknown_population_value' => 'Valeur non reconnue.',
    'below_legal_minimum_wage' => 'Rémunération inférieure au salaire minimum légal (:minimum € de l\'heure, :reference).',
    'part_time_below_minimum' => 'Temps partiel de :hours h inférieur à la durée minimale (:minimum h) : indiquez la demande écrite et motivée du salarié ou la dérogation applicable.',
    'forfait_days_above_max' => 'Forfait de :days jours supérieur au plafond de :max jours (:reference).',
    'notice_shortened' => 'Le préavis applicable court jusqu\'au :date : indiquez s\'il s\'agit d\'une faute grave, d\'une dispense par l\'employeur (préavis payé) ou d\'un accord des deux parties.',
];
