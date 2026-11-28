<?php

namespace Modules\SpecialRequests\Console;

use Illuminate\Console\Command;
use Modules\SpecialRequests\Enums\SpecialRequestOfferStatus;
use Modules\SpecialRequests\Enums\SpecialRequestStatus;
use Modules\SpecialRequests\Models\SpecialRequestOffer;
use Modules\SpecialRequests\Services\SpecialRequestService;

/**
 * Scheduled hourly (P19b, D-139): a sent offer whose response deadline has passed becomes expired, and its request
 * moves from offered to expired with a history row. No stock, money or commission is involved (BR-196, BR-205).
 */
class ExpireSpecialRequestOffers extends Command
{
    protected $signature = 'special-requests:expire-offers';

    protected $description = 'Expire special request offers whose response deadline has passed';

    public function handle(SpecialRequestService $service): int
    {
        $ids = SpecialRequestOffer::query()
            ->where('special_request_offers.status', SpecialRequestOfferStatus::Sent)
            ->where('response_deadline_at', '<=', now())
            ->join('special_requests as sr', 'sr.id', '=', 'special_request_offers.special_request_id')
            ->where('sr.status', SpecialRequestStatus::Offered->value)
            ->orderBy('special_request_offers.special_request_id')->limit(1000)
            ->distinct()->pluck('special_request_offers.special_request_id');

        $expired = 0;
        foreach ($ids as $id) {
            if ($service->expire((int) $id)) {
                $expired++;
            }
        }

        $this->info("Expired special request offers: {$expired}");

        return self::SUCCESS;
    }
}
