<?php

namespace App\Services;

use App\Models\AccountingAccount;
use App\Models\AccountingVoucher;
use Illuminate\Support\Facades\DB;
use Morilog\Jalali\Jalalian;
use RuntimeException;

/**
 * فایل دفاتر تجاری الکترونیکی از همان آرتیکل‌های دفتر.
 * مبالغ خروجی ریال است؛ دفتر داخلی تومان می‌ماند.
 */
class AccountingElectronicLedgerService
{
    public const COLUMNS = [
        'ردیف',
        'تاریخ',
        'کد حساب کل',
        'عنوان حساب کل',
        'کد حساب معین',
        'عنوان حساب معین',
        'شرح',
        'مبلغ بدهکار',
        'مبلغ بستانکار',
    ];

    private const MAX_ROWS = 50000;

    /**
     * @return array<string, mixed>
     */
    public static function preview(int $atelierId, ?string $from = null, ?string $to = null): array
    {
        $fromG = AccountingReportService::parseDate($from);
        $toG = AccountingReportService::parseDate($to);
        if ($fromG && $toG && $fromG > $toG) {
            throw new RuntimeException('بازهٔ تاریخ نامعتبر است.');
        }

        $accounts = AccountingAccount::query()
            ->forAtelier($atelierId)
            ->get()
            ->keyBy('id');

        $query = DB::table('accounting_lines')
            ->join('accounting_vouchers', 'accounting_vouchers.id', '=', 'accounting_lines.voucher_id')
            ->where('accounting_vouchers.atelier_id', $atelierId)
            ->whereIn('accounting_vouchers.status', [
                AccountingVoucher::STATUS_POSTED,
                AccountingVoucher::STATUS_REVERSED,
            ])
            ->orderBy('accounting_vouchers.date')
            ->orderBy('accounting_vouchers.number')
            ->orderBy('accounting_lines.sort_order')
            ->orderBy('accounting_lines.id');

        if ($fromG) {
            $query->whereDate('accounting_vouchers.date', '>=', $fromG);
        }
        if ($toG) {
            $query->whereDate('accounting_vouchers.date', '<=', $toG);
        }

        $totalLines = (clone $query)->count();
        $lines = $query->limit(self::MAX_ROWS)->get([
            'accounting_lines.account_id',
            'accounting_lines.debit',
            'accounting_lines.credit',
            'accounting_lines.description as line_description',
            'accounting_vouchers.id as voucher_id',
            'accounting_vouchers.number',
            'accounting_vouchers.date',
            'accounting_vouchers.description as voucher_description',
        ]);

        $rows = [];
        $indexesByVoucher = [];
        foreach ($lines as $line) {
            $debit = round((float) $line->debit, 2);
            $credit = round((float) $line->credit, 2);
            $debitRial = self::tomanToRial($debit);
            $creditRial = self::tomanToRial($credit);
            if ($debitRial === 0 && $creditRial === 0) {
                continue;
            }
            $map = self::kolMoein($accounts, (int) $line->account_id);
            $voucherId = (int) $line->voucher_id;
            $indexesByVoucher[$voucherId][] = count($rows);
            $rows[] = [
                'row' => (int) $line->number,
                'date' => self::jalaliSlash((string) $line->date),
                'kol_code' => $map['kol_code'],
                'kol_name' => $map['kol_name'],
                'moein_code' => $map['moein_code'],
                'moein_name' => $map['moein_name'],
                'description' => self::clip(trim((string) ($line->voucher_description ?: $line->line_description))),
                'debit' => $debitRial,
                'credit' => $creditRial,
                'debit_toman' => $debit,
                'credit_toman' => $credit,
            ];
        }

        $roundingAdjusted = 0;
        $unbalancedVouchers = [];
        foreach ($indexesByVoucher as $indexes) {
            $debitToman = 0.0;
            $creditToman = 0.0;
            $debitRial = 0;
            $creditRial = 0;
            foreach ($indexes as $index) {
                $debitToman += $rows[$index]['debit_toman'];
                $creditToman += $rows[$index]['credit_toman'];
                $debitRial += $rows[$index]['debit'];
                $creditRial += $rows[$index]['credit'];
            }
            $diff = $debitRial - $creditRial;
            $tomanBalanced = abs($debitToman - $creditToman) <= 0.015;
            if ($diff === 0 && $tomanBalanced) {
                continue;
            }
            // گرد کردن جداگانهٔ هر آرتیکل می‌تواند سندِ تراز را در ریال یک یا چند واحد جابه‌جا کند.
            if ($tomanBalanced && abs($diff) <= count($indexes)) {
                self::plugRialRounding($rows, $indexes, $diff);
                $roundingAdjusted++;
                continue;
            }
            $unbalancedVouchers[] = $rows[$indexes[0]]['row'];
        }

        $debitRial = 0;
        $creditRial = 0;
        foreach ($rows as $row) {
            $debitRial += $row['debit'];
            $creditRial += $row['credit'];
        }

        $balanced = $debitRial === $creditRial && $unbalancedVouchers === [];
        $truncated = $totalLines > self::MAX_ROWS;
        $note = 'مبالغ این فایل به ریال است (تومان × ۱۰). قبل از بارگذاری، قالب روز را از سامانه دفاتر تجاری الکترونیکی بگیرید و در صورت اختلاف سرستون فقط همین خروجی را اصلاح کنید. کد حساب همان کدینگ فروشگاه است.';
        if ($roundingAdjusted > 0) {
            $note .= ' اختلاف گرد کردن تبدیل ریال روی '.$roundingAdjusted.' سند در همین فایل تراز شد.';
        }

        return [
            'from' => self::toJalali($fromG),
            'to' => self::toJalali($toG),
            'unit' => 'rial',
            'columns' => self::COLUMNS,
            'rows' => $rows,
            'totals' => [
                'debit' => $debitRial,
                'credit' => $creditRial,
                'row_count' => count($rows),
                'source_line_count' => $totalLines,
            ],
            'balanced' => $balanced,
            'truncated' => $truncated,
            'download_allowed' => $balanced && ! $truncated && $rows !== [],
            'rounding_adjusted' => $roundingAdjusted,
            'unbalanced_vouchers' => $unbalancedVouchers,
            'note' => $note,
        ];
    }

    /**
     * تومان با دو رقم اعشار؛ ریال عدد صحیح.
     */
    protected static function tomanToRial(float $toman): int
    {
        $cents = (int) round($toman * 100);

        return intdiv($cents + ($cents >= 0 ? 5 : -5), 10);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, int>  $indexes
     */
    protected static function plugRialRounding(array &$rows, array $indexes, int $diff): void
    {
        if ($diff === 0) {
            return;
        }

        $side = $diff > 0 ? 'credit' : 'debit';
        $best = null;
        $bestAmount = 0;
        foreach ($indexes as $index) {
            $amount = (int) $rows[$index][$side];
            if ($amount > $bestAmount) {
                $bestAmount = $amount;
                $best = $index;
            }
        }
        if ($best === null) {
            return;
        }

        $rows[$best][$side] = $bestAmount + abs($diff);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, AccountingAccount>  $accounts
     * @return array{kol_code: string, kol_name: string, moein_code: string, moein_name: string}
     */
    protected static function kolMoein($accounts, int $accountId): array
    {
        $kol = null;
        $moein = null;
        $current = $accounts->get($accountId);
        $guard = 0;
        while ($current && $guard < 12) {
            if ($current->level === AccountingAccount::LEVEL_MOEIN && $moein === null) {
                $moein = $current;
            }
            if ($current->level === AccountingAccount::LEVEL_KOL) {
                $kol = $current;
                break;
            }
            $current = $current->parent_id ? $accounts->get((int) $current->parent_id) : null;
            $guard++;
        }

        $leaf = $accounts->get($accountId);

        return [
            'kol_code' => $kol ? (string) $kol->code : (string) ($leaf->code ?? ''),
            'kol_name' => $kol ? (string) $kol->name : (string) ($leaf->name ?? ''),
            'moein_code' => $moein ? (string) $moein->code : '',
            'moein_name' => $moein ? (string) $moein->name : '',
        ];
    }

    protected static function jalaliSlash(string $gregorian): string
    {
        try {
            return Jalalian::fromCarbon(\Carbon\Carbon::parse($gregorian))->format('Y/m/d');
        } catch (\Throwable $e) {
            return $gregorian;
        }
    }

    protected static function toJalali(?string $gregorian): ?string
    {
        if (! $gregorian) {
            return null;
        }

        return Jalalian::fromCarbon(\Carbon\Carbon::parse($gregorian))->format('Y-m-d');
    }

    protected static function clip(string $text): string
    {
        if (mb_strlen($text) <= 255) {
            return $text;
        }

        return mb_substr($text, 0, 255);
    }
}
