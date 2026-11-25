<?php

// C3.1 (ADR-907) — regularisations in payroll preparation
return [
    'already_processed' => 'Cette régularisation a déjà été traitée.',
    'run_closed' => 'Cette période de paie est validée ou exportée : choisissez une période encore ouverte.',
    'run_not_later' => 'Une régularisation s’intègre dans une période POSTÉRIEURE à la journée corrigée (jamais dans la période verrouillée).',
    'cannot_reopen' => 'Cette régularisation ne peut pas être remise à traiter (période déjà validée ou exportée).',
];
