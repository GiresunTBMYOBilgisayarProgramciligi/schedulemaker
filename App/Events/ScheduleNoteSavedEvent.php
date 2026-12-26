<?php

namespace App\Events;

use App\Models\ScheduleNote;
use App\Models\User;

/**
 * Program notu eklendi veya metni değişti.
 */
class ScheduleNoteSavedEvent
{
    public function __construct(
        public ScheduleNote $note,
        public User $lecturer,
        public User $author,
        public bool $isUpdate
    ) {
    }
}
