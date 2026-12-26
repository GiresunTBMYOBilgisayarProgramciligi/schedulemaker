<?php

namespace App\Listeners;

use App\Core\Log;
use App\Events\ScheduleNoteSavedEvent;
use App\Models\User;
use App\Notifications\NoteAddedNotification;
use App\Policies\ScheduleNotePolicy;
use App\Policies\UserPolicy;
use App\Repositories\ScheduleNoteRepository;
use App\Services\Notification\NotificationService;
use Throwable;

/**
 * Program notu eklenince veya değişince, notu görebilen herkese bildirir: hocanın programlarını düzenleyebilenler
 * ve not hocanın adına yazıldıysa hocanın kendisi. Notu yazana bildirim gitmez.
 */
class NotifyScheduleNoteSavedListener
{
    public function handle(ScheduleNoteSavedEvent $event): void
    {
        try {
            $notifications = new NotificationService();
            foreach ($this->recipients($event) as $recipient) {
                $notifications->notify($recipient, new NoteAddedNotification(
                    $event->note,
                    $event->lecturer,
                    $event->author,
                    $event->isUpdate,
                    $this->noteUrl($recipient, $event)
                ));
            }
        } catch (Throwable $e) {
            // Alıcılar bulunamasa da hocanın notu kaydedilmiş sayılır
            Log::channel('notification')->error("Not bildirimi gönderilemedi: {$e->getMessage()}", ['note_id' => $event->note->id, 'exception' => $e]);
        }
    }

    /**
     * @return array<int, User> [kullanıcı ID => kullanıcı]
     */
    private function recipients(ScheduleNoteSavedEvent $event): array
    {
        $policy = new ScheduleNotePolicy();
        $recipients = [$event->lecturer->id => $event->lecturer];
        foreach ((new ScheduleNoteRepository())->getNoteManagerCandidates() as $candidate) {
            if ($policy->canManageLecturerNotes($candidate, $event->lecturer->id)) {
                $recipients[$candidate->id] = $candidate;
            }
        }
        unset($recipients[$event->author->id]);

        return $recipients;
    }

    /**
     * Not hocanın profilinde görülür; profili göremeyen düzenleyici notu program düzenleme sayfasında görür.
     */
    private function noteUrl(User $recipient, ScheduleNoteSavedEvent $event): string
    {
        if ($recipient->id === $event->lecturer->id) {
            return '/admin/profile#notes';
        }
        $policy = new UserPolicy();
        if ($policy->before($recipient, 'view') || $policy->view($recipient, $event->lecturer)) {
            return "/admin/profile/{$event->lecturer->id}#notes";
        }

        return ($event->note->schedule_type === 'lesson' ? '/admin/editschedule' : '/admin/editexamschedule') . "?lecturer_id={$event->lecturer->id}";
    }
}
