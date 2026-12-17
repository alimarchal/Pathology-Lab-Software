<?php

namespace Tests\Feature\Integrations;

use App\Services\Messaging\WhatsApp\InvalidPhoneNumber;
use App\Services\Messaging\WhatsApp\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** E.164 normalisation, default country Pakistan (92). */
class PhoneNumberTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function pakistaniMobiles(): array
    {
        return [
            'leading 0' => ['03001234567', '923001234567'],
            'leading 0 with dash' => ['0300-1234567', '923001234567'],
            'leading 0 with spaces' => ['0300 123 4567', '923001234567'],
            'plus 92' => ['+923001234567', '923001234567'],
            'plus 92 spaced' => ['+92 300 1234567', '923001234567'],
            '0092' => ['00923001234567', '923001234567'],
            '0092 spaced' => ['0092 300 1234567', '923001234567'],
            'bare 92' => ['923001234567', '923001234567'],
            'no leading zero' => ['3001234567', '923001234567'],
            'trunk zero after country code' => ['+92 0300 1234567', '923001234567'],
            'brackets' => ['(0300) 123-4567', '923001234567'],
            'landline Lahore' => ['042-35761234', '924235761234'],
            'foreign UK mobile' => ['+44 7911 123456', '447911123456'],
            'foreign 00 UAE' => ['00971501234567', '971501234567'],
        ];
    }

    #[DataProvider('pakistaniMobiles')]
    public function test_numbers_normalise_to_e164_digits(string $input, string $expected): void
    {
        $this->assertSame($expected, PhoneNumber::digits($input));
        $this->assertSame('+'.$expected, PhoneNumber::e164($input));
    }

    /** @return array<string, array{string}> */
    public static function invalid(): array
    {
        return ['empty' => [''], 'letters' => ['abc'], 'too short' => ['0300123'], 'too long' => ['+92300123456789012'], 'pk mobile missing digit' => ['030012345'], 'pk mobile extra digit' => ['0300123456789'], 'zeros' => ['0000']];
    }

    #[DataProvider('invalid')]
    public function test_bad_numbers_are_rejected(string $input): void
    {
        $this->expectException(InvalidPhoneNumber::class);
        PhoneNumber::digits($input);
    }

    public function test_another_default_country_code_is_honoured(): void
    {
        $this->assertSame('971501234567', PhoneNumber::digits('0501234567', '971'));
        $this->assertFalse(PhoneNumber::valid('x'));
        $this->assertTrue(PhoneNumber::valid('0300-1234567'));
    }

    public function test_hash_differs_per_company_and_mask_hides_the_middle(): void
    {
        $this->assertNotSame(PhoneNumber::hash('company-a', '923001234567'), PhoneNumber::hash('company-b', '923001234567'));
        $this->assertSame(PhoneNumber::hash('company-a', '923001234567'), PhoneNumber::hash('company-a', '923001234567'));
        $this->assertSame('923*******67', PhoneNumber::mask('923001234567'));
    }
}
