<?php

use App\Libraries\PlayerMatchChatService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class PlayerMatchChatServiceTest extends CIUnitTestCase
{
    public function testOnlyTheStoredOrganizerCanModerate(): void
    {
        $service = new PlayerMatchChatService();
        $match = ['organizer_player_id' => 42];

        $this->assertTrue($service->canPlayerModerateMatch($match, 42));
        $this->assertFalse($service->canPlayerModerateMatch($match, 43));
        $this->assertFalse($service->canPlayerModerateMatch($match, 0));
    }

    public function testMissingOrganizerCannotModerate(): void
    {
        $service = new PlayerMatchChatService();

        $this->assertFalse($service->canPlayerModerateMatch([], 42));
    }
}
