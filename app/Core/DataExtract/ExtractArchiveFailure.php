<?php

namespace App\Core\DataExtract;

/**
 * ADR-974.4 (P1c-5.5) — the archive ITSELF can no longer be written (a volume not created / closed, an incomplete write,
 * ENOSPC, an absolute limit) : fatal to the whole attempt — never reported as one dataset's error (the archive would no
 * longer be trustworthy). Nothing is published.
 */
class ExtractArchiveFailure extends \RuntimeException {}
