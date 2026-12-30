<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail; // ← تفعيل الواجهة
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;             // ← مطلوب لـ Sanctum

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasApiTokens ;
    protected $fillable = [
        'full_name',
        'email',
        'pending_email',
        'phone',
        'password',
        'phone_otp',
        'phone_otp_expires_at',
        'role',
        'is_active',
        'fcm_token',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'phone_otp',          // لا نكشف الـ OTP المشفّر في الـ Response
        'phone_otp_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at'     => 'datetime',
            'phone_verified_at'     => 'datetime',
            'phone_otp_expires_at'  => 'datetime',
            'is_active'             => 'boolean',
        ];
    }

    // ── Roles ──────────────────────────────────────────────

    public const ROLE_ADMIN      = 'admin';       // كل شيء
    public const ROLE_ACCOUNTANT = 'accountant';  // قراءة فقط: اللوحة + التقارير (بلا عمليات مالية)

    public const STAFF_ROLES   = [self::ROLE_ADMIN, self::ROLE_ACCOUNTANT];
    public const FINANCE_ROLES = [self::ROLE_ADMIN]; // العمليات المالية للأدمن وحده

    /** null (قبل تنفيذ الـ migration) يُعامل كحساب مفعّل حتى لا يُقفل أحد */
    public function isActive(): bool
    {
        return $this->is_active === null ? true : (bool) $this->is_active;
    }

    public function isStaff(): bool
    {
        return $this->isActive() && in_array($this->role, self::STAFF_ROLES, true);
    }

    public function canManageFinance(): bool
    {
        return $this->isActive() && in_array($this->role, self::FINANCE_ROLES, true);
    }

    public function isAdmin(): bool
    {
        return $this->isActive() && $this->role === self::ROLE_ADMIN;
    }

    /** يستثني الحسابات التي حذفها أصحابها (تبقى صفوفاً مجهولة للمحاسبة) */
    public function scopeNotDeleted($query)
    {
        return $query->whereNull('account_deleted_at');
    }

    // ── Relationships ──────────────────────────────────────

    public function subscription()
    {
        return $this->hasOne(Subscription::class);
    }

    public function fundTransfers()
    {
        return $this->hasMany(FundTransfer::class, 'created_by');
    }
}
