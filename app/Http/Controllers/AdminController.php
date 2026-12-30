<?php

namespace App\Http\Controllers;

use App\Models\AppFund;
use App\Models\CharityFund;
use App\Models\FundTransfer;
use App\Models\Payment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    // ──────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────

    /** قيم source المسموحة — الدفعات القديمة بلا قيمة تُعامل كـ gateway */
    private function sourceOf($payment): string
    {
        return in_array($payment->source, ['manual', 'historical'], true)
            ? $payment->source
            : 'gateway';
    }

    /** مجموع المبالغ المستلمة (حسب paid_at) داخل فترة، مقسّمة حسب المصدر */
    private function receivedBreakdown(Carbon $from, Carbon $to): array
    {
        $rows = Payment::whereNotNull('paid_at')
            ->whereBetween('paid_at', [$from, $to])
            ->get(['amount', 'source']);

        $out = ['gateway' => 0.0, 'manual' => 0.0, 'historical' => 0.0];
        foreach ($rows as $p) {
            $out[$this->sourceOf($p)] += (float) $p->amount;
        }

        return $out;
    }

    /** إحصاءات الاستحقاق: ما كان مطلوباً في الفترة وما تم تحصيله منه */
    private function duesStats($payments): array
    {
        $expected = 0.0; $collected = 0.0; $overdueAmount = 0.0;
        $paidCount = 0; $overdueCount = 0; $pendingCount = 0;

        foreach ($payments as $p) {
            $amount = (float) $p->amount;
            $expected += $amount;
            $status = Payment::getStatus($p->month_number, $p->year, $p->paid_at);

            if ($status === 'paid') {
                $collected += $amount; $paidCount++;
            } elseif ($status === 'overdue') {
                $overdueAmount += $amount; $overdueCount++;
            } else {
                $pendingCount++;
            }
        }

        return [
            'expected_total'       => round($expected, 2),
            'collected_total'      => round($collected, 2),
            'overdue_total'        => round($overdueAmount, 2),
            'paid_count'           => $paidCount,
            'overdue_count'        => $overdueCount,
            'pending_count'        => $pendingCount,
        ];
    }

    // ══════════════════════════════════════════════════════════
    // GET /api/admin/dashboard-stats
    // ══════════════════════════════════════════════════════════
    public function dashboardStats()
    {
        $now   = Carbon::now();
        $start = $now->copy()->startOfMonth();
        $end   = $now->copy()->endOfMonth();

        $totalSubscribers = User::notDeleted()->where('role', 'subscriber')->count();

        $appFund    = AppFund::first();
        $charityFund = CharityFund::first();

        // مدفوعات هذا الشهر = ما وصل فعلاً (بوابة + يدوي)، بدون الدفعات التاريخية
        $received = $this->receivedBreakdown($start, $end);

        return response()->json([
            'total_subscribers'    => $totalSubscribers,
            'app_fund_balance'     => $appFund ? (float) $appFund->balance : 0.0,
            'charity_fund_balance' => $charityFund ? (float) $charityFund->balance : 0.0,
            'this_month_payments'  => round($received['gateway'] + $received['manual'], 2),
        ], 200);
    }

    // ══════════════════════════════════════════════════════════
    // GET /api/admin/subscribers-report?month=&year=
    // حالة الأشهر الـ 12 لكل مشترك + حالة الشهر المحدد + المبلغ المدفوع الفعلي
    // (الحقول القديمة بقيت كما هي حتى لا ينكسر التطبيق)
    // ══════════════════════════════════════════════════════════
    public function subscribersReport(Request $request)
    {
        $month = max(1, min(12, (int) $request->query('month', Carbon::now()->month)));
        $year  = (int) $request->query('year', Carbon::now()->year);

        $subscribers = User::notDeleted()->where('role', 'subscriber')
            ->with(['subscription.payments' => function ($q) use ($year) {
                $q->where('year', $year);
            }])
            ->orderBy('full_name')
            ->get();

        $summary = ['paid' => 0, 'overdue' => 0, 'pending' => 0, 'none' => 0];

        $data = $subscribers->map(function (User $user) use ($month, $year, &$summary) {
            $subscription = $user->subscription;

            if (!$subscription) {
                $summary['none']++;
                return [
                    'id'             => $user->id,
                    'full_name'      => $user->full_name,
                    'phone'          => $user->phone,
                    'annual_amount'  => 0,
                    'monthly_amount' => 0,
                    'months'         => array_fill(0, 12, 'pending'),
                    'month_status'   => 'none',
                    'paid_total'     => 0,
                    'paid_count'     => 0,
                ];
            }

            $payments  = $subscription->payments->keyBy('month_number');
            $months    = [];
            $paidTotal = 0.0;
            $paidCount = 0;

            for ($m = 1; $m <= 12; $m++) {
                $payment = $payments->get($m);
                $status  = $payment
                    ? Payment::getStatus($payment->month_number, $payment->year, $payment->paid_at)
                    : 'pending';
                $months[] = $status;

                if ($status === 'paid') {
                    $paidTotal += (float) $payment->amount; // المبلغ الفعلي وليس العدد × القسط الحالي
                    $paidCount++;
                }
            }

            $monthStatus = $months[$month - 1];
            $summary[$monthStatus]++;

            return [
                'id'             => $user->id,
                'full_name'      => $user->full_name,
                'phone'          => $user->phone,
                'annual_amount'  => (float) $subscription->annual_amount,
                'monthly_amount' => (float) $subscription->monthly_amount,
                'months'         => $months,
                'month_status'   => $monthStatus,
                'paid_total'     => round($paidTotal, 2),
                'paid_count'     => $paidCount,
            ];
        })->values();

        return response()->json([
            'data'    => $data,
            'month'   => $month,
            'year'    => $year,
            'summary' => $summary,
        ], 200);
    }

    // ══════════════════════════════════════════════════════════
    // GET /api/admin/fund-transfers?type=monthly|annual&month=&year=
    // السبب الجذري: التطبيق يرسل دائماً month حتى في الوضع السنوي،
    // والكود القديم كان يفلتر بالشهر متى وُجد → التقرير السنوي يعرض شهراً واحداً.
    // الآن type=annual يتجاهل الشهر.
    // ══════════════════════════════════════════════════════════
    public function fundTransfers(Request $request)
    {
        [$from, $to] = $this->periodRange($request);

        $transfers = FundTransfer::with('admin:id,full_name')
            ->whereBetween('transfer_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('transfer_date', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->map(fn ($t) => [
                'id'             => $t->id,
                'amount'         => (float) $t->amount,
                'recipient_name' => $t->recipient_name,
                'receipt_number' => $t->receipt_number,
                'transfer_date'  => $t->transfer_date,
                'note'           => $t->note ?? '',
            ]);

        return response()->json(['data' => $transfers], 200);
    }

    // ══════════════════════════════════════════════════════════
    // GET /api/admin/fund-summary?type=monthly|annual&month=&year=
    // ══════════════════════════════════════════════════════════
    public function fundSummary(Request $request)
    {
        [$from, $to] = $this->periodRange($request);
        $annual = $request->query('type') === 'annual';
        $year   = (int) $request->query('year', Carbon::now()->year);
        $month  = max(1, min(12, (int) $request->query('month', Carbon::now()->month)));

        $received = $this->receivedBreakdown($from, $to);

        $transferred = (float) FundTransfer::whereBetween(
            'transfer_date', [$from->toDateString(), $to->toDateString()]
        )->sum('amount');

        // الاستحقاق: دفعات الشهر (أو السنة) المحدد
        $dues = Payment::where('year', $year)
            ->when(! $annual, fn ($q) => $q->where('month_number', $month))
            ->get(['month_number', 'year', 'amount', 'paid_at']);

        $appFund     = AppFund::first();
        $charityFund = CharityFund::first();

        return response()->json(array_merge([
            // الحقول القديمة — total_received = كل ما سُجّل مدفوعاً بتاريخ الفترة
            'total_received_this_month'    => round(array_sum($received), 2),
            'total_transferred_this_month' => round($transferred, 2),
            'app_fund_balance'             => $appFund ? (float) $appFund->balance : 0.0,
            'charity_fund_balance'         => $charityFund ? (float) $charityFund->balance : 0.0,
            // الجديد
            'type'                         => $annual ? 'annual' : 'monthly',
            'received_gateway'             => round($received['gateway'], 2),
            'received_manual'              => round($received['manual'], 2),
            'received_historical'          => round($received['historical'], 2),
        ], $this->duesStats($dues)), 200);
    }

    // ══════════════════════════════════════════════════════════
    // GET /api/admin/yearly-report?year=
    // جدول 12 شهراً: المستحق، المحصّل، الوارد حسب المصدر، المحوّل
    // ══════════════════════════════════════════════════════════
    public function yearlyReport(Request $request)
    {
        $year = (int) $request->query('year', Carbon::now()->year);

        $dues = Payment::where('year', $year)
            ->get(['month_number', 'year', 'amount', 'paid_at'])
            ->groupBy('month_number');

        $received = Payment::whereNotNull('paid_at')
            ->whereYear('paid_at', $year)
            ->get(['amount', 'source', 'paid_at'])
            ->groupBy(fn ($p) => (int) Carbon::parse($p->paid_at)->month);

        $transfers = FundTransfer::whereYear('transfer_date', $year)
            ->get(['amount', 'transfer_date'])
            ->groupBy(fn ($t) => (int) Carbon::parse($t->transfer_date)->month);

        $rows   = [];
        $totals = [
            'expected_total' => 0.0, 'collected_total' => 0.0,
            'received_gateway' => 0.0, 'received_manual' => 0.0,
            'received_historical' => 0.0, 'transferred' => 0.0,
        ];

        for ($m = 1; $m <= 12; $m++) {
            $stats = $this->duesStats($dues->get($m, collect()));

            $r = ['gateway' => 0.0, 'manual' => 0.0, 'historical' => 0.0];
            foreach ($received->get($m, collect()) as $p) {
                $r[$this->sourceOf($p)] += (float) $p->amount;
            }

            $transferred = (float) $transfers->get($m, collect())->sum('amount');

            $rows[] = [
                'month'               => $m,
                'expected_total'      => $stats['expected_total'],
                'collected_total'     => $stats['collected_total'],
                'overdue_total'       => $stats['overdue_total'],
                'received_gateway'    => round($r['gateway'], 2),
                'received_manual'     => round($r['manual'], 2),
                'received_historical' => round($r['historical'], 2),
                'transferred'         => round($transferred, 2),
            ];

            $totals['expected_total']      += $stats['expected_total'];
            $totals['collected_total']     += $stats['collected_total'];
            $totals['received_gateway']    += $r['gateway'];
            $totals['received_manual']     += $r['manual'];
            $totals['received_historical'] += $r['historical'];
            $totals['transferred']         += $transferred;
        }

        return response()->json([
            'year'   => $year,
            'months' => $rows,
            'totals' => array_map(fn ($v) => round($v, 2), $totals),
        ], 200);
    }

    // ══════════════════════════════════════════════════════════
    // GET /api/admin/report-years
    // السنوات المتاحة فعلاً في البيانات (بدل القائمة الثابتة 2024–2026)
    // ══════════════════════════════════════════════════════════
    public function reportYears()
    {
        $years = Payment::query()->distinct()->pluck('year')->map(fn ($y) => (int) $y)->all();
        $years[] = (int) Carbon::now()->year;

        $years = array_values(array_unique($years));
        rsort($years);

        return response()->json(['years' => $years], 200);
    }

    // ──────────────────────────────────────────────────────────
    // نطاق الفترة من الطلب: annual = السنة كاملة، غير ذلك = الشهر
    // ──────────────────────────────────────────────────────────
    private function periodRange(Request $request): array
    {
        $year  = (int) $request->query('year', Carbon::now()->year);
        $month = max(1, min(12, (int) $request->query('month', Carbon::now()->month)));

        if ($request->query('type') === 'annual') {
            $from = Carbon::create($year, 1, 1)->startOfDay();
            $to   = Carbon::create($year, 12, 31)->endOfDay();
        } else {
            $from = Carbon::create($year, $month, 1)->startOfDay();
            $to   = $from->copy()->endOfMonth();
        }

        return [$from, $to];
    }
}
