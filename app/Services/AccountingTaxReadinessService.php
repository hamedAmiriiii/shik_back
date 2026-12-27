<?php

namespace App\Services;

use App\Models\AccountingVoucher;
use App\Models\FormalInvoiceSellerProfile;
use App\Models\MoadianDocument;
use App\Models\MoadianShopSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;

/**
 * چک‌لیست آمادگی مدارک مالیاتی. فقط وضعیت را می‌خواند.
 */
class AccountingTaxReadinessService
{
    /**
     * @return array<string, mixed>
     */
    public static function report(int $atelierId): array
    {
        $items = [];
        $seller = self::seller($atelierId);
        $legalName = trim((string) ($seller->legal_name ?? ''));
        $economic = trim((string) ($seller->economic_code ?? ''));
        $national = trim((string) ($seller->national_id ?? ''));
        $postal = trim((string) ($seller->postal_code ?? ''));
        $address = trim((string) ($seller->address ?? ''));

        $items[] = self::item(
            'seller_identity',
            'هویت فروشنده',
            $legalName !== '' && ($economic !== '' || $national !== '') && $postal !== '' && $address !== '',
            'required',
            $legalName === '' || ($economic === '' && $national === '') || $postal === '' || $address === ''
                ? 'نام قانونی، کد اقتصادی یا شناسه ملی، کد پستی و نشانی فروشنده را در تنظیمات مؤدیان کامل کنید.'
                : 'مشخصات فروشنده برای فاکتور رسمی و مؤدیان ثبت شده است.',
            '/admin/accounting/moadian?tab=settings'
        );

        $openingPosted = false;
        $cashMatches = false;
        if (AccountingVoucher::tablesReady()) {
            $openingStatus = AccountingOpeningService::status($atelierId);
            $openingPosted = (bool) $openingStatus['posted'];
            $cashMatches = (bool) $openingStatus['cash_matches'];
        }
        $openingOk = $openingPosted || $cashMatches;
        $openingDetail = $openingPosted
            ? 'افتتاحیه ثبت شده است.'
            : ($cashMatches
                ? 'مانده نقد دفتر با حساب‌های فروشگاه یکی است؛ سند افتتاحیه لازم نیست.'
                : 'مانده نقد دفتر با حساب‌های فروشگاه یکی نیست. از صفحهٔ حسابداری افتتاحیه را ثبت کنید.');
        $items[] = self::item(
            'opening',
            'مانده نقد و افتتاحیه',
            $openingOk,
            'required',
            $openingDetail,
            '/admin/accounting'
        );

        $yearStart = Jalalian::now()->format('Y').'-01-01';
        $balanced = false;
        $trialDetail = 'تراز آزمایشی خوانده نشد.';
        try {
            $trial = AccountingReportService::trialBalance($atelierId, $yearStart, null);
            $balanced = (bool) ($trial['balanced'] ?? false);
            $trialDetail = $balanced
                ? 'تراز آزمایشی از اول سال شمسی تا امروز برقرار است.'
                : 'تراز آزمایشی برقرار نیست. عدد گزارش را عوض نکنید؛ سند نامتوازن را پیدا کنید.';
        } catch (\Throwable $e) {
            $trialDetail = $e->getMessage();
        }
        $items[] = self::item(
            'trial_balance',
            'تراز دفتر از اول سال',
            $balanced,
            'required',
            $trialDetail,
            '/admin/accounting/trial-balance'
        );

        $saleVat = SaleVatService::enabledForAtelier($atelierId);
        $purchaseVat = PurchaseVatService::enabledForAtelier($atelierId);
        $items[] = self::item(
            'vat_settings',
            'تنظیم ارزش افزوده',
            $saleVat || $purchaseVat,
            'info',
            ($saleVat || $purchaseVat)
                ? 'ارزش افزوده فروش یا خرید برای این فروشگاه روشن است.'
                : 'ارزش افزوده خاموش است. اگر فروشگاه مشمول است، از تنظیمات حسابداری روشنش کنید.',
            '/admin/accounting/settings'
        );

        $moadianEnabled = false;
        $moadianReady = false;
        $moadianDetail = 'جدول سامانه مؤدیان ساخته نشده است.';
        $missingSstid = 0;
        $failedDocs = 0;
        if (MoadianShopSetting::tableReady()) {
            $settings = MoadianShopSetting::forAtelier($atelierId);
            $moadianEnabled = (bool) $settings->enabled;
            if (! $moadianEnabled) {
                $moadianDetail = 'سامانه مؤدیان خاموش است. اگر فروشگاه مشمول صدور صورتحساب الکترونیکی است، آن را روشن کنید.';
            } else {
                $problems = $settings->readinessProblems();
                if (trim((string) $settings->paused_reason) !== '') {
                    $problems[] = 'ارسال متوقف شده: '.$settings->paused_reason;
                }
                if (! $settings->last_verified_at) {
                    $problems[] = 'آزمایش اتصال هنوز موفق نبوده است.';
                }
                $moadianReady = $problems === [];
                $moadianDetail = $moadianReady
                    ? 'مؤدیان روشن است و تنظیمات ارسال کامل به نظر می‌رسد.'
                    : implode(' ', $problems);
            }

            if (Schema::hasColumn('products', 'moadian_sstid') && trim((string) $settings->default_sstid) === '') {
                $missingQuery = DB::table('products')
                    ->where('atelier_id', $atelierId)
                    ->where(function ($q) {
                        $q->whereNull('moadian_sstid')->orWhere('moadian_sstid', '');
                    });
                if (Schema::hasColumn('products', 'deleted_at')) {
                    $missingQuery->whereNull('deleted_at');
                }
                $missingSstid = (int) $missingQuery->count();
            }
            $failedDocs = (int) MoadianDocument::query()
                ->where('atelier_id', $atelierId)
                ->where('status', MoadianDocument::STATUS_FAILED)
                ->count();
        }

        $items[] = self::item(
            'moadian',
            'سامانه مؤدیان',
            ! $moadianEnabled || $moadianReady,
            $moadianEnabled ? 'required' : 'info',
            $moadianDetail,
            '/admin/accounting/moadian'
        );
        $items[] = self::item(
            'sstid',
            'شناسه کالا/خدمت',
            $missingSstid === 0,
            $moadianEnabled ? 'required' : 'warning',
            $missingSstid === 0
                ? 'کالای بدون شناسه و بدون پیش‌فرض نمانده است.'
                : $missingSstid.' کالا شناسه کالا/خدمت ندارد و شناسه پیش‌فرض هم تعیین نشده است.',
            '/admin/accounting/moadian?tab=stuff'
        );
        $items[] = self::item(
            'moadian_failed',
            'صورتحساب ناموفق مؤدیان',
            $failedDocs === 0,
            $failedDocs > 0 ? 'required' : 'info',
            $failedDocs === 0
                ? 'صورتحساب ناموفقی در صف نیست.'
                : $failedDocs.' صورتحساب ناموفق مانده است.',
            '/admin/accounting/moadian'
        );

        $requiredOpen = 0;
        foreach ($items as $item) {
            if ($item['severity'] === 'required' && ! $item['ok']) {
                $requiredOpen++;
            }
        }

        return [
            'ready' => $requiredOpen === 0,
            'required_open' => $requiredOpen,
            'year_start' => $yearStart,
            'items' => $items,
            'note' => 'این فهرست آمادگی مدارک را نشان می‌دهد و تکلیف قانونی فروشگاه را تعیین نمی‌کند. مشمول بودن را با حسابدار پرونده چک کنید.',
        ];
    }

    /**
     * @return array{key: string, title: string, ok: bool, severity: string, detail: string, href: string}
     */
    protected static function item(string $key, string $title, bool $ok, string $severity, string $detail, string $href): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'ok' => $ok,
            'severity' => $severity,
            'detail' => $detail,
            'href' => $href,
        ];
    }

    protected static function seller(int $atelierId): ?FormalInvoiceSellerProfile
    {
        if (! Schema::hasTable('formal_invoice_seller_profiles')) {
            return null;
        }

        return FormalInvoiceSellerProfile::query()->where('atelier_id', $atelierId)->first();
    }
}
