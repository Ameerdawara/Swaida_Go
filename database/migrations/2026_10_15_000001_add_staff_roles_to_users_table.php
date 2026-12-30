<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * إضافة فقط — لا حذف ولا تعديل لأي بيانات موجودة.
 *
 *  1) توسيع enum الدور ليشمل: accountant (محاسب) و viewer (مشاهد).
 *     القيم القديمة (subscriber / admin) تبقى كما هي.
 *  2) عمود is_active لتعطيل حساب موظف دون حذفه (الافتراضي: مفعّل).
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement(
                "ALTER TABLE users MODIFY role ENUM('subscriber','admin','accountant','viewer') NOT NULL DEFAULT 'subscriber'"
            );
        }
        // sqlite / غيره: العمود يُعامل كنص ولا يحتاج تعديلاً.

        if (! Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_active')->default(true)->after('role');
            });
        }
    }

    public function down(): void
    {
        // لا نتراجع تلقائياً حفاظاً على الحسابات الموجودة
    }
};
