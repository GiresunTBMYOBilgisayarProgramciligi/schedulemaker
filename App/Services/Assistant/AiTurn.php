<?php

namespace App\Services\Assistant;

/**
 * Yapay zekâ servisinin tek bir cevabı: ya sorgu istekleri ($toolCalls) ya da son metin ($text).
 */
readonly class AiTurn
{
    /**
     * @param array<int, array{id: string, name: string, input: array}> $toolCalls
     * @param array $replay Servisin cevabı; sohbet geçmişine değiştirilmeden eklenir (düşünme imzaları bozulmamalı)
     */
    public function __construct(
        public array $toolCalls,
        public string $text,
        public array $replay
    ) {
    }
}
