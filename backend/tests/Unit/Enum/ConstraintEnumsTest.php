<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class ConstraintEnumsTest extends TestCase
{
    public function testConstraintScopeValues(): void
    {
        self::assertSame('CLUB', ConstraintScope::CLUB->value);
        self::assertSame('TEAM', ConstraintScope::TEAM->value);
        self::assertSame('COACH', ConstraintScope::COACH->value);
        self::assertSame('FACILITY', ConstraintScope::FACILITY->value);
    }

    public function testConstraintFamilyValues(): void
    {
        self::assertSame('TIME', ConstraintFamily::TIME->value);
        self::assertSame('DAY', ConstraintFamily::DAY->value);
        self::assertSame('FACILITY', ConstraintFamily::FACILITY->value);
        self::assertSame('COACH_AVAILABILITY', ConstraintFamily::COACH_AVAILABILITY->value);
    }

    /** Une contrainte, une règle de match, une passerelle ne prennent que `HARD` ou `PREFERRED` : jamais « éteint ». */
    public function testAnActiveRuleTakesHardOrPreferredOnly(): void
    {
        self::assertSame('HARD', RuleIntensity::HARD->value);
        self::assertSame('PREFERRED', RuleIntensity::PREFERRED->value);
        self::assertSame(['HARD', 'PREFERRED'], RuleIntensity::withoutOff());
    }
}
