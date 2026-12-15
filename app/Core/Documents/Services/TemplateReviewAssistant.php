<?php

namespace App\Core\Documents\Services;

use App\Core\Ai\AiGatewayManager;
use App\Core\Ai\AiRequestLog;
use App\Core\Ai\DTOs\AiCapability;
use App\Core\Documents\DocumentTemplate;
use Illuminate\Support\Str;

/**
 * MF-5 (plan §7) — the document editor's review assistant, on the EXISTING AI gateway (Ollama by default, no second
 * engine). It reads the template being edited (fields stay as their human labels, never data : no personal data is
 * sent) and returns SUGGESTIONS : possibly missing mentions, unclear wording, inconsistencies. It never edits the
 * template and never states a rule : every suggestion is labelled as an AI suggestion to be checked, the person
 * decides (insert / ignore) and the legal review stays a human step (example_unvalidated → validated).
 */
final class TemplateReviewAssistant
{
    public const MODULE_KEY = 'documents.template_review';

    private const KINDS = ['missing', 'wording', 'consistency'];

    public function available(): bool
    {
        $adapter = AiGatewayManager::adapterForCapability(AiCapability::Completion);

        return $adapter->key() !== 'null' && $adapter->isAvailable();
    }

    /**
     * @param  array{name?: string, kind?: string, audience?: string}  $context  what the document is (no personal data)
     * @return list<array{kind: string, title: string, detail: string, proposed_text: ?string}>
     */
    public function review(DocumentTemplate $template, array $fieldLabels, array $context, ?int $companyId, int $actorId): array
    {
        $adapter = AiGatewayManager::adapterForCapability(AiCapability::Completion);
        if ($adapter->key() === 'null' || ! $adapter->isAvailable()) {
            throw new \DomainException(__('The review assistant is not available.'));
        }

        $prompt = $this->prompt($this->plainText($template, $fieldLabels), $context);
        $started = microtime(true);
        $log = ['capability' => 'completion', 'company_id' => $companyId, 'module_key' => self::MODULE_KEY, 'metadata' => ['template_id' => $template->id, 'actor_id' => $actorId]];
        try {
            $res = $adapter->complete($prompt, ['max_tokens' => 900, 'temperature' => 0.2]);
            AiRequestLog::query()->create($log + ['provider' => $res->provider ?: $adapter->key(), 'model' => $res->model, 'input_tokens' => 0, 'output_tokens' => $res->tokensUsed,
                'latency_ms' => (int) round((microtime(true) - $started) * 1000), 'status' => 'success']);
        } catch (\Throwable $e) {
            AiRequestLog::query()->create($log + ['provider' => $adapter->key(), 'model' => '', 'status' => 'error', 'error_message' => Str::limit($e->getMessage(), 200, '')]);
            throw new \DomainException(__('The review assistant did not answer. Try again later.'));
        }

        return $this->parse($res->text);
    }

    /** The template as plain text, the fields shown by their human label (« [Nom du salarié] »), never a value. */
    public function plainText(DocumentTemplate $template, array $fieldLabels): string
    {
        $parts = [];
        foreach (['header_html' => 'EN-TÊTE', 'body_html' => 'CORPS', 'footer_html' => 'PIED DE PAGE'] as $col => $label) {
            $html = (string) ($template->{$col} ?? '');
            if (trim(strip_tags($html)) === '') {
                continue;
            }
            $html = preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', fn ($m) => '['.($fieldLabels[$m[1]] ?? $m[1]).']', $html) ?? $html;
            $html = preg_replace('#</(p|h[1-6]|li|tr|div)>|<br\s*/?>#i', "\n", $html) ?? $html;
            $parts[] = "## {$label}\n".trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return Str::limit(implode("\n\n", $parts), 12000, '…');
    }

    private function prompt(string $text, array $context): string
    {
        $what = trim(implode(' · ', array_filter([$context['name'] ?? null, $context['kind'] ?? null, $context['audience'] ?? null])));

        return <<<PROMPT
        Tu relis un MODÈLE de document RH français ({$what}). Les champs entre crochets seront remplis automatiquement.
        Propose au plus 6 remarques utiles pour améliorer ce modèle : mentions qui semblent manquer, formulations peu
        claires, incohérences. Règles : n'invente aucune règle juridique ; ne cite un article de loi que si tu en es
        certain ; formule chaque remarque comme un point à vérifier ; aucune donnée personnelle.
        Réponds UNIQUEMENT par un tableau JSON, sans texte autour, de la forme :
        [{"kind":"missing|wording|consistency","title":"…","detail":"…","proposed_text":"texte à insérer ou null"}]

        MODÈLE :
        {$text}
        PROMPT;
    }

    /** Tolerant parse : the first JSON array in the answer, only well-formed items, sizes bounded. */
    public function parse(string $answer): array
    {
        if (! preg_match('/\[.*\]/s', $answer, $m)) {
            return [];
        }
        $items = json_decode($m[0], true);
        if (! is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $it) {
            if (! is_array($it) || ! is_string($it['title'] ?? null) || trim($it['title']) === '') {
                continue;
            }
            $out[] = [
                'kind' => in_array($it['kind'] ?? null, self::KINDS, true) ? $it['kind'] : 'wording',
                'title' => Str::limit(trim(strip_tags($it['title'])), 160, '…'),
                'detail' => Str::limit(trim(strip_tags((string) ($it['detail'] ?? ''))), 600, '…'),
                'proposed_text' => is_string($it['proposed_text'] ?? null) && trim($it['proposed_text']) !== '' && strtolower(trim($it['proposed_text'])) !== 'null'
                    ? Str::limit(trim(strip_tags($it['proposed_text'])), 1500, '…') : null,
            ];
            if (count($out) === 6) {
                break;
            }
        }

        return $out;
    }
}
