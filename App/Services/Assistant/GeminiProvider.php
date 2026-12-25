<?php

namespace App\Services\Assistant;

/**
 * Gemini (Google) — Interactions API. Sohbet Google tarafında saklanmaz (store: false).
 */
class GeminiProvider extends HttpAiProvider
{
    private const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

    protected function headers(): array
    {
        return ['x-goog-api-key' => $this->apiKey, 'Api-Revision' => '2026-05-20'];
    }

    protected function label(): string
    {
        return 'Gemini';
    }

    public function models(): array
    {
        $models = [];
        foreach ($this->send('GET', self::BASE_URL . '/models?pageSize=1000')->models ?? [] as $model) {
            // Ses, görüntü ve gömme (embedding) modelleri sorgu çalıştıramaz
            $id = (string) preg_replace('#^models/#', '', (string) ($model->name ?? ''));
            if (
                str_starts_with($id, 'gemini-')
                && in_array('generateContent', $model->supportedGenerationMethods ?? [], true)
                && !preg_match('/image|tts|live|audio|embedding|computer|robotics|omni/', $id)
            ) {
                $models[] = ['id' => $id, 'label' => ($model->displayName ?? '') ?: $id];
            }
        }
        usort($models, fn(array $a, array $b) => strnatcmp($b['id'], $a['id']));

        return $models;
    }

    protected function initialInput(array $messages): array
    {
        return array_map(fn(array $m) => [
            'type' => $m['role'] === 'user' ? 'user_input' : 'model_output',
            'content' => [['type' => 'text', 'text' => $m['text']]],
        ], $messages);
    }

    protected function request(string $model, string $system, array $input, array $tools): AiTurn
    {
        $response = $this->send('POST', self::BASE_URL . '/interactions', [
            'model' => $model,
            // Önbellek kendiliğinden çalışır; işlev listesi ve talimatların her istekte aynı olması yeterlidir
            'system_instruction' => $system,
            'input' => $input,
            // Parametresiz işlevde boş nesne şeması kabul edilmeyebilir; alan hiç gönderilmez
            'tools' => array_map(fn(array $tool) => ['type' => 'function'] + ((array) $tool['parameters']['properties'] === []
                ? array_diff_key($tool, ['parameters' => 0])
                : $tool), $tools),
            'generation_config' => ['max_output_tokens' => self::MAX_OUTPUT_TOKENS],
            'store' => false,
        ]);

        $status = $response->status ?? null;
        if ($status === 'incomplete') {
            throw $this->truncated();
        }
        if (!in_array($status, ['completed', 'requires_action'], true)) {
            throw $this->failure(null, is_string($status) ? $status : null);
        }

        $calls = [];
        $text = '';
        foreach ($response->steps ?? [] as $step) {
            if ($step->type === 'function_call') {
                // İç içe nesneler de diziye çevrilir
                $arguments = json_decode((string) json_encode($step->arguments ?? null), true);
                $calls[] = ['id' => $step->id, 'name' => $step->name, 'input' => is_array($arguments) ? $arguments : []];
            } elseif ($step->type === 'model_output') {
                foreach ($step->content ?? [] as $part) {
                    $text .= ($part->type ?? null) === 'text' ? $part->text : '';
                }
            }
        }

        return new AiTurn($calls, $text, $response->steps ?? [], [
            'input' => (int) ($response->usage->total_input_tokens ?? 0),
            'cached' => (int) ($response->usage->total_cached_tokens ?? 0),
            'output' => (int) ($response->usage->total_output_tokens ?? 0) + (int) ($response->usage->total_thought_tokens ?? 0),
        ]);
    }

    protected function toolResults(array $results): array
    {
        return array_map(fn(array $r) => [
            'type' => 'function_result',
            'call_id' => $r['id'],
            'name' => $r['name'],
            'result' => [['type' => 'text', 'text' => $r['content']]],
            'is_error' => $r['is_error'],
        ], $results);
    }

    /** Google geçersiz anahtarda bazı uçlarda 401 yerine 400 döndürür */
    protected function normalizeStatus(int $status, mixed $error): int
    {
        $message = is_object($error) && is_string($error->message ?? null) ? $error->message : '';

        return $status === 400 && str_contains($message, 'API key') ? 401 : $status;
    }
}
