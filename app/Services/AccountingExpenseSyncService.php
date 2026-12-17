<?php

namespace App\Services;

use App\Models\AccountingVoucher;
use App\Models\Expense;
use Illuminate\Support\Facades\Schema;
use Throwable;

class AccountingExpenseSyncService
{
    /**
     * @param  array<int, string>  $userNames
     * @return array{total:int, ok:int, skip:int, fail:int, by_user:array<string, array{cnt:int, sum:float}>, errors:array<int, array{id:int, message:string}>, dry_run:bool}
     */
    public static function syncMissing(
        int $atelierId,
        bool $dryRun = false,
        array $userNames = [],
        bool $all = false,
        int $limit = 0
    ): array {
        $query = Expense::query()->where('atelier_id', $atelierId)->orderBy('id');

        if (Schema::hasColumn('expenses', 'credit_source')) {
            $query->where(function ($q) {
                $q->whereNull('credit_source')
                    ->orWhereNotIn('credit_source', [
                        CustomerCreditExpenseService::SOURCE_LOYALTY,
                        CustomerCreditExpenseService::SOURCE_RETURN,
                    ]);
            });
        }

        $userNames = array_values(array_filter(array_map('strval', $userNames)));
        if ($userNames) {
            $query->whereIn('user_name', $userNames);
        }

        if (! $all) {
            $postedIds = AccountingVoucher::query()
                ->forAtelier($atelierId)
                ->posted()
                ->where('source_type', AccountingVoucher::SOURCE_EXPENSE)
                ->whereNull('reverses_voucher_id')
                ->pluck('source_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            if ($postedIds) {
                $query->whereNotIn('id', $postedIds);
            }
        }

        if ($limit > 0) {
            $query->limit($limit);
        }

        $expenses = $query->get();
        $byUser = [];
        foreach ($expenses as $expense) {
            $name = (string) ($expense->user_name ?: '(خالی)');
            if (! isset($byUser[$name])) {
                $byUser[$name] = ['cnt' => 0, 'sum' => 0.0];
            }
            $byUser[$name]['cnt']++;
            $byUser[$name]['sum'] = round($byUser[$name]['sum'] + (float) $expense->amount, 0);
        }

        $result = [
            'dry_run' => $dryRun,
            'total' => $expenses->count(),
            'ok' => 0,
            'skip' => 0,
            'fail' => 0,
            'by_user' => $byUser,
            'errors' => [],
        ];

        if ($dryRun || $expenses->isEmpty()) {
            return $result;
        }

        foreach ($expenses as $expense) {
            try {
                $voucher = AccountingDocumentPoster::syncExpense(
                    $expense->fresh(['payments', 'accountingAccount'])
                );
                if ($voucher) {
                    $result['ok']++;
                } else {
                    $result['skip']++;
                }
            } catch (Throwable $e) {
                $result['fail']++;
                if (count($result['errors']) < 20) {
                    $result['errors'][] = [
                        'id' => (int) $expense->id,
                        'message' => $e->getMessage(),
                    ];
                }
            }
        }

        return $result;
    }
}
