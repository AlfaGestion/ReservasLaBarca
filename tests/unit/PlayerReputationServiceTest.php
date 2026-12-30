<?php

use App\Libraries\PlayerReputationService;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class PlayerReputationServiceTest extends CIUnitTestCase
{
    private function settings(): array
    {
        return [
            'min_score' => 0,
            'max_score' => 100,
            'cancel_24_hours_min' => 1440,
            'cancel_24_hours_points' => 0,
            'cancel_2_hours_min' => 120,
            'cancel_2_hours_points' => -5,
            'cancel_30_minutes_min' => 30,
            'cancel_30_minutes_points' => -15,
            'cancel_under_30_points' => -25,
        ];
    }

    public function testCancellationBoundariesUseConfiguredRule(): void
    {
        $service = new PlayerReputationService();
        $settings = $this->settings();

        $this->assertSame('cancel_24_hours', $service->cancellationRule(1440, $settings)['type']);
        $this->assertSame(0, $service->cancellationRule(1440, $settings)['points']);
        $this->assertSame('cancel_2_hours', $service->cancellationRule(1439, $settings)['type']);
        $this->assertSame(-5, $service->cancellationRule(120, $settings)['points']);
        $this->assertSame('cancel_30_minutes', $service->cancellationRule(119, $settings)['type']);
        $this->assertSame(-15, $service->cancellationRule(30, $settings)['points']);
        $this->assertSame('cancel_under_30', $service->cancellationRule(29, $settings)['type']);
        $this->assertSame(-25, $service->cancellationRule(0, $settings)['points']);
    }

    public function testScoreNeverExceedsConfiguredBounds(): void
    {
        $service = new PlayerReputationService();
        $settings = $this->settings();

        $this->assertSame(0, $service->scoreAfter(10, -25, $settings));
        $this->assertSame(100, $service->scoreAfter(98, 5, $settings));
        $this->assertSame(55, $service->scoreAfter(60, -5, $settings));
    }

    public function testCancellationRulesCanBeChangedWithoutCodeChanges(): void
    {
        $service = new PlayerReputationService();
        $settings = $this->settings();
        $settings['cancel_24_hours_points'] = -2;
        $settings['cancel_2_hours_min'] = 180;

        $this->assertSame(-2, $service->cancellationRule(1440, $settings)['points']);
        $this->assertSame('cancel_2_hours', $service->cancellationRule(180, $settings)['type']);
        $this->assertSame('cancel_30_minutes', $service->cancellationRule(179, $settings)['type']);
    }
}
