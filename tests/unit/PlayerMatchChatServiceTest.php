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

    public function testPlayerPayloadDoesNotExposeDeletedMessageContent(): void
    {
        $service = new PlayerMatchChatService();
        $method = (new ReflectionClass($service))->getMethod('redactMessages');
        $method->setAccessible(true);

        $result = $method->invoke($service, [[
            'id' => 10,
            'message' => 'Contenido moderado',
            'deleted_at' => '2026-12-31 12:00:00',
            'reply_to_message' => 'Respuesta original',
            'reply_to_deleted_at' => '2026-12-31 12:01:00',
        ]]);

        $this->assertSame('', $result[0]['message']);
        $this->assertSame('', $result[0]['reply_to_message']);
    }
}
