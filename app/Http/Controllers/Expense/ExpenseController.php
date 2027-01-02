<?php

namespace App\Http\Controllers\Expense;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expense\SaveExpenseRequest;
use App\Http\Resources\Expense\ExpenseResource;
use App\Models\Expense;
use App\Traits\LogsAuditEvents;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** مصاريف المنصة (بالدرهم) — تُطرح من صافي أرباح المنصة. للأدمن والمحاسب (view-finance-reports) */
class ExpenseController extends Controller
{
    use LogsAuditEvents;

    private const AUDITED = ['spent_on', 'category', 'amount', 'note'];

    public function index(Request $request)
    {
        $this->authorize('view-finance-reports');

        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'category' => ['nullable', Rule::in(array_keys(Expense::CATEGORIES))],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        $query = Expense::query()
            ->when($request->filled('from'), fn ($q) => $q->whereDate('spent_on', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('spent_on', '<=', $request->string('to')))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->string('category')))
            ->when($request->filled('search'), fn ($q) => $q->where('note', 'like', '%'.$request->string('search').'%'));

        $total = round((float) (clone $query)->sum('amount'), 2);

        $expenses = $query->with('creator:id,name')
            ->orderByDesc('spent_on')
            ->latest('id')
            ->paginate($request->integer('per_page', 20));

        return $this->paginateWithData(
            $expenses->through(fn (Expense $e) => new ExpenseResource($e)),
            ['total' => $total, 'currency' => 'AED'],
        );
    }

    public function store(SaveExpenseRequest $request)
    {
        $expense = Expense::create([...$request->validated(), 'created_by' => $request->user()->id]);

        $this->audit('expense.created', $expense, [], $expense->only(self::AUDITED));

        return $this->success(new ExpenseResource($expense->load('creator:id,name')), 'تمت إضافة المصروف', 201);
    }

    public function update(SaveExpenseRequest $request, Expense $expense)
    {
        $old = $expense->only(self::AUDITED);
        $expense->update($request->validated());

        $this->audit('expense.updated', $expense, $old, $expense->only(self::AUDITED));

        return $this->success(new ExpenseResource($expense->load('creator:id,name')), 'تم تعديل المصروف');
    }

    public function destroy(Expense $expense)
    {
        $this->authorize('view-finance-reports');

        $this->audit('expense.deleted', $expense, $expense->only(self::AUDITED));
        $expense->delete();

        return $this->success(null, 'تم حذف المصروف');
    }
}
