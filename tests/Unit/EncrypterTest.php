<?php

namespace Tests\Unit;

use App\Core\Encrypter;
use PHPUnit\Framework\TestCase;

class EncrypterTest extends TestCase
{
    public function testRoundTripAndRandomizedOutput(): void
    {
        $first = Encrypter::encrypt('gizli-anahtar', 'ai_key:1');
        $this->assertStringNotContainsString('gizli', base64_decode($first));
        $this->assertNotSame($first, Encrypter::encrypt('gizli-anahtar', 'ai_key:1'));
        $this->assertSame('gizli-anahtar', Encrypter::decrypt($first, 'ai_key:1'));
    }

    public function testValueIsBoundToItsOwnerAndTamperingIsDetected(): void
    {
        $value = Encrypter::encrypt('gizli-anahtar', 'ai_key:1');
        $this->assertNull(Encrypter::decrypt($value, 'ai_key:2'));

        $raw = base64_decode($value);
        $raw[-1] = $raw[-1] ^ "\x01";
        $this->assertNull(Encrypter::decrypt(base64_encode($raw), 'ai_key:1'));
        $this->assertNull(Encrypter::decrypt('bozuk', 'ai_key:1'));
        $this->assertNull(Encrypter::decrypt('', 'ai_key:1'));
    }
}
