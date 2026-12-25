<?php

namespace App\Services\Assistant;

/**
 * Yapay zekâ servisinin tek bir cevabı: ya sorgu istekleri ($toolCalls) ya da son metin ($text).
 */
readonly class AiTurn
{
    /**
     * @param array<int, array{id: string, name: string, input: array}> $toolCalls
     * @param array{input: int, cached: int, output: int} $usage input: önbellekten okunanlar dahil bütün girdi
     * @param array $replay Servisin cevabı; sohbet geçmişine değiştirilmeden eklenir (düşünme imzaları bozulmamalı)
     */
    public function __construct(
        public array $toolCalls,
        public string $text,
        public array $replay,
        public array $usage = ['input' => 0, 'cached' => 0, 'output' => 0]
    ) {
    }
}
