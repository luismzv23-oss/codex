<?php

use App\Libraries\DashboardInsights;
use CodeIgniter\Test\CIUnitTestCase;

final class DashboardInsightsSeriesTest extends CIUnitTestCase
{
    public function testDailySeriesFillsMissingDaysWithZero(): void
    {
        $series = DashboardInsights::dailySeries('2026-11-01', '2026-11-04', ['2026-11-02' => '150.50']);
        $this->assertSame(['2026-11-01', '2026-11-02', '2026-11-03'], array_column($series, 'date'));
        $this->assertSame([0.0, 150.5, 0.0], array_column($series, 'amount'));
        $this->assertSame('02/11', $series[1]['label']);
    }

    public function testPreviousPeriodAlignsWithCurrentLength(): void
    {
        // Período actual de 7 días y anterior de igual duración: misma cantidad de puntos para comparar.
        $current = DashboardInsights::dailySeries('2026-11-08', '2026-11-15', []);
        $previous = DashboardInsights::dailySeries('2026-11-01', '2026-11-08', ['2026-11-07' => 10]);
        $this->assertCount(count($current), $previous);
        $this->assertSame(10.0, $previous[6]['amount']);
    }

    public function testDailySeriesCrossesMonthBoundary(): void
    {
        $series = DashboardInsights::dailySeries('2026-10-30', '2026-11-02', []);
        $this->assertSame(['30/10', '31/10', '01/11'], array_column($series, 'label'));
    }
}
