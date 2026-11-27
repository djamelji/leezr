<?php

namespace App\Modules\Workforce\Conventions\Extraction;

use App\Core\Ai\AiGatewayManager;
use App\Core\Ai\Adapters\NullAiAdapter;
use App\Core\Ai\DTOs\AiCapability;
use App\Core\Workforce\ConventionCollectiveRule;

/**
 * ADR-916 — OPTIONAL assisted extraction through the existing AI gateway, for an article the deterministic extractors
 * could not read. Off unless configured (`conventions.extraction.ai`) and a completion provider is active. Its output
 * is treated exactly like the deterministic one : every excerpt must be found verbatim in the article (else rejected),
 * nothing is validated, the legal reviewer decides.
 */
final class AiProvisionExtractor
{
    public static function enabled(): bool
    {
        return (bool) config('conventions.extraction.ai') && ! (AiGatewayManager::adapterForCapability(AiCapability::Completion) instanceof NullAiAdapter);
    }

    /** @return list<array<string, mixed>> */
    public static function propose(string $text, array $topics): array
    {
        if (! self::enabled()) {
            return [];
        }
        $types = implode(', ', ConventionCollectiveRule::RULE_TYPES);
        $prompt = "Tu lis un article officiel de convention collective française. Extrais UNIQUEMENT les dispositions chiffrées explicitement écrites "
            ."(congés, préavis, période d'essai, majorations, repos, salaires minimaux, classifications). Réponds par un tableau JSON, sans texte autour, "
            ."d'objets {\"domain\":\"workforce|workforce_leave|workforce_payroll|workforce_contract\",\"rule_type\":\"un de : {$types}\",\"rule_key\":\"snake_case\","
            ."\"value\":{...},\"excerpts\":[\"citation exacte de l'article\"]}. Si rien n'est explicite, réponds []. N'invente aucune valeur.\n\nThèmes : "
            .implode(', ', $topics)."\n\nArticle :\n".mb_substr($text, 0, 12000);
        $res = AiGatewayManager::adapterForCapability(AiCapability::Completion)->complete($prompt, ['max_tokens' => 2000, 'temperature' => 0]);
        $items = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $res->text)), true);

        return collect(is_array($items) ? $items : [])->filter(fn ($i) => is_array($i) && in_array($i['rule_type'] ?? null, ConventionCollectiveRule::RULE_TYPES, true)
            && ! empty($i['rule_key']) && isset($i['value']) && ! empty($i['excerpts']))
            ->map(fn ($i) => ['domain' => (string) ($i['domain'] ?? 'workforce'), 'rule_type' => $i['rule_type'], 'rule_key' => 'ai.'.ProvisionExtractors::slug((string) $i['rule_key']),
                'value' => (array) $i['value'], 'excerpts' => array_values((array) $i['excerpts']), 'confidence' => 0.5, 'extractor' => 'ai_v1'])->values()->all();
    }
}
