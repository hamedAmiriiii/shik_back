<?php
// Run standalone: php tests/financial-events.php. No database or application boot.
namespace Illuminate\Support\Facades {
    class Schema {
        public static function hasTable($table) { return true; }
    }
}
namespace App\Models {
    class Events {
        private $rows;
        public function __construct($rows) { $this->rows = $rows; }
        public function where($key, $value) {
            $this->rows = array_filter($this->rows, fn ($row) => $row->$key === $value);
            return $this;
        }
        public function forAtelier($id) { return $this->where('atelier_id', $id); }
        public function whereBetween($key, $dates) {
            $this->rows = array_filter($this->rows, fn ($row) => $row->$key >= $dates[0] && $row->$key <= $dates[1]);
            return $this;
        }
        public function get() { return $this->rows; }
        public function sum($key) { return array_sum(array_column($this->rows, $key)); }
    }
    class Cheque {
        const TYPE_RECEIVED = 'received';
        const STATUS_CLEARED = 'cleared';
        public static function query() {
            $row = ['atelier_id' => 36, 'amount' => 1700000, 'type' => 'received',
                'status' => 'cleared', 'cleared_at' => '2026-12-27'];
            return new Events([(object) $row, (object) (['amount' => 950000] + $row),
                (object) (['type' => 'issued'] + $row), (object) (['status' => 'transferred'] + $row),
                (object) (['atelier_id' => 37] + $row)]);
        }
    }
    class Purchase {
        public $credit_used = 0;
        public $remaining = 2000000;
        public function loadMissing($relations) {}
        public function isInstallment() { return false; }
        public function isDebt() { return false; }
        public function isCheque() { return true; }
        public function saleChequeRows() { return []; }
        public function isChequeSettled() { return true; }
        public function payableAmount() { return $this->remaining; }
        public function chequeAmount() { return 1700000; }
    }
    class PurchaseItemReturn {
        public $id = 624;
        public $purchase_id = 13143;
        public $produced_good_id = null;
        public $raw_material_id = null;
        public function getRawOriginal($key) { return $this->$key; }
        public $atelier_id = 36;
        public $created_at = '2026-12-27';
        public $return_sale_total = 1000000;
        public $return_purchase_total = 300000;
        public $cash_refunded = 50000;
        public static function query() {
            $other = new self();
            $other->atelier_id = 37;
            return new Events([new self(), $other]);
        }
        public $card_refunded = 100000;
        public $card_refund_destination = 'pos_terminal';
    }
    class DailyShopReconciliationAccountDeposit {
        public $id = 821;
        public $amount = 2500000;
        public $shop_account_id = 77;
    }
    class AccountingVoucher {
        const SOURCE_RECON_DEPOSIT = 'recon_deposit';
        const SOURCE_PURCHASE = 'purchase';
        const SOURCE_PURCHASE_RETURN = 'purchase_return';
        public $lines = [];
        public function loadMissing($relations) {}
    }
}
namespace App\Tools {
    class PriceTools {
        public static function roundToman($amount) { return round($amount); }
    }
}
namespace App\Services {
    use App\Models\AccountingVoucher;
    use App\Models\Purchase;
    use App\Models\PurchaseItemReturn;
    use App\Models\DailyShopReconciliationAccountDeposit;

    class PurchaseSaleSnapshot {
        public static function forPurchase($purchase) {
            return ['remaining_cash' => $purchase->remaining * .05, 'remaining_card' => $purchase->remaining * .1];
        }
    }
    class ChartOfAccountsSeeder {
        const CODE_TILL = '11101';
        const CODE_REFUND_CLEARING = '11103';
    }
    class AccountingLedger {
        public static function accountId($shop, $code) { return (int) $code; }
        public static function ready() { return true; }
        public static function mapped($shop, $key) {
            if ($key === 'purchase_return.ar') return 11201;
            if (strpos($key, 'purchase') === 0) return 412;
            if ($key !== 'recon_deposit.pos') throw new \Exception('Unexpected cash withdrawal');
            return 11102;
        }
        public static function eventDate($date) { return $date; }
        public static function push(&$lines, $id, $debit, $credit, $description = '') {
            if ($debit || $credit) $lines[] = ['account_id' => $id, 'debit' => $debit, 'credit' => $credit];
        }
        public static function accountMovement($shop, $account) { return 2500000; }
        public static function shopCashAccountId($shop, $account) { return 11111; }
    }
    class AccountingVoucherService {
        public static function findPosted(...$args) { return $args[1] === 'purchase' ? new AccountingVoucher() : null; }
        public static function post($shop, $date, $description, $source, $id, $lines) {
            $voucher = new AccountingVoucher();
            $voucher->lines = $lines;
            return $voucher;
        }
    }
    require __DIR__.'/../app/Services/DailyBalanceCheck.php';
    require __DIR__.'/../app/Services/PurchaseItemReturnService.php';
    require __DIR__.'/../app/Services/ShopSalesReportService.php';
    require __DIR__.'/../app/Services/AccountingTreasuryPoster.php';
    require __DIR__.'/../app/Services/AccountingReturnPoster.php';

    function check($ok, $name) {
        if (! $ok) throw new \Exception($name);
        echo "PASS $name\n";
    }

    $purchase = new Purchase();
    $first = PurchaseItemReturnService::allocateReturnSettlement($purchase, .5, ['card_refund_destination' => 'pos_terminal']);
    $purchase->remaining = 1000000;
    $last = PurchaseItemReturnService::allocateReturnSettlement($purchase, 1);
    check($first['cheque_credit'] == 850000 && $last['cheque_credit'] == 850000, 'two partial returns of a cleared cheque');
    check($first['pos'] == 100000 && $last['card_credit'] == 100000 && $first['cash'] + $last['cash'] == 100000, 'mixed destinations');
    $options = ['cheque_refund_paid' => true];
    $bank = PurchaseItemReturnService::allocateReturnSettlement(new Purchase(), .5, $options);
    check($bank['cheque_credit'] == 0 && $bank['cheque_bank_refunded'] == 850000
        && $bank['card_credit'] == 100000, 'recorded payment without reference and separate card credit');
    $full = PurchaseItemReturnService::allocateReturnSettlement(new Purchase(), 1, $options + ['card_refund_destination' => 'pos_terminal']);
    check($full['cheque_bank_refunded'] == 1700000 && $full['pos'] == 200000, 'full cheque refund with POS');
    $posted = AccountingReturnPoster::post(new PurchaseItemReturn(), $bank);
    $lines = array_column($posted->lines, 'credit', 'account_id');
    check($lines[11103] == 850000 && $lines[11201] == 100000
        && array_sum(array_column($posted->lines, 'debit')) == array_sum(array_column($posted->lines, 'credit')),
        'balanced voucher, paid share excluded from customer credit');
    check(!isset($lines[11111]) && !isset($lines[11101]), 'no bank or till selected for recorded payment');
    $old = ShopSalesReportService::returnsImpactInRange(36, '2026-12-24', '2026-12-24');
    $now = ShopSalesReportService::returnsImpactInRange(36, '2026-12-27', '2026-12-27');
    check($old['pos_refunded'] == 0 && $now['pos_refunded'] == 100000 && $now['cash_refunded'] == 50000, 'refund date and tenant isolation');
    check(ShopSalesReportService::chequesCollectedInRange(36, '2026-12-27', '2026-12-27') == 2650000, 'received cheques only, once each');
    $row = new PurchaseItemReturn();
    check(ShopSalesReportService::posRefund($row) == 100000, 'POS refund');
    foreach (['customer_credit', 'shop_account', null] as $destination) {
        $row->card_refund_destination = $destination;
        check(ShopSalesReportService::posRefund($row) == 0, 'non-POS refund '.($destination ?? 'legacy'));
    }
    $deposit = new DailyShopReconciliationAccountDeposit();
    $voucher = AccountingTreasuryPoster::syncReconDeposit($deposit, 36, '2026-12-27');
    check(count($voucher->lines) === 2 && $voucher->lines[0]['debit'] == 2500000
        && $voucher->lines[1]['credit'] == 2500000 && $voucher->lines[1]['account_id'] === 11102, 'balanced POS settlement');
    $deposit->amount = 2600000;
    try {
        AccountingTreasuryPoster::syncReconDeposit($deposit, 36, '2026-12-27');
        throw new \Exception('Overdraft accepted');
    } catch (\InvalidArgumentException $e) {
        check(true, 'reject 100000 overdraft');
    }
}

namespace App\Services {
    $books = [['code' => '11101', 'book' => -100000.0], ['code' => '11111', 'book' => 3550000.0]];
    $counts = [['code' => '11111', 'book' => 3550000, 'actual' => 3450000],
        ['code' => '11101', 'book' => -100000, 'actual' => 0]];
    $compared = DailyBalanceCheck::compare($books, $counts);
    check(array_column($compared, 'difference') === [100000.0, -100000.0], 'offsetting discrepancies stay separate');
    check(!isset($books[0]['actual']), 'comparison does not rewrite ledger');
    foreach ([
        'missing account' => [$counts[0]],
        'duplicate account' => [$counts[0], $counts[0]],
        'negative cash count' => [$counts[0], ['actual' => -1] + $counts[1]],
        'stale ledger' => [['book' => 3500000] + $counts[0], $counts[1]],
        'unknown account' => [['code' => '99999'] + $counts[0], $counts[1]],
    ] as $case => $invalid) {
        try {
            DailyBalanceCheck::compare($books, $invalid);
            throw new \Exception('Invalid count accepted: '.$case);
        } catch (\InvalidArgumentException $e) {
            check(true, 'reject '.$case);
        }
    }
}
