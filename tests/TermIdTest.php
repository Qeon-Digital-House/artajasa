<?php

namespace Rrq\ArtaJasa\Tests;

use PHPUnit\Framework\TestCase;
use Rrq\ArtaJasa\TermId;

class TermIdTest extends TestCase
{
    public function test_a_mobile_number_becomes_digits_in_62_form(): void
    {
        $this->assertSame('6281234567890', TermId::fromMobile('081234567890'));
        $this->assertSame('6281234567890', TermId::fromMobile('81234567890'));
        $this->assertSame('6281234567890', TermId::fromMobile('6281234567890'));
        $this->assertSame('6281234567890', TermId::fromMobile('+62 812-3456-7890'));
    }

    public function test_a_number_that_does_not_fit_gives_null(): void
    {
        $this->assertNull(TermId::fromMobile(null));
        $this->assertNull(TermId::fromMobile(''));
        $this->assertNull(TermId::fromMobile('0812'));
        $this->assertNull(TermId::fromMobile('6281234567890123'));
    }

    public function test_never_longer_than_15_digits(): void
    {
        $this->assertSame('628123456789012', TermId::fromMobile('08123456789012'));
        $this->assertSame(TermId::MAX_LENGTH, strlen(TermId::fromMobile('08123456789012')));
    }
}
