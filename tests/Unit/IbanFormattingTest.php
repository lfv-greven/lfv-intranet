<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class IbanFormattingTest extends TestCase
{
    public function test_iban_can_be_normalized_printed_and_masked(): void
    {
        $iban = 'DE89370400440532013000';

        $this->assertSame($iban, iban_to_machine_format('de89 3704 0044 0532 0130 00'));
        $this->assertSame('DE89 3704 0044 0532 0130 00', iban_to_human_format($iban));
        $this->assertTrue(verify_iban($iban));
        $this->assertFalse(verify_iban('DE00370400440532013000'));

        $masked = iban_to_obfuscated_format($iban);

        $this->assertStringStartsWith('DE**', $masked);
        $this->assertNotSame($iban, iban_to_machine_format($masked));
        $this->assertStringNotContainsString('0532013000', $masked);
    }
}
