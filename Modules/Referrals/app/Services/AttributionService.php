<?php

namespace Modules\Referrals\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Models\Product;
use Modules\Referrals\Enums\ReferralAttributionStatus as Status;
use Modules\Referrals\Enums\ReferralClickEventType as Event;
use Modules\Referrals\Enums\ReferralClickLandingType;
use Modules\Referrals\Enums\ReferralLinkStatus;
use Modules\Referrals\Models\ReferralAttribution;
use Modules\Referrals\Models\ReferralClick;
use Modules\Referrals\Models\ReferralCodeAttempt;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Models\ReferralVisitor;
use Modules\Resellers\Services\ResellerEligibility;
use Modules\Settings\Services\StoreSettings;

/**
 * Clicks and attribution (P12 tasks 5–6). Attributions are created on the server only (BR-052).
 *
 * Qualifying click (D-13): valid, active link; active marketer (ResellerEligibility, D-55); a real arrival at the
 * product page (this service is called on arrival, never on a bare link request); not a bot or link preview; not a
 * duplicate within referrals.click_dedup_minutes; not the marketer's own account (D-18).
 *
 * Attribution (D-93, D-94): per product; the last qualifying click wins and restarts the period
 * (referrals.validity_days); a manually entered short code never moves an existing attribution.
 * Disabling a link or suspending a marketer blocks new qualifying clicks only; earlier attributions stay (D-55).
 */
class AttributionService
{
    /** User agents of crawlers and link-preview fetchers (WhatsApp, Telegram, Facebook, …): never qualifying. */
    private const BOT_PATTERN = '/bot|crawl|spider|slurp|facebookexternalhit|facebot|whatsapp|telegram|twitterbot|linkedin|slack|discord|skype|preview|embedly|pinterest|headless|phantom|curl|wget|python|httpclient/i';

    public function __construct(
        private readonly ResellerEligibility $eligibility,
        private readonly StoreSettings $settings,
    ) {}

    /**
     * A successful arrival on the product page from a link (app deep link or landing page).
     *
     * @param  array{ip?: string|null, user_agent?: string|null, source_platform?: string|null, utm_source?: string|null, utm_medium?: string|null, utm_campaign?: string|null, referrer_url?: string|null}  $context
     */
    public function recordVisit(ReferralLink $link, Product $product, ?ReferralVisitor $visitor, ?User $user, ReferralClickLandingType $landing, ?int $reelId, array $context, Event $event = Event::LinkClick): ReferralClick
    {
        $bot = self::isBot($context['user_agent'] ?? null);
        $duplicate = ! $bot && $this->isDuplicate($link, $visitor, $user, $context);
        $qualified = ! $bot && ! $duplicate && $link->product_id === $product->id && $this->linkUsable($link) && ! $this->isOwnLink($link, $user);

        return DB::transaction(function () use ($link, $visitor, $user, $landing, $reelId, $context, $event, $bot, $duplicate, $qualified): ReferralClick {
            // The counter first (P26): inserting the click takes a shared lock on the link row (foreign key), and
            // upgrading it to the counter's exclusive lock afterwards deadlocked concurrent clicks on one link.
            // Taking the exclusive lock first queues them instead.
            if ($qualified) {
                ReferralLink::query()->whereKey($link->id)->increment('clicks_count');
            }
            $click = $this->click($link, $visitor, $user, $event, $landing, $reelId, $context, $bot, $duplicate, $qualified);

            if ($qualified) {
                $this->attribute($link, $click, $visitor, $user, replaceOther: true);
            }

            return $click;
        }, attempts: 3); // a deadlock under load is still retried
    }

    /**
     * Short code typed by hand after install (D-12, D-39). Attempts are limited per visitor and IP; an existing
     * attribution for the product is never replaced (D-94).
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @return array{link: ReferralLink, attributed: bool}
     */
    public function redeemCode(string $typed, ?ReferralVisitor $visitor, ?User $user, array $context): array
    {
        $ipHash = self::hashOrNull($context['ip'] ?? null);
        $limit = $this->settings->int('referrals.code_attempts_per_hour') ?? 10;

        $failed = ReferralCodeAttempt::query()
            ->where('is_successful', false)
            ->where('created_at', '>=', now()->subHour())
            ->where(fn ($q) => $q->when($visitor !== null, fn ($w) => $w->orWhere('visitor_id', $visitor?->id))
                ->when($ipHash !== null, fn ($w) => $w->orWhere('ip_hash', $ipHash))
                ->when($user !== null, fn ($w) => $w->orWhere('user_id', $user?->id)))
            ->count();
        if (($visitor !== null || $ipHash !== null || $user !== null) && $failed >= $limit) {
            throw new ApiException('REFERRAL_CODE_ATTEMPTS_EXCEEDED', 429, 'referrals.code_attempts_exceeded', retryAfter: 3600);
        }

        $code = ShortCodeGenerator::normalize($typed);
        $link = ReferralLink::query()->where('short_code', $code)->first();

        $attempt = new ReferralCodeAttempt;
        $attempt->forceFill([
            'visitor_id' => $visitor?->id, 'user_id' => $user?->id, 'entered_code' => mb_substr($typed, 0, 32),
            'is_successful' => $link !== null, 'ip_hash' => $ipHash,
        ])->save();

        if ($link === null) {
            throw new ApiException('REFERRAL_CODE_INVALID', 422, 'referrals.code_invalid');
        }
        if ($this->isOwnLink($link, $user)) {
            // Only the marketer themself sees this reason (error-codes.md §5).
            throw new ApiException('SELF_REFERRAL_NOT_ALLOWED', 422, 'referrals.self_referral_not_allowed');
        }

        $qualified = $this->linkUsable($link);

        $attributed = DB::transaction(function () use ($link, $visitor, $user, $context, $qualified): bool {
            if ($qualified) {
                ReferralLink::query()->whereKey($link->id)->increment('clicks_count'); // lock order as in recordVisit
            }
            $click = $this->click($link, $visitor, $user, Event::ManualCode, ReferralClickLandingType::Product, null, $context, false, false, $qualified);
            if (! $qualified) {
                return false;
            }

            return $this->attribute($link, $click, $visitor, $user, replaceOther: false);
        }, attempts: 3);

        return ['link' => $link, 'attributed' => $attributed];
    }

    /**
     * The attribution in force for a buyer and product at a moment (for P13). Expired rows are marked lazily.
     * Whether the marketer may earn on it is checked by the caller with ResellerEligibility at order time (D-55).
     */
    public function current(Product $product, ?User $user, ?ReferralVisitor $visitor, ?DateTimeInterface $at = null): ?ReferralAttribution
    {
        if ($user === null && $visitor === null) {
            return null;
        }
        $at = CarbonImmutable::instance($at ?? now());
        $this->expire($product, $user, $visitor);

        return ReferralAttribution::query()
            ->where('product_id', $product->id)
            ->where('status', Status::Active)
            ->where(fn ($q) => $q->when($user !== null, fn ($w) => $w->orWhere('user_id', $user?->id))
                ->when($visitor !== null, fn ($w) => $w->orWhere('visitor_id', $visitor?->id)))
            ->where('attributed_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $at))
            ->orderByDesc('attributed_at')->orderByDesc('id')
            ->first();
    }

    // ---------------------------------------------------------------------------------

    /** Creates or renews the attribution. Returns false when a code may not replace another marketer's attribution. */
    private function attribute(ReferralLink $link, ReferralClick $click, ?ReferralVisitor $visitor, ?User $user, bool $replaceOther): bool
    {
        if ($visitor === null && $user === null) {
            return false;
        }

        $expiresAt = now()->addDays($this->settings->int('referrals.validity_days') ?? 30);
        $existing = $this->current($link->product ?? Product::query()->findOrFail($link->product_id), $user, $visitor);

        if ($existing !== null && $existing->referral_link_id === $link->id) {
            // The same link again: restart the period from this click (D-93).
            $existing->forceFill([
                'click_id' => $click->id, 'attributed_at' => now(), 'expires_at' => $expiresAt,
                'user_id' => $existing->user_id ?? $user?->id, 'visitor_id' => $existing->visitor_id ?? $visitor?->id,
            ])->save();

            return true;
        }

        if ($existing !== null && ! $replaceOther) {
            return false; // D-94: a typed code never moves an existing attribution.
        }

        $new = new ReferralAttribution;
        $new->forceFill([
            'visitor_id' => $visitor?->id,
            'user_id' => $user?->id,
            'user_linked_at' => $user !== null && $visitor !== null ? now() : null,
            'product_id' => $link->product_id,
            'referral_link_id' => $link->id,
            'click_id' => $click->id,
            'status' => Status::Active,
            'attributed_at' => now(),
            'expires_at' => $expiresAt,
        ])->save();

        // Last qualifying click wins (D-94): every other active attribution of this buyer for the product is replaced.
        // One statement per key (P26): with `user_id = ? OR visitor_id = ?` MySQL fell back to the product index and
        // locked every buyer's rows for the product, so concurrent clicks on one link deadlocked. Each statement now
        // uses its own (key, product_id, status) index and locks only this buyer's rows.
        foreach (['user_id' => $user?->id, 'visitor_id' => $visitor?->id] as $column => $id) {
            if ($id === null) {
                continue;
            }
            ReferralAttribution::query()
                ->where($column, $id)
                ->where('product_id', $link->product_id)
                ->where('status', Status::Active)
                ->whereKeyNot($new->id)
                ->update(['status' => Status::Replaced, 'replaced_by_id' => $new->id, 'updated_at' => now()]);
        }

        return true;
    }

    /** @param  array<string, mixed>  $context */
    private function click(ReferralLink $link, ?ReferralVisitor $visitor, ?User $user, Event $event, ReferralClickLandingType $landing, ?int $reelId, array $context, bool $bot, bool $duplicate, bool $qualified): ReferralClick
    {
        $click = new ReferralClick;
        $click->forceFill([
            'referral_link_id' => $link->id,
            'visitor_id' => $visitor?->id,
            'user_id' => $user?->id,
            'event_type' => $event,
            'landing_type' => $landing,
            'reel_id' => $reelId,
            'source_platform' => self::limit($context['source_platform'] ?? null, 50),
            'utm_source' => self::limit($context['utm_source'] ?? null, 100),
            'utm_medium' => self::limit($context['utm_medium'] ?? null, 100),
            'utm_campaign' => self::limit($context['utm_campaign'] ?? null, 100),
            'referrer_url' => self::limit($context['referrer_url'] ?? null, 500),
            'ip_hash' => self::hashOrNull($context['ip'] ?? null),
            'user_agent_hash' => self::hashOrNull($context['user_agent'] ?? null),
            'is_bot' => $bot,
            'is_duplicate' => $duplicate,
            'is_qualified' => $qualified,
        ])->save();

        return $click;
    }

    /** @param  array<string, mixed>  $context */
    private function isDuplicate(ReferralLink $link, ?ReferralVisitor $visitor, ?User $user, array $context): bool
    {
        $minutes = $this->settings->int('referrals.click_dedup_minutes') ?? 30;
        $ipHash = self::hashOrNull($context['ip'] ?? null);
        $uaHash = self::hashOrNull($context['user_agent'] ?? null);

        $query = ReferralClick::query()->where('referral_link_id', $link->id)->where('is_qualified', true)
            ->where('created_at', '>=', now()->subMinutes($minutes));

        if ($visitor !== null || $user !== null) {
            return $query->where(fn ($q) => $q->when($visitor !== null, fn ($w) => $w->orWhere('visitor_id', $visitor?->id))
                ->when($user !== null, fn ($w) => $w->orWhere('user_id', $user?->id)))->exists();
        }

        return $ipHash !== null && $query->where('ip_hash', $ipHash)->where('user_agent_hash', $uaHash)->exists();
    }

    /** Link active and its marketer approved and not suspended now (D-55). */
    private function linkUsable(ReferralLink $link): bool
    {
        return $link->status === ReferralLinkStatus::Active && $this->eligibility->isActive($link->resellerProfile?->user);
    }

    private function isOwnLink(ReferralLink $link, ?User $user): bool
    {
        return $user !== null && $link->resellerProfile?->user_id === $user->id;
    }

    /** One statement per key, each on its (key, product_id, status) index (see attribute()). */
    private function expire(Product $product, ?User $user, ?ReferralVisitor $visitor): void
    {
        foreach (['user_id' => $user?->id, 'visitor_id' => $visitor?->id] as $column => $id) {
            if ($id === null) {
                continue;
            }
            ReferralAttribution::query()
                ->where($column, $id)
                ->where('product_id', $product->id)
                ->where('status', Status::Active)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->update(['status' => Status::Expired, 'updated_at' => now()]);
        }
    }

    public static function isBot(?string $userAgent): bool
    {
        return $userAgent === null || trim($userAgent) === '' || preg_match(self::BOT_PATTERN, $userAgent) === 1;
    }

    private static function hashOrNull(?string $value): ?string
    {
        return $value === null || $value === '' ? null : hash_hmac('sha256', $value, (string) config('app.key'));
    }

    private static function limit(mixed $value, int $max): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, $max) : null;
    }
}
