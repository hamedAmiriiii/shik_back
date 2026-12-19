<?php

namespace App\Services;

use App\Models\Atelier;
use App\Models\DocumentPayment;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\UserShiksho;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ذینفع فاکتور/هزینه = کاربر باشگاه مشتریان (user_shiksho) که از او خرید شده.
 */
class ShopBeneficiaryService
{
    /** ذینفع سیستمی برای اسناد بدون طرف‌حساب — در بستانکاران دیده می‌شود */
    public const UNKNOWN_CREDITOR_NAME = 'بستانکار نامشخص';

    public const UNKNOWN_CREDITOR_PHONE = '09000000099';

    public static function supports(string $table): bool
    {
        return Schema::hasTable('user_shiksho')
            && Schema::hasColumn($table, 'beneficiary_id');
    }

    /**
     * ذینفع «بستانکار نامشخص» را برای فروشگاه می‌سازد/برمی‌گرداند.
     */
    public static function ensureUnknownCreditor(int $atelierId): ?UserShiksho
    {
        if ($atelierId <= 0 || ! Schema::hasTable('user_shiksho')) {
            return null;
        }

        $user = UserShiksho::query()->firstOrCreate(
            [
                'atelier_id' => $atelierId,
                'phone' => self::UNKNOWN_CREDITOR_PHONE,
            ],
            [
                'name' => self::UNKNOWN_CREDITOR_NAME,
                'credit' => 0,
            ]
        );

        if (Schema::hasColumn('user_shiksho', 'name')
            && trim((string) $user->name) !== self::UNKNOWN_CREDITOR_NAME) {
            $user->name = self::UNKNOWN_CREDITOR_NAME;
            $user->save();
        }

        return $user;
    }

    /**
     * همهٔ فاکتور/هزینه‌های بدون ذینفع این فروشگاه را به «بستانکار نامشخص» وصل می‌کند.
     *
     * @return array{expenses: int, invoices: int, beneficiary_id: int}
     */
    public static function backfillNullBeneficiaries(int $atelierId): array
    {
        $unknown = self::ensureUnknownCreditor($atelierId);
        if (! $unknown) {
            return ['expenses' => 0, 'invoices' => 0, 'beneficiary_id' => 0];
        }

        $id = (int) $unknown->id;
        $expenses = 0;
        $invoices = 0;

        if (self::supports('expenses')) {
            $expensesQ = DB::table('expenses')
                ->where('atelier_id', $atelierId)
                ->whereNull('beneficiary_id');
            if (Schema::hasColumn('expenses', 'credit_source')) {
                $expensesQ->where(function ($q) {
                    $q->whereNull('credit_source')
                        ->orWhereNotIn('credit_source', [
                            CustomerCreditExpenseService::SOURCE_LOYALTY,
                            CustomerCreditExpenseService::SOURCE_RETURN,
                            CustomerCreditExpenseService::SOURCE_MANUAL,
                        ]);
                });
            }
            $expenses = $expensesQ->update([
                'beneficiary_id' => $id,
                'updated_at' => now(),
            ]);
        }

        if (self::supports('invoices')) {
            $invoices = DB::table('invoices')
                ->where('atelier_id', $atelierId)
                ->whereNull('beneficiary_id')
                ->update([
                    'beneficiary_id' => $id,
                    'updated_at' => now(),
                ]);
        }

        return [
            'expenses' => (int) $expenses,
            'invoices' => (int) $invoices,
            'beneficiary_id' => $id,
        ];
    }

    /**
     * برای همه فروشگاه‌ها ذینفع نامشخص را می‌سازد و ردیف‌های خالی را وصل می‌کند.
     *
     * @return array{ateliers: int}
     */
    public static function ensureUnknownCreditorForAllShops(): array
    {
        if (! Schema::hasTable('ateliers')) {
            return ['ateliers' => 0];
        }

        $count = 0;
        Atelier::query()->orderBy('id')->pluck('id')->each(function ($id) use (&$count) {
            self::backfillNullBeneficiaries((int) $id);
            $count++;
        });

        return ['ateliers' => $count];
    }

    /**
     * اگر beneficiary خالی باشد، به «بستانکار نامشخص» وصل می‌کند.
     * هزینه‌های اعتبار مشتری (loyalty) بدهی بستانکار نیستند و وصل نمی‌شوند.
     */
    public static function assignUnknownIfEmpty(Model $model): void
    {
        $table = $model->getTable();
        if (! self::supports($table)) {
            return;
        }
        if ($model->getAttribute('beneficiary_id')) {
            return;
        }
        if ($table === 'expenses' && self::isCustomerCreditMirror($model)) {
            return;
        }
        $atelierId = (int) ($model->getAttribute('atelier_id') ?? 0);
        if ($atelierId <= 0) {
            return;
        }
        $unknown = self::ensureUnknownCreditor($atelierId);
        if ($unknown) {
            $model->setAttribute('beneficiary_id', (int) $unknown->id);
        }
    }

    public static function isCustomerCreditMirror(Model $model): bool
    {
        if ($model->getTable() !== 'expenses' || ! Schema::hasColumn('expenses', 'credit_source')) {
            return false;
        }
        $source = trim((string) ($model->getAttribute('credit_source') ?? ''));

        return in_array($source, [
            CustomerCreditExpenseService::SOURCE_LOYALTY,
            CustomerCreditExpenseService::SOURCE_RETURN,
            CustomerCreditExpenseService::SOURCE_MANUAL,
        ], true);
    }

    /**
     * @return array<string, string>
     */
    public static function requestRules(string $table): array
    {
        if (! self::supports($table)) {
            return [];
        }

        return [
            'beneficiary_id' => 'nullable|integer',
            'user_shiksho_id' => 'nullable|integer',
        ];
    }

    public static function findForShop(int $atelierId, int $id): ?UserShiksho
    {
        return UserShiksho::query()
            ->where('id', $id)
            ->where('atelier_id', $atelierId)
            ->first();
    }

    /**
     * beneficiary_id / user_shiksho_id را در $fields یکدست می‌کند.
     * اگر فیلد نفرستاده باشند و $onlyIfPresent=true باشد، از $fields حذف می‌شود.
     *
     * @return string|null پیام خطا
     */
    public static function applyToFields(int $atelierId, array &$fields, bool $onlyIfPresent = false, string $table = 'invoices'): ?string
    {
        if (! self::supports($table)) {
            unset($fields['beneficiary_id'], $fields['user_shiksho_id']);

            return null;
        }
        $present = array_key_exists('beneficiary_id', $fields)
            || array_key_exists('user_shiksho_id', $fields);

        if (! $present) {
            if ($onlyIfPresent) {
                unset($fields['beneficiary_id'], $fields['user_shiksho_id']);

                return null;
            }
            $unknown = self::ensureUnknownCreditor($atelierId);
            $fields['beneficiary_id'] = $unknown ? (int) $unknown->id : null;

            return null;
        }

        $raw = array_key_exists('beneficiary_id', $fields)
            ? $fields['beneficiary_id']
            : $fields['user_shiksho_id'];
        unset($fields['user_shiksho_id']);

        if ($raw === null || $raw === '' || $raw === false) {
            $unknown = self::ensureUnknownCreditor($atelierId);
            $fields['beneficiary_id'] = $unknown ? (int) $unknown->id : null;

            return null;
        }

        $id = (int) $raw;
        if ($id <= 0) {
            $unknown = self::ensureUnknownCreditor($atelierId);
            $fields['beneficiary_id'] = $unknown ? (int) $unknown->id : null;

            return null;
        }

        if (! self::findForShop($atelierId, $id)) {
            return 'ذینفع انتخاب‌شده متعلق به این فروشگاه نیست.';
        }

        $fields['beneficiary_id'] = $id;

        return null;
    }

    public static function hideSensitive(?UserShiksho $user): void
    {
        if (! $user) {
            return;
        }

        $user->makeHidden([
            'credit',
            'installment_credit',
            'credit_last_updated_at',
            'last_warning_sent_at',
            'atelier_id',
        ]);
    }

    /**
     * @template T of Model
     *
     * @param  T  $model
     * @return T
     */
    public static function attachTo(Model $model): Model
    {
        if (! self::supports($model->getTable())) {
            return $model;
        }

        $model->loadMissing('beneficiary');
        self::hideSensitive($model->beneficiary);

        return $model;
    }

    /**
     * @return array<string, float|int>
     */
    public static function totalsFor(UserShiksho $user): array
    {
        $atelierId = (int) $user->atelier_id;
        $id = (int) $user->id;

        $invoices = self::documentTotals(Invoice::query(), $atelierId, $id, 'invoices');
        $expenses = self::documentTotals(Expense::query(), $atelierId, $id, 'expenses');

        $purchased = round($invoices['total'] + $expenses['total'], 2);
        $unpaid = round($invoices['unpaid'] + $expenses['unpaid'], 2);
        // purchased و unpaid هر دو روی مبلغ قابل‌پرداخت (پایه+VAT−تخفیف) هستند؛
        // قبلاً purchased فقط amount بود و با نسیهٔ شامل VAT، paid منفی می‌شد.
        $paid = round(max(0, $purchased - $unpaid), 2);
        $advanceAvailable = BeneficiaryAdvanceService::availableBalance($atelierId, $id);

        return [
            'purchased_total' => $purchased,
            'paid_total' => $paid,
            'unpaid_total' => $unpaid,
            'advance_available' => $advanceAvailable,
            'invoice_total' => $invoices['total'],
            'expense_total' => $expenses['total'],
            'unpaid_invoice_total' => $invoices['unpaid'],
            'unpaid_expense_total' => $expenses['unpaid'],
            'invoice_count' => $invoices['count'],
            'expense_count' => $expenses['count'],
            'unpaid_invoice_count' => $invoices['unpaid_count'],
            'unpaid_expense_count' => $expenses['unpaid_count'],
        ];
    }

    /**
     * @return array{total: float, unpaid: float, count: int, unpaid_count: int}
     */
    protected static function documentTotals(Builder $query, int $atelierId, int $beneficiaryId, string $table): array
    {
        if (! self::supports($table)) {
            return ['total' => 0.0, 'unpaid' => 0.0, 'count' => 0, 'unpaid_count' => 0];
        }

        $base = $query->where('atelier_id', $atelierId)->where('beneficiary_id', $beneficiaryId);
        // آینهٔ اعتبار مشتری در جمع بستانکار شمرده نشود
        if ($table === 'expenses' && Schema::hasColumn('expenses', 'credit_source')) {
            $base->where(function ($q) {
                $q->whereNull('credit_source')
                    ->orWhereNotIn('credit_source', [
                        CustomerCreditExpenseService::SOURCE_LOYALTY,
                        CustomerCreditExpenseService::SOURCE_RETURN,
                        CustomerCreditExpenseService::SOURCE_MANUAL,
                    ]);
            });
        }
        $payableSql = self::documentPayableSql($table);
        $sumPayable = static function (Builder $q) use ($payableSql): float {
            return round((float) $q->toBase()
                ->selectRaw("COALESCE(SUM({$payableSql}), 0) as payable_sum")
                ->value('payable_sum'), 2);
        };
        $total = $sumPayable(clone $base);
        $count = (int) (clone $base)->count();

        if (! Schema::hasColumn($table, 'payment_status')) {
            return [
                'total' => $total,
                'unpaid' => 0.0,
                'count' => $count,
                'unpaid_count' => 0,
            ];
        }

        $unpaidQuery = (clone $base)->whereIn('payment_status', [
            DocumentPaymentService::STATUS_UNPAID,
            DocumentPaymentService::STATUS_PARTIAL,
        ]);

        $unpaid = $sumPayable(clone $unpaidQuery);
        if (Schema::hasTable('document_payments')) {
            $fk = $table === 'expenses' ? 'expense_id' : 'invoice_id';
            $creditUnpaid = (float) DocumentPayment::query()
                ->where('method', DocumentPaymentService::METHOD_CREDIT)
                ->where('settled', false)
                ->whereIn($fk, (clone $base)->select('id'))
                ->sum('amount');
            $fullUnpaid = $sumPayable(
                (clone $base)->where('payment_status', DocumentPaymentService::STATUS_UNPAID)
                    ->whereNotIn('id', function ($q) use ($fk) {
                        $q->select($fk)->from('document_payments')->whereNotNull($fk);
                    })
            );
            $unpaid = round($creditUnpaid + $fullUnpaid, 2);
        }

        return [
            'total' => $total,
            'unpaid' => $unpaid,
            'count' => $count,
            'unpaid_count' => (int) (clone $unpaidQuery)->count(),
        ];
    }

    /**
     * مبلغ قابل‌پرداخت یک ردیف سند در SQL (هم‌تراز PurchaseVatService::payableAmount).
     */
    public static function documentPayableSql(string $table, string $alias = ''): string
    {
        $prefix = $alias !== '' ? rtrim($alias, '.').'.' : '';
        $expr = $prefix.'amount';
        if (PurchaseVatService::columnsReady($table)) {
            $expr = "({$prefix}amount + COALESCE({$prefix}vat_amount, 0))";
        }
        if ($table === 'invoices' && Schema::hasColumn('invoices', 'discount_amount')) {
            $expr = "({$expr} - COALESCE({$prefix}discount_amount, 0))";
        }

        return "GREATEST(0, {$expr})";
    }
}
