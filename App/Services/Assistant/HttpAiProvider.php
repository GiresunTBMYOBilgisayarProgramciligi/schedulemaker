<?php

namespace App\Services\Assistant;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;

/**
 * Resmi PHP kütüphanesi olmayan servisler için JSON isteği gönderen ortak sınıf.
 */
abstract class HttpAiProvider extends AiProvider
{
    /** Servis geçici olarak yoğunken tekrar denemeden önce beklenecek süreler (saniye) */
    private const RETRY_DELAYS = [1, 3];

    /** @param int[] $retryDelays */
    public function __construct(#[\SensitiveParameter] string $apiKey, ?ClientInterface $http = null, private array $retryDelays = self::RETRY_DELAYS)
    {
        parent::__construct($apiKey, $http);
    }

    /** @return array<string, string> Anahtarı taşıyan başlıklar (anahtar adrese yazılmaz) */
    abstract protected function headers(): array;

    /**
     * Cevap nesne olarak çözülür: boş {} değerleri geri gönderilirken [] olmamalıdır.
     */
    protected function send(string $method, string $url, ?array $body = null): \stdClass
    {
        $request = new Request(
            $method,
            $url,
            $this->headers() + ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );

        try {
            $response = $this->http->sendRequest($request);
            foreach ($this->retryDelays as $delay) {
                if ($response->getStatusCode() < 500) {
                    break;
                }
                sleep($delay);
                $response = $this->http->sendRequest($request);
            }
            $decoded = json_decode((string) $response->getBody());
        } catch (ClientExceptionInterface | \RuntimeException $e) {
            $timedOut = $e instanceof ConnectException && ($e->getHandlerContext()['errno'] ?? null) === 28; // CURLE_OPERATION_TIMEDOUT
            throw $this->connectionFailure($timedOut);
        }

        $status = $response->getStatusCode();
        if ($status !== 200) {
            $error = $decoded->error ?? null;
            $code = is_object($error) ? ($error->code ?? $error->type ?? $error->status ?? null) : null;
            // Google eski uçlarda sayısal code ve metin status döndürür
            $code = is_int($code) ? ($error->status ?? null) : $code;
            throw $this->failure($this->normalizeStatus($status, $error), is_string($code) ? $code : null);
        }
        if (!$decoded instanceof \stdClass) {
            throw $this->connectionFailure();
        }

        return $decoded;
    }

    /** Servisin durum kodunu ortak anlama çevirir (gerekiyorsa alt sınıf ezer) */
    protected function normalizeStatus(int $status, mixed $error): int
    {
        return $status;
    }
}
