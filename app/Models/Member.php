<?php

namespace App\Models;

use App\Services\SmsService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Member extends Model
{
    use SoftDeletes;

    /** status_reason given to members imported without a mobile number (they have no login yet). */
    public const NO_PHONE_FLAG = 'No mobile number - add one to create their login.';

    public const STATUSES = [
        'pending' => 'Pending',
        'active' => 'Active',
        'suspended' => 'Suspended',
        'inactive' => 'Inactive',
        'rejected' => 'Rejected',
    ];

    protected $fillable = [
        'member_no', 'user_id', 'full_name', 'national_id', 'phone', 'email', 'residential_address',
        'alternative_contact', 'registration_date', 'status', 'source', 'approved_by', 'approved_at',
        'rejected_by', 'rejected_at', 'rejection_reason', 'status_reason',
    ];

    protected $casts = [
        'registration_date' => 'date',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    public function user() { return $this->belongsTo(User::class); }
    public function wallet() { return $this->hasOne(Wallet::class); }
    public function beneficiaries() { return $this->hasMany(Beneficiary::class); }
    public function invoices() { return $this->hasMany(Invoice::class); }
    public function payments() { return $this->hasMany(Payment::class); }
    public function walletTransactions() { return $this->hasMany(WalletTransaction::class); }
    public function cases() { return $this->hasMany(WelfareCase::class); }
    public function approver() { return $this->belongsTo(User::class, 'approved_by'); }

    public function scopeActive($q) { return $q->where('status', 'active'); }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }

    /** The member's login username: their phone number as stored (07XXXXXXXX). */
    public function getLoginUsernameAttribute(): ?string
    {
        return SmsService::localPhone($this->phone);
    }

    /** Phones are always stored as 07XXXXXXXX (foreign numbers keep their +country code). */
    public function setPhoneAttribute($value): void
    {
        $this->attributes['phone'] = SmsService::localPhone($value);
    }

    public function scopeWithoutPhone($q)
    {
        return $q->where(fn ($q) => $q->whereNull('phone')->orWhere('phone', ''));
    }

    /** Empty National ID is stored as NULL so several members may leave it out. */
    public function setNationalIdAttribute($value): void
    {
        $value = is_string($value) ? trim($value) : $value;
        $this->attributes['national_id'] = ($value === '' || $value === null) ? null : $value;
    }

    /**
     * Is this phone number already used by another (non-rejected) member?
     * Compared in normalised form so 0712 345 678 and +254712345678 match.
     */
    public static function phoneTaken(?string $phone, ?int $ignoreId = null): bool
    {
        $target = SmsService::normalizePhone($phone);
        if (! $target) {
            return false;
        }
        return self::where('status', '!=', 'rejected')
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->pluck('phone')
            ->contains(fn ($p) => SmsService::normalizePhone($p) === $target);
    }

    public function getBalanceAttribute(): float
    {
        return (float) ($this->wallet->balance ?? 0);
    }

    public function outstandingAmount(): float
    {
        return (float) $this->invoices()->open()->selectRaw('COALESCE(SUM(amount - amount_paid),0) as o')->value('o');
    }
}
