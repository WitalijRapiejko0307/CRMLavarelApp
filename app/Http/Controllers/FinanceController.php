<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\Income;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

class FinanceController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'tenant', 'tenant.writable']);
    }

    // ─── Page ────────────────────────────────────────────────────────────────

    /**
     * GET /finances
     * Finance dashboard: expenses + income for a month or an arbitrary period,
     * optionally filtered by expense category and description search.
     */
    public function index(Request $request): Response
    {
        [$filters, $errors] = $this->resolveFilters($request);

        $expenseBase = Expense::query();
        $incomeQuery = Income::query();

        $this->applyPeriod($expenseBase, $filters);
        $this->applyPeriod($incomeQuery, $filters);

        if ($filters['q'] !== '') {
            $like = '%' . addcslashes($filters['q'], '%_\\') . '%';
            $expenseBase->where('description', 'like', $like);
            $incomeQuery->where(function ($w) use ($like) {
                $w->where('description', 'like', $like)->orWhere('source', 'like', $like);
            });
        }

        // Category chips: period + search, but WITHOUT the category filter.
        $byCategory = (clone $expenseBase)
            ->get(['category', 'amount'])
            ->groupBy(fn ($e) => $e->category ?? 'Прочее')
            ->map(fn ($items) => $items->sum('amount'))
            ->sortByDesc(fn ($v) => $v)
            ->all();

        $expenseQuery = clone $expenseBase;
        if ($filters['categories']) {
            $expenseQuery->whereIn('category', $filters['categories']);
        }

        $expenses = $expenseQuery->orderByDesc('date')->orderByDesc('id')->get();
        $incomeList = $incomeQuery->orderByDesc('date')->orderByDesc('id')->get();

        $totalExpenses = $expenses->sum('amount');
        $totalIncome   = $incomeList->sum('amount');

        return Inertia::render('Finance/Index', [
            'expenses'       => $expenses,
            'incomeList'     => $incomeList,
            'totalExpenses'  => $totalExpenses,
            'totalIncome'    => $totalIncome,
            'profit'         => $totalIncome - $totalExpenses,
            'byCategory'     => $byCategory,
            'categories'     => Expense::CATEGORIES,
            'month'          => $filters['month'] ?? '',
            'filters'        => $filters,
            'filterErrors'   => $errors,
        ]);
    }

    /**
     * Parse month / from / to / category[] / q. Invalid input falls back to the
     * current month and is reported via the returned errors.
     *
     * @return array{0: array, 1: array}
     */
    private function resolveFilters(Request $request): array
    {
        $validator = Validator::make($request->all(), [
            'month'      => ['nullable', 'date_format:Y-m'],
            'from'       => ['nullable', 'date_format:Y-m-d'],
            'to'         => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'category'   => ['nullable', 'array'],
            'category.*' => ['string', 'max:100'],
            'q'          => ['nullable', 'string', 'max:100'],
        ], [
            'to.after_or_equal' => 'Дата «по» не может быть раньше даты «с»',
            'month.date_format' => 'Некорректный месяц',
            'from.date_format'  => 'Некорректная дата «с»',
            'to.date_format'    => 'Некорректная дата «по»',
        ]);

        $errors = [];
        $input  = $request->all();
        if ($validator->fails()) {
            $errors = $validator->errors()->all();
            $input  = [];
        }

        $categories = array_values(array_filter((array) ($input['category'] ?? []), 'is_string'));
        $q          = trim((string) ($input['q'] ?? ''));
        $from       = $input['from'] ?? null;
        $to         = $input['to'] ?? null;

        if ($from || $to) {
            return [[
                'mode' => 'range', 'month' => null, 'from' => $from, 'to' => $to,
                'categories' => $categories, 'q' => $q,
            ], $errors];
        }

        return [[
            'mode' => 'month', 'month' => $input['month'] ?? now()->format('Y-m'),
            'from' => null, 'to' => null, 'categories' => $categories, 'q' => $q,
        ], $errors];
    }

    private function applyPeriod($query, array $filters): void
    {
        if ($filters['mode'] === 'range') {
            if ($filters['from']) {
                $query->whereDate('date', '>=', $filters['from']);
            }
            if ($filters['to']) {
                $query->whereDate('date', '<=', $filters['to']);
            }
            return;
        }

        $start = Carbon::createFromFormat('Y-m-d', $filters['month'] . '-01')->startOfMonth();
        $query->whereDate('date', '>=', $start->toDateString())
              ->whereDate('date', '<=', $start->copy()->endOfMonth()->toDateString());
    }

    // ─── Expenses ─────────────────────────────────────────────────────────────

    /**
     * POST /finances/expenses
     */
    public function storeExpense(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount'      => ['required', 'numeric', 'min:0.01'],
            'category'    => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'date'        => ['required', 'date'],
        ]);

        $expense = Expense::create(array_merge($data, [
            'tenant_id' => Auth::user()->tenant_id,
        ]));

        return response()->json(['success' => true, 'expense' => $expense]);
    }

    /**
     * PUT /finances/expenses/{expense}
     */
    public function updateExpense(Request $request, Expense $expense): JsonResponse
    {
        abort_if($expense->tenant_id !== Auth::user()->tenant_id, 403);

        $data = $request->validate([
            'amount'      => ['required', 'numeric', 'min:0.01'],
            'category'    => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'date'        => ['required', 'date'],
        ]);

        $expense->update($data);

        return response()->json(['success' => true, 'expense' => $expense]);
    }

    /**
     * DELETE /finances/expenses/{expense}
     */
    public function destroyExpense(Expense $expense): JsonResponse
    {
        abort_if($expense->tenant_id !== Auth::user()->tenant_id, 403);

        $expense->delete();

        return response()->json(['success' => true]);
    }

    // ─── Income ───────────────────────────────────────────────────────────────

    /**
     * POST /finances/income
     */
    public function storeIncome(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount'      => ['required', 'numeric', 'min:0.01'],
            'description' => ['nullable', 'string', 'max:500'],
            'source'      => ['nullable', 'string', 'max:100'],
            'date'        => ['required', 'date'],
        ]);

        $income = Income::create(array_merge($data, [
            'tenant_id' => Auth::user()->tenant_id,
        ]));

        return response()->json(['success' => true, 'income' => $income]);
    }

    /**
     * PUT /finances/income/{income}
     */
    public function updateIncome(Request $request, Income $income): JsonResponse
    {
        abort_if($income->tenant_id !== Auth::user()->tenant_id, 403);

        if ($income->isAutomatic()) {
            return response()->json([
                'success' => false,
                'message' => 'Доход из заказа нельзя редактировать',
            ], 403);
        }

        $data = $request->validate([
            'amount'      => ['required', 'numeric', 'min:0.01'],
            'description' => ['nullable', 'string', 'max:500'],
            'source'      => ['nullable', 'string', 'max:100'],
            'date'        => ['required', 'date'],
        ]);

        $income->update($data);

        return response()->json(['success' => true, 'income' => $income]);
    }

    /**
     * DELETE /finances/income/{income}
     */
    public function destroyIncome(Income $income): JsonResponse
    {
        abort_if($income->tenant_id !== Auth::user()->tenant_id, 403);

        if ($income->isAutomatic()) {
            return response()->json([
                'success' => false,
                'message' => 'Доход из заказа нельзя удалить',
            ], 403);
        }

        $income->delete();

        return response()->json(['success' => true]);
    }
}
