<?php

namespace App\Enums;

/**
 * Program asistanının kullanabileceği yapay zekâ servisleri.
 */
enum AiProviderType: string
{
    case CLAUDE = 'claude';
    case GEMINI = 'gemini';
    case OPENAI = 'openai';

    public function label(): string
    {
        return match ($this) {
            self::CLAUDE => 'Claude (Anthropic)',
            self::GEMINI => 'Gemini (Google)',
            self::OPENAI => 'OpenAI (ChatGPT)',
        };
    }

    /**
     * Kullanıcının API anahtarını oluşturacağı sayfa.
     */
    public function keyUrl(): string
    {
        return match ($this) {
            self::CLAUDE => 'https://platform.claude.com/settings/keys',
            self::GEMINI => 'https://aistudio.google.com/apikey',
            self::OPENAI => 'https://platform.openai.com/api-keys',
        };
    }
}
