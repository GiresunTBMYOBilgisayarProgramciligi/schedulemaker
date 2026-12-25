<?php

namespace App\Services\Assistant;

use App\Core\Log;
use App\DTOs\AssistantQuestionDTO;
use App\Exceptions\ValidationException;
use App\Services\Assistant\Tools\AssistantToolSet;
use App\Services\Assistant\Tools\LecturerTools;
use App\Services\Assistant\Tools\PlanningTools;
use App\Services\Assistant\Tools\RecordTools;
use App\Services\Assistant\Tools\ScheduleTools;

/**
 * Yapay zekânın kullanabildiği bütün işlevlerin listesi. Liste her istekte servise gönderilir; soruya uygun işlevi
 * yapay zekâ seçip parametreleriyle ister, site denetleyip çalıştırır. Yapay zekâ veritabanına doğrudan erişmez.
 *
 * İşlevlerin açıklaması: docs/asistan_islevleri.md
 */
class AssistantTools
{
    /** @var class-string<AssistantToolSet>[] */
    private const TOOL_SETS = [RecordTools::class, ScheduleTools::class, LecturerTools::class, PlanningTools::class];

    /** @var array<string, array{description: string, properties: array, required: string[], handler: callable}> */
    private array $tools = [];
    private int $successfulQueries = 0;

    public function __construct(AssistantQuestionDTO $context)
    {
        foreach (self::TOOL_SETS as $class) {
            $this->tools += (new $class($context))->tools();
        }
    }

    /**
     * @return array<int, array{name: string, description: string, parameters: array}>
     */
    public function definitions(): array
    {
        return array_map(fn(string $name, array $tool) => [
            'name' => $name,
            'description' => $tool['description'],
            'parameters' => [
                'type' => 'object',
                // Parametresiz işlevde [] değil {} gönderilmelidir
                'properties' => $tool['properties'] ?: new \stdClass(),
                'required' => $tool['required'],
                'additionalProperties' => false,
            ],
        ], array_keys($this->tools), $this->tools);
    }

    /**
     * @return array{content: string, is_error: bool}
     */
    public function run(string $name, array $input): array
    {
        try {
            $result = ($this->tools[$name] ?? throw new ValidationException('Böyle bir işlev yok'))['handler']($input);
        } catch (ValidationException $e) {
            return ['content' => $e->getMessage(), 'is_error' => true];
        } catch (\Throwable $e) {
            Log::channel('system')->error('Asistan sorgusu çalıştırılamadı: ' . $e->getMessage(), ['tool' => $name, 'file' => $e->getFile(), 'line' => $e->getLine()]);
            return ['content' => 'Sorgu sistemde bir hata nedeniyle çalıştırılamadı.', 'is_error' => true];
        }

        $this->successfulQueries++;

        return ['content' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 'is_error' => false];
    }

    /** Cevap için programa hiç bakılmadıysa kullanıcı uyarılır */
    public function hasQueried(): bool
    {
        return $this->successfulQueries > 0;
    }
}
