<?php

use App\Libraries\PlayerMatchAutoManagementService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class PlayerMatchAutoManagementServiceTest extends CIUnitTestCase
{
    public function testCompletionStatusHonorsMinimumAndTolerance(): void
    {
        $service = new PlayerMatchAutoManagementService();

        $this->assertSame('incomplete', $service->completionStatus(7, 10, 2));
        $this->assertSame('tolerated', $service->completionStatus(8, 10, 2));
        $this->assertSame('complete', $service->completionStatus(10, 10, 0));
    }

    public function testCompletionStatusNeverTreatsNegativeValuesAsComplete(): void
    {
        $service = new PlayerMatchAutoManagementService();

        $this->assertSame('incomplete', $service->completionStatus(-1, 4, 0));
        $this->assertSame('tolerated', $service->completionStatus(0, 4, 4));
    }
}
