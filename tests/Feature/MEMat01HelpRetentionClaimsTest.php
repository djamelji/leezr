<?php

namespace Tests\Feature;

use Database\Seeders\HelpCenterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * M-E MAT-01 (P0) — the help centre no longer promises an automatic deletion after 90 days, a guaranteed complete
 * deletion, or a self-service deletion. Fresh installs get the neutral wording from the seed sources; existing
 * content is corrected by a targeted migration that never overwrites an independently edited article.
 */
class MEMat01HelpRetentionClaimsTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = 'migrations/2027_01_22_000600_me_mat01_help_data_retention_claims.php';

    private function migration(): object
    {
        return require database_path(self::FILE);
    }

    private function article(string $slug, string $audience = 'public'): object
    {
        return DB::table('documentation_articles')->where('slug', $slug)->where('audience', $audience)->first();
    }

    public function test_seeded_help_carries_no_unfounded_retention_claim(): void
    {
        $this->seed(HelpCenterSeeder::class);
        $all = DB::table('documentation_articles')->whereIn('audience', ['public', 'platform'])->get(['content', 'excerpt']);
        $text = $all->map(fn ($a) => $a->content.' '.$a->excerpt)->implode(' ');

        foreach (['suppression définitive', 'Suppression complète sur demande', 'Depuis votre espace (export, suppression)', 'pendant 90 jours', 'conservées 90 jours', 'rétention 90 jours'] as $claim)
            $this->assertStringNotContainsString($claim, $text, $claim);
        $this->assertStringContainsString('contactez le support Leezr', $this->article('politique-de-confidentialite')->content);
    }

    public function test_existing_content_is_corrected_an_edited_article_is_left_alone_and_down_restores_only_its_own(): void
    {
        $this->seed(HelpCenterSeeder::class);
        $passages = collect($this->migration()::passages());

        // DEV state : every article still carries the earlier seeded text
        foreach ($passages as [$slug, $audience, $field, $old, $new]) {
            $a = $this->article($slug, $audience);
            DB::table('documentation_articles')->where('id', $a->id)->update([$field => str_replace($new, $old, $a->{$field})]);
        }
        // … except one article edited independently by Platform (its passage reworded by an editor)
        $edited = $this->article('cycle-vie-client', 'platform');
        DB::table('documentation_articles')->where('id', $edited->id)->update(['content' => 'Texte rédigé par l\'équipe Platform.']);

        $this->migration()->up();
        $this->migration()->up(); // idempotent

        foreach ($passages->where(1, 'public') as [$slug, $audience, $field, $old, $new]) {
            $text = $this->article($slug, $audience)->{$field};
            $this->assertStringNotContainsString($old, $text);
            $this->assertStringContainsString($new, $text);
        }
        $this->assertSame('Texte rédigé par l\'équipe Platform.', $this->article('cycle-vie-client', 'platform')->content); // conflict reported, never overwritten

        $this->migration()->down();
        foreach ($passages->where(1, 'public') as [$slug, $audience, $field, $old])
            $this->assertStringContainsString($old, $this->article($slug, $audience)->{$field});
        $this->assertSame('Texte rédigé par l\'équipe Platform.', $this->article('cycle-vie-client', 'platform')->content);
    }
}
