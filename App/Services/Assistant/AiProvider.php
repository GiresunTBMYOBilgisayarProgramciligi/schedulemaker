<?php

namespace App\Services\Assistant;

use App\Exceptions\AiAssistantException;
use App\Core\Log;
use GuzzleHttp\Client;
use Psr\Http\Client\ClientInterface;

/**
 * Yapay zekâ servislerinin ortak akışı: soruyu gönderir, servisin istediği sorguları çalıştırıp sonuçlarını geri verir ve
 * son metni döndürür. Alt sınıflar yalnızca kendi servislerinin istek/cevap biçimini bilir.
 */
abstract class AiProvider
{
    /** Bir soru için servise en fazla kaç istek gönderilebileceği (her istekte birden çok sorgu olabilir) */
    public const MAX_ROUNDS = 8;
    /** Bir soruda çalıştırılabilecek toplam sorgu */
    public const MAX_TOOL_CALLS = 16;
    /** Bir sorunun toplam süresi (saniye) */
    public const TIME_LIMIT = 110;
    protected const REQUEST_TIMEOUT = 60;
    protected const MAX_OUTPUT_TOKENS = 16000;

    protected ClientInterface $http;

    public function __construct(#[\SensitiveParameter] protected string $apiKey, ?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client([
            'timeout' => self::REQUEST_TIMEOUT,
            'connect_timeout' => 10,
            'http_errors' => false,
            'allow_redirects' => false, // anahtar başka bir adrese taşınmasın
        ]);
    }

    /**
     * Anahtarın erişebildiği, sohbet için uygun modeller. Geçersiz anahtarda AiAssistantException fırlatır.
     *
     * @return array<int, array{id: string, label: string}>
     */
    abstract public function models(): array;

    /** @param array<int, array{role: string, text: string}> $messages */
    abstract protected function initialInput(array $messages): array;

    /** @param array<int, array{name: string, description: string, parameters: array}> $tools */
    abstract protected function request(string $model, string $system, array $input, array $tools): AiTurn;

    /** @param array<int, array{id: string, name: string, content: string, is_error: bool}> $results */
    abstract protected function toolResults(array $results): array;

    /**
     * @param array<int, array{role: string, text: string}> $messages Son mesaj kullanıcının sorusudur
     * @param callable(string, array): array{content: string, is_error: bool} $runTool
     * @throws AiAssistantException
     */
    final public function answer(string $model, string $system, array $messages, array $tools, callable $runTool): string
    {
        $input = $this->initialInput($messages);
        $deadline = microtime(true) + self::TIME_LIMIT;
        $toolCallCount = 0;

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            if (microtime(true) > $deadline) {
                throw new AiAssistantException('Cevap hazırlanırken süre doldu. Soruyu daraltarak tekrar deneyin.');
            }

            $turn = $this->request($model, $system, $input, $tools);
            if ($turn->toolCalls === []) {
                return trim($turn->text) !== ''
                    ? trim($turn->text)
                    : throw new AiAssistantException('Yapay zekâ boş cevap döndürdü. Soruyu tekrar gönderin.');
            }

            $toolCallCount += count($turn->toolCalls);
            if ($toolCallCount > self::MAX_TOOL_CALLS) {
                break;
            }
            $results = array_map(
                fn(array $call) => ['id' => $call['id'], 'name' => $call['name']] + $runTool($call['name'], $call['input']),
                $turn->toolCalls
            );
            array_push($input, ...$turn->replay, ...$this->toolResults($results));
        }

        throw new AiAssistantException('Bu soru çok fazla sorgu gerektirdi. Tek bir gün, hoca veya program için sormayı deneyin.');
    }

    /**
     * HTTP durum kodunu kullanıcının anlayacağı bir hataya çevirir. Servisin mesajı anahtarın bir parçasını
     * içerebildiği için kullanıcıya gösterilmez ve loglanmaz; yalnızca durum kodu ve hata türü loglanır.
     */
    protected function failure(int $status, ?string $code = null): AiAssistantException
    {
        Log::channel('system')->warning('Yapay zekâ servisi hata döndürdü', [
            'provider' => static::class,
            'http_status' => $status,
            'error_code' => $code !== null ? substr((string) preg_replace('/[^A-Za-z0-9_.-]/', '', $code), 0, 60) : null,
        ]);

        $quota = $code !== null && preg_match('/quota|billing|credit|spend_limit|usage_limit/', $code) === 1;

        return new AiAssistantException(match (true) {
            $status === 401 => 'API anahtarı geçersiz veya iptal edilmiş. Profil sayfanızdan anahtarı yenileyin.',
            $status === 402, $quota => 'Yapay zekâ hesabınızın kredisi veya kullanım hakkı bitmiş. Servisin sitesinden hesabınızı kontrol edin.',
            $status === 403 => 'API anahtarınızın bu işlem için izni yok.',
            $status === 404 => 'Seçtiğiniz modele erişilemiyor. Profil sayfanızdan başka bir model seçin.',
            $status === 429 => 'Yapay zekâ servisinin istek sınırına ulaşıldı. Bir dakika sonra tekrar deneyin.',
            $status >= 500 => 'Yapay zekâ servisi şu anda cevap veremiyor. Biraz sonra tekrar deneyin.',
            default => 'Yapay zekâ servisi isteği kabul etmedi. Profil sayfanızdan başka bir model seçmeyi deneyin.',
        });
    }

    protected function connectionFailure(): AiAssistantException
    {
        return new AiAssistantException('Yapay zekâ servisine ulaşılamadı veya cevap zamanında gelmedi. Biraz sonra tekrar deneyin.');
    }

    protected function refused(): AiAssistantException
    {
        return new AiAssistantException('Yapay zekâ servisi bu soruyu cevaplamayı reddetti. Soruyu farklı bir şekilde sormayı deneyin.');
    }

    protected function truncated(): AiAssistantException
    {
        return new AiAssistantException('Cevap çok uzun olduğu için yarıda kesildi. Soruyu daraltarak tekrar deneyin.');
    }
}
