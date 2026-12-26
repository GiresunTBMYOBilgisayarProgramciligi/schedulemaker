<?php

namespace Tests\Unit;

use App\Exceptions\AiAssistantException;
use App\Services\Assistant\AiProvider;
use App\Services\Assistant\AiTurn;
use App\Services\Assistant\ClaudeProvider;
use App\Services\Assistant\GeminiProvider;
use App\Services\Assistant\OpenAiProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Servislerin istek/cevap biçimleri. HTTP cevapları sahtedir, gerçek servise bağlanılmaz.
 */
class AiProviderTest extends TestCase
{
    private const KEY = 'test-anahtari-1234567890';
    private const TOOLS = [['name' => 'kayit_bul', 'description' => 'Arar', 'parameters' => [
        'type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query'], 'additionalProperties' => false,
    ]]];

    private array $sent = [];

    private function provider(string $class, array $responses): AiProvider
    {
        $this->sent = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        $client = new Client(['handler' => $stack, 'http_errors' => false]);

        return new $class(self::KEY, $client, [0, 0]);
    }

    private static function json(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    private function body(int $index): array
    {
        return json_decode((string) $this->sent[$index]['request']->getBody(), true);
    }

    private static function claudeMessage(string $stopReason, array $content): array
    {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'content' => $content,
            'stop_reason' => $stopReason, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    }

    /** Her servis için: sorgu isteyen cevap, son cevap */
    private static function turns(string $class): array
    {
        return match ($class) {
            ClaudeProvider::class => [
                self::claudeMessage('tool_use', [
                    ['type' => 'thinking', 'thinking' => '', 'signature' => 'imza=='],
                    ['type' => 'tool_use', 'id' => 'c1', 'name' => 'kayit_bul', 'input' => ['query' => 'Samet']],
                ]),
                self::claudeMessage('end_turn', [['type' => 'text', 'text' => 'Salı 09:00', 'citations' => null]]),
            ],
            OpenAiProvider::class => [
                ['status' => 'completed', 'output' => [
                    ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'imza=='],
                    ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'c1', 'name' => 'kayit_bul', 'arguments' => '{"query":"Samet"}'],
                ]],
                ['status' => 'completed', 'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Salı 09:00', 'annotations' => []]]]]],
            ],
            GeminiProvider::class => [
                ['status' => 'requires_action', 'steps' => [
                    ['type' => 'thought', 'signature' => 'imza=='],
                    ['type' => 'function_call', 'id' => 'c1', 'name' => 'kayit_bul', 'arguments' => ['query' => 'Samet'], 'signature' => 'imza2'],
                ]],
                ['status' => 'completed', 'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'Salı 09:00']]]]],
            ],
        };
    }

    public static function providers(): array
    {
        return ['claude' => [ClaudeProvider::class], 'openai' => [OpenAiProvider::class], 'gemini' => [GeminiProvider::class]];
    }

    #[DataProvider('providers')]
    public function testToolLoop(string $class): void
    {
        $provider = $this->provider($class, array_map(self::json(...), self::turns($class)));
        $calls = [];
        $answer = $provider->answer('model-x', 'Sistem', [
            ['role' => 'user', 'text' => 'Merhaba'], ['role' => 'assistant', 'text' => 'Buyurun'], ['role' => 'user', 'text' => 'Samet hoca?'],
        ], self::TOOLS, function (string $name, array $input) use (&$calls) {
            $calls[] = [$name, $input];
            return ['content' => '{"sonuclar":[]}', 'is_error' => false];
        });

        $this->assertSame('Salı 09:00', $answer);
        $this->assertSame([['kayit_bul', ['query' => 'Samet']]], $calls);
        $this->assertCount(2, $this->sent);

        // Anahtar yalnızca başlıkta gider
        $request = $this->sent[0]['request'];
        $this->assertStringContainsString(self::KEY, json_encode($request->getHeaders()));
        $this->assertStringNotContainsString(self::KEY, (string) $request->getUri());
        $this->assertStringNotContainsString(self::KEY, (string) $request->getBody());

        // İkinci istek ilkinin devamıdır: önceki mesajlar ve düşünme imzası bozulmadan, sorgu sonucu en sonda
        $listKey = $class === ClaudeProvider::class ? 'messages' : 'input';
        $first = $this->body(0)[$listKey];
        $second = $this->body(1)[$listKey];
        $this->assertSame($first, array_slice($second, 0, count($first)));
        $this->assertStringContainsString('imza==', json_encode($second));
        $last = json_encode(end($second));
        $this->assertStringContainsString('c1', $last);
        $this->assertStringContainsString('sonuclar', $last);
    }

    #[DataProvider('providers')]
    public function testEveryRequestCarriesTheFullToolList(string $class): void
    {
        $noParams = ['name' => 'donem', 'description' => 'Dönem', 'parameters' => ['type' => 'object', 'properties' => new \stdClass(), 'required' => [], 'additionalProperties' => false]];
        $this->provider($class, array_map(self::json(...), self::turns($class)))
            ->answer('m', 's', [['role' => 'user', 'text' => 'x']], [...self::TOOLS, $noParams], fn() => ['content' => '{}', 'is_error' => false]);
        foreach ([0, 1] as $request) {
            $this->assertSame(['kayit_bul', 'donem'], array_column($this->body($request)['tools'], 'name'));
        }
        $raw = (string) $this->sent[0]['request']->getBody();
        $this->assertStringNotContainsString('"properties":[]', $raw);
        if ($class === GeminiProvider::class) {
            $this->assertArrayNotHasKey('parameters', $this->body(0)['tools'][1]);
        }
    }

    public function testStaticPrefixIsMarkedForCaching(): void
    {
        $ask = function (string $class, string $model): array {
            $this->provider($class, [self::json(self::turns($class)[1])])->answer($model, 'Sabit', [['role' => 'user', 'text' => 'x']], self::TOOLS, fn() => []);
            return $this->body(0);
        };
        $claude = $ask(ClaudeProvider::class, 'claude-opus-5-6');
        $this->assertSame(['type' => 'text', 'text' => 'Sabit', 'cache_control' => ['type' => 'ephemeral']], $claude['system'][0]);
        $this->assertSame(['type' => 'ephemeral'], $claude['cache_control']);

        foreach (['gpt-5' => false, 'gpt-5-2025-08-07' => false, 'gpt-5.5-pro' => false, 'gpt-5.6' => true, 'gpt-5.10' => true, 'gpt-6' => true, 'gpt-6.2-sol' => true] as $model => $marked) {
            $body = $ask(OpenAiProvider::class, $model);
            $this->assertArrayNotHasKey('instructions', $body);
            $this->assertSame(['developer', 'Sabit'], [$body['input'][0]['role'], $body['input'][0]['content'][0]['text']]);
            $this->assertSame($marked, isset($body['input'][0]['content'][0]['prompt_cache_breakpoint']), $model);
            $this->assertSame(!$marked, isset($body['prompt_cache_key']), $model);
        }
    }

    #[DataProvider('providers')]
    public function testUsageIsSummedOverRequests(string $class): void
    {
        $usage = match ($class) {
            ClaudeProvider::class => ['input_tokens' => 10, 'cache_read_input_tokens' => 70, 'cache_creation_input_tokens' => 20, 'output_tokens' => 5],
            OpenAiProvider::class => ['input_tokens' => 100, 'input_tokens_details' => ['cached_tokens' => 70], 'output_tokens' => 5],
            GeminiProvider::class => ['total_input_tokens' => 100, 'total_cached_tokens' => 70, 'total_output_tokens' => 2, 'total_thought_tokens' => 3],
        };
        $provider = $this->provider($class, array_map(fn(array $turn) => self::json(['usage' => $usage] + $turn), self::turns($class)));
        $provider->answer('m', 's', [['role' => 'user', 'text' => 'x']], self::TOOLS, fn() => ['content' => '{}', 'is_error' => false]);
        $this->assertSame(['requests' => 2, 'input' => 200, 'cached' => 140, 'output' => 10], $provider->usage());
    }

    public function testConversationsAreNotStoredByProvider(): void
    {
        foreach ([OpenAiProvider::class, GeminiProvider::class] as $class) {
            $this->provider($class, [self::json(self::turns($class)[1])])->answer('m', 's', [['role' => 'user', 'text' => 'x']], self::TOOLS, fn() => []);
            $this->assertFalse($this->body(0)['store']);
        }
    }

    public function testEmptyObjectsSurviveReplay(): void
    {
        $turns = self::turns(GeminiProvider::class);
        $turns[0]['steps'][1]['arguments'] = new \stdClass();
        $this->provider(GeminiProvider::class, array_map(self::json(...), $turns))
            ->answer('m', 's', [['role' => 'user', 'text' => 'x']], self::TOOLS, fn() => ['content' => '{}', 'is_error' => false]);
        $this->assertStringContainsString('"arguments":{}', (string) $this->sent[1]['request']->getBody());
    }

    #[DataProvider('providers')]
    public function testEndlessToolCallsAreStopped(string $class): void
    {
        $provider = $this->provider($class, array_map(fn() => self::json(self::turns($class)[0]), range(1, 30)));
        try {
            $provider->answer('m', 's', [['role' => 'user', 'text' => 'x']], self::TOOLS, fn() => ['content' => '{}', 'is_error' => false]);
            $this->fail('Sınır uygulanmadı');
        } catch (AiAssistantException $e) {
            $this->assertStringContainsString('çok fazla sorgu', $e->getMessage());
        }
        $this->assertCount(AiProvider::MAX_ROUNDS, $this->sent);
    }

    #[DataProvider('providers')]
    public function testErrorsAreTranslatedWithoutLeakingProviderMessage(string $class): void
    {
        $cases = [
            [401, 'authentication_error', 'geçersiz'],
            [404, 'not_found_error', 'modele erişilemiyor'],
            [402, 'billing_error', 'kredisi'],
        ];
        foreach ($cases as [$status, $code, $expected]) {
            $body = ['type' => 'error', 'error' => ['type' => $code, 'code' => $code, 'message' => 'Incorrect key ' . self::KEY]];
            $this->assertFails($this->provider($class, [self::json($body, $status)]), $expected);
        }
        $request = new Request('POST', 'https://example.com');
        $this->assertFails($this->provider($class, [new ConnectException('x', $request), new ConnectException('x', $request), new ConnectException('x', $request)]), 'ulaşılamadı');
    }

    public function testTemporaryOverloadIsRetriedThenExplained(): void
    {
        $busy = fn() => self::json(['error' => ['code' => 'service_unavailable', 'message' => '']], 503);
        foreach ([ClaudeProvider::class => 'Claude', OpenAiProvider::class => 'OpenAI', GeminiProvider::class => 'Gemini'] as $class => $label) {
            $answer = $this->provider($class, [$busy(), $busy(), self::json(self::turns($class)[1])])
                ->answer('m', 's', [['role' => 'user', 'text' => 'x']], self::TOOLS, fn() => []);
            $this->assertSame('Salı 09:00', $answer);

            $this->assertFails($this->provider($class, [$busy(), $busy(), $busy()]), "$label: servisin sunucuları şu anda aşırı yoğun");
            $this->assertFails($this->provider($class, [$busy(), $busy(), $busy()]), '(Hata: HTTP 503');
        }
    }

    public function testTimeoutIsDistinguishedFromUnreachableService(): void
    {
        $timeout = new ConnectException('x', new Request('POST', 'https://example.com'), null, ['errno' => 28]);
        foreach (self::providers() as [$class]) {
            $this->assertFails($this->provider($class, [$timeout]), 'saniye içinde cevap vermedi');
            $this->assertCount(1, $this->sent, 'Zaman aşımında yeniden denenmemeli');
        }
    }

    public function testRequestIsCutWhenQuestionTimeRunsOut(): void
    {
        // Bağlantıyı kabul edip hiç cevap vermeyen sunucu
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $url = 'http://' . stream_socket_get_name($server, false);
        $provider = new class (self::KEY, null, [], 2, $url) extends AiProvider {
            public function __construct(string $key, ?Client $http, array $delays, int $limit, private string $url)
            {
                parent::__construct($key, $http, $delays, $limit);
            }
            public function models(): array
            {
                return [];
            }
            protected function initialInput(array $messages): array
            {
                return $messages;
            }
            protected function toolResults(array $results): array
            {
                return [];
            }
            protected function request(string $model, string $system, array $input, array $tools): AiTurn
            {
                try {
                    $this->sendWithRetry(new Request('GET', $this->url));
                } catch (ConnectException $e) {
                    throw $this->connectionFailure($e);
                }
                return new AiTurn([], 'cevap', []);
            }
        };
        $start = microtime(true);
        $this->assertFails($provider, 'süre doldu');
        $this->assertLessThan(4, microtime(true) - $start);
        fclose($server);
    }

    public function testQuotaErrorsOfEachProvider(): void
    {
        $this->assertFails($this->provider(OpenAiProvider::class, [self::json(['error' => ['type' => 'insufficient_quota', 'code' => 'credit_balance_exhausted', 'message' => '']], 429)]), 'kredisi');
        $this->assertFails($this->provider(OpenAiProvider::class, [self::json(['error' => ['type' => 'rate_limit_error', 'code' => 'rate_limit_exceeded', 'message' => '']], 429)]), 'istek sınırına');
        $this->assertFails($this->provider(GeminiProvider::class, [self::json(['error' => ['code' => 'quota_exceeded', 'message' => '']], 429)]), 'kredisi');
        $this->assertFails($this->provider(GeminiProvider::class, [self::json(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'API key not valid.']], 400)]), 'geçersiz');
        $this->assertFails($this->provider(ClaudeProvider::class, [self::json(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Your credit balance is too low']], 400)]), 'kredisi');
    }

    public function testRefusalAndTruncation(): void
    {
        $this->assertFails($this->provider(ClaudeProvider::class, [self::json(self::claudeMessage('refusal', []))]), 'reddetti');
        $this->assertFails($this->provider(ClaudeProvider::class, [self::json(self::claudeMessage('max_tokens', []))]), 'yarıda');
        $this->assertFails($this->provider(OpenAiProvider::class, [self::json(['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => []])]), 'yarıda');
        $this->assertFails($this->provider(OpenAiProvider::class, [self::json(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'no']]]]])]), 'reddetti');
        $this->assertFails($this->provider(GeminiProvider::class, [self::json(['status' => 'incomplete', 'steps' => []])]), 'yarıda');
    }

    public function testModelLists(): void
    {
        $claude = $this->provider(ClaudeProvider::class, [self::json(['data' => [
            ['type' => 'model', 'id' => 'claude-opus-5-6', 'display_name' => 'Claude Opus 5.6', 'created_at' => '2026-01-01T00:00:00Z'],
        ], 'has_more' => false, 'first_id' => null, 'last_id' => null])]);
        $this->assertSame([['id' => 'claude-opus-5-6', 'label' => 'Claude Opus 5.6']], $claude->models());

        $openAi = $this->provider(OpenAiProvider::class, [self::json(['data' => array_map(
            fn(string $id) => ['id' => $id, 'shutdown_date' => null],
            ['gpt-6.2-sol', 'gpt-4o', 'gpt-6-realtime', 'text-embedding-3', 'gpt-image-2', 'gpt-5']
        )])]);
        $this->assertSame(['gpt-6.2-sol', 'gpt-5'], array_column($openAi->models(), 'id'));

        $gemini = $this->provider(GeminiProvider::class, [self::json(['models' => [
            ['name' => 'models/gemini-3.8-flash', 'displayName' => 'Gemini 3.8 Flash', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/gemini-3.8-flash-image', 'displayName' => 'x', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/gemini-embedding-1', 'displayName' => 'x', 'supportedGenerationMethods' => ['embedContent']],
        ]])]);
        $this->assertSame([['id' => 'gemini-3.8-flash', 'label' => 'Gemini 3.8 Flash']], $gemini->models());
    }

    private function assertFails(AiProvider $provider, string $expected): void
    {
        try {
            $provider->answer('m', 's', [['role' => 'user', 'text' => 'x']], self::TOOLS, fn() => ['content' => '{}', 'is_error' => false]);
            $this->fail("Hata bekleniyordu: $expected");
        } catch (AiAssistantException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }
}
