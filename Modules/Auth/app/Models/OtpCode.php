<?php

namespace Modules\Auth\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Modules\Auth\Database\Factories\OtpCodeFactory;
use Modules\Auth\Enums\OtpCodePurpose;

/** Table `otp_codes` (docs/database/data-dictionary.md). Owned by the Auth module. */
class OtpCode extends Model
{
    /** @use HasFactory<OtpCodeFactory> */
    use HasFactory;

    protected $table = 'otp_codes';

    public const UPDATED_AT = null;

    protected $fillable = ['phone', 'purpose', 'expires_at'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'purpose' => OtpCodePurpose::class,
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function newFactory(): OtpCodeFactory
    {
        return OtpCodeFactory::new();
    }
}
