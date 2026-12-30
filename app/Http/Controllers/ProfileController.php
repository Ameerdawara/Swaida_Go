<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\VerifyNewEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * تعديل الملف الشخصي (لكل المستخدمين المسجَّلين، مشتركين وموظفين).
 *
 *  PATCH /api/profile            الاسم والهاتف (مباشر)
 *  POST  /api/profile/password   تغيير كلمة المرور (تتطلب الحالية)
 *  POST  /api/profile/email      طلب تغيير البريد (تتطلب كلمة المرور + تأكيد بالرابط)
 *  GET   /api/email/change/verify/{id}/{hash}   رابط التأكيد (موقَّع، عام)
 */
class ProfileController extends Controller
{
    private function payload(User $u): array
    {
        return [
            'id'            => $u->id,
            'full_name'     => $u->full_name,
            'email'         => $u->email,
            'pending_email' => $u->pending_email,
            'phone'         => $u->phone,
            'role'          => $u->role,
        ];
    }

    private function fail($validator): JsonResponse
    {
        return response()->json([
            'message' => $validator->errors()->first(),
            'errors'  => $validator->errors(),
        ], 422);
    }

    private function wrongPassword(): JsonResponse
    {
        return response()->json([
            'message' => 'كلمة المرور الحالية غير صحيحة.',
            'errors'  => ['current_password' => ['كلمة المرور الحالية غير صحيحة.']],
        ], 422);
    }

    // ══════════════════════════════════════════════════════════
    // PATCH /api/profile   { full_name?, phone? }
    // ══════════════════════════════════════════════════════════
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'full_name' => 'sometimes|required|string|min:2|max:255',
            'phone'     => [
                'sometimes', 'required', 'string', 'max:20',
                'regex:/^[0-9+\-\s()]{7,20}$/',
                Rule::unique('users', 'phone')->ignore($user->id),
            ],
        ], [
            'full_name.required' => 'الاسم الكامل مطلوب.',
            'full_name.min'      => 'الاسم قصير جداً.',
            'full_name.max'      => 'الاسم طويل جداً.',
            'phone.required'     => 'رقم الهاتف مطلوب.',
            'phone.regex'        => 'صيغة رقم الهاتف غير صحيحة.',
            'phone.max'          => 'رقم الهاتف طويل جداً.',
            'phone.unique'       => 'رقم الهاتف مستخدم مسبقاً.',
        ]);

        if ($validator->fails()) {
            return $this->fail($validator);
        }

        if ($request->has('full_name')) {
            $user->full_name = trim($request->full_name);
        }
        if ($request->has('phone')) {
            $user->phone = trim($request->phone);
        }

        try {
            $user->save();
        } catch (\Throwable $e) {
            Log::error('[Profile.update] ' . $e->getMessage());
            return response()->json(['message' => 'تعذر تحديث البيانات'], 500);
        }

        return response()->json([
            'message' => 'تم تحديث بياناتك بنجاح.',
            'user'    => $this->payload($user),
        ], 200);
    }

    // ══════════════════════════════════════════════════════════
    // POST /api/profile/password   { current_password, password }
    // ══════════════════════════════════════════════════════════
    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'current_password' => 'required|string',
            'password'         => 'required|string|min:8|max:100|different:current_password',
        ], [
            'current_password.required' => 'كلمة المرور الحالية مطلوبة.',
            'password.required'         => 'كلمة المرور الجديدة مطلوبة.',
            'password.min'              => 'كلمة المرور الجديدة يجب أن تكون 8 أحرف على الأقل.',
            'password.different'        => 'كلمة المرور الجديدة يجب أن تختلف عن الحالية.',
        ]);

        if ($validator->fails()) {
            return $this->fail($validator);
        }

        if (! Hash::check($request->current_password, $user->password)) {
            return $this->wrongPassword();
        }

        try {
            $user->password = Hash::make($request->password);
            $user->save();

            // إنهاء كل الجلسات الأخرى (أجهزة أخرى)، وإبقاء هذه الجلسة
            $current   = $user->currentAccessToken();
            $currentId = $current instanceof PersonalAccessToken ? $current->id : null;
            $user->tokens()
                ->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))
                ->delete();
        } catch (\Throwable $e) {
            Log::error('[Profile.changePassword] ' . $e->getMessage());
            return response()->json(['message' => 'تعذر تغيير كلمة المرور'], 500);
        }

        return response()->json(['message' => 'تم تغيير كلمة المرور بنجاح.'], 200);
    }

    // ══════════════════════════════════════════════════════════
    // POST /api/profile/email   { email, current_password }
    // لا يتغير بريد الدخول الفعلي حتى يضغط المستخدم رابط التأكيد.
    // ══════════════════════════════════════════════════════════
    public function requestEmailChange(Request $request): JsonResponse
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'email'            => 'required|string|email|max:255',
            'current_password' => 'required|string',
        ], [
            'email.required'            => 'البريد الإلكتروني الجديد مطلوب.',
            'email.email'               => 'صيغة البريد الإلكتروني غير صحيحة.',
            'current_password.required' => 'كلمة المرور الحالية مطلوبة.',
        ]);

        if ($validator->fails()) {
            return $this->fail($validator);
        }

        if (! Hash::check($request->current_password, $user->password)) {
            return $this->wrongPassword();
        }

        $new = trim($request->email);

        if (strcasecmp($new, (string) $user->email) === 0) {
            return response()->json(['message' => 'هذا هو بريدك الحالي بالفعل.'], 422);
        }

        $taken = User::where('id', '!=', $user->id)
            ->where(fn ($q) => $q->where('email', $new)->orWhere('pending_email', $new))
            ->exists();
        if ($taken) {
            return response()->json(['message' => 'البريد الإلكتروني مستخدم مسبقاً.'], 422);
        }

        try {
            $user->pending_email = $new;
            $user->save();

            Notification::route('mail', $new)->notify(new VerifyNewEmail($user->id, $new));
        } catch (\Throwable $e) {
            Log::error('[Profile.requestEmailChange] ' . $e->getMessage());
            // فشل الإرسال: لا نترك طلباً معلّقاً
            $user->pending_email = null;
            $user->save();
            return response()->json(['message' => 'تعذر إرسال رسالة التأكيد. حاول لاحقاً.'], 500);
        }

        return response()->json([
            'message'       => 'أرسلنا رابط التأكيد إلى بريدك الجديد. اضغطه خلال 60 دقيقة لإتمام التغيير.',
            'pending_email' => $new,
        ], 200);
    }

    // ══════════════════════════════════════════════════════════
    // GET /api/email/change/verify/{id}/{hash}   (موقَّع)
    // ══════════════════════════════════════════════════════════
    public function verifyEmailChange(Request $request, int $id, string $hash): JsonResponse
    {
        $user = User::find($id);

        if (! $user || empty($user->pending_email)) {
            return response()->json(['message' => 'الرابط غير صالح أو سبق استخدامه.'], 410);
        }

        if (! hash_equals($hash, sha1($user->pending_email))) {
            return response()->json(['message' => 'رابط التأكيد غير صالح.'], 403);
        }

        $pending = $user->pending_email;

        // قد يكون أحدهم سجّل بهذا البريد أثناء انتظار التأكيد
        if (User::where('id', '!=', $user->id)->where('email', $pending)->exists()) {
            $user->pending_email = null;
            $user->save();
            return response()->json(['message' => 'هذا البريد أصبح مستخدماً من حساب آخر.'], 409);
        }

        try {
            $user->email             = $pending;
            $user->pending_email     = null;
            $user->email_verified_at = now();
            $user->save();

            // هوية الدخول تغيّرت: تُلغى كل الجلسات ويُعاد الدخول بالبريد الجديد
            $user->tokens()->delete();
        } catch (\Throwable $e) {
            Log::error('[Profile.verifyEmailChange] ' . $e->getMessage());
            return response()->json(['message' => 'تعذر إتمام التغيير'], 500);
        }

        return response()->json([
            'message' => 'تم تأكيد بريدك الجديد. سجّل الدخول به الآن.',
        ], 200);
    }
}
