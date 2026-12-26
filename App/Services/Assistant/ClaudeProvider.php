<?php

namespace App\Services\Assistant;

use Anthropic\Client as AnthropicClient;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Closure;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Claude (Anthropic) — resmi PHP kütüphanesi ve Messages API.
 */
class ClaudeProvider extends AiProvider
{
    private AnthropicClient $client;

    public function __construct(#[\SensitiveParameter] string $apiKey, mixed ...$options)
    {
        parent::__construct($apiKey, ...$options);
        // Yeniden denemeyi kütüphane değil ortak sınıf yapar: kütüphane zaman aşımında da dener ve kalan süreyi bilmez
        $transporter = new class ($this->sendWithRetry(...)) implements ClientInterface {
            public function __construct(private Closure $send)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return ($this->send)($request);
            }
        };
        $this->client = new AnthropicClient(
            apiKey: $apiKey,
            baseUrl: 'https://api.anthropic.com',
            requestOptions: ['maxRetries' => 0, 'transporter' => $transporter],
            openTelemetry: false
        );
    }

    protected function label(): string
    {
        return 'Claude';
    }

    public function models(): array
    {
        $page = $this->call(fn() => $this->client->models->list(limit: 100));
        $models = [];
        foreach ($page->getItems() as $model) {
            $models[] = ['id' => $model->id, 'label' => $model->displayName];
        }

        return $models;
    }

    protected function initialInput(array $messages): array
    {
        return array_map(fn(array $m) => ['role' => $m['role'], 'content' => $m['text']], $messages);
    }

    protected function request(string $model, string $system, array $input, array $tools): AiTurn
    {
        $message = $this->call(fn() => $this->client->beta->messages->create(
            maxTokens: self::MAX_OUTPUT_TOKENS,
            messages: $input,
            model: $model,
            // Aynı sorunun ardışık istekleri için: konuşmanın sonuna kadar olan bölüm
            cacheControl: ['type' => 'ephemeral'],
            // Güvenlik filtresi zararsız bir soruyu reddederse servis soruyu yedek modelle yanıtlar
            fallbacks: 'default',
            // Farklı sorular için: işlev listesi + sabit talimatlar
            system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
            tools: array_map(fn(array $tool) => [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'inputSchema' => $tool['parameters'],
            ], $tools),
            betas: ['server-side-fallback-2026-07-01'],
        ));

        $stopReason = (string) $message->stopReason;
        if ($stopReason === 'refusal') {
            throw $this->refused();
        }
        if (in_array($stopReason, ['max_tokens', 'model_context_window_exceeded'], true)) {
            throw $this->truncated();
        }

        $calls = [];
        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'tool_use' && $stopReason === 'tool_use') {
                $calls[] = ['id' => $block->id, 'name' => $block->name, 'input' => (array) $block->input];
            } elseif ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        return new AiTurn($calls, $text, [['role' => 'assistant', 'content' => $message->content]], [
            // Claude önbellekten okunan ve önbelleğe yazılan tokenları ayrı sayar
            'input' => $message->usage->inputTokens + ($message->usage->cacheReadInputTokens ?? 0) + ($message->usage->cacheCreationInputTokens ?? 0),
            'cached' => $message->usage->cacheReadInputTokens ?? 0,
            'output' => $message->usage->outputTokens,
        ]);
    }

    protected function toolResults(array $results): array
    {
        return [['role' => 'user', 'content' => array_map(fn(array $r) => [
            'type' => 'tool_result',
            'toolUseID' => $r['id'],
            'content' => $r['content'],
            'isError' => $r['is_error'],
        ], $results)]];
    }

    private function call(callable $request): mixed
    {
        try {
            return $request();
        } catch (APIStatusException $e) {
            // Kredi bitince servis genel bir 400 hatası döndürür; ayırt edici olan yalnızca mesajdır
            $status = str_contains($e->getMessage(), 'credit balance') ? 402 : (int) $e->status;
            throw $this->failure($status, $e->getType());
        } catch (APIException $e) {
            throw $this->connectionFailure($e);
        }
    }
}
