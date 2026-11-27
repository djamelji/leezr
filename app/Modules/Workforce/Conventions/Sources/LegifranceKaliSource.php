<?php

namespace App\Modules\Workforce\Conventions\Sources;

use Illuminate\Support\Facades\Http;

/**
 * ADR-915 — Légifrance (DILA, PISTE API), KALI collection : refreshes the identity, versions and amendments of the
 * conventions ALREADY in the catalogue (by IDCC). It publishes texts, not structured values : it never returns
 * provisions, and activity codes are not part of KALI (they come from a published correspondence, snapshot source).
 *
 * Fail-closed : without credentials (secret, separate GO) it refuses. The payload mapping is defensive (unknown fields
 * are ignored) and must be checked against the live API once credentials are granted — until then it is exercised
 * only with recorded responses.
 */
final class LegifranceKaliSource implements ConventionSource
{
    public function __construct(private readonly array $config) {}

    public function name(): string
    {
        return 'legifrance';
    }

    public function available(): array
    {
        foreach (['oauth_url', 'api_url', 'client_id', 'client_secret'] as $k) {
            if (empty($this->config[$k])) {
                return ['ok' => false, 'reason' => 'credentials_missing'];
            }
        }

        return ['ok' => true, 'reason' => null];
    }

    public function fetch(string $marketKey, array $knownIdcc = []): iterable
    {
        if ($marketKey !== ($this->config['market_key'] ?? 'FR') || ! $this->available()['ok']) {
            return;
        }
        $token = Http::asForm()->timeout(20)->post($this->config['oauth_url'], [
            'grant_type' => 'client_credentials', 'client_id' => $this->config['client_id'], 'client_secret' => $this->config['client_secret'], 'scope' => 'openid',
        ])->throw()->json('access_token');

        foreach ($knownIdcc as $idcc) {
            $res = Http::withToken((string) $token)->acceptJson()->timeout(30)
                ->post(rtrim($this->config['api_url'], '/').'/consult/kaliContIdcc', ['id' => (string) $idcc]);
            if (! $res->successful()) {
                continue;
            }
            $c = $res->json() ?? [];
            $id = $c['id'] ?? null;
            if (! $id) {
                continue;
            }
            $versions = [['kind' => 'base', 'label' => (string) ($c['titre'] ?? $c['title'] ?? $idcc), 'source_ref' => (string) $id,
                'source_url' => 'https://www.legifrance.gouv.fr/conv_coll/id/'.$id, 'effective_from' => self::date($c['dateDebut'] ?? $c['dateDebutVersion'] ?? null),
                'effective_until' => null, 'published_on' => self::date($c['dateParution'] ?? null)]];
            foreach (($c['textesAttaches'] ?? $c['attachedTexts'] ?? []) as $t) {
                if (empty($t['id'])) {
                    continue;
                }
                $versions[] = ['kind' => 'amendment', 'label' => (string) ($t['titre'] ?? $t['title'] ?? $t['id']), 'source_ref' => (string) $t['id'],
                    'source_url' => 'https://www.legifrance.gouv.fr/conv_coll/id/'.$t['id'], 'effective_from' => self::date($t['dateDebut'] ?? $t['dateEffet'] ?? null),
                    'effective_until' => self::date($t['dateFin'] ?? null), 'published_on' => self::date($t['dateParution'] ?? $t['dateSignature'] ?? null)];
            }
            yield ['idcc' => (string) $idcc, 'title' => (string) ($c['titre'] ?? $c['title'] ?? $idcc), 'short_name' => null, 'source_ref' => (string) $id,
                'source_url' => 'https://www.legifrance.gouv.fr/conv_coll/id/'.$id, 'activity_criteria' => null, 'versions' => $versions, 'provisions' => []];
        }
    }

    /** dates arrive as Y-m-d or as epoch milliseconds */
    private static function date(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            return gmdate('Y-m-d', (int) ((int) $v / 1000));
        }

        return substr((string) $v, 0, 10);
    }
}
