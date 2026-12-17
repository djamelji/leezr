<?php

namespace App\Core\Home;

/**
 * R2.3 Q1 — a home contribution (priority or decision provider) says whether it is a SOURCE for this viewer : its own
 * gate, the one its priorities() / decisions() apply. The home renders a block only for a viewer with a source
 * (HomeSources), never an empty card for a right the viewer does not have.
 */
interface HomeSource
{
    public function appliesTo(HomeContext $ctx): bool;
}
