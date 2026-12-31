<?php

use App\Controllers\PlayerPortal;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class PlayerPortalTest extends CIUnitTestCase
{
    private function parseBirthDate(string $value): ?string
    {
        $reflection = new ReflectionClass(PlayerPortal::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('parseBirthDate');
        $method->setAccessible(true);

        return $method->invoke($controller, $value);
    }

    public function testBirthDateUsesArgentineFormatAndDatabaseFormat(): void
    {
        $this->assertSame('1990-02-28', $this->parseBirthDate('28/02/1990'));
    }

    public function testBirthDateRejectsInvalidCalendarDate(): void
    {
        $this->assertNull($this->parseBirthDate('31/02/1990'));
    }

    public function testBirthDateRejectsFutureDate(): void
    {
        $future = (new DateTime('today'))->modify('+1 day')->format('d/m/Y');

        $this->assertNull($this->parseBirthDate($future));
    }

    public function testBirthDateRejectsEvidentlyInvalidYear(): void
    {
        $this->assertNull($this->parseBirthDate('01/01/1800'));
    }
}
