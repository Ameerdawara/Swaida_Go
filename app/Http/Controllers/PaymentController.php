<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\AppFund;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

class PaymentController extends Controller
{

    // ─────────────────────────────────────────────────────────────────────────
    // Helper: إشعار كل الأدمن والمحاسبين المفعّلين + حفظه في جدول notifications
    // (كان يُرسل لبريد ثابت admin@gmail.com فقط)
    // ─────────────────────────────────────────────────────────────────────────
    private function notifyAdmin(float $totalPaid, string $payerName): void
    {
        try {
            $recipients = \App\Models\User::whereIn('role', \App\Models\User::STAFF_ROLES)
                ->get()
                ->filter(fn ($u) => $u->isActive());

            if ($recipients->isEmpty()) {
                Log::warning('[FCM] لا يوجد أدمن أو محاسب مفعّل لاستلام الإشعار.');
                return;
            }

            $title   = 'إشعار دفع جديد 💰';
            $message = "قام {$payerName} بدفع مبلغ " . number_format($totalPaid, 2) . ' دولار.';

            foreach ($recipients as $recipient) {
                // فشل مستلم واحد لا يمنع وصول الإشعار للباقين
                try {
                    if (!empty($recipient->fcm_token)) {
                        $fcm    = app(\App\Services\FCMService::class);
                        $result = $fcm->sendToDevice(
                            $recipient->fcm_token,
                            $title,
                            $message,
                            ['type' => 'admin_payment_received']
                        );
                        Log::info('[FCM] نتيجة إشعار الدفع', [
                            'recipient_id' => $recipient->id,
                            'success'      => $result ? 'ناجح' : 'فشل',
                        ]);
                    }

                    $recipient->notifications()->create([
                        'id'   => \Illuminate\Support\Str::uuid(),
                        'type' => 'admin_payment_received',
                        'data' => [
                            'title'      => $title,
                            'body'       => $message,
                            'type'       => 'admin_payment_received',
                            'payer_name' => $payerName,
                            'amount'     => $totalPaid,
                        ],
                    ]);
                } catch (\Throwable $e) {
                    Log::error('[notifyAdmin] مستلم ' . $recipient->id . ': ' . $e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            Log::error('[notifyAdmin] خطأ: ' . $e->getMessage());
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helper: معالجة الدفع الفعلية
    // ─────────────────────────────────────────────────────────────────────────
    private function processPayments(array $paymentIds, ?string $gatewayRef = null): array
    {
        // lockForUpdate: يمنع معالجتين متزامنتين لنفس الدفعات (webhook مكرر) من إضافة المبلغ مرتين
        $payments = Payment::whereIn('id', $paymentIds)
            ->whereNull('paid_at')
            ->with('subscription.user')
            ->lockForUpdate()
            ->get();

        if ($payments->isEmpty()) {
            // DomainException (لا Exception عامة): الـ webhook يميّز «مدفوعة مسبقاً» عن الأعطال الحقيقية
            throw new \DomainException('الدفعات مدفوعة مسبقاً أو غير موجودة');
        }

        $totalPaid = 0;

        foreach ($payments as $payment) {
            $payment->status              = 'paid';
            $payment->paid_at             = Carbon::now();
            $payment->payment_gateway_ref = $gatewayRef ?? 'tap_' . uniqid();
            $payment->source              = 'gateway';
            $payment->save();
            $totalPaid += $payment->amount;
        }

        $appFund               = AppFund::firstOrCreate(['id' => 1]);
        $appFund->balance     += $totalPaid;
        $appFund->last_updated = Carbon::now();
        $appFund->save();

        $payer     = $payments->first()->subscription?->user;
        $payerName = $payer?->full_name ?? 'مستخدم مجهول';

        return [
            'total_paid' => $totalPaid,
            'payer_name' => $payerName,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // createTapCheckout — إنشاء جلسة دفع عبر Tap Payment
    // ─────────────────────────────────────────────────────────────────────────
    private function createTapCheckout(float $amount, array $paymentIds, int $userId): string
    {
        $user = \App\Models\User::find($userId);

        // مفتاح Tap مفقود: كان السبب الفعلي لخطأ الدفع (TAP_SECRET_KEY غير موجود في .env فيُرسل
        // Bearer فارغ → 401 / كود 2107). نفشل هنا برسالة واضحة في السجل بدل طلب مصيره الرفض.
        $secret = (string) config('services.tap.secret_key');
        if ($secret === '') {
            Log::critical('[Tap] TAP_SECRET_KEY غير مضبوط في .env (ثم نفّذ php artisan config:clear)');
            throw new \RuntimeException('Tap secret key is not configured');
        }

        $customer = ['first_name' => $user?->full_name ?: 'مستخدم'];
        if (!empty($user?->email)) {
            $customer['email'] = $user->email; // لا نرسل email فارغاً
        }

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $secret,
            'Content-Type'  => 'application/json',
        ])->connectTimeout(10)->timeout(25)->post('https://api.tap.company/v2/charges', [
            'amount'       => round($amount, 2),
            'currency'     => 'USD',
            'threeDSecure' => true,
            'description'  => 'اشتراك - ' . count($paymentIds) . ' شهر',
            'metadata'     => [
                'payment_ids' => implode(',', $paymentIds),
                'user_id'     => $userId,
            ],
            'customer' => $customer,
            'source'   => ['id' => 'src_all'],
            'post'     => ['url' => url('/api/payment/webhook')],
            'redirect' => ['url' => url('/api/payment/success')],
        ]);

        // لا نسجّل الـ body كاملاً: يحوي اسم العميل وبريده ورابط الدفع (token) — يكفي المعرّف والحالة
        Log::info('Tap API Response', [
            'status'    => $response->status(),
            'charge_id' => $response->json('id'),
            'tap_state' => $response->json('status'),
        ]);

        if (!$response->successful()) {
            // الخطأ من Tap (كود/وصف) ليس سرياً؛ يُسجَّل للمراجعة ولا يُرسل للعميل
            Log::error('Tap Error', [
                'status' => $response->status(),
                'errors' => $response->json('errors'),
            ]);
            throw new \Exception('فشل Tap: HTTP ' . $response->status());
        }

        $json        = $response->json();
        $checkoutUrl = $json['transaction']['url'] ?? null;

        if (!$checkoutUrl) {
            throw new \Exception('لم يرجع checkout URL من Tap (charge ' . ($json['id'] ?? '?') . ')');
        }

        return $checkoutUrl;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // initiate — تهيئة جلسة الدفع
    // ─────────────────────────────────────────────────────────────────────────
    public function initiate(Request $request)
    {
        // إمّا months (+ year اختيارياً، الافتراضي السنة الحالية) أو payment_ids (لمتأخرات سنوات سابقة)
        $request->validate([
            'months'        => 'required_without:payment_ids|array',
            'months.*'      => 'integer|min:1|max:12',
            'year'          => 'sometimes|integer|min:2000|max:' . Carbon::now()->year,
            'payment_ids'   => 'required_without:months|array|min:1',
            'payment_ids.*' => 'integer',
        ]);

        $user         = $request->user();
        $subscription = $user->subscription;

        if (!$subscription) {
            return response()->json(['message' => 'لا يوجد اشتراك نشط'], 404);
        }

        // السبب الجذري للخطأ القديم: كان البحث بـ month_number فقط دون year، فمع وجود أكثر من سنة
        // يُجلب الشهر نفسه من كل السنوات ويُحصَّل ثمن أشهر لم تحن. الآن السنة شرط دائماً.
        $query = Payment::where('subscription_id', $subscription->id)->whereNull('paid_at');

        if ($request->filled('payment_ids')) {
            // الملكية مضمونة بشرط subscription_id، ولا دفع مسبق لسنة لم تبدأ بعد
            $query->whereIn('id', $request->payment_ids)
                  ->where('year', '<=', Carbon::now()->year);
        } else {
            $query->where('year', (int) $request->input('year', Carbon::now()->year))
                  ->whereIn('month_number', $request->months);
        }

        $payments = $query->get();

        if ($payments->isEmpty()) {
            return response()->json(['message' => 'لم يتم العثور على دفعات مستحقة'], 400);
        }

        $monthsOut = $payments->pluck('month_number')->map(fn ($m) => (int) $m)->values()->all();

        $baseAmount           = $payments->sum('amount');
        $setting              = Setting::first();
        $commissionPercentage = $setting ? $setting->commission_percentage : 0;
        $commissionAmount     = $baseAmount * ($commissionPercentage / 100);
        $fixedFee             = 0.5;
        $totalToPay           = $baseAmount + $commissionAmount + $fixedFee;
        $paymentIds           = $payments->pluck('id')->toArray();

        // نوسم بدء عملية الدفع: يمنع تغيير الباقة أثناء الـ checkout (انظر SubscriptionController::change)
        try {
            Payment::whereIn('id', $paymentIds)->update(['checkout_started_at' => Carbon::now()]);
        } catch (\Throwable $e) {
            // لا نُفشل الدفع إذا لم يُنفَّذ الـ migration بعد
            Log::warning('[initiate] تعذّر وسم checkout_started_at: ' . $e->getMessage());
        }

        // ── Mock Mode للتطوير المحلي ──────────────────────────────────────────
        if (app()->environment('local')) {
            $mockUrl = url('/api/payment/mock-success?payment_ids=' . implode(',', $paymentIds));
            return response()->json([
                'message'      => '[MOCK] تم حساب إجمالي الرسوم',
                'details'      => [
                    'base_amount'  => round($baseAmount, 2),
                    'commission'   => round($commissionAmount, 2),
                    'fixed_fee'    => $fixedFee,
                    'total_to_pay' => round($totalToPay, 2),
                ],
                'payment_ids'  => $paymentIds,
                'checkout_url' => $mockUrl,
                'total_amount' => round($totalToPay, 2),
                'months'       => $monthsOut,
            ], 200);
        }
        // ─────────────────────────────────────────────────────────────────────

        try {
            $checkoutUrl = $this->createTapCheckout(
                amount: $totalToPay,
                paymentIds: $paymentIds,
                userId: $user->id
            );
        } catch (\Exception $e) {
            // التفاصيل في السجل فقط؛ العميل يرى رسالة عامة (كان يُرسَل إليه نص خطأ Tap كاملاً)
            Log::error('Tap Checkout Error', ['error' => $e->getMessage(), 'user_id' => $user->id]);
            return response()->json([
                'message' => 'تعذّر إنشاء جلسة الدفع حالياً. حاول مرة أخرى بعد قليل.',
            ], 500);
        }

        return response()->json([
            'message'      => 'تم حساب إجمالي الرسوم',
            'details'      => [
                'base_amount'  => round($baseAmount, 2),
                'commission'   => round($commissionAmount, 2),
                'fixed_fee'    => $fixedFee,
                'total_to_pay' => round($totalToPay, 2),
            ],
            'payment_ids'  => $paymentIds,
            'checkout_url' => $checkoutUrl,
            'total_amount' => round($totalToPay, 2),
            'months'       => $monthsOut,
        ], 200);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // mockSuccess — يحاكي نجاح الدفع في بيئة local
    // ─────────────────────────────────────────────────────────────────────────
    public function mockSuccess(Request $request)
    {
        if (!app()->environment('local')) {
            return response()->json(['message' => 'غير متاح'], 403);
        }

        $ids = array_filter(explode(',', $request->query('payment_ids', '')));

        if (empty($ids)) {
            return response()->json(['message' => 'payment_ids مطلوبة'], 400);
        }

        DB::beginTransaction();
        try {
            $result = $this->processPayments(array_map('intval', $ids), 'mock_ref_' . uniqid());
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('[MOCK] فشل: ' . $e->getMessage());
            return response()->json(['message' => 'فشل', 'error' => $e->getMessage()], 500);
        }

        $this->notifyAdmin($result['total_paid'], $result['payer_name']);

        return response()->json([
            'message'    => '[MOCK] تم معالجة الدفع بنجاح',
            'total_paid' => round($result['total_paid'], 2),
            'payer'      => $result['payer_name'],
        ], 200);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // webhook — استقبال تأكيد الدفع من Tap
    // ─────────────────────────────────────────────────────────────────────────
    public function webhook(Request $request)
    {
        // لا نسجّل الـ body كاملاً (يحتوي بيانات العميل) — يكفي المعرّف والحالة
        Log::info('[Tap Webhook] طلب وارد', [
            'ip'     => $request->ip(),
            'id'     => $request->input('id'),
            'status' => $request->input('status'),
        ]);

        // فلترة سريعة: لا نستدعي Tap إلا للدفعات التي تدّعي النجاح
        if ($request->input('status') !== 'CAPTURED') {
            return response()->json(['message' => 'تم الاستقبال'], 200);
        }

        $chargeId = $request->input('id');
        if (!is_string($chargeId) || !preg_match('/^chg_[A-Za-z0-9_\-]+$/', $chargeId)) {
            Log::warning('[Tap Webhook] معرّف شحنة غير صالح', ['id' => $chargeId]);
            return response()->json(['message' => 'بيانات غير صالحة'], 400);
        }

        // ── منع المعالجة المكررة لنفس الشحنة ─────────────────────────────
        if (Payment::where('payment_gateway_ref', $chargeId)->exists()) {
            Log::info('[Tap Webhook] شحنة معالجة مسبقاً', ['id' => $chargeId]);
            return response()->json(['message' => 'تمت المعالجة مسبقاً'], 200);
        }

        // ── التحقق من الشحنة مباشرة من Tap (لا نثق بما أُرسل إلى الـ webhook) ──
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . config('services.tap.secret_key'),
                'Accept'        => 'application/json',
            ])->timeout(15)->get('https://api.tap.company/v2/charges/' . rawurlencode($chargeId));
        } catch (\Exception $e) {
            // خطأ شبكة → 500 ليعيد Tap المحاولة لاحقاً
            Log::error('[Tap Webhook] تعذّر الاتصال بـ Tap للتحقق', ['error' => $e->getMessage()]);
            return response()->json(['message' => 'تعذّر التحقق'], 500);
        }

        if ($response->status() === 404) {
            Log::warning('[Tap Webhook] شحنة غير موجودة لدى Tap — طلب مشبوه', [
                'id' => $chargeId,
                'ip' => $request->ip(),
            ]);
            return response()->json(['message' => 'شحنة غير معروفة'], 400);
        }

        if (!$response->successful()) {
            Log::error('[Tap Webhook] فشل التحقق من Tap', ['status' => $response->status()]);
            return response()->json(['message' => 'تعذّر التحقق'], 500);
        }

        $charge = $response->json();

        if (($charge['id'] ?? null) !== $chargeId || ($charge['status'] ?? null) !== 'CAPTURED') {
            Log::info('[Tap Webhook] الشحنة ليست CAPTURED لدى Tap', [
                'id'     => $chargeId,
                'status' => $charge['status'] ?? null,
            ]);
            return response()->json(['message' => 'تم الاستقبال'], 200);
        }

        if (($charge['currency'] ?? null) !== 'USD') {
            Log::warning('[Tap Webhook] عملة غير متوقعة', ['id' => $chargeId, 'currency' => $charge['currency'] ?? null]);
            return response()->json(['message' => 'بيانات غير صالحة'], 400);
        }

        // payment_ids نأخذها من الشحنة المخزّنة لدى Tap (التي أنشأناها نحن) وليس من الطلب الوارد
        $metadata   = $charge['metadata'] ?? [];
        $paymentIds = array_values(array_filter(array_map('intval', explode(',', $metadata['payment_ids'] ?? ''))));

        if (empty($paymentIds)) {
            Log::warning('[Tap Webhook] شحنة بدون payment_ids', ['id' => $chargeId]);
            return response()->json(['message' => 'بيانات ناقصة'], 400);
        }

        // ── التحقق من أن المبلغ المدفوع يغطّي الدفعات المطلوبة ─────────────
        // (المبلغ المدفوع = الأساس + العمولة + الرسم الثابت، فيجب ألا يقلّ عن الأساس)
        $expectedBase = (float) Payment::whereIn('id', $paymentIds)->whereNull('paid_at')->sum('amount');
        $paidAmount   = (float) ($charge['amount'] ?? 0);

        if ($expectedBase <= 0) {
            // شحنة CAPTURED (أُخذ المال فعلاً) لكن لا دفعات معلّقة: الغالب أن العميل دفع مرتين لنفس الأشهر.
            // يحتاج استرداد يدوي من لوحة Tap؛ نرد 200 كي لا يعيد Tap الإرسال بلا نهاية.
            Log::critical('[Tap Webhook] شحنة مدفوعة بلا دفعات معلّقة — راجع استرداد المبلغ (دفع مزدوج؟)', [
                'id'     => $chargeId,
                'amount' => $charge['amount'] ?? null,
            ]);
            return response()->json(['message' => 'لا توجد دفعات معلّقة'], 200);
        }

        if ($paidAmount + 0.01 < $expectedBase) {
            Log::error('[Tap Webhook] المبلغ المدفوع أقل من المطلوب', [
                'id'       => $chargeId,
                'paid'     => $paidAmount,
                'expected' => $expectedBase,
            ]);
            return response()->json(['message' => 'المبلغ غير مطابق'], 400);
        }

        DB::beginTransaction();
        try {
            $result = $this->processPayments($paymentIds, $chargeId);
            DB::commit();
        } catch (\DomainException $e) {
            // عالجها webhook آخر في اللحظة نفسها: لا خطأ ولا إعادة محاولة (إعادة المحاولة لن تغيّر شيئاً)
            DB::rollBack();
            Log::warning('[Tap Webhook] الدفعات عُولجت للتو بطلب متزامن', ['id' => $chargeId]);
            return response()->json(['message' => 'تمت المعالجة مسبقاً'], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('[Tap Webhook] فشل: ' . $e->getMessage());
            return response()->json(['message' => 'فشل'], 500);
        }

        $this->notifyAdmin($result['total_paid'], $result['payer_name']);
        return response()->json(['message' => 'تم بنجاح'], 200);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // latestReceipt — آخر دفعة مكتملة للمستخدم الحالي
    // ─────────────────────────────────────────────────────────────────────────
    public function latestReceipt(Request $request)
    {
        $user         = $request->user();
        $subscription = $user->subscription;

        if (!$subscription) {
            return response()->json(['message' => 'لا يوجد اشتراك'], 404);
        }

        $payment = Payment::where('subscription_id', $subscription->id)
            ->whereNotNull('paid_at')
            ->orderBy('paid_at', 'desc')
            ->first();

        if (!$payment) {
            return response()->json(['message' => 'لا توجد دفعات مكتملة'], 404);
        }

        return response()->json([
            'id'             => $payment->id,
            'months'         => [$payment->month_number],
            'amount'         => (float) $payment->amount,
            'paid_at'        => $payment->paid_at,
            'receipt_number' => $payment->payment_gateway_ref
                ?? 'REC-' . str_pad($payment->id, 6, '0', STR_PAD_LEFT),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // markPreviousMonthsAsPaid — تسجيل يدوي من المدير
    // السبب الجذري للخطأ القديم: كان يغيّر الحالة فقط دون زيادة رصيد صندوق التطبيق،
    // فيختلف الرصيد عن مجموع الدفعات. الآن يزيد الرصيد داخل transaction ويحدد المصدر manual.
    // ─────────────────────────────────────────────────────────────────────────
    public function markPreviousMonthsAsPaid(Request $request)
    {
        $request->validate([
            'subscription_id' => 'required|exists:subscriptions,id',
            'up_to_month'     => 'required|integer|min:1|max:12',
            'up_to_year'      => 'required|integer|min:2024',
        ], [
            'subscription_id.required' => 'رقم الاشتراك مطلوب.',
            'subscription_id.exists'   => 'الاشتراك المحدد غير موجود.',
            'up_to_month.required'     => 'يرجى تحديد الشهر.',
            'up_to_year.required'      => 'يرجى تحديد السنة.',
        ]);

        try {
            $result = DB::transaction(function () use ($request) {
                // نستهدف غير المدفوع فعلاً (paid_at فارغ) لنتجنب احتساب دفعة مرتين
                $payments = Payment::where('subscription_id', $request->subscription_id)
                    ->whereNull('paid_at')
                    ->where(function ($query) use ($request) {
                        $query->where('year', '<', $request->up_to_year)
                            ->orWhere(function ($q) use ($request) {
                                $q->where('year', $request->up_to_year)
                                  ->where('month_number', '<=', $request->up_to_month);
                            });
                    })
                    ->lockForUpdate()
                    ->get();

                $total = 0.0;
                foreach ($payments as $payment) {
                    $payment->status  = 'paid';
                    $payment->paid_at = Carbon::now();
                    $payment->source  = 'manual';
                    $payment->note    = $payment->note ?: 'تسجيل يدوي بواسطة المدير';
                    $payment->save();
                    $total += (float) $payment->amount;
                }

                if ($total > 0) {
                    $appFund               = AppFund::lockForUpdate()->firstOrCreate(['id' => 1]);
                    $appFund->balance     += $total;
                    $appFund->last_updated = Carbon::now();
                    $appFund->save();
                }

                return ['count' => $payments->count(), 'total' => $total];
            });
        } catch (\Throwable $e) {
            Log::error('[markPreviousMonthsAsPaid] ' . $e->getMessage());
            return response()->json(['message' => 'تعذر تنفيذ العملية'], 500);
        }

        return response()->json([
            'message'      => "تم بنجاح تحديث {$result['count']} شهر كمدفوعة لهذا المشترك.",
            'updated'      => $result['count'],
            'total_amount' => round($result['total'], 2),
        ], 200);
    }
}
