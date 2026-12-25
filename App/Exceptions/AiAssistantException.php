<?php

namespace App\Exceptions;

/**
 * Program asistanında kullanıcıya gösterilebilecek hata (geçersiz anahtar, biten kredi, zaman aşımı vb.).
 * Mesaj API anahtarını veya servisin ham cevabını içermemelidir.
 */
class AiAssistantException extends AppException
{
}
