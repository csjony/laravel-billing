<?php

namespace Tests\Unit;

use App\Billing\Webhooks\InvalidSignature;
use App\Billing\Webhooks\StripeSignature;
use PHPUnit\Framework\TestCase;

class StripeSignatureTest extends TestCase
{
    private const SECRET = 'whsec_test';

    public function test_accepts_a_valid_signature(): void
    {
        $header = StripeSignature::sign('{"id":"evt_1"}', self::SECRET, 1_000);

        StripeSignature::verify('{"id":"evt_1"}', $header, self::SECRET, 300, 1_100);
        $this->addToAssertionCount(1);
    }

    public function test_accepts_when_any_v1_signature_matches(): void
    {
        $valid = StripeSignature::sign('{}', self::SECRET, 1_000);
        $header = 't=1000,v1=deadbeef,'.explode(',', $valid)[1];

        StripeSignature::verify('{}', $header, self::SECRET, 300, 1_000);
        $this->addToAssertionCount(1);
    }

    public function test_rejects_a_changed_payload(): void
    {
        $this->expectException(InvalidSignature::class);
        StripeSignature::verify('{"amount":1}', StripeSignature::sign('{"amount":100}', self::SECRET, 1_000), self::SECRET, 300, 1_000);
    }

    public function test_rejects_the_wrong_secret(): void
    {
        $this->expectException(InvalidSignature::class);
        StripeSignature::verify('{}', StripeSignature::sign('{}', 'whsec_other', 1_000), self::SECRET, 300, 1_000);
    }

    public function test_rejects_an_old_delivery(): void
    {
        $this->expectException(InvalidSignature::class);
        StripeSignature::verify('{}', StripeSignature::sign('{}', self::SECRET, 1_000), self::SECRET, 300, 1_301);
    }

    public function test_rejects_missing_or_malformed_headers(): void
    {
        foreach ([null, '', 't=abc,v1=x', 't=1000'] as $header) {
            try {
                StripeSignature::verify('{}', $header, self::SECRET, 300, 1_000);
                $this->fail('Expected rejection for '.var_export($header, true));
            } catch (InvalidSignature) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
