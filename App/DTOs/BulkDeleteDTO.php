<?php

namespace App\DTOs;

/**
 * Toplu silme isteği verilerini taşıyan kesin tipli DTO.
 */
readonly class BulkDeleteDTO
{
    /**
     * @param int[] $ids Silinecek kayıt ID'leri
     * @param array<string, bool> $options Silme seçenekleri (örn. ['with_lessons' => true])
     */
    public function __construct(
        public array $ids = [],
        public array $options = []
    ) {
    }

    /** Seçenek işaretli mi? */
    public function option(string $name): bool
    {
        return !empty($this->options[$name]);
    }

    /**
     * @param array $data
     * @return self
     */
    public static function fromArray(array $data): self
    {
        $ids = array_map('intval', (array)($data['ids'] ?? []));
        $options = [];
        foreach ((array)($data['options'] ?? []) as $name => $value) {
            if (is_string($name)) {
                $options[$name] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }
        }
        return new self(ids: $ids, options: $options);
    }

    public function toArray(): array
    {
        return [
            'ids' => $this->ids,
            'options' => $this->options,
        ];
    }
}
