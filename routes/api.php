<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\AppFundController;
use App\Http\Controllers\CharityFundController;
use App\Http\Controllers\FundTransferController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminHistoricalPaymentController;
use App\Http\Controllers\AdminStaffController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PasswordResetController;
use App\Models\Payment;
use App\Models\User;
/*
|--------------------------------------------------------------------------
| API Routes - Swaida Go
|--------------------------------------------------------------------------
*/

// -----------------------------------------------------------
// 1. المسارات العامة (Public Routes)
// -----------------------------------------------------------

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login',    [AuthController::class, 'login']);

Route::get('/email/verify/{id}/{hash}', function (Request $request, $id, $hash) {
    $user = User::findOrFail($id);
    if (! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
        return response()->json(['message' => 'رابط التوثيق غير صالح أو منتهي الصلاحية.'], 403);
    }
    if ($user->hasVerifiedEmail()) {
        return response()->json(['message' => 'البريد الإلكتروني موثق مسبقاً.'], 200);
    }
    if ($user->markEmailAsVerified()) {
        event(new \Illuminate\Auth\Events\Verified($user));
    }
    return response()->json(['message' => 'تم توثيق البريد الإلكتروني بنجاح.'], 200);
})->middleware(['signed'])->name('verification.verify');

// تأكيد تغيير البريد من الملف الشخصي (رابط موقَّع يصل للبريد الجديد)
Route::get('/email/change/verify/{id}/{hash}', [ProfileController::class, 'verifyEmailChange'])
    ->middleware(['signed', 'throttle:20,1'])
    ->name('email.change.verify');

// نسيت كلمة المرور: رمز من 6 أرقام عبر البريد
Route::post('/auth/forgot-password', [PasswordResetController::class, 'sendCode'])->middleware('throttle:5,1');
Route::post('/auth/reset-password',  [PasswordResetController::class, 'reset'])->middleware('throttle:10,1');

Route::get('/auth/email-verification-status', [AuthController::class, 'checkEmailVerificationStatus']);
Route::post('/auth/resend-email-verification', [AuthController::class, 'resendEmailVerification']);
Route::post('/verify-otp',      [AuthController::class, 'verifyOtp']);
Route::post('/auth/resend-otp', [AuthController::class, 'resendOtp']);
Route::post('/payment/webhook', [PaymentController::class, 'webhook']);

// ── Mock payment — للتطوير المحلي فقط ──────────────────────
// هذه المسارات عامة (بدون auth) لأن الـ WebView يفتحها كمتصفح
if (app()->environment('local')) {

    // STEP 1: يعرض صفحة تأكيد HTML — المستخدم يختار تأكيد أو إلغاء
    Route::get('/payment/mock-success', function (Request $request) {
        $paymentIds = $request->query('payment_ids', '');
        $ids        = array_filter(explode(',', $paymentIds));

        if (empty($ids)) {
            return response()->json(['message' => 'لا توجد معرّفات دفعات'], 400);
        }

        return response('
<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>تأكيد الدفع</title>
  <style>
    * { margin:0; padding:0; box-sizing:border-box; }
    body {
      font-family: Arial, sans-serif; background: #f4f7f5;
      display:flex; align-items:center; justify-content:center;
      min-height:100vh; padding:24px;
    }
    .card {
      background:white; border-radius:20px; padding:36px 28px;
      max-width:380px; width:100%;
      box-shadow:0 4px 24px rgba(0,0,0,0.08); text-align:center;
    }
    .icon { font-size:56px; margin-bottom:16px; }
    h2   { color:#1a3a2a; font-size:20px; margin-bottom:8px; }
    p    { color:#6b7280; font-size:14px; margin-bottom:28px; line-height:1.6; }
    .btn {
      display:block; width:100%; padding:14px;
      background:linear-gradient(135deg,#2d6a4f,#40916c);
      color:white; border:none; border-radius:12px;
      font-size:16px; font-weight:bold; cursor:pointer;
      text-decoration:none; margin-bottom:12px;
    }
    .btn-cancel { background:none; color:#ef4444; border:1.5px solid #ef4444; }
    .badge {
      margin-top:20px; font-size:11px; color:#9ca3af;
      display:flex; align-items:center; justify-content:center; gap:4px;
    }
  </style>
</head>
<body>
  <div class="card">
    <div class="icon">💳</div>
    <h2>تأكيد الدفع التجريبي</h2>
    <p>هذه بيئة اختبار محلية.<br>اضغط "تأكيد الدفع" لمحاكاة إتمام العملية.</p>
    <a href="/api/payment/mock-confirm?payment_ids=' . htmlspecialchars($paymentIds) . '" class="btn">
      ✅ تأكيد الدفع
    </a>
    <a href="/api/payment/cancel" class="btn btn-cancel">
      ❌ إلغاء
    </a>
    <div class="badge">🔒 بيئة تطوير محلية فقط</div>
  </div>
</body>
</html>
        ', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    });

    // STEP 2: ينفّذ الدفع فعلاً بعد تأكيد المستخدم
    Route::get('/payment/mock-confirm', function (Request $request) {
        $paymentIds = array_filter(explode(',', $request->query('payment_ids', '')));

        if (empty($paymentIds)) {
            return response()->json(['message' => 'لا توجد معرّفات دفعات'], 400);
        }

        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $payments = \App\Models\Payment::whereIn('id', $paymentIds)
                ->whereNull('paid_at')
                ->get();

            foreach ($payments as $payment) {
                $payment->status              = 'paid';
                $payment->paid_at             = \Carbon\Carbon::now();
                // رقم مرجعي واضح يظهر كـ receipt number
                $payment->payment_gateway_ref = 'MOCK-' . strtoupper(\Illuminate\Support\Str::random(8));
                $payment->save();
            }

            $appFund = \App\Models\AppFund::firstOrCreate(['id' => 1]);
            $appFund->balance     += $payments->sum('amount');
            $appFund->last_updated = \Carbon\Carbon::now();
            $appFund->save();

            \Illuminate\Support\Facades\DB::commit();
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json(['message' => 'فشل: ' . $e->getMessage()], 500);
        }

        // ⚠️ مهم: Flutter يكتشف النجاح عبر _successUrlPattern = '/payment/success'
        // لذلك الـ redirect يجب أن يحتوي هذا المسار بالضبط
        return redirect(url('/api/payment/success?session_id=mock_' . time()));
    });

    // مسار الإلغاء — Flutter يكتشف /payment/cancel ويعود لـ /home
    Route::get('/payment/cancel', function () {
        return response(
            '<h3 style="text-align:center;margin-top:40px;font-family:Arial;color:#ef4444">تم إلغاء الدفع</h3>',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    });
}
// ───────────────────────────────────────────────────────────


// صفحة العودة من Tap بعد الدفع (تعمل في كل البيئات).
// لا تعالج الدفع: التسجيل يتم عبر الـ webhook فقط.
Route::get('/payment/success', function () {
    return response(
        '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<h3 dir="rtl" style="text-align:center;margin-top:40px;font-family:Arial">انتهت عملية الدفع. عد إلى التطبيق للتحقق.</h3>',
        200,
        ['Content-Type' => 'text/html; charset=UTF-8']
    );
});

// -----------------------------------------------------------
// 2. المسارات المحمية - للمشتركين (Authenticated Users)
// -----------------------------------------------------------

Route::middleware('auth:sanctum')->group(function () {
   Route::get('/notifications', function (Request $request) {
    return response()->json(
        $request->user()
            ->notifications()
            ->latest()
            ->get()
            ->map(fn($n) => [
                'id'         => $n->id,
                'type'       => $n->type,
                'title'      => $n->data['title'] ?? '',
                'body'       => $n->data['body'] ?? '',
                'read_at'    => $n->read_at,
                'created_at' => $n->created_at,
            ])
    );
});

Route::post('/notifications/{id}/read', function (Request $request, $id) {
    $request->user()
        ->notifications()
        ->where('id', $id)
        ->update(['read_at' => now()]);

    return response()->json(['message' => 'تم التعليم كمقروء']);
});

    Route::get('/user', function (Request $request) {
        $user = $request->user()->load(['subscription.payments']);

        $monthNames = [
            1 => 'يناير', 2 => 'فبراير', 3 => 'مارس', 4 => 'أبريل',
            5 => 'مايو', 6 => 'يونيو', 7 => 'يوليو', 8 => 'أغسطس',
            9 => 'سبتمبر', 10 => 'أكتوبر', 11 => 'نوفمبر', 12 => 'ديسمبر',
        ];

        return response()->json([
            'id'        => $user->id,
            'full_name' => $user->full_name,
            'email'     => $user->email,
            'pending_email' => $user->pending_email,
            'phone'     => $user->phone,
            'joined_at' => $user->created_at->toDateString(),

            'subscription' => $user->subscription ? [
                'id'             => $user->subscription->id,
                'annual_amount'  => (float) $user->subscription->annual_amount,
                'monthly_amount' => (float) $user->subscription->monthly_amount,
                'start_date'     => $user->subscription->start_date,

                'months' => $user->subscription->payments
                    ->where('year', (int) now()->year)
                    ->sortBy('month_number')
                    ->map(fn($p) => [
                    'month_number' => $p->month_number,
                    'month_name'   => ($monthNames[$p->month_number] ?? 'شهر') . ' ' . $p->year,
                    'status'       => Payment::getStatus($p->month_number, $p->year, $p->paid_at),
                    'amount'       => (float) $p->amount,
                    'paid_at'      => $p->paid_at,
                ])->values(),
            ] : null,

            'payment_history' => $user->subscription
                ? $user->subscription->payments
                    ->filter(fn($p) => $p->paid_at !== null)
                    ->map(fn($p) => [
                        'id'             => $p->id,
                        'months'         => [$p->month_number],
                        'amount'         => (float) $p->amount,
                        'paid_at'        => $p->paid_at,
                        'receipt_number' => $p->payment_gateway_ref ?? 'REC-' . str_pad($p->id, 6, '0', STR_PAD_LEFT),
                    ])->values()
                : [],
        ]);
    });

    // الملف الشخصي (لكل المستخدمين المسجَّلين)
    Route::patch('/profile',          [ProfileController::class, 'update']);
    Route::post('/profile/password',  [ProfileController::class, 'changePassword'])->middleware('throttle:5,1');
    Route::post('/profile/email',     [ProfileController::class, 'requestEmailChange'])->middleware('throttle:5,1');

    Route::post('/update-fcm-token', [AuthController::class, 'updateFcmToken']);

    // حذف الحساب (POST وليس DELETE: بعض الاستضافات تحجب جسم DELETE)
    Route::post('/account/delete', [AuthController::class, 'deleteAccount'])->middleware('throttle:5,1');

    Route::post('/logout', function (Request $request) {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'تم تسجيل الخروج بنجاح.'], 200);
    });

    Route::prefix('subscription')->group(function () {
        Route::post('/', [SubscriptionController::class, 'store']);
        Route::get('/',  [SubscriptionController::class, 'show']);
        Route::post('/change-preview', [SubscriptionController::class, 'previewChange'])->middleware('throttle:30,1');
        Route::post('/change',         [SubscriptionController::class, 'change'])->middleware('throttle:10,1');
        // بداية سنة جديدة: دفع المتأخرات ثم تجديد / تغيير / إيقاف
        Route::get('/year-status',     [SubscriptionController::class, 'yearStatus']);
        Route::post('/renew',          [SubscriptionController::class, 'renew'])->middleware('throttle:10,1');
        Route::post('/stop',           [SubscriptionController::class, 'stop'])->middleware('throttle:10,1');
    });

    Route::prefix('payment')->group(function () {
        Route::post('/initiate', [PaymentController::class, 'initiate']);
        Route::get('/latest-receipt', [PaymentController::class, 'latestReceipt']);
    });

    Route::get('/settings/commission', [SettingController::class, 'getCommission']);

    // -----------------------------------------------------------
    // 3. مسارات الإدارة - للمدير فقط
    // -----------------------------------------------------------

    Route::prefix('admin')->group(function () {

        // قراءة التقارير واللوحة — أدمن + محاسب
        Route::middleware('can:staff-read')->group(function () {
            Route::get('/dashboard-stats',    [AdminController::class, 'dashboardStats']);
            Route::get('/subscribers-report', [AdminController::class, 'subscribersReport']);
            Route::get('/fund-summary',       [AdminController::class, 'fundSummary']);
            Route::get('/fund-transfers',     [AdminController::class, 'fundTransfers']);
            Route::get('/yearly-report',      [AdminController::class, 'yearlyReport']);
            Route::get('/report-years',       [AdminController::class, 'reportYears']);
            Route::get('/app-fund',           [AppFundController::class, 'index']);
            Route::get('/charity-fund',       [CharityFundController::class, 'index']);
            Route::get('/transfers-history',  [FundTransferController::class, 'index']);
            Route::get('/subscribers-list',   [AdminHistoricalPaymentController::class, 'subscribersList']);
            Route::get('/subscriber-payments/{userId}', [AdminHistoricalPaymentController::class, 'subscriberPayments']);
        });

        // العمليات المالية — أدمن فقط
        Route::middleware('can:staff-finance')->group(function () {
            Route::post('/fund-transfers',            [FundTransferController::class, 'store']);
            Route::post('/mark-historical-paid',      [AdminHistoricalPaymentController::class, 'markHistoricalPaid']);
            Route::post('/payments/mark-manual-paid', [PaymentController::class, 'markPreviousMonthsAsPaid']);
        });

        // الأدمن فقط — العمولة وإدارة حسابات الموظفين
        Route::middleware('IsAdmin')->group(function () {
            Route::post('/settings/commission', [SettingController::class, 'updateCommission']);
            Route::get('/staff',                [AdminStaffController::class, 'index']);
            Route::post('/staff',               [AdminStaffController::class, 'store']);
            Route::patch('/staff/{id}',         [AdminStaffController::class, 'update']);
        });
    });
});
