<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\PasswordResetCode;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;

/**
 * إعادة تعيين كلمة المرور بالرمز (مناسبة للتطبيق: لا تحتاج صفحة ويب).
 *
 *  POST /api/auth/forgot-password   { email }                     → يرسل رمزاً من 6 أرقام
 *  POST /api/auth/reset-password    { email, code, password }     → يعيّن كلمة المرور
 *
 * الأمان:
 *  - الرمز صالح 15 دقيقة، ويُستخدم مرة واحدة، ويُخزَّن كبصمة HMAC لا كنص.
 *  - 5 محاولات خاطئة كحد أقصى ثم يُلغى الرمز.
 *  - فاصل 60 ثانية بين طلبين لنفس البريد + throttle على المسارين.
 *  - رد "forgot" واحد سواء كان البريد مسجلاً أم لا.
 *  - عند النجاح تُنهى كل جلسات الحساب (قد يكون الحساب مخترقاً).
 */
class PasswordResetController extends Controller
{
    private const TTL_MINUTES      = 15;
    private const COOLDOWN_SECONDS = 60;
    private const MAX_ATTEMPTS     = 5;

    private function normalize(string $email): string
    {
        return strtolower(trim($email));
    }

    private function hashCode(string $email, string $code): string
    {
        return hash_hmac('sha256', $email . '|' . $code, (string) config('app.key'));
    }

    private function fail($validator): JsonResponse
    {
        return response()->json([
            'message' => $validator->errors()->first(),
            'errors'  => $validator->errors(),
        ], 422);
    }

    // ══════════════════════════════════════════════════════════
    // POST /api/auth/forgot-password
    // ══════════════════════════════════════════════════════════
    public function sendCode(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email|max:255',
        ], [
            'email.required' => 'البريد الإلكتروني مطلوب.',
            'email.email'    => 'صيغة البريد الإلكتروني غير صحيحة.',
        ]);

        if ($validator->fails()) {
            return $this->fail($validator);
        }

        $email = $this->normalize($request->email);

        $generic = response()->json([
            'message'              => 'إن كان البريد مسجلاً لدينا فقد أرسلنا إليه رمز إعادة التعيين.',
            'expires_in_minutes'   => self::TTL_MINUTES,
            'resend_after_seconds' => self::COOLDOWN_SECONDS,
        ], 200);

        try {
            // تنظيف الرموز القديمة جداً (يبقي الجدول صغيراً دون جدولة مهمة)
            DB::table('password_reset_codes')
                ->where('expires_at', '<', Carbon::now()->subDay())
                ->delete();

            $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
            if (! $user) {
                return $generic;
            }

            // فاصل بين الطلبات (نفس الرد العام، فلا يُكشف شيء)
            $recent = DB::table('password_reset_codes')
                ->where('email', $email)
                ->where('created_at', '>', Carbon::now()->subSeconds(self::COOLDOWN_SECONDS))
                ->exists();
            if ($recent) {
                return $generic;
            }

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            DB::transaction(function () use ($email, $code) {
                DB::table('password_reset_codes')->where('email', $email)->delete(); // رمز واحد فعّال
                DB::table('password_reset_codes')->insert([
                    'email'      => $email,
                    'code_hash'  => $this->hashCode($email, $code),
                    'attempts'   => 0,
                    'expires_at' => Carbon::now()->addMinutes(self::TTL_MINUTES),
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
            });

            Notification::route('mail', $user->email)
                ->notify(new PasswordResetCode($code, self::TTL_MINUTES));
        } catch (\Throwable $e) {
            // لا نُظهر الفشل للعميل حتى لا نكشف وجود الحساب؛ نسجّله للمراجعة
            Log::error('[PasswordReset.sendCode] ' . $e->getMessage());
        }

        return $generic;
    }

    // ══════════════════════════════════════════════════════════
    // POST /api/auth/reset-password
    // ══════════════════════════════════════════════════════════
    public function reset(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email'    => 'required|string|email|max:255',
            'code'     => 'required|digits:6',
            'password' => 'required|string|min:8|max:100',
        ], [
            'email.required'    => 'البريد الإلكتروني مطلوب.',
            'email.email'       => 'صيغة البريد الإلكتروني غير صحيحة.',
            'code.required'     => 'رمز التحقق مطلوب.',
            'code.digits'       => 'رمز التحقق يتكون من 6 أرقام.',
            'password.required' => 'كلمة المرور الجديدة مطلوبة.',
            'password.min'      => 'كلمة المرور يجب ألا تقل عن 8 أحرف.',
        ]);

        if ($validator->fails()) {
            return $this->fail($validator);
        }

        $email = $this->normalize($request->email);

        $invalid = fn (string $msg) => response()->json([
            'message' => $msg,
            'errors'  => ['code' => [$msg]],
        ], 422);

        try {
            // قفل الصف: يمنع تجريب رموز كثيرة بالتوازي لتجاوز حد المحاولات
            return DB::transaction(function () use ($request, $email, $invalid) {
                $row = DB::table('password_reset_codes')
                    ->where('email', $email)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if (! $row || Carbon::parse($row->expires_at)->isPast()) {
                    return $invalid('الرمز غير صحيح أو منتهي الصلاحية. اطلب رمزاً جديداً.');
                }

                if ($row->attempts >= self::MAX_ATTEMPTS) {
                    DB::table('password_reset_codes')->where('id', $row->id)->delete();
                    return $invalid('تجاوزت عدد المحاولات. اطلب رمزاً جديداً.');
                }

                if (! hash_equals($row->code_hash, $this->hashCode($email, (string) $request->code))) {
                    $attempts = $row->attempts + 1;
                    if ($attempts >= self::MAX_ATTEMPTS) {
                        DB::table('password_reset_codes')->where('id', $row->id)->delete();
                        return $invalid('تجاوزت عدد المحاولات. اطلب رمزاً جديداً.');
                    }
                    DB::table('password_reset_codes')->where('id', $row->id)->update([
                        'attempts'   => $attempts,
                        'updated_at' => Carbon::now(),
                    ]);
                    $left = self::MAX_ATTEMPTS - $attempts;
                    return $invalid("الرمز غير صحيح. تبقّى {$left} محاولات.");
                }

                $user = User::whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
                if (! $user) {
                    DB::table('password_reset_codes')->where('email', $email)->delete();
                    return $invalid('الرمز غير صحيح أو منتهي الصلاحية. اطلب رمزاً جديداً.');
                }

                $user->password = Hash::make($request->password);
                // وصول الرمز إلى البريد يثبت ملكية الصندوق
                if (! $user->email_verified_at) {
                    $user->email_verified_at = now();
                }
                $user->save();

                $user->tokens()->delete();
                DB::table('password_reset_codes')->where('email', $email)->delete();

                return response()->json([
                    'message' => 'تم تعيين كلمة المرور بنجاح. سجّل الدخول بكلمة المرور الجديدة.',
                ], 200);
            });
        } catch (\Throwable $e) {
            Log::error('[PasswordReset.reset] ' . $e->getMessage());
            return response()->json(['message' => 'تعذر إعادة تعيين كلمة المرور'], 500);
        }
    }
}
