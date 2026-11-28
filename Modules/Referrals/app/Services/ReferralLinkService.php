<?php

namespace Modules\Referrals\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Models\Product;
use Modules\Referrals\Enums\ReferralLinkStatus;
use Modules\Referrals\Models\ReferralLink;
use Modules\Resellers\Models\ResellerProfile;

/**
 * Referral links (P12 task 4). One link per marketer and product (uq_link_reseller_product); asking again
 * returns the same link. The long token is random and unguessable; the short code (D-12, D-39) is for typing.
 *
 * Disable / enable (D-67): the marketer can disable and re-enable their own link; a link the administration
 * disabled can only be re-enabled by the administration. Effect on referrals: D-55 (applied in batch 4).
 */
class ReferralLinkService
{
    public function __construct(
        private readonly MarketingCatalog $marketing,
        private readonly ShortCodeGenerator $codes,
        private readonly AuditLogger $audit,
    ) {}

    public function linkFor(ResellerProfile $profile, Product $product): ReferralLink
    {
        $existing = ReferralLink::query()->where('reseller_profile_id', $profile->id)->where('product_id', $product->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        if (! $this->marketing->isMarketable($product)) {
            throw new ApiException('COMMISSION_NOT_ACTIVE', 422, 'referrals.commission_not_active');
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $link = new ReferralLink;
                $link->forceFill([
                    'reseller_profile_id' => $profile->id,
                    'product_id' => $product->id,
                    'token' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
                    'short_code' => $this->codes->generate(),
                    'status' => ReferralLinkStatus::Active,
                ])->save();

                $this->audit->record('referral_links.created', $link, after: ['product_id' => $product->id]);

                return $link->refresh();
            } catch (QueryException $e) {
                // A parallel request created the link (unique pair) → return it; or a short-code collision → retry.
                $raced = ReferralLink::query()->where('reseller_profile_id', $profile->id)->where('product_id', $product->id)->first();
                if ($raced !== null) {
                    return $raced;
                }
                if ($attempt === 4) {
                    throw $e;
                }
            }
        }

        throw ApiException::fromCode(ErrorCode::ServerError);
    }

    public function disable(ReferralLink $link, string $byType, User $actor, ?string $reason = null): ReferralLink
    {
        return $this->change($link, function (ReferralLink $link) use ($byType, $actor): void {
            if ($link->status === ReferralLinkStatus::Disabled) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'referrals.link_already_disabled');
            }
            $link->forceFill([
                'status' => ReferralLinkStatus::Disabled,
                'disabled_by_type' => $byType,
                'disabled_by' => $actor->id,
                'disabled_at' => now(),
            ])->save();
        }, 'referral_links.disabled', $actor, ['by' => $byType, 'reason' => $reason]);
    }

    public function enable(ReferralLink $link, string $byType, User $actor): ReferralLink
    {
        return $this->change($link, function (ReferralLink $link) use ($byType): void {
            if ($link->status === ReferralLinkStatus::Active) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'referrals.link_already_active');
            }
            if ($byType === 'reseller' && $link->disabled_by_type === 'admin') {
                throw new ApiException('REFERRAL_LINK_DISABLED_BY_ADMIN', 403, 'referrals.link_disabled_by_admin');
            }
            $link->forceFill(['status' => ReferralLinkStatus::Active, 'disabled_by_type' => null, 'disabled_by' => null, 'disabled_at' => null])->save();
        }, 'referral_links.enabled', $actor, ['by' => $byType]);
    }

    /**
     * @param  callable(ReferralLink): void  $mutate
     * @param  array<string, mixed>  $meta
     */
    private function change(ReferralLink $link, callable $mutate, string $action, User $actor, array $meta): ReferralLink
    {
        $before = ['status' => $link->status->value, 'disabled_by_type' => $link->disabled_by_type];

        $link = DB::transaction(function () use ($link, $mutate): ReferralLink {
            $locked = ReferralLink::query()->whereKey($link->id)->lockForUpdate()->firstOrFail();
            $mutate($locked);

            return $locked;
        });

        $this->audit->record($action, $link, before: $before, after: ['status' => $link->status->value, 'disabled_by_type' => $link->disabled_by_type], actor: $actor, meta: array_filter($meta));

        return $link;
    }
}
