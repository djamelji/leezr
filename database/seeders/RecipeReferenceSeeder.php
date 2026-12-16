<?php

namespace Database\Seeders;

use App\Console\Recipe\RecipeDatabaseGuard;
use Illuminate\Database\Seeder;

/**
 * R0 (ChatGPT, 2026-12-16) — the REFERENCE dataset of the browser recipes, built FROM AN EMPTY DATABASE.
 *
 *   scripts/recipe/reference-env.sh --defaults-file=<cnf> --from-empty --clone=leezr_recipe_<name>
 *
 * Runs after the ordinary local seed (DatabaseSeeder in APP_ENV=local) and declares every profile the reference
 * journeys use, by STABLE keys (emails, codes, jobdomain keys) : the specs look the ids up, never hard-code them.
 * Deterministic and idempotent (upserts by those keys). Fictitious companies and people only ; no external secret.
 *
 * Refused — before writing anything — unless the live connection is a MARKED recipe clone (RecipeDatabaseGuard :
 * never APP_ENV=production, never a known DEV / production database, never an unmarked base). This is what keeps a
 * recipe seeder from ever running on the shared DEV or on PROD by mistake.
 */
class RecipeReferenceSeeder extends Seeder
{
    public function run(): void
    {
        self::assertRecipeClone();

        foreach ($this->profiles() as $profile) {
            $this->call($profile);
        }
    }

    /** @throws \RuntimeException when the live database is not a marked recipe clone */
    public static function assertRecipeClone(): void
    {
        $verdict = app(RecipeDatabaseGuard::class)->assess('db:seed '.static::class);
        if (! $verdict['allowed']) {
            throw new \RuntimeException('RecipeReferenceSeeder refused : '.implode(' ; ', $verdict['reasons']));
        }
    }

    /** @return list<class-string<Seeder>> the reference profiles, in dependency order */
    protected function profiles(): array
    {
        return [
            Recipe\RecipePlatformProfile::class,   // trades : logistics functions, a fictitious trade, roles of every trade
            Recipe\RecipeLogisticsProfile::class,  // Leezr Logistics : HR / manager / employee profiles, pay, time, templates
            Recipe\RecipeIsolationProfile::class,  // Sec Recette, Beta Services
            Recipe\RecipeP2Profile::class,         // Transports Fictifs 59 + Platform operators (ADR-982)
            BillingRecetteSeeder::class,           // INV-RECETTE-OWNER + annexes, INV-RECETTE-V2(-LARGE)… (ADR-614 / ADR-632)
        ];
    }
}
