<?php

namespace Modules\Users\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Users\Models\Address;

/**
 * Customer addresses. At most one active default per user; the database enforces it with a
 * generated-column unique key (uq_address_one_default), so the old default is cleared first.
 */
class AddressService
{
    /** @param  array<string, mixed>  $data */
    public function create(User $user, array $data): Address
    {
        return DB::transaction(function () use ($user, $data): Address {
            $makeDefault = (bool) ($data['is_default'] ?? false) || ! $user->addresses()->where('is_active', true)->exists();

            if ($makeDefault) {
                $this->clearDefault($user);
            }

            $address = new Address;
            $address->fill([...$data, 'user_id' => $user->id, 'is_default' => $makeDefault, 'is_active' => true])->save();

            return $address;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(Address $address, array $data): Address
    {
        return DB::transaction(function () use ($address, $data): Address {
            $deactivating = array_key_exists('is_active', $data) && ! $data['is_active'];

            if ($deactivating) {
                // An inactive address cannot stay the default.
                $data['is_default'] = false;
            } elseif (($data['is_default'] ?? false) === true && ! $address->is_default) {
                $this->clearDefault($address->user);
            }

            $address->fill($data)->save();

            return $address->refresh();
        });
    }

    private function clearDefault(User $user): void
    {
        $user->addresses()->where('is_default', true)->update(['is_default' => false]);
    }
}
