<?php

namespace App\Services\Assistant;

use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientExceptionInterface;

/**
 * Resmi PHP kütüphanesi olmayan servisler için JSON isteği gönderen ortak sınıf.
 */
abstract class HttpAiProvider extends AiProvider
{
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
            $response = $this->sendWithRetry($request);
            $decoded = json_decode((string) $response->getBody());
        } catch (ClientExceptionInterface | \RuntimeException $e) {
            throw $this->connectionFailure($e);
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
