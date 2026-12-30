<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * إضافة فقط — جدول جديد، لا يمس أي بيانات موجودة.
 *
 * رموز إعادة تعيين كلمة المرور: لا يُخزَّن الرمز نفسه، بل بصمته (HMAC).
 * رمز واحد فعّال لكل بريد، مع عدّاد محاولات وانتهاء صلاحية.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('password_reset_codes')) {
            Schema::create('password_reset_codes', function (Blueprint $table) {
                $table->id();
                $table->string('email')->index();
                $table->string('code_hash', 64);
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->timestamp('expires_at');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // لا نتراجع تلقائياً
    }
};
