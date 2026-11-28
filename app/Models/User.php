<?php

namespace App\Models;

use App\Enums\UserStatus;
use App\Models\Concerns\HasPublicId;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Modules\Assistant\Models\AiAssistantUsage;
use Modules\Auth\Models\Role;
use Modules\Auth\Models\UserRole;
use Modules\Cart\Models\Cart;
use Modules\Currency\Models\Currency;
use Modules\Notifications\Models\UserNotification;
use Modules\Orders\Models\Order;
use Modules\Reels\Models\ReelView;
use Modules\Referrals\Models\ReferralAttribution;
use Modules\Referrals\Models\ReferralClick;
use Modules\Referrals\Models\ReferralCodeAttempt;
use Modules\Referrals\Models\ReferralVisitor;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Reviews\Models\ProductReview;
use Modules\Settings\Models\Language;
use Modules\SpecialRequests\Models\SpecialRequest;
use Modules\Users\Models\Address;
use Modules\Users\Models\DeviceToken;

/**
 * Table `users` (Laravel's table, modified to the P02 schema). Business logic is owned by the Auth module;
 * the model stays here because Laravel's auth configuration depends on it (02-backend.md §2.3).
 *
 * Not mass assignable: password (set by the Auth service), status, roles, verification and login times.
 */
#[Fillable(['name', 'phone', 'email', 'preferred_locale', 'preferred_currency'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPublicId, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            'is_guest' => 'boolean', // D-166: ordered without an account
        ];
    }

    /** @return BelongsToMany<Role, $this, UserRole> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles', 'user_id', 'role_id')
            ->using(UserRole::class)
            ->withPivot('assigned_by')
            ->withTimestamps(createdAt: 'created_at', updatedAt: false);
    }

    /** @return HasOne<ResellerProfile, $this> */
    public function resellerProfile(): HasOne
    {
        return $this->hasOne(ResellerProfile::class, 'user_id');
    }

    /** @return BelongsTo<Language, $this> */
    public function preferredLocale(): BelongsTo
    {
        return $this->belongsTo(Language::class, 'preferred_locale', 'code');
    }

    /** @return BelongsTo<Currency, $this> */
    public function preferredCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'preferred_currency', 'code');
    }

    /** @return HasMany<Address, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class, 'user_id');
    }

    /** @return HasMany<ResellerApplication, $this> */
    public function resellerApplications(): HasMany
    {
        return $this->hasMany(ResellerApplication::class, 'user_id');
    }

    /** @return HasMany<ReferralVisitor, $this> */
    public function referralVisitors(): HasMany
    {
        return $this->hasMany(ReferralVisitor::class, 'user_id');
    }

    /** @return HasMany<ReelView, $this> */
    public function reelViews(): HasMany
    {
        return $this->hasMany(ReelView::class, 'user_id');
    }

    /** @return HasMany<ReferralClick, $this> */
    public function referralClicks(): HasMany
    {
        return $this->hasMany(ReferralClick::class, 'user_id');
    }

    /** @return HasMany<ReferralCodeAttempt, $this> */
    public function referralCodeAttempts(): HasMany
    {
        return $this->hasMany(ReferralCodeAttempt::class, 'user_id');
    }

    /** @return HasMany<ReferralAttribution, $this> */
    public function referralAttributions(): HasMany
    {
        return $this->hasMany(ReferralAttribution::class, 'user_id');
    }

    /** @return HasMany<Cart, $this> */
    public function carts(): HasMany
    {
        return $this->hasMany(Cart::class, 'user_id');
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'user_id');
    }

    /** @return HasMany<ProductReview, $this> */
    public function productReviews(): HasMany
    {
        return $this->hasMany(ProductReview::class, 'user_id');
    }

    /** @return HasMany<SpecialRequest, $this> */
    public function specialRequests(): HasMany
    {
        return $this->hasMany(SpecialRequest::class, 'user_id');
    }

    /** @return HasMany<AiAssistantUsage, $this> */
    public function aiAssistantUsages(): HasMany
    {
        return $this->hasMany(AiAssistantUsage::class, 'user_id');
    }

    /** @return HasMany<UserNotification, $this> */
    public function userNotifications(): HasMany
    {
        return $this->hasMany(UserNotification::class, 'user_id');
    }

    /** @return HasMany<DeviceToken, $this> */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class, 'user_id');
    }
}
