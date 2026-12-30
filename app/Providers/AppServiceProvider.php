<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // الأدمن فقط: العمولة وإدارة حسابات الموظفين
        Gate::define('admin-only', fn (User $user) => $user->isAdmin());

        // قراءة التقارير واللوحة: أدمن + محاسب
        Gate::define('staff-read', fn (User $user) => $user->isStaff());

        // العمليات المالية (تحويل، تسجيل دفعات): أدمن فقط
        Gate::define('staff-finance', fn (User $user) => $user->canManageFinance());
    }
}
