<?php

namespace App\Services;

use App\Models\AccountingVoucher;
use App\Models\DocumentPayment;
use App\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * نسیهٔ باز فاکتور خرید که در واقع از جیب صاحب / سرمایه اولیه پرداخت شده را
 * از بدهی تأمین‌کننده (۲۱۱۰۱) به سرمایه (۳۱۱) منتقل می‌کند — بدون حرکت نقد.
 */
class AccountingInvoiceCreditCapitalService
{
    public const SOURCE_TYPE = AccountingVoucher::SOURCE_BALANCE_ADJUST;

    public const SOURCE_ID_BASE = 480201;

    /**
     * @param  array<int, int>  $excludeBeneficiaryIds
     * @param  array<int, string>  $excludePhones
     * @return array{
     *   dry_run: bool,
     *   invoice_count: int,
     *   payment_count: int,
     *   total_amount: float,
     *   supplier_ap_open_before: float,
     *   excluded_ap_open: float,
     *   exclude_beneficiary_ids: array<int, int>,
     *   voucher_id: ?int,
     *   already_done: bool,
     *   message: string
     * }
     */
    public static function convert(
        int $atelierId,
        ?float $amount = null,
        bool $dryRun = false,
        array $excludeBeneficiaryIds = [],
        array $excludePhones = []
    ): array {
        if ($atelierId <= 0) {
            throw new RuntimeException('فروشگاه نامعتبر است.');
        }
        if (! AccountingLedger::ready()) {
            throw new RuntimeException('جدول سند حسابداری آماده نیست.');
        }
        if (! Schema::hasTable('document_payments')) {
            throw new RuntimeException('جدول پرداخت اسناد آماده نیست.');
        }

        ChartOfAccountsSeeder::ensureForAtelier($atelierId);

        $sourceId = self::SOURCE_ID_BASE + ($atelierId % 100000);
        $existing = AccountingVoucherService::findPosted(
            $atelierId,
            self::SOURCE_TYPE,
            $sourceId
        );

        $excludeIds = self::resolveExcludedBeneficiaryIds($atelierId, $excludeBeneficiaryIds, $excludePhones);
        $apOpenAll = self::supplierApOpen($atelierId);
        $excludedOpen = self::supplierApOpen($atelierId, $excludeIds, onlyExcluded: true);
        $apOpenConvertible = self::supplierApOpen($atelierId, $excludeIds);

        $maxAmount = $amount !== null
            ? round(max(0, min((float) $amount, $apOpenConvertible)), 2)
            : round($apOpenConvertible, 2);

        $plan = self::planPayments($atelierId, $maxAmount, $excludeIds);

        $base = [
            'dry_run' => $dryRun,
            'invoice_count' => count($plan['invoice_ids']),
            'payment_count' => count($plan['rows']),
            'total_amount' => $plan['total'],
            'supplier_ap_open_before' => $apOpenAll,
            'excluded_ap_open' => $excludedOpen,
            'exclude_beneficiary_ids' => $excludeIds,
            'voucher_id' => $existing ? (int) $existing->id : null,
            'already_done' => (bool) $existing,
        ];

        if ($existing) {
            return $base + ['message' => 'این تبدیل فاکتور→سرمایه قبلاً ثبت شده است.'];
        }

        if ($dryRun || $plan['total'] < 0.01) {
            return $base + [
                'message' => $plan['total'] < 0.01
                    ? 'نسیه باز فاکتور برای تبدیل به سرمایه پیدا نشد.'
                    : "dry-run: {$base['invoice_count']} فاکتور / {$plan['total']} — کنارگذاشته={$excludedOpen}",
            ];
        }

        $apId = AccountingLedger::mapped($atelierId, 'document_payment.ap');
        $equityId = AccountingLedger::mapped($atelierId, 'opening.equity');
        $today = Carbon::now('Asia/Tehran')->toDateString();

        try {
            $voucher = DB::transaction(function () use (
                $atelierId,
                $plan,
                $apId,
                $equityId,
                $today,
                $sourceId
            ) {
                $voucher = AccountingVoucherService::post(
                    $atelierId,
                    $today,
                    'تبدیل نسیه فاکتور خرید به سرمایه صاحب',
                    self::SOURCE_TYPE,
                    $sourceId,
                    [
                        [
                            'account_id' => $apId,
                            'debit' => $plan['total'],
                            'credit' => 0,
                            'description' => 'بستن بدهی تأمین‌کننده (پرداخت از سرمایه اولیه)',
                        ],
                        [
                            'account_id' => $equityId,
                            'debit' => 0,
                            'credit' => $plan['total'],
                            'description' => 'افزایش سرمایه صاحب فروشگاه',
                        ],
                    ]
                );

                foreach ($plan['rows'] as $row) {
                    /** @var DocumentPayment $payment */
                    $payment = $row['payment'];
                    $take = round((float) $row['take'], 2);
                    $rowAmount = round((float) $payment->amount, 2);

                    if ($rowAmount - $take <= 0.001) {
                        $payment->update([
                            'settled' => true,
                            'updated_at' => now(),
                        ]);
                    } else {
                        $payment->update([
                            'amount' => round($rowAmount - $take, 2),
                            'updated_at' => now(),
                        ]);
                        DocumentPayment::create([
                            'atelier_id' => $atelierId,
                            'invoice_id' => (int) $payment->invoice_id,
                            'expense_id' => null,
                            'method' => DocumentPaymentService::METHOD_CREDIT,
                            'amount' => $take,
                            'shop_account_id' => null,
                            'settled' => true,
                            'sort_order' => (int) DocumentPayment::query()
                                ->where('invoice_id', $payment->invoice_id)
                                ->max('sort_order') + 1,
                        ]);
                    }
                }

                foreach ($plan['invoice_ids'] as $invoiceId) {
                    $invoice = Invoice::query()
                        ->where('atelier_id', $atelierId)
                        ->where('id', $invoiceId)
                        ->first();
                    if ($invoice) {
                        DocumentPaymentService::refreshDocumentSummary($invoice);
                    }
                }

                return $voucher;
            });
        } catch (Throwable $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        return [
            'dry_run' => false,
            'invoice_count' => count($plan['invoice_ids']),
            'payment_count' => count($plan['rows']),
            'total_amount' => $plan['total'],
            'supplier_ap_open_before' => $apOpenAll,
            'excluded_ap_open' => $excludedOpen,
            'exclude_beneficiary_ids' => $excludeIds,
            'voucher_id' => (int) $voucher->id,
            'already_done' => false,
            'message' => 'تبدیل شد — '.count($plan['invoice_ids']).' فاکتور / '.$plan['total'].' به سرمایه ۳۱۱',
        ];
    }

    /**
     * @param  array<int, int>  $excludeBeneficiaryIds
     */
    public static function supplierApOpen(
        int $atelierId,
        array $excludeBeneficiaryIds = [],
        bool $onlyExcluded = false
    ): float {
        $q = DB::table('document_payments as dp')
            ->join('invoices as i', 'i.id', '=', 'dp.invoice_id')
            ->where('i.atelier_id', $atelierId)
            ->where('dp.method', DocumentPaymentService::METHOD_CREDIT)
            ->where('dp.settled', false);

        if ($excludeBeneficiaryIds !== []) {
            if ($onlyExcluded) {
                $q->whereIn('i.beneficiary_id', $excludeBeneficiaryIds);
            } else {
                $q->where(function ($inner) use ($excludeBeneficiaryIds) {
                    $inner->whereNull('i.beneficiary_id')
                        ->orWhereNotIn('i.beneficiary_id', $excludeBeneficiaryIds);
                });
            }
        } elseif ($onlyExcluded) {
            return 0.0;
        }

        return round((float) $q->sum('dp.amount'), 2);
    }

    /**
     * @param  array<int, int>  $excludeBeneficiaryIds
     * @param  array<int, string>  $excludePhones
     * @return array<int, int>
     */
    protected static function resolveExcludedBeneficiaryIds(
        int $atelierId,
        array $excludeBeneficiaryIds,
        array $excludePhones
    ): array {
        $ids = [];
        foreach ($excludeBeneficiaryIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        $phones = array_values(array_filter(array_map(
            static fn ($p) => preg_replace('/\D+/', '', (string) $p) ?: '',
            $excludePhones
        )));
        if ($phones !== [] && Schema::hasTable('user_shiksho')) {
            $found = DB::table('user_shiksho')
                ->where('atelier_id', $atelierId)
                ->where(function ($q) use ($phones) {
                    foreach ($phones as $phone) {
                        $q->orWhereRaw(
                            "REPLACE(REPLACE(REPLACE(COALESCE(phone,''), ' ', ''), '-', ''), '+', '') LIKE ?",
                            ['%'.$phone]
                        );
                    }
                })
                ->pluck('id');
            foreach ($found as $id) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values($ids);
    }

    /**
     * @param  array<int, int>  $excludeBeneficiaryIds
     * @return array{total: float, invoice_ids: array<int>, rows: array<int, array{payment: DocumentPayment, take: float}>}
     */
    protected static function planPayments(
        int $atelierId,
        float $maxAmount,
        array $excludeBeneficiaryIds = []
    ): array {
        if ($maxAmount < 0.01) {
            return ['total' => 0.0, 'invoice_ids' => [], 'rows' => []];
        }

        $invoiceIdsQuery = DB::table('invoices')
            ->where('atelier_id', $atelierId)
            ->select('id');
        if ($excludeBeneficiaryIds !== []) {
            $invoiceIdsQuery->where(function ($q) use ($excludeBeneficiaryIds) {
                $q->whereNull('beneficiary_id')
                    ->orWhereNotIn('beneficiary_id', $excludeBeneficiaryIds);
            });
        }

        $payments = DocumentPayment::query()
            ->where('atelier_id', $atelierId)
            ->where('method', DocumentPaymentService::METHOD_CREDIT)
            ->where('settled', false)
            ->whereNotNull('invoice_id')
            ->whereIn('invoice_id', $invoiceIdsQuery)
            ->orderBy('invoice_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $left = $maxAmount;
        $total = 0.0;
        $rows = [];
        $invoiceIds = [];

        foreach ($payments as $payment) {
            if ($left < 0.01) {
                break;
            }
            $rowAmount = round((float) $payment->amount, 2);
            if ($rowAmount < 0.01) {
                continue;
            }
            $take = round(min($rowAmount, $left), 2);
            $rows[] = ['payment' => $payment, 'take' => $take];
            $invoiceIds[(int) $payment->invoice_id] = true;
            $total = round($total + $take, 2);
            $left = round($left - $take, 2);
        }

        return [
            'total' => $total,
            'invoice_ids' => array_map('intval', array_keys($invoiceIds)),
            'rows' => $rows,
        ];
    }
}
