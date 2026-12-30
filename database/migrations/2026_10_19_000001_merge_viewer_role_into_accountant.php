<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * دمج دور «مشاهد» في «محاسب».
 *
 * المحاسب صار دور القراءة فقط (اللوحة + التقارير)، فأي حساب viewer موجود
 * يتحوّل إلى accountant بنفس صلاحياته الفعلية تماماً، فلا يتغيّر ما يراه.
 *
 * UPDATE فقط — لا حذف. قيمة 'viewer' تبقى في enum دون استخدام (أأمن من تصغيره).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('role', 'viewer')->update(['role' => 'accountant']);
    }

    public function down(): void
    {
        // لا رجوع: لا يمكن معرفة من كان viewer ومن كان accountant بعد الدمج
    }
};
