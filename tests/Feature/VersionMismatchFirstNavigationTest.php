<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * ADR-948.1 — a version-mismatch flag left in sessionStorage must never abort the FIRST navigation of a page load
 * (the page already runs the current build) : aborting it kept the boot screen « Mise à jour en cours… » forever.
 */
class VersionMismatchFirstNavigationTest extends TestCase
{
    public function test_the_mismatch_guard_only_aborts_in_app_navigations(): void
    {
        $src = file_get_contents(resource_path('js/plugins/1.router/guards.js'));

        $this->assertStringContainsString("import { START_LOCATION } from 'vue-router'", $src);
        $this->assertMatchesRegularExpression('/beforeEach\(async \(to, from\) =>/', $src);

        $block = substr($src, strpos($src, "getItem('lzr:version-mismatch')"), 900);
        $this->assertStringContainsString("removeItem('lzr:version-mismatch')", $block, 'the flag is always consumed');
        $this->assertMatchesRegularExpression('/if \(from !== START_LOCATION\) \{.*?return false/s', $block, 'abort only after the first navigation');
        $this->assertSame(1, substr_count($block, 'return false'), 'no unconditional abort');
    }
}
