<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * M-E MAT-01 (P0, public promise not kept). The help centre promised:
 *  - an automatic, definitive deletion 90 days after termination;
 *  - a complete deletion on request;
 *  - self-service deletion « depuis votre espace ».
 * No such engine exists; the product itself says « aucune suppression automatique ».
 *
 * The claims are replaced by the factual, neutral wording ruled by ChatGPT (2026-12-14). No retention period is
 * invented, no new delay is introduced, and no complete erasure is guaranteed; this is not a GDPR policy.
 *
 * Targeted and idempotent, and it preserves editorial work. The seeder never rewrites existing content, so DEV keeps
 * the seeded text. For each passage, scoped by article slug and audience:
 *  - the new text already there → nothing to do;
 *  - the expected old text there → replaced;
 *  - neither → the article was edited independently: the conflict is reported (log + console) and nothing is
 *    overwritten.
 * The database/seeders/data/help-center-*.php sources carry the same wording for new installs.
 */
return new class extends Migration
{
    private const NEUTRAL = "Des fonctionnalités d'export de données sont disponibles selon les droits et les conditions d'accès au compte. Pour toute demande concernant vos données personnelles, notamment leur effacement, contactez le support Leezr.";

    private const RESUBSCRIBE = "Contactez le support Leezr, qui vous indique les possibilités selon la situation de votre compte.";

    /** @return list<array{0: string, 1: string, 2: string, 3: string, 4: string}> slug, audience, field, old, new */
    public static function passages(): array
    {
        $n = self::NEUTRAL;

        return [
            ['changer-de-plan-ou-resilier', 'public', 'content',
                '<li><strong>Conservation des données</strong> — Après résiliation, votre compte reste en lecture seule pendant 90 jours. Vous pouvez exporter vos données. Passé 90 jours, suppression définitive.</li>',
                "<li><strong>Vos données</strong> — {$n}</li>"],
            ['changer-de-plan-ou-resilier', 'public', 'content',
                'aucun piège, aucun frais caché, et 90 jours pour récupérer vos données en cas de résiliation.',
                "aucun piège, aucun frais caché, et l'export de vos données reste disponible selon les conditions d'accès au compte."],
            ['changer-de-plan-ou-resilier', 'public', 'content',
                '<li><strong>Puis-je me réabonner après résiliation ?</strong> — Oui, pendant les 90 jours de conservation, vous réactivez et retrouvez toutes vos données.</li>',
                '<li><strong>Puis-je me réabonner après résiliation ?</strong> — '.self::RESUBSCRIBE.'</li>'],
            ['hebergement-et-conformite-rgpd', 'public', 'content',
                "droits d'accès, de rectification, de suppression et de portabilité exercables à tout moment.</li>",
                "droits d'accès, de rectification, d'effacement et de portabilité : pour toute demande, contactez le support Leezr.</li>"],
            ['hebergement-et-conformite-rgpd', 'public', 'content',
                '<li><strong>Souveraineté des données</strong> — Vous restez propriétaire de toutes vos données. Export intégral possible à tout moment. Suppression complète sur demande.</li>',
                "<li><strong>Souveraineté des données</strong> — Vous restez propriétaire de vos données. {$n}</li>"],
            ['hebergement-et-conformite-rgpd', 'public', 'content',
                '<li><strong>Comment exercer mon droit à la suppression ?</strong> — Depuis votre espace ou par demande au support. Les données personnelles sont effacées, les données comptables sont anonymisées conformément aux obligations légales.</li>',
                "<li><strong>Comment exercer mon droit à l'effacement ?</strong> — Contactez le support Leezr. Certaines données peuvent devoir être conservées pour respecter des obligations légales.</li>"],
            ['politique-de-confidentialite', 'public', 'content',
                'opposition (refuser certains traitements). Exercables depuis votre espace ou par demande au support.</li>',
                'opposition (refuser certains traitements). Pour toute demande, contactez le support Leezr.</li>'],
            ['politique-de-confidentialite', 'public', 'content',
                '<p>Vous connaissez vos droits : vos données vous appartiennent, elles ne sont ni vendues ni partagées, et vous pouvez les exporter ou les supprimer à tout moment.</p>',
                "<p>Vous connaissez vos droits : vos données vous appartiennent, elles ne sont ni vendues ni partagées. {$n}</p>"],
            ['politique-de-confidentialite', 'public', 'content',
                '<li><strong>Comment exercer mes droits RGPD ?</strong> — Depuis votre espace (export, suppression) ou par email au support. Délai maximal de traitement : 30 jours.</li>',
                "<li><strong>Comment exercer mes droits RGPD ?</strong> — {$n}</li>"],
            ['politique-de-confidentialite', 'public', 'content',
                "— Ses données personnelles sont supprimées sur demande. Les données d'expédition sont anonymisées pour les obligations comptables.</li>",
                '— Toute demande concernant ses données personnelles, notamment leur effacement, est à adresser au support Leezr.</li>'],
            ['comment-annuler-mon-abonnement', 'public', 'excerpt',
                'Résiliation en libre-service, sans frais. Données conservées 90 jours pour export.',
                "Résiliation en libre-service, sans frais. Export de vos données selon les conditions d'accès au compte."],
            ['comment-annuler-mon-abonnement', 'public', 'content',
                '<li><strong>90 jours en lecture seule</strong> — Après résiliation, connectez-vous pendant 90 jours pour consulter et exporter vos données (documents, membres, expéditions). Passé 90 jours, suppression définitive.</li>',
                "<li><strong>Vos données après résiliation</strong> — {$n}</li>"],
            ['comment-annuler-mon-abonnement', 'public', 'content',
                "<p>Votre abonnement est résilié sans frais, vous conservez l'accès en lecture pendant 90 jours pour récupérer vos données.</p>",
                "<p>Votre abonnement est résilié sans frais. Des fonctionnalités d'export de données sont disponibles selon les droits et les conditions d'accès au compte.</p>"],
            ['comment-annuler-mon-abonnement', 'public', 'content',
                '<li><strong>Puis-je me réabonner après résiliation ?</strong> — Oui, pendant les 90 jours vous réactivez et retrouvez tout. Après, il faut créer un nouveau compte.</li>',
                '<li><strong>Puis-je me réabonner après résiliation ?</strong> — '.self::RESUBSCRIBE.'</li>'],
            ['cycle-vie-client', 'platform', 'content',
                'Les données entrent en rétention 90 jours avant suppression définitive.',
                "Aucune suppression automatique des données n'est effectuée à la résiliation : une demande d'effacement est à traiter avec le support."],
        ];
    }

    public function up(): void
    {
        $this->apply(fn (array $p) => [$p[3], $p[4]]);
    }

    public function down(): void
    {
        $this->apply(fn (array $p) => [$p[4], $p[3]]); // restores only passages still carrying this migration's wording
    }

    private function apply(callable $direction): void
    {
        foreach (self::passages() as $p) {
            [$slug, $audience, $field] = $p;
            [$from, $to] = $direction($p);
            $article = DB::table('documentation_articles')->where('slug', $slug)->where('audience', $audience)->first(['id', $field]);
            if (! $article) {
                continue; // article absent (fresh install seeds the corrected text)
            }
            $text = (string) $article->{$field};
            if (str_contains($text, $to)) {
                continue; // already applied
            }
            if (! str_contains($text, $from)) {
                $msg = "MAT-01: article {$audience}/{$slug} ({$field}) was edited independently — passage not found, left as administered";
                Log::warning($msg);
                fwrite(STDERR, $msg.PHP_EOL);

                continue;
            }
            DB::table('documentation_articles')->where('id', $article->id)->update([$field => str_replace($from, $to, $text)]);
        }
    }
};
