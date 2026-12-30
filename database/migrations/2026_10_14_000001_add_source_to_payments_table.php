<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * إضافة فقط — لا حذف ولا تعديل لأي بيانات موجودة.
 *
 * السبب الجذري لأخطاء التقارير: الدفعات اليدوية والتاريخية كانت تُسجَّل بـ paid_at = الآن،
 * فتظهر في تقرير الشهر الحالي كأنها أموال وصلت من بوابة الدفع.
 * العمود الجديد source يميّز مصدر الدفعة:
 *   gateway    = دفع إلكتروني عبر Tap
 *   manual     = تسجيل يدوي من المدير
 *   historical = دفعات قبل إطلاق التطبيق
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payments', 'source')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->string('source', 20)->default('gateway')->after('payment_gateway_ref');
            });
        }

        // ملء القيمة للسجلات القديمة (تحديث العمود الجديد فقط):
        // مدفوعة بلا مرجع من البوابة = تسجيل يدوي. الباقي يبقى gateway.
        DB::table('payments')
            ->whereNotNull('paid_at')
            ->whereNull('payment_gateway_ref')
            ->update(['source' => 'manual']);

        // فهارس لتسريع التقارير
        Schema::table('payments', function (Blueprint $table) {
            $table->index('paid_at', 'payments_paid_at_index');
            $table->index(['year', 'month_number'], 'payments_year_month_index');
        });
    }

    public function down(): void
    {
        // لا نحذف العمود تلقائياً حفاظاً على البيانات
    }
};
