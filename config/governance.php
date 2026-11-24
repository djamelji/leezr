<?php

return [
    // ADR-897 — four-eyes rule for Platform publications (Market rules) : the operator who proposed a version can not
    // validate it himself. On by default ; a single-operator installation may turn it off explicitly.
    'four_eyes' => (bool) env('PLATFORM_FOUR_EYES', true),
];
