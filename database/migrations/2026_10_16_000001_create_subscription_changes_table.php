<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * إضافة فقط — لا حذف ولا تعديل لأي بيانات موجودة.
 *
 *  1) subscription_changes: سجل تدقيق لكل تغيير باقة (من → إلى، ومتى، وكم شهراً تأثر).
 *  2) payments.checkout_started_at: وقت بدء آخر عملية دفع للدفعة،
 *     نستخدمه لمنع تغيير الباقة أثناء عملية دفع جارية
 *     (وإلا يختلف المبلغ المدفوع عن المطلوب عند وصول الـ webhook).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscription_changes')) {
            Schema::create('subscription_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->decimal('old_annual', 8, 2);
                $table->decimal('new_annual', 8, 2);
                $table->decimal('old_monthly', 8, 2);
                $table->decimal('new_monthly', 8, 2);
                $table->smallInteger('effective_year');
                $table->tinyInteger('effective_month');
                $table->tinyInteger('affected_months');
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('payments', 'checkout_started_at')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->timestamp('checkout_started_at')->nullable()->after('paid_at');
            });
        }
    }

    public function down(): void
    {
        // لا نتراجع تلقائياً حفاظاً على السجل
    }
};
