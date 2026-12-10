<?php

// ADR-897 — Platform › Market › Règles (proposals, validation)
return [
    'pending_exists' => 'Une version de cette règle attend déjà d\'être validée : validez-la, refusez-la ou retirez-la d\'abord.',
    'only_author_withdraws' => 'Seul l\'auteur peut retirer sa proposition.',
    'already_decided' => 'Cette proposition a déjà été traitée.',
    'four_eyes' => 'Règle des quatre yeux : la personne qui a préparé cette version ne peut pas la valider elle-même.',
    'not_migrated' => 'La préparation de versions n\'est pas encore installée sur cet environnement (migration en attente).',
    // C1 (ADR-907)
    'articulation_unknown_key' => 'Le mode d’articulation vise une clé absente de la valeur (:key).',
    'articulation_unknown_mode' => 'Mode d’articulation inconnu (:mode).',
    'articulation_needs_direction' => 'Ce mode exige le sens favorable (plus haut ou plus bas) pour :key.',
    'unknown_definition' => 'Cette règle n’est pas définie par le moteur : seule une nouvelle version d’une règle existante ou une première version d’une règle définie peut être proposée.',
    'definition_keys' => 'La valeur doit contenir exactement : :keys.',
    'definition_numeric' => 'La clé :key doit être un nombre.',
    'unknown_subdivision' => 'Cette subdivision n’existe pas pour ce Market.',
    'subdivision_exists' => 'Cette subdivision existe déjà.',
    'subdivision_in_use' => 'Cette subdivision est utilisée (règles, jours fériés ou établissements) : elle ne peut pas être supprimée.',
    'zone_not_admitted' => 'Ce fuseau n’est pas admis pour ce Market : ajoutez-le d’abord à ses fuseaux admis.',
    'legal_reviewer_required' => 'Seul un relecteur juridique désigné (rôle dédié) peut réaliser cette revue.',
    'law_simulation_required' => 'Lancez d’abord une simulation de moins d’une heure sur la même source (aucun import depuis).',
    'legal_review_not_author' => 'Le relecteur ne peut être ni l’auteur ni le validateur de cette version.',
    'category_convention_market' => "Cette convention n'appartient pas à ce Market.",
    'category_exists' => "Cette catégorie existe déjà.",
    // ADR-958 — anomalies shown to the reviewer (read-only, nothing corrected)
    'auto_validated_note' => 'Vérifiée automatiquement (non revue par un juriste) : identifiant officiel, extrait verbatim, date, structure et cohérence vérifiés (ADR-960).',
    'anomaly_traceability' => 'Traçabilité à examiner : aucun identifiant d’article officiel (LEGIARTI, KALIARTI) ou date d’effet générique (:date).',
    'anomaly_traceability_check' => 'Retrouver l’article en vigueur et sa date d’effet réelle à la source officielle. Ce signal ne rend pas la règle invalide.',
    'anomaly_references_disagree' => 'Deux références donnent des valeurs différentes pour la même grandeur (:quantity) au :date.',
    'anomaly_references_disagree_check' => 'Vérifier la valeur officielle à cette date et l’usage de chaque référence (moteur qui la lit) avant de valider l’une ou l’autre.',
    'anomaly_quantity_min_wage_hourly' => 'salaire minimum horaire légal',
    'anomaly_grid_below_minimum' => 'Écart potentiel à examiner : :n échelon(s) sur :total de la grille en vigueur (effet :from) sont sous le minimum légal enregistré au :date (:floor €). Ce minimum peut lui-même être en relecture.',
    'anomaly_grid_structure' => 'Structure de la grille à vérifier : :n ligne(s) sur :total mêlent des montants d’ordres différents (annuel et mensuel lus comme une seule série ?). Ces lignes ne sont pas comparées au minimum légal.',
    'anomaly_grid_structure_check' => 'Relire le tableau de l’article source et la lecture qui en a été faite (colonnes, unités, ancienneté).',
    'anomaly_grid_below_minimum_check' => 'Une grille plus récente manque probablement pour cette population, ou le minimum légal de référence est lui-même à vérifier. Comparer à la même date, pour la même population.',
    // ADR-962.75
    'catalog_not_list' => "La liste des types doit être un tableau d'entrées.",
    'catalog_invalid' => 'Entrées invalides du catalogue : :entries.',
];
