<?php

namespace Modules\Referrals\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Referrals\Models\ReferralVisitor;
use Modules\Resellers\Models\ResellerProfile;

/**
 * Anonymous visitor identity (DD-20). The app keeps a random token in secure storage; only its SHA-256 is stored,
 * so a leaked database cannot be used to act as a visitor. When the visitor registers or signs in, the visitor
 * and its attributions are linked to the account (P12 task 6).
 */
class VisitorService
{
    /** @return array{visitor: ReferralVisitor, token: string} */
    public function create(): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $visitor = new ReferralVisitor;
        $visitor->forceFill([
            'token_hash' => self::hash($token),
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ])->save();

        return ['visitor' => $visitor, 'token' => $token];
    }

    /** The visitor for a token, or null. Updates last_seen_at. */
    public function find(?string $token): ?ReferralVisitor
    {
        if ($token === null || $token === '' || strlen($token) > 64) {
            return null;
        }

        $visitor = ReferralVisitor::query()->where('token_hash', self::hash($token))->first();
        if ($visitor !== null) {
            $visitor->forceFill(['last_seen_at' => now()])->save();
        }

        return $visitor;
    }

    /**
     * Links an anonymous visitor to an account (registration or sign-in). A visitor already linked to another
     * account is left as it is. Attributions follow the visitor, except those on the account's own links (D-18).
     */
    public function linkToUser(ReferralVisitor $visitor, User $user): void
    {
        if ($visitor->user_id !== null && $visitor->user_id !== $user->id) {
            return;
        }

        DB::transaction(function () use ($visitor, $user): void {
            if ($visitor->user_id === null) {
                $visitor->forceFill(['user_id' => $user->id, 'linked_at' => now()])->save();
            }

            $ownProfile = ResellerProfile::query()->where('user_id', $user->id)->value('id');

            DB::table('referral_attributions as a')
                ->where('a.visitor_id', $visitor->id)
                ->whereNull('a.user_id')
                ->when($ownProfile !== null, fn ($q) => $q->whereNotIn('a.referral_link_id', fn ($s) => $s->select('id')->from('referral_links')->where('reseller_profile_id', $ownProfile)))
                ->update(['a.user_id' => $user->id, 'a.user_linked_at' => now(), 'a.updated_at' => now()]);
        });
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
