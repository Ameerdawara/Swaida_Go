<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionChange;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SubscriptionController extends Controller
{
    private const MIN_ANNUAL = 60;
    private const MAX_ANNUAL = 1200;

    /** مدة اعتبار عملية الدفع "جارية" بعد بدء الـ checkout */
    private const CHECKOUT_LOCK_MINUTES = 60;

    // عرض تفاصيل الاشتراك الحالي للمستخدم مع حالة الأشهر الـ 12
    public function show(Request $request)
    {
        $subscription = Subscription::with('payments')->where('user_id', $request->user()->id)->first();

        if (!$subscription) {
            return response()->json(['message' => 'لا يوجد اشتراك حالي'], 404);
        }

        // تحديث حالة الدفعات ديناميكياً قبل إرجاعها (للتأكد من حالات overdue و pending)
        $subscription->payments->each(function ($payment) {
            $payment->status = Payment::getStatus($payment->month_number, $payment->year, $payment->paid_at);
        });

        return response()->json(['subscription' => $subscription], 200);
    }

    // إنشاء اشتراك جديد
    public function store(Request $request)
    {
        $request->validate([
            'annual_amount' => 'required|numeric|min:' . self::MIN_ANNUAL . '|max:' . self::MAX_ANNUAL,
        ], [
            'annual_amount.required' => 'مبلغ الاشتراك السنوي مطلوب',
            'annual_amount.numeric'  => 'مبلغ الاشتراك يجب أن يكون رقمًا',
            'annual_amount.min'      => 'مبلغ الاشتراك السنوي يجب ألا يقل عن ' . self::MIN_ANNUAL,
            'annual_amount.max'      => 'مبلغ الاشتراك السنوي يجب ألا يزيد عن ' . self::MAX_ANNUAL,
        ]);

        $user = $request->user();

        if (Subscription::where('user_id', $user->id)->where('status', 'active')->exists()) {
            return response()->json(['message' => 'لديك اشتراك نشط بالفعل'], 400);
        }

        $monthly_amount = round($request->annual_amount / 12, 2);
        $currentYear = Carbon::now()->year;

        DB::beginTransaction();
        try {
            $subscription = Subscription::create([
                'user_id' => $user->id,
                'annual_amount' => $request->annual_amount,
                'monthly_amount' => $monthly_amount,
                'start_date' => Carbon::now()->toDateString(),
                'status' => 'active',
            ]);

            $payments = [];
            for ($month = 1; $month <= 12; $month++) {
                $payments[] = [
                    'subscription_id' => $subscription->id,
                    'month_number' => $month,
                    'year' => $currentYear,
                    'amount' => $monthly_amount,
                    'status' => 'pending',
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ];
            }
            Payment::insert($payments);

            DB::commit();
            return response()->json([
                'message' => 'تم تفعيل الاشتراك بنجاح وتوليد الدفعات',
                'subscription' => $subscription->load('payments')
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('[Subscription.store] ' . $e->getMessage());
            // لا نُرجع نص الاستثناء للعميل (قد يكشف تفاصيل داخلية)
            return response()->json(['message' => 'حدث خطأ أثناء إنشاء الاشتراك'], 500);
        }
    }

    // ══════════════════════════════════════════════════════════
    // تغيير الباقة (زيادة أو تقليل المبلغ السنوي)
    //
    // القاعدة: يسري المبلغ الجديد على الأشهر "غير المدفوعة" من الشهر الحالي فصاعداً.
    //   • الأشهر المدفوعة تبقى بمبلغها الفعلي (لا تُمَس).
    //   • المتأخرات (أشهر سابقة غير مدفوعة) تبقى بمبلغها القديم لأنها دَيْن قائم.
    // ══════════════════════════════════════════════════════════

    // POST /api/subscription/change-preview   { annual_amount }
    public function previewChange(Request $request): JsonResponse
    {
        $subscription = Subscription::where('user_id', $request->user()->id)->first();
        $error = $this->validateRequest($request, $subscription);
        if ($error) {
            return $error;
        }

        $newAnnual = round((float) $request->annual_amount, 2);
        $plan = $this->buildPlan($subscription, $newAnnual, false);

        return response()->json($this->planPayload($subscription, $plan), 200);
    }

    // POST /api/subscription/change   { annual_amount }
    public function change(Request $request): JsonResponse
    {
        $subscription = Subscription::where('user_id', $request->user()->id)->first();
        $error = $this->validateRequest($request, $subscription);
        if ($error) {
            return $error;
        }

        $newAnnual = round((float) $request->annual_amount, 2);

        try {
            $result = DB::transaction(function () use ($request, $subscription, $newAnnual) {
                // قفل الاشتراك ثم إعادة التحقق داخل القفل (تفادي السباق مع webhook أو طلب مزدوج)
                $locked = Subscription::lockForUpdate()->findOrFail($subscription->id);

                if (abs($newAnnual - (float) $locked->annual_amount) < 0.005) {
                    return ['status' => 422, 'message' => 'هذا هو مبلغ اشتراكك الحالي بالفعل.'];
                }

                $plan = $this->buildPlan($locked, $newAnnual, true);

                if ($plan['blocked_reason']) {
                    return ['status' => 409, 'message' => $plan['blocked_reason']];
                }
                if ($plan['affected_count'] === 0) {
                    return ['status' => 422, 'message' => 'لا توجد أشهر قادمة غير مدفوعة لتطبيق التغيير عليها.'];
                }

                foreach ($plan['payments'] as $payment) {
                    $payment->amount = $plan['new_monthly'];
                    $payment->save();
                }

                $oldAnnual  = (float) $locked->annual_amount;
                $oldMonthly = (float) $locked->monthly_amount;

                $locked->annual_amount  = $newAnnual;
                $locked->monthly_amount = $plan['new_monthly'];
                $locked->save();

                SubscriptionChange::create([
                    'subscription_id' => $locked->id,
                    'changed_by'      => $request->user()->id,
                    'old_annual'      => $oldAnnual,
                    'new_annual'      => $newAnnual,
                    'old_monthly'     => $oldMonthly,
                    'new_monthly'     => $plan['new_monthly'],
                    'effective_year'  => $plan['year'],
                    'effective_month' => $plan['month'],
                    'affected_months' => $plan['affected_count'],
                ]);

                return ['status' => 200, 'subscription' => $locked, 'plan' => $plan];
            });
        } catch (\Throwable $e) {
            Log::error('[Subscription.change] ' . $e->getMessage());
            return response()->json(['message' => 'تعذر تغيير الباقة'], 500);
        }

        if ($result['status'] !== 200) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        $payload = $this->planPayload($result['subscription'], $result['plan']);
        $payload['message'] = 'تم تغيير الباقة بنجاح. يسري المبلغ الجديد على الأشهر القادمة غير المدفوعة.';

        return response()->json($payload, 200);
    }


    // ══════════════════════════════════════════════════════════
    // بداية سنة جديدة
    //
    //   1) متأخرات من سنوات سابقة  → state = must_pay (دفع إجباري فوراً)
    //   2) لا متأخرات ولا دفعات للسنة الحالية بعد → state = choose
    //        تجديد (نفس المبلغ) | تغيير (مبلغ جديد) | إيقاف
    //   3) متوقف سابقاً → state = stopped (تجديد/تغيير فقط)
    //   4) غير ذلك → ok
    //
    // دفعات السنة الجديدة لا تُولَّد تلقائياً: تُولَّد عند اختيار المشترك (renew).
    // ══════════════════════════════════════════════════════════

    // GET /api/subscription/year-status
    public function yearStatus(Request $request): JsonResponse
    {
        $subscription = Subscription::where('user_id', $request->user()->id)->first();

        if (!$subscription) {
            return response()->json(['state' => 'no_subscription'], 200);
        }

        return response()->json($this->yearStatusPayload($subscription), 200);
    }

    // POST /api/subscription/renew   { annual_amount? }
    //   بدون annual_amount = تجديد بنفس المبلغ، ومعه = تغيير الباقة ثم التجديد.
    public function renew(Request $request): JsonResponse
    {
        $subscription = Subscription::where('user_id', $request->user()->id)->first();
        if (!$subscription) {
            return response()->json(['message' => 'لا يوجد اشتراك حالي'], 404);
        }

        $validator = Validator::make($request->all(), [
            'annual_amount' => 'sometimes|nullable|numeric|min:' . self::MIN_ANNUAL . '|max:' . self::MAX_ANNUAL,
        ], [
            'annual_amount.numeric' => 'مبلغ الاشتراك يجب أن يكون رقمًا',
            'annual_amount.min'     => 'مبلغ الاشتراك السنوي يجب ألا يقل عن ' . self::MIN_ANNUAL,
            'annual_amount.max'     => 'مبلغ الاشتراك السنوي يجب ألا يزيد عن ' . self::MAX_ANNUAL,
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        try {
            $result = DB::transaction(function () use ($request, $subscription) {
                // قفل الاشتراك ثم إعادة الفحص داخل القفل (يمنع طلبين متزامنين من توليد دفعات مرتين)
                $locked = Subscription::lockForUpdate()->findOrFail($subscription->id);
                $status = $this->yearStatusPayload($locked);

                if ($status['state'] === 'must_pay') {
                    return ['status' => 409, 'message' => 'يجب دفع الأشهر المتأخرة أولاً قبل تجديد الاشتراك.'];
                }
                if ($status['state'] === 'ok') {
                    return ['status' => 409, 'message' => 'تم تجديد اشتراكك لهذه السنة مسبقاً.'];
                }

                $year       = (int) Carbon::now()->year;
                $oldAnnual  = (float) $locked->annual_amount;
                $oldMonthly = (float) $locked->monthly_amount;
                $newAnnual  = $request->filled('annual_amount')
                    ? round((float) $request->annual_amount, 2)
                    : $oldAnnual;
                $newMonthly = round($newAnnual / 12, 2);
                $changed    = abs($newAnnual - $oldAnnual) >= 0.005;

                $now      = Carbon::now();
                $payments = [];
                for ($month = 1; $month <= 12; $month++) {
                    $payments[] = [
                        'subscription_id' => $locked->id,
                        'month_number'    => $month,
                        'year'            => $year,
                        'amount'          => $newMonthly,
                        'status'          => 'pending',
                        'created_at'      => $now,
                        'updated_at'      => $now,
                    ];
                }
                Payment::insert($payments);

                $locked->annual_amount  = $newAnnual;
                $locked->monthly_amount = $newMonthly;
                $locked->stopped_at     = null;
                $locked->save();

                if ($changed) {
                    SubscriptionChange::create([
                        'subscription_id' => $locked->id,
                        'changed_by'      => $request->user()->id,
                        'old_annual'      => $oldAnnual,
                        'new_annual'      => $newAnnual,
                        'old_monthly'     => $oldMonthly,
                        'new_monthly'     => $newMonthly,
                        'effective_year'  => $year,
                        'effective_month' => 1,
                        'affected_months' => 12,
                    ]);
                }

                return ['status' => 200, 'changed' => $changed, 'subscription' => $locked];
            });
        } catch (\Throwable $e) {
            Log::error('[Subscription.renew] ' . $e->getMessage());
            return response()->json(['message' => 'تعذر تجديد الاشتراك'], 500);
        }

        if ($result['status'] !== 200) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        $payload = $this->yearStatusPayload($result['subscription']->fresh());
        $payload['message'] = $result['changed']
            ? 'تم تغيير الباقة وتجديد الاشتراك للسنة الجديدة.'
            : 'تم تجديد الاشتراك للسنة الجديدة.';

        return response()->json($payload, 200);
    }

    // POST /api/subscription/stop
    public function stop(Request $request): JsonResponse
    {
        $subscription = Subscription::where('user_id', $request->user()->id)->first();
        if (!$subscription) {
            return response()->json(['message' => 'لا يوجد اشتراك حالي'], 404);
        }

        try {
            $result = DB::transaction(function () use ($subscription) {
                $locked = Subscription::lockForUpdate()->findOrFail($subscription->id);
                $status = $this->yearStatusPayload($locked);

                switch ($status['state']) {
                    case 'must_pay':
                        return ['status' => 409, 'message' => 'يجب دفع الأشهر المتأخرة أولاً قبل إيقاف الاشتراك.'];
                    case 'ok':
                        return ['status' => 409, 'message' => 'يمكن إيقاف الاشتراك عند بداية سنة جديدة فقط.'];
                    case 'stopped':
                        return ['status' => 409, 'message' => 'اشتراكك متوقف بالفعل.'];
                }

                $locked->stopped_at = Carbon::now();
                $locked->save();

                return ['status' => 200, 'subscription' => $locked];
            });
        } catch (\Throwable $e) {
            Log::error('[Subscription.stop] ' . $e->getMessage());
            return response()->json(['message' => 'تعذر إيقاف الاشتراك'], 500);
        }

        if ($result['status'] !== 200) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        $payload = $this->yearStatusPayload($result['subscription']->fresh());
        $payload['message'] = 'تم إيقاف الاشتراك. يمكنك تجديده في أي وقت.';

        return response()->json($payload, 200);
    }

    private function yearStatusPayload(Subscription $subscription): array
    {
        $year = (int) Carbon::now()->year;

        // أي دفعة غير مدفوعة من سنة سابقة = دَيْن واجب الدفع فوراً
        $unpaidBefore = Payment::where('subscription_id', $subscription->id)
            ->where('year', '<', $year)
            ->whereNull('paid_at')
            ->orderBy('year')
            ->orderBy('month_number')
            ->get(['id', 'year', 'month_number', 'amount']);

        $hasCurrentYear = Payment::where('subscription_id', $subscription->id)
            ->where('year', $year)
            ->exists();

        if ($unpaidBefore->isNotEmpty()) {
            $state = 'must_pay';
        } elseif ($hasCurrentYear) {
            $state = 'ok';
        } elseif ($subscription->stopped_at !== null) {
            $state = 'stopped';
        } else {
            $state = 'choose';
        }

        return [
            'state'          => $state,
            'current_year'   => $year,
            'annual_amount'  => (float) $subscription->annual_amount,
            'monthly_amount' => (float) $subscription->monthly_amount,
            'min_annual'     => self::MIN_ANNUAL,
            'max_annual'     => self::MAX_ANNUAL,
            'can_stop'       => $state === 'choose',
            'overdue'        => [
                'count'       => $unpaidBefore->count(),
                'total'       => round((float) $unpaidBefore->sum('amount'), 2),
                'payment_ids' => $unpaidBefore->pluck('id')->values()->all(),
                'items'       => $unpaidBefore->map(fn ($p) => [
                    'id'           => (int) $p->id,
                    'year'         => (int) $p->year,
                    'month_number' => (int) $p->month_number,
                    'amount'       => (float) $p->amount,
                ])->values()->all(),
            ],
        ];
    }

    // ──────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────

    private function validateRequest(Request $request, ?Subscription $subscription): ?JsonResponse
    {
        if (!$subscription) {
            return response()->json(['message' => 'لا يوجد اشتراك حالي'], 404);
        }
        if ($subscription->status !== 'active') {
            return response()->json(['message' => 'الاشتراك غير نشط، لا يمكن تغيير الباقة.'], 400);
        }

        $validator = Validator::make($request->all(), [
            'annual_amount' => 'required|numeric|min:' . self::MIN_ANNUAL . '|max:' . self::MAX_ANNUAL,
        ], [
            'annual_amount.required' => 'مبلغ الاشتراك السنوي مطلوب',
            'annual_amount.numeric'  => 'مبلغ الاشتراك يجب أن يكون رقمًا',
            'annual_amount.min'      => 'مبلغ الاشتراك السنوي يجب ألا يقل عن ' . self::MIN_ANNUAL,
            'annual_amount.max'      => 'مبلغ الاشتراك السنوي يجب ألا يزيد عن ' . self::MAX_ANNUAL,
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        return null;
    }

    /**
     * يحسب أثر التغيير دون كتابة شيء.
     * $lock = true داخل المعاملة: يقفل الدفعات المتأثرة.
     */
    private function buildPlan(Subscription $subscription, float $newAnnual, bool $lock): array
    {
        $now        = Carbon::now();
        $year       = (int) $now->year;
        $month      = (int) $now->month;
        $newMonthly = round($newAnnual / 12, 2);

        $query = Payment::where('subscription_id', $subscription->id)
            ->where('year', $year)
            ->where('month_number', '>=', $month)
            ->whereNull('paid_at')
            ->orderBy('month_number');

        if ($lock) {
            $query->lockForUpdate();
        }

        $payments = $query->get();

        // عملية دفع جارية على هذا الاشتراك؟
        $blockedReason = null;
        $inFlight = Payment::where('subscription_id', $subscription->id)
            ->whereNull('paid_at')
            ->whereNotNull('checkout_started_at')
            ->where('checkout_started_at', '>=', $now->copy()->subMinutes(self::CHECKOUT_LOCK_MINUTES))
            ->exists();

        if ($inFlight) {
            $blockedReason = 'لديك عملية دفع قيد المعالجة. انتظر قليلاً (حتى تكتمل أو تنتهي) ثم أعد المحاولة.';
        }

        $before = (float) $payments->sum('amount');
        $after  = round($newMonthly * $payments->count(), 2);

        return [
            'year'           => $year,
            'month'          => $month,
            'new_monthly'    => $newMonthly,
            'new_annual'     => $newAnnual,
            'payments'       => $payments,
            'affected_count' => $payments->count(),
            'months'         => $payments->pluck('month_number')->values()->all(),
            'before'         => round($before, 2),
            'after'          => $after,
            'blocked_reason' => $blockedReason,
        ];
    }

    private function planPayload(Subscription $subscription, array $plan): array
    {
        $diff = round($plan['after'] - $plan['before'], 2);

        return [
            'current' => [
                'annual_amount'  => (float) $subscription->annual_amount,
                'monthly_amount' => (float) $subscription->monthly_amount,
            ],
            'new' => [
                'annual_amount'  => $plan['new_annual'],
                'monthly_amount' => $plan['new_monthly'],
            ],
            'effective_from'   => ['year' => $plan['year'], 'month' => $plan['month']],
            'affected_months'  => $plan['months'],
            'affected_count'   => $plan['affected_count'],
            'remaining_before' => $plan['before'],
            'remaining_after'  => $plan['after'],
            'difference'       => $diff,
            'direction'        => $diff > 0 ? 'increase' : ($diff < 0 ? 'decrease' : 'same'),
            'can_change'       => $plan['blocked_reason'] === null && $plan['affected_count'] > 0,
            'blocked_reason'   => $plan['blocked_reason']
                ?? ($plan['affected_count'] === 0 ? 'لا توجد أشهر قادمة غير مدفوعة لتطبيق التغيير عليها.' : null),
        ];
    }
}
