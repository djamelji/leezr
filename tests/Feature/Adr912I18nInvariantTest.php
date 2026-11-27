<?php

namespace Tests\Feature;

use App\Core\Modules\ModuleRegistry;
use Tests\TestCase;

/**
 * ADR-912 U0 (UX-11, UX-12) — the Company and Platform screens never show a raw i18n key nor an English permission
 * label in French.
 *  - every literal key `t('a.b')` / `$t('a.b')` used by a component, drawer or page exists in fr AND en (a key with
 *    an inline default used to show the French default in English) ;
 *  - every Company permission has a translated label in fr AND en (the person file's « effective permissions »
 *    used to fall back to the humanized English key).
 */
class Adr912I18nInvariantTest extends TestCase
{
    private const LOCALES = ['fr', 'en'];

    private function locale(string $code): array
    {
        return json_decode(file_get_contents(base_path("resources/js/plugins/i18n/locales/{$code}.json")), true);
    }

    private function has(array $tree, string $key): bool
    {
        foreach (explode('.', $key) as $part) {
            if (! is_array($tree) || ! array_key_exists($part, $tree)) {
                return false;
            }
            $tree = $tree[$part];
        }

        return true;
    }

    public function test_no_raw_i18n_key_in_components_and_pages(): void
    {
        $files = [];
        foreach (['components', 'pages/company', 'pages/platform', 'layouts', 'core'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path("js/{$dir}"), \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->getExtension() === 'vue') {
                    $files[] = $f->getPathname();
                }
            }
        }
        $this->assertNotEmpty($files);

        $locales = array_combine(self::LOCALES, array_map(fn ($l) => $this->locale($l), self::LOCALES));
        $missing = [];
        foreach ($files as $file) {
            preg_match_all("/(?<![\\w.$])\\\$?t\\(\\s*'([a-zA-Z]\\w*(?:\\.\\w+)+)'(?!\\s*\\+)/", file_get_contents($file), $m);
            foreach (array_unique($m[1]) as $key) {
                foreach ($locales as $code => $tree) {
                    if (! $this->has($tree, $key)) {
                        $missing[] = str_replace(resource_path('js/'), '', $file)." → {$key} ({$code})";
                    }
                }
            }
        }

        $this->assertSame([], $missing, "Raw i18n keys would be displayed:\n".implode("\n", $missing));
    }

    public function test_every_company_permission_has_a_translated_label(): void
    {
        $keys = [];
        foreach (ModuleRegistry::definitions() as $manifest) {
            if ($manifest->scope !== 'company') {
                continue;
            }
            foreach ($manifest->permissions ?? [] as $p) {
                $keys[] = $p['key'];
            }
        }
        $this->assertNotEmpty($keys);

        $missing = [];
        foreach (self::LOCALES as $code) {
            $perms = $this->locale($code)['permissionCatalog']['permissions'] ?? [];
            foreach ($keys as $key) {
                if (empty($perms[$key]['label'])) {
                    $missing[] = "{$key} ({$code})";
                }
            }
        }

        $this->assertSame([], $missing, 'Company permissions without label: '.implode(', ', $missing));
    }
}
