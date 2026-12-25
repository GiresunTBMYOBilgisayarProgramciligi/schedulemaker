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
        // GPT-5.6 ve sonrasında sabit bölümün sonu işaretlenir; eski modeller işareti desteklemez, ortak anahtar kullanır
        $marksCache = preg_match('/^gpt-(\d+)(?:\.(\d+))?/', $model, $version) === 1
            && version_compare($version[1] . '.' . ($version[2] ?? 0), '5.6', '>=');
        // Talimatlar "instructions" alanında değil ilk mesajda gönderilir: yeni modeller o alanı önbelleğe almaz
        $instructions = ['role' => 'developer', 'content' => [
            ['type' => 'input_text', 'text' => $system] + ($marksCache ? ['prompt_cache_breakpoint' => ['mode' => 'explicit']] : []),
        ]];

        $response = $this->send('POST', self::BASE_URL . '/responses', [
            'model' => $model,
            'input' => [$instructions, ...$input],
            'tools' => array_map(fn(array $tool) => ['type' => 'function', 'strict' => false] + $tool, $tools),
            'max_output_tokens' => self::MAX_OUTPUT_TOKENS,
            'store' => false,
            // Sunucuda saklanmadığı için düşünme adımları şifreli olarak alınıp geri gönderilir
            'include' => ['reasoning.encrypted_content'],
        ] + ($marksCache ? [] : ['prompt_cache_key' => 'program-asistani']));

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

        return new AiTurn($calls, $text, $response->output ?? [], [
            'input' => (int) ($response->usage->input_tokens ?? 0),
            'cached' => (int) ($response->usage->input_tokens_details->cached_tokens ?? 0),
            'output' => (int) ($response->usage->output_tokens ?? 0),
        ]);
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
