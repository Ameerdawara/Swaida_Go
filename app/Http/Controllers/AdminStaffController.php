<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * إدارة حسابات الموظفين (محاسب = قراءة فقط) — للأدمن فقط.
 *
 * قواعد الأمان:
 *  - لا يمكن إنشاء أدمن جديد من هنا (فقط محاسب).
 *  - لا يمكن تعديل حساب أدمن، ولا تعديل حسابك الخاص.
 *  - لا حذف نهائي: التعطيل فقط، وتُلغى كل توكنات الحساب فوراً.
 */
class AdminStaffController extends Controller
{
    private const ASSIGNABLE_ROLES = [User::ROLE_ACCOUNTANT];

    private function row(User $u): array
    {
        return [
            'id'         => $u->id,
            'full_name'  => $u->full_name,
            'email'      => $u->email,
            'phone'      => $u->phone,
            'role'       => $u->role,
            'is_active'  => $u->isActive(),
            'created_at' => optional($u->created_at)->toDateTimeString(),
        ];
    }

    private function validationError($validator): JsonResponse
    {
        return response()->json([
            'message' => $validator->errors()->first(),
            'errors'  => $validator->errors(),
        ], 422);
    }

    // GET /api/admin/staff
    public function index(): JsonResponse
    {
        $order = array_flip(User::STAFF_ROLES); // admin, accountant

        $staff = User::whereIn('role', User::STAFF_ROLES)
            ->orderBy('full_name')
            ->get()
            ->sortBy(fn (User $u) => $order[$u->role] ?? 99)
            ->map(fn (User $u) => $this->row($u))
            ->values();

        return response()->json(['data' => $staff], 200);
    }

    // POST /api/admin/staff
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'full_name' => 'required|string|max:255',
            'email'     => 'required|string|email|max:255|unique:users,email',
            'phone'     => 'required|string|max:20|unique:users,phone',
            'password'  => 'required|string|min:8|max:100',
            'role'      => 'required|in:' . implode(',', self::ASSIGNABLE_ROLES),
        ], [
            'full_name.required' => 'الاسم مطلوب.',
            'email.required'     => 'البريد الإلكتروني مطلوب.',
            'email.email'        => 'صيغة البريد الإلكتروني غير صحيحة.',
            'email.unique'       => 'هذا البريد مستخدم من قبل.',
            'phone.required'     => 'رقم الهاتف مطلوب.',
            'phone.unique'       => 'رقم الهاتف مستخدم من قبل.',
            'password.required'  => 'كلمة المرور مطلوبة.',
            'password.min'       => 'كلمة المرور يجب ألا تقل عن 8 أحرف.',
            'role.required'      => 'يرجى اختيار الدور.',
            'role.in'            => 'الدور يجب أن يكون محاسباً.',
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        try {
            $user = new User();
            $user->full_name         = $request->full_name;
            $user->email             = $request->email;
            $user->phone             = $request->phone;
            $user->password          = Hash::make($request->password);
            $user->role              = $request->role;
            $user->is_active         = true;
            // حسابات الموظفين يُنشئها الأدمن، فلا تحتاج توثيق بريد/هاتف
            $user->email_verified_at = now();
            $user->phone_verified_at = now();
            $user->save();
        } catch (\Throwable $e) {
            Log::error('[AdminStaff.store] ' . $e->getMessage());
            return response()->json(['message' => 'تعذر إنشاء الحساب'], 500);
        }

        return response()->json([
            'message' => 'تم إنشاء الحساب بنجاح.',
            'data'    => $this->row($user),
        ], 201);
    }

    // PATCH /api/admin/staff/{id}
    public function update(Request $request, int $id): JsonResponse
    {
        $staff = User::whereIn('role', User::STAFF_ROLES)->findOrFail($id);

        if ($staff->id === $request->user()->id) {
            return response()->json(['message' => 'لا يمكنك تعديل حسابك من هذه الشاشة.'], 403);
        }
        if ($staff->role === User::ROLE_ADMIN) {
            return response()->json(['message' => 'لا يمكن تعديل حساب أدمن.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'full_name' => 'sometimes|required|string|max:255',
            'role'      => 'sometimes|required|in:' . implode(',', self::ASSIGNABLE_ROLES),
            'is_active' => 'sometimes|required|boolean',
            'password'  => 'sometimes|required|string|min:8|max:100',
        ], [
            'full_name.required' => 'الاسم مطلوب.',
            'role.in'            => 'الدور يجب أن يكون محاسباً.',
            'is_active.boolean'  => 'قيمة التفعيل غير صحيحة.',
            'password.min'       => 'كلمة المرور يجب ألا تقل عن 8 أحرف.',
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator);
        }

        $revokeTokens = false;

        if ($request->has('full_name')) {
            $staff->full_name = $request->full_name;
        }
        if ($request->has('role') && $request->role !== $staff->role) {
            $staff->role  = $request->role;
            $revokeTokens = true; // لإعادة تسجيل الدخول بالدور الجديد
        }
        if ($request->has('is_active')) {
            $active = $request->boolean('is_active');
            if ($active !== $staff->isActive()) {
                $staff->is_active = $active;
                if (! $active) {
                    $revokeTokens = true;
                }
            }
        }
        if ($request->filled('password')) {
            $staff->password = Hash::make($request->password);
            $revokeTokens    = true;
        }

        try {
            $staff->save();
            if ($revokeTokens) {
                $staff->tokens()->delete();
            }
        } catch (\Throwable $e) {
            Log::error('[AdminStaff.update] ' . $e->getMessage());
            return response()->json(['message' => 'تعذر تحديث الحساب'], 500);
        }

        return response()->json([
            'message' => 'تم تحديث الحساب بنجاح.',
            'data'    => $this->row($staff->fresh()),
        ], 200);
    }
}
