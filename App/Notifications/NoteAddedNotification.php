<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Mailers\ScheduleNoteMailer;
use App\Models\ScheduleNote;
use App\Models\User;

/**
 * Bir hoca için program notu eklendi veya mevcut not değiştirildi.
 */
class NoteAddedNotification extends Notification
{
    /**
     * @param User $author Notu yazan; hocanın kendisi veya onun adına yazan düzenleyici
     * @param string $url Alıcının notu görebildiği sayfa (yetkisine göre değişir)
     */
    public function __construct(
        private readonly ScheduleNote $note,
        private readonly User $lecturer,
        private readonly User $author,
        private readonly bool $isUpdate,
        private readonly string $url
    ) {
    }

    public function type(): NotificationType
    {
        return NotificationType::NOTE_ADDED;
    }

    public function title(): string
    {
        return ($this->isUpdate ? 'Program notu güncellendi: ' : 'Yeni program notu: ') . $this->lecturer->getFullName();
    }

    public function body(): string
    {
        $text = "{$this->note->getContextLabel()} için not " . ($this->isUpdate ? 'güncellendi.' : 'eklendi.');

        return $this->author->id === $this->lecturer->id ? $text : "$text Yazan: {$this->author->getFullName()}";
    }

    public function url(): string
    {
        return $this->url;
    }

    public function sendMail(User $user): bool
    {
        return (new ScheduleNoteMailer())->sendNoteAddedEmail($user, $this->note, $this->lecturer, $this->author, $this->isUpdate, $this->url);
    }
}
