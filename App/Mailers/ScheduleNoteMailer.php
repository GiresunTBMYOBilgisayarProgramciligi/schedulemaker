<?php

namespace App\Mailers;

use App\Core\Mailer;
use App\Core\View;
use App\Enums\ScheduleNoteStatus;
use App\Models\ScheduleNote;
use App\Models\User;
use Exception;
use function App\Helpers\appUrl;

class ScheduleNoteMailer extends Mailer
{
    /**
     * Akademisyene not durumu güncellemesini e-posta ile gönderir.
     * 
     * @param ScheduleNote $note
     * @param User $lecturer
     * @param User $editor
     * @return bool
     */
    public function sendStatusFeedbackEmail(ScheduleNote $note, User $lecturer, User $editor): bool
    {
        try {
            if (empty($lecturer->mail)) {
                return false;
            }

            // Görüldü veya Beklemede durumlarında e-posta bildirimi gönderilmez
            if ($note->status === ScheduleNoteStatus::READ->value || $note->status === ScheduleNoteStatus::PENDING->value) {
                return false;
            }

            $this->resetMailerState();
            $this->mailer->addAddress($lecturer->mail, $lecturer->getFullName());
            $this->mailer->Subject = 'Ders Programı İstek Durumu: ' . $note->getStatusEnum()->getLabel();

            $body = View::renderEmail('schedule_note_feedback', [
                'note'     => $note,
                'lecturer' => $lecturer,
                'editor'   => $editor
            ]);

            $this->mailer->Body = $body;

            return $this->send();
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Eklenen veya değiştirilen program notunu, notu görebilen kullanıcıya e-posta ile bildirir.
     *
     * @param string $path Notun görülebildiği site içi sayfa
     */
    public function sendNoteAddedEmail(User $recipient, ScheduleNote $note, User $lecturer, User $author, bool $isUpdate, string $path): bool
    {
        try {
            if (empty($recipient->mail)) {
                return false;
            }

            $this->resetMailerState();
            $this->mailer->addAddress($recipient->mail, $recipient->getFullName());
            $this->mailer->Subject = ($isUpdate ? 'Program Notu Güncellendi: ' : 'Yeni Program Notu: ') . $lecturer->getFullName();
            $this->mailer->Body = View::renderEmail('schedule_note_added', [
                'recipient' => $recipient,
                'note'      => $note,
                'lecturer'  => $lecturer,
                'author'    => $author,
                'isUpdate'  => $isUpdate,
                'noteUrl'   => appUrl() . $path,
            ]);

            return $this->send();
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Akademisyene notunun silindiğini e-posta ile bildirir.
     */
    public function sendNoteDeletedEmail(ScheduleNote $note, User $lecturer, User $deletedBy): bool
    {
        try {
            if (empty($lecturer->mail)) {
                return false;
            }

            $this->resetMailerState();
            $this->mailer->addAddress($lecturer->mail, $lecturer->getFullName());
            $this->mailer->Subject = 'Ders Programı Notunuz Silindi';

            $body = View::renderEmail('schedule_note_deleted', [
                'note'      => $note,
                'lecturer'  => $lecturer,
                'deletedBy' => $deletedBy
            ]);

            $this->mailer->Body = $body;

            return $this->send();
        } catch (Exception $e) {
            return false;
        }
    }
}
