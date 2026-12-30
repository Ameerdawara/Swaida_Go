<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;

class AuthController extends Controller
{
    // ══════════════════════════════════════════════════════════
    // الثوابت
    // ══════════════════════════════════════════════════════════
    private const LOGIN_LIMIT = 10;
    private const LOGIN_DECAY = 60;      // ثانية
    private const TICKET_TTL_HOURS = 24; // صلاحية تذكرة الدخول التلقائي بعد توثيق البريد

    // ── تذكرة التسجيل ─────────────────────────────────────────
    // أمن: كان GET /auth/email-verification-status يُعيد access_token لأي شخص يعرف بريداً موثّقاً
    // (استيلاء على أي حساب دون كلمة مرور). الآن لا يُصدر التوكن إلا لمن يحمل التذكرة السرية
    // التي أُعطيت لجهاز المسجِّل وحده عند التسجيل. تُستهلك مرة واحدة وتُخزَّن كبصمة لا كنص.
    private function ticketKey(int $userId): string
    {
        return 'email_verify_ticket:' . $userId;
    }

    private function hashTicket(string $ticket): string
    {
        return hash_hmac('sha256', $ticket, (string) config('app.key'));
    }

    // ══════════════════════════════════════════════════════════
    // 1. تسجيل مستخدم جديد
    //    POST /register
    //    - ينشئ المستخدم
    //    - يرسل رابط توثيق البريد (signed URL عبر Laravel المدمج)
    //    - يحفظ FCM token إن أُرسل
    //    لا يُعاد token هنا — يُعاد فقط بعد توثيق البريد
    // ══════════════════════════════════════════════════════════
    public function register(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'full_name' => 'required|string|max:255',
            'email'     => 'required|string|email|max:255|unique:users',
            'phone'     => 'required|string|unique:users',
            'password'  => 'required|string|min:8',
            'fcm_token' => 'nullable|string',
        ], [
            'full_name.required' => 'الاسم الكامل مطلوب.',
            'full_name.max'      => 'الاسم طويل جداً.',
            'email.required'     => 'البريد الإلكتروني مطلوب.',
            'email.email'        => 'صيغة البريد الإلكتروني غير صحيحة.',
            'email.unique'       => 'البريد الإلكتروني مستخدم مسبقاً.',
            'phone.required'     => 'رقم الهاتف مطلوب.',
            'phone.unique'       => 'رقم الهاتف مستخدم مسبقاً.',
            'password.required'  => 'كلمة المرور مطلوبة.',
            'password.min'       => 'كلمة المرور يجب أن تكون 8 أحرف على الأقل.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::create([
            'full_name' => $request->full_name,
            'email'     => $request->email,
            'phone'     => $request->phone,
            'password'  => Hash::make($request->password),
            'role'      => 'subscriber',
            'fcm_token' => $request->fcm_token,
        ]);

        // تذكرة سرية لجهاز المسجِّل (للدخول التلقائي بعد توثيق البريد)
        $ticket = Str::random(48);
        Cache::put($this->ticketKey($user->id), $this->hashTicket($ticket), now()->addHours(self::TICKET_TTL_HOURS));

        // إطلاق حدث Registered → يُرسل Laravel رابط توثيق البريد تلقائياً.
        // فشل الإرسال (SMTP) لا يجوز أن يُرجع 500 بعد إنشاء الحساب: يبقى الحساب بريده مأخوذ
        // ولا يستطيع المستخدم التسجيل مجدداً. نسجّل الخطأ ونترك له زر «إعادة الإرسال».
        $emailSent = true;
        try {
            event(new Registered($user));
        } catch (\Throwable $e) {
            $emailSent = false;
            Log::error('[Register] فشل إرسال رسالة التوثيق: ' . $e->getMessage(), ['user_id' => $user->id]);
        }

        return response()->json([
            'message'             => $emailSent
                ? 'تم التسجيل بنجاح. يرجى توثيق بريدك الإلكتروني.'
                : 'تم التسجيل، لكن تعذر إرسال رسالة التوثيق الآن. اضغط «إعادة الإرسال» بعد قليل.',
            'email_sent'          => $emailSent,
            'verification_ticket' => $ticket,
        ], 201);
    }

    // ══════════════════════════════════════════════════════════
    // 2. إعادة إرسال رابط توثيق البريد الإلكتروني
    //    POST /auth/resend-email-verification
    //    يقبل: email
    // ══════════════════════════════════════════════════════════
    public function resendEmailVerification(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ], [
            'email.required' => 'البريد الإلكتروني مطلوب.',
            'email.email'    => 'صيغة البريد الإلكتروني غير صحيحة.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::where('email', $request->email)->first();

        if (!$user) {
            // نُعيد 200 عمداً لمنع كشف وجود البريد (Security: User Enumeration)
            return response()->json(['message' => 'إذا كان البريد مسجلاً، سيصلك رابط التوثيق.'], 200);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'البريد الإلكتروني موثّق مسبقاً.'], 200);
        }

        // فاصل 60 ثانية لكل بريد (يمنع إغراق صندوق شخص برسائل التوثيق)
        $resendKey = 'verify-resend:' . Str::lower($request->email);
        if (RateLimiter::tooManyAttempts($resendKey, 1)) {
            $seconds = RateLimiter::availableIn($resendKey);
            return response()->json(['message' => "انتظر {$seconds} ثانية قبل إعادة الإرسال."], 429);
        }
        RateLimiter::hit($resendKey, 60);

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            Log::error('[ResendVerification] ' . $e->getMessage(), ['user_id' => $user->id]);
            return response()->json(['message' => 'تعذر إرسال الرسالة حالياً. حاول لاحقاً.'], 500);
        }

        return response()->json(['message' => 'تم إرسال رابط التوثيق مجدداً إلى بريدك الإلكتروني.'], 200);
    }

    // ══════════════════════════════════════════════════════════
    // 3. فحص حالة توثيق البريد الإلكتروني (Polling)
    //    GET /auth/email-verification-status?email=...
    //    Flutter يستدعيه كل 5 ثوانٍ للتحقق من اكتمال التوثيق
    //    عند النجاح → يُنشئ access_token ويُعيده مباشرة (دخول تلقائي)
    // ══════════════════════════════════════════════════════════
    public function checkEmailVerificationStatus(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ], [
            'email.required' => 'البريد الإلكتروني مطلوب.',
            'email.email'    => 'صيغة البريد الإلكتروني غير صحيحة.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // رد واحد لكل الحالات غير الناجحة: لا نكشف وجود البريد ولا حالة توثيقه لمن لا يملك التذكرة
        $notYet = response()->json(['email_verified' => false], 200);

        $ticket = (string) $request->input('ticket', '');
        if ($ticket === '') {
            return $notYet;
        }

        $user = User::where('email', $request->email)->first();
        if (!$user) {
            return $notYet;
        }

        $stored = Cache::get($this->ticketKey($user->id));
        if (!is_string($stored) || !hash_equals($stored, $this->hashTicket($ticket))) {
            return $notYet;
        }

        // التذكرة صحيحة (هذا جهاز المسجِّل) لكن البريد لم يُوثَّق بعد → يستمر الـ polling
        if (!$user->hasVerifiedEmail()) {
            return $notYet;
        }

        // حساب معطَّل لا يحصل على توكن (يتوافق مع login)
        if (!$user->isActive()) {
            Cache::forget($this->ticketKey($user->id));
            return $notYet;
        }

        // ── البريد موثّق + تذكرة صالحة → دخول تلقائي (مرة واحدة) ─────────────
        Cache::forget($this->ticketKey($user->id));
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'email_verified' => true,
            'access_token'   => $token,
            'token_type'     => 'Bearer',
            'user'           => $user,
        ], 200);
    }

    // ══════════════════════════════════════════════════════════
    // 4. تسجيل الدخول
    //    POST /login
    //    يقبل: email + password
    //    يشترط: توثيق البريد فقط
    // ══════════════════════════════════════════════════════════
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email'    => 'required|string|email',
            'password' => 'required|string',
        ], [
            'email.required'    => 'البريد الإلكتروني مطلوب.',
            'email.email'       => 'صيغة البريد الإلكتروني غير صحيحة.',
            'password.required' => 'كلمة المرور مطلوبة.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Rate limiting لمنع Brute Force
        $rateLimitKey = 'login:' . Str::lower($request->email) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($rateLimitKey, self::LOGIN_LIMIT)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            return response()->json([
                'message' => "محاولات كثيرة جداً. حاول بعد {$seconds} ثانية.",
            ], 429);
        }

        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            RateLimiter::hit($rateLimitKey, self::LOGIN_DECAY);
            return response()->json(['message' => 'بيانات الدخول غير صحيحة.'], 401);
        }

        // نجح التحقق — نصفّر العداد
        RateLimiter::clear($rateLimitKey);

        if (!$user->hasVerifiedEmail()) {
            return response()->json(['message' => 'يرجى توثيق بريدك الإلكتروني أولاً.'], 403);
        }

        // حساب موظف معطَّل من الأدمن
        if (!$user->isActive()) {
            return response()->json(['message' => 'تم تعطيل هذا الحساب. تواصل مع مدير النظام.'], 403);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message'      => 'تم تسجيل الدخول بنجاح.',
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'user'         => $user,
        ], 200);
    }

    // ══════════════════════════════════════════════════════════
    // 5. تحديث رمز إشعارات FCM
    //    POST /update-fcm-token  (requires auth:sanctum)
    // ══════════════════════════════════════════════════════════
    public function updateFcmToken(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'fcm_token' => 'required|string',
        ], [
            'fcm_token.required' => 'رمز الإشعارات مطلوب.',
            'fcm_token.string'   => 'صيغة رمز الإشعارات غير صحيحة.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user            = $request->user();
        $user->fcm_token = $request->fcm_token;
        $user->save();

        return response()->json(['message' => 'تم تحديث رمز الإشعارات بنجاح.'], 200);
    }

    // ══════════════════════════════════════════════════════════
    // 6. حذف الحساب (يتطلبه Google Play)
    //    POST /account/delete  (requires auth:sanctum)
    //    يقبل: password — يمسح الهوية ويُبقي السجلات المالية مجهولة
    // ══════════════════════════════════════════════════════════
    public function deleteAccount(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'password' => 'required|string',
        ], [
            'password.required' => 'كلمة المرور مطلوبة لتأكيد الحذف.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = $request->user();

        if ($user->role !== 'subscriber') {
            return response()->json([
                'message' => 'حسابات الإدارة لا تُحذف من التطبيق. تواصل مع مدير النظام.',
            ], 403);
        }

        // 422 وليس 401 حتى لا يعتبره التطبيق انتهاء جلسة فيُخرج المستخدم
        if (!Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'كلمة المرور غير صحيحة.'], 422);
        }

        try {
            DB::transaction(function () use ($user) {
                $subscription = Subscription::where('user_id', $user->id)->lockForUpdate()->first();

                if ($subscription) {
                    // الأشهر غير المدفوعة تُلغى: لا ديون على حساب محذوف ولا تشويه للتقارير.
                    // المدفوعة تبقى كسجل مالي.
                    Payment::where('subscription_id', $subscription->id)
                        ->whereNull('paid_at')
                        ->delete();

                    $subscription->stopped_at = now();
                    $subscription->save();
                }

                $user->notifications()->delete();
                $user->tokens()->delete();

                $user->forceFill([
                    'full_name'            => 'حساب محذوف',
                    'email'                => 'deleted-' . $user->id . '@deleted.invalid',
                    'pending_email'        => null,
                    'phone'                => 'deleted-' . $user->id,
                    'password'             => Hash::make(Str::random(40)),
                    'fcm_token'            => null,
                    'phone_otp'            => null,
                    'phone_otp_expires_at' => null,
                    'is_active'            => false,
                    'account_deleted_at'   => now(),
                ])->save();
            });
        } catch (\Throwable $e) {
            Log::error('[DeleteAccount] ' . $e->getMessage(), ['user_id' => $user->id]);
            return response()->json(['message' => 'تعذر حذف الحساب الآن. حاول لاحقاً.'], 500);
        }

        Cache::forget($this->ticketKey($user->id));

        return response()->json(['message' => 'تم حذف حسابك وبياناتك.'], 200);
    }
}