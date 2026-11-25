<?php

// C3.1 (ADR-907) — regularisations in payroll preparation
return [
    'already_processed' => 'This regularisation has already been processed.',
    'run_closed' => 'This payroll period is validated or exported: choose a period still open.',
    'run_not_later' => 'A regularisation goes into a period LATER than the corrected day (never into the locked period).',
    'cannot_reopen' => 'This regularisation cannot be set back to « to process » (period already validated or exported).',
];
