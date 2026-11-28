<?php

namespace Tests\Feature\Settings;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Commissions\CommissionTestCase;

/** P20 acceptance (D-156): changing the referral validity never moves existing attributions; the next click uses it. */
class ReferralValiditySettingTest extends CommissionTestCase
{
    public function test_a_new_validity_applies_to_later_clicks_only(): void
    {
        $visit = fn () => $this->bearer($this->customer)->postJson('/api/v1/referrals/visits', [
            'link_code' => $this->links[$this->pot->id]->short_code, 'product_id' => $this->pot->public_id,
        ], self::UA)->assertOk();

        $visit();
        $before = DB::table('referral_attributions')->where('product_id', $this->pot->id)->value('expires_at');
        $this->assertNotNull($before);

        $this->actingAsStaff($this->admin);
        $this->patchJson('/api/v1/admin/settings', ['settings' => ['referrals.validity_days' => 10]], self::ORIGIN)->assertOk();
        $this->assertSame($before, DB::table('referral_attributions')->where('product_id', $this->pot->id)->value('expires_at'), 'not retroactive');

        // The next qualifying click restarts the period with the new value (D-93).
        $this->travel(config('souqna.referrals.click_dedup_minutes', 30) + 31)->minutes();
        $this->app['auth']->forgetGuards();
        $visit();
        $after = DB::table('referral_attributions')->where('product_id', $this->pot->id)->value('expires_at');
        $this->assertSame(now()->addDays(10)->toDateString(), substr((string) $after, 0, 10));
    }
}
