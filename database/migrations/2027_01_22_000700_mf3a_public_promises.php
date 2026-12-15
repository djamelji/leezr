<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MF-3A (R-009, R-046) — the public site promises only what the product does.
 *
 *  - Three public help articles sell features withdrawn from the Company or never built (Workflows and automation
 *    templates, an API, plans adding workflows / AI / analytics / API, « tournées multi-points »). They are UNPUBLISHED,
 *    never deleted : their text stays for the phase-B rewrite (after the owner decisions OD-01, OD-02, OD-15).
 *  - The logistics JobDomain described itself as « fleet management », a preview module nobody can buy.
 *
 * Targeted and reversible : only the published public articles of these slugs, and the description only while it still
 * has the seeded value (an edited description is left as is). New installs get the same state from the seed data.
 */
return new class extends Migration
{
    public const SLUGS = ['automatisation-des-workflows', 'les-plans-disponibles', 'les-modules-complementaires'];

    private const OLD_DESCRIPTION = 'Transport, fleet management, dispatch';

    private const NEW_DESCRIPTION = 'Transport, delivery, shipments';

    public function up(): void
    {
        DB::table('documentation_articles')->where('audience', 'public')->whereIn('slug', self::SLUGS)
            ->where('is_published', true)->update(['is_published' => false, 'updated_at' => now()]);
        DB::table('jobdomains')->where('key', 'logistique')->where('description', self::OLD_DESCRIPTION)
            ->update(['description' => self::NEW_DESCRIPTION, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('documentation_articles')->where('audience', 'public')->whereIn('slug', self::SLUGS)
            ->where('is_published', false)->update(['is_published' => true, 'updated_at' => now()]);
        DB::table('jobdomains')->where('key', 'logistique')->where('description', self::NEW_DESCRIPTION)
            ->update(['description' => self::OLD_DESCRIPTION, 'updated_at' => now()]);
    }
};
