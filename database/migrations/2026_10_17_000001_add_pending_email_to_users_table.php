<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * إضافة فقط — لا حذف ولا تعديل لأي بيانات موجودة.
 *
 * pending_email: البريد الجديد المطلوب، ينتظر تأكيد المستخدم بالرابط.
 * لا يُستبدل email الفعلي (هوية الدخول) إلا بعد الضغط على الرابط.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'pending_email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('pending_email')->nullable()->after('email');
                $table->index('pending_email', 'users_pending_email_index');
            });
        }
    }

    public function down(): void
    {
        // لا نتراجع تلقائياً
    }
};
