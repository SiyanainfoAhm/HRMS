<?php

namespace Tests\Unit;

use App\Services\RetirementBenefitService as R;
use App\Support\Money;
use PHPUnit\Framework\TestCase;

/** CIRT gratuity and leave encashment formulas, with the examples from CIRT's circular. */
final class RetirementBenefitFormulaTest extends TestCase
{
    public function test_years_counted_for_gratuity_follow_the_six_month_rule(): void
    {
        $this->assertSame(34, R::gratuityYears(34, 5, 20), '(i) 34 years 5 months -> 34');
        $this->assertSame(35, R::gratuityYears(34, 7, 0), '(ii) 34 years 7 months -> 35');
        $this->assertSame(34, R::gratuityYears(34, 6, 0), '(iii) 34 years 6 months 0 days -> 34');
        $this->assertSame(35, R::gratuityYears(34, 6, 1), '(iv) 34 years 6 months 1 day -> 35');
        $this->assertSame(0, R::gratuityYears(0, 0, 0));
    }

    public function test_service_runs_from_joining_through_the_last_working_day(): void
    {
        $this->assertSame(['years' => 34, 'months' => 6, 'days' => 0], R::serviceLength('1990-07-01', '2024-12-31'));
        $this->assertSame(['years' => 34, 'months' => 6, 'days' => 1], R::serviceLength('1990-07-01', '2025-01-01'));
        $this->assertSame(['years' => 34, 'months' => 5, 'days' => 30], R::serviceLength('1990-07-01', '2024-12-30'));
        $this->assertSame(['years' => 0, 'months' => 0, 'days' => 1], R::serviceLength('2026-12-15', '2026-12-15'), 'one day');
        $this->assertSame(['years' => 0, 'months' => 0, 'days' => 0], R::serviceLength('2026-12-15', '2026-12-01'), 'before joining');
    }

    public function test_gratuity_is_whole_rupees_with_the_25_lakh_ceiling(): void
    {
        $da = Money::percentOf(70000, 63);
        $this->assertSame(44100.0, $da, 'DA 63% of 70,000');
        // (70,000 + 44,100) x 15 = 17,11,500; x 34 / 26 = 22,38,115.38 -> 22,38,115
        $this->assertSame(['amount' => 2238115, 'capped' => false], R::gratuity(70000, $da, 34));
        // x 35 / 26 = 23,03,942.31 -> 23,03,942
        $this->assertSame(['amount' => 2303942, 'capped' => false], R::gratuity(70000, $da, 35));
        // 1,44,000 + 90,720 = 2,34,720 x 15 x 35 / 26 = 47,39,538 -> capped at 25,00,000
        $this->assertSame(['amount' => 2500000, 'capped' => true], R::gratuity(144000, Money::percentOf(144000, 63), 35));
        // rounding half up: 1,000 x 15 x 1 / 26 = 576.92 -> 577
        $this->assertSame(['amount' => 577, 'capped' => false], R::gratuity(1000, 0, 1));
        $this->assertSame(['amount' => 0, 'capped' => false], R::gratuity(70000, $da, 0));
    }

    public function test_leave_encashment_keeps_paise_and_is_capped_at_300_days(): void
    {
        // (70,000 + 44,100) / 30 x 300 = 11,41,000
        $this->assertSame(1141000.0, R::leaveEncashment(70000, 44100, 300));
        // / 30 x 100 = 3,80,333.33 (paise kept)
        $this->assertSame(380333.33, R::leaveEncashment(70000, 44100, 100));
        // half days: / 30 x 250.5 = 9,52,735
        $this->assertSame(952735.0, R::leaveEncashment(70000, 44100, 250.5));
        // / 30 x 7 = 26,623.33
        $this->assertSame(26623.33, R::leaveEncashment(70000, 44100, 7));
        $this->assertSame(1141000.0, R::leaveEncashment(70000, 44100, 450), 'more than 300 days -> 300');
        $this->assertSame(0.0, R::leaveEncashment(70000, 44100, 0));
    }
}
