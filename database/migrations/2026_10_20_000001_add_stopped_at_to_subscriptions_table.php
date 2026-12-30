<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * إضافة فقط — عمود nullable، لا تعديل لأي بيانات موجودة.
 *
 * stopped_at: وقت إيقاف المشترك لاشتراكه عند بداية سنة جديدة (null = غير متوقف).
 * نستخدم عموداً مستقلاً ولا نمسّ عمود status (قيمه المسموحة غير معروفة هنا)،
 * فتبقى status = 'active' ويبقى منطق store/change كما هو.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('subscriptions', 'stopped_at')) {
            Schema::table('subscriptions', function (Blueprint $table) {
                $table->timestamp('stopped_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        // لا نتراجع تلقائياً حفاظاً على البيانات
    }
};
