<?php

// ADR-962.49 (F1) — server messages of platform billing
return [
    'approval' => [
        'missingContractedPrice' => 'Cette demande n\'a pas de prix contractuel enregistré : elle ne peut pas être approuvée sans prix établi. Confirmez d\'abord le prix de l\'abonnement (Facturation › Revue tarifaire).',
    ],
    // ADR-971 — payment disputes
    'dispute_not_lost' => 'Seul un litige perdu peut voir son montant récupérable passé en perte.',
    'dispute_no_claim' => 'Ce litige ne laisse aucun montant récupérable à passer en perte.',
    'dispute_double_loss' => 'Le passage en perte dépasserait le montant facturé, une fois déduits les avoirs et les pertes déjà constatées : revue humaine requise.',
    'dispute_currency_review' => 'La devise de règlement du litige diffère de celle de la facture : aucun taux n\'est inventé, revue humaine requise.',
    'dispute_claim_written_off' => 'Montant récupérable du litige passé en perte.',
];
