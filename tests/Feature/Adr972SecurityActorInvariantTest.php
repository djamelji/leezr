<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * ADR-972.2 — security_alerts.actor_id references platform_users : only a Platform surface (authenticated operator) may
 * pass an actorId to SecurityDetector::check. A Company detection passes null and puts the company user in the evidence.
 */
class Adr972SecurityActorInvariantTest extends TestCase
{
    public function test_only_platform_surfaces_name_a_security_actor(): void
    {
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($it as $file) {
            if (! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            if (! preg_match_all('/SecurityDetector::check\(([^;]*?)\);/s', $src, $m)) {
                continue;
            }
            foreach ($m[1] as $args) {
                // split the top-level arguments
                $parts = [];
                $depth = 0;
                $cur = '';
                foreach (str_split($args) as $ch) {
                    if (in_array($ch, ['(', '['], true)) {
                        $depth++;
                    } elseif (in_array($ch, [')', ']'], true)) {
                        $depth--;
                    }
                    if ($ch === ',' && $depth === 0) {
                        $parts[] = trim($cur);
                        $cur = '';

                        continue;
                    }
                    $cur .= $ch;
                }
                $parts[] = trim($cur);
                $actor = $parts[3] ?? 'null';
                $rel = str_replace(base_path().'/', '', $file->getPathname());
                if ($actor !== 'null' && ! str_contains($rel, '/Platform/')) {
                    $offenders[] = "{$rel}: actorId={$actor}";
                }
            }
        }
        $this->assertSame([], $offenders, 'A non-Platform caller names a security actor (company identity in a platform_users FK).');
    }
}
