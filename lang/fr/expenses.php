<?php

// ADR-873
return [
    'no_future' => 'Une dépense ne peut pas être dans le futur.',
    'too_old' => 'Dépense trop ancienne (plus de 90 jours).',
    'bad_category' => 'Catégorie inconnue.',
    'bad_amount' => 'Montant invalide.',
    'not_cancellable' => 'Cette note de frais n\'est plus annulable.',
    'already_decided' => 'Cette note de frais a déjà été traitée.',
    'reason_required' => 'Indiquez le motif du refus.',
    // ADR-898 — receipts (antivirus pipeline)
    'receipt_unavailable' => 'Justificatif indisponible : aucune analyse antivirus n\'est configurée sur cet environnement. La note de frais reste déclarable sans pièce jointe.',
    'receipt_not_editable' => 'Le justificatif ne peut être ajouté qu’à une de vos notes en attente.',
    'receipt_infected' => 'Fichier refusé : l’analyse antivirus a détecté une menace. Il a été supprimé.',
    'receipt_scan_failed' => 'Analyse antivirus impossible pour le moment : le fichier n’a pas été conservé. Réessayez plus tard.',
];
