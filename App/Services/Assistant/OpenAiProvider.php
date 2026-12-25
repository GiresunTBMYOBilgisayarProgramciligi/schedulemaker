<?php

namespace App\Services\Assistant;

/**
 * OpenAI — Responses API. Sohbet OpenAI tarafında saklanmaz (store: false).
 */
class OpenAiProvider extends HttpAiProvider
{
    private const BASE_URL = 'https://api.openai.com/v1';

    protected function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->apiKey];
    }

    protected function label(): string
    {
        return 'OpenAI';
    }

    public function models(): array
    {
        $models = [];
        foreach ($this->send('GET', self::BASE_URL . '/models')->data ?? [] as $model) {
            // Yalnızca GPT-5 ve sonrası sohbet modelleri: ses, görüntü ve arama modelleri sorgu çalıştıramaz
            $id = (string) ($model->id ?? '');
            if (
                preg_match('/^gpt-([5-9]|[1-9]\d)([.-]|$)/', $id)
                && !preg_match('/audio|realtime|image|tts|transcribe|search|chat|codex|live/', $id)
                && empty($model->shutdown_date)
            ) {
                $models[] = ['id' => $id, 'label' => $id];
            }
        }
        usort($models, fn(array $a, array $b) => strnatcmp($b['id'], $a['id']));

        return $models;
    }

    protected function initialInput(array $messages): array
    {
        return array_map(fn(array $m) => ['role' => $m['role'], 'content' => $m['text']], $messages);
    }

    protected function request(string $model, string $system, array $input, array $tools): AiTurn
    {
        $response = $this->send('POST', self::BASE_URL . '/responses', [
            'model' => $model,
            'instructions' => $system,
            'input' => $input,
            'tools' => array_map(fn(array $tool) => ['type' => 'function', 'strict' => false] + $tool, $tools),
            'max_output_tokens' => self::MAX_OUTPUT_TOKENS,
            'store' => false,
            // Sunucuda saklanmadığı için düşünme adımları şifreli olarak alınıp geri gönderilir
            'include' => ['reasoning.encrypted_content'],
        ]);

        if (($response->status ?? null) === 'incomplete') {
            throw ($response->incomplete_details->reason ?? null) === 'content_filter' ? $this->refused() : $this->truncated();
        }
        if (($response->status ?? null) !== 'completed') {
            $code = $response->error->code ?? null;
            throw $this->failure(null, is_string($code) ? $code : null);
        }

        $calls = [];
        $text = '';
        foreach ($response->output ?? [] as $item) {
            if ($item->type === 'function_call') {
                $arguments = json_decode((string) $item->arguments, true);
                $calls[] = ['id' => $item->call_id, 'name' => $item->name, 'input' => is_array($arguments) ? $arguments : []];
            } elseif ($item->type === 'message') {
                foreach ($item->content ?? [] as $part) {
                    if ($part->type === 'refusal') {
                        throw $this->refused();
                    }
                    $text .= $part->type === 'output_text' ? $part->text : '';
                }
            }
        }

        return new AiTurn($calls, $text, $response->output ?? []);
    }

    protected function toolResults(array $results): array
    {
        return array_map(fn(array $r) => [
            'type' => 'function_call_output',
            'call_id' => $r['id'],
            'output' => $r['content'],
        ], $results);
    }
}
