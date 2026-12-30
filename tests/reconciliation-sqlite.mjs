// Node 22.17+. All schemas are in RAM. No Laravel config or network connection.
import { DatabaseSync } from 'node:sqlite';
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import test from 'node:test';

const sql = name => readFileSync(new URL('../database/sql/' + name + '.sql', import.meta.url), 'utf8');
const db = new DatabaseSync(':memory:');
db.exec(`
CREATE TABLE accounting_accounts(id INTEGER PRIMARY KEY, atelier_id INTEGER, code TEXT);
CREATE TABLE accounting_vouchers(id INTEGER PRIMARY KEY, atelier_id INTEGER, date TEXT,
    source_type TEXT, source_id INTEGER, status TEXT, reverses_voucher_id INTEGER);
CREATE TABLE accounting_lines(id INTEGER PRIMARY KEY, voucher_id INTEGER REFERENCES accounting_vouchers,
    account_id INTEGER REFERENCES accounting_accounts, debit INTEGER, credit INTEGER);
CREATE TABLE purchase_item_returns(id INTEGER PRIMARY KEY, atelier_id INTEGER, purchase_id INTEGER,
    created_at TEXT, return_sale_total INTEGER, credit_used_refund INTEGER, cash_refunded INTEGER,
    card_refunded INTEGER, card_refund_destination TEXT);
CREATE TABLE daily_shop_reconciliations(id INTEGER PRIMARY KEY);
INSERT INTO daily_shop_reconciliations VALUES(506);
INSERT INTO purchase_item_returns VALUES(624,36,13143,'2026-12-27',1000000,0,50000,100000,'pos_terminal');
INSERT INTO accounting_accounts VALUES (1,36,'11101'),(2,36,'11102'),(3,36,'11111'),
    (4,36,'412'),(5,36,'11103'),(6,36,'311'),(7,37,'11101'),(8,37,'311');
`);
const line = db.prepare('INSERT INTO accounting_lines(voucher_id,account_id,debit,credit) VALUES(?,?,?,?)');
function post(id,day,type,source,entries,status='posted',reverses=null,shop=36) {
  db.prepare('INSERT INTO accounting_vouchers VALUES(?,?,?,?,?,?,?)')
    .run(id,shop,'2026-12-'+day,type,source,status,reverses);
  for (const [acct,value] of entries) line.run(id,acct,Math.max(0,value),Math.max(0,-value));
}
// Synthetic counterpart and opening balances. Keep the two dates of the correction distinct.
post(1,24,'opening',1,[[1,600000],[2,2500000],[3,950000],[6,-4050000]]);
post(2,27,'cheque_clear',122,[[1,1700000],[6,-1700000]]);
post(3,27,'cheque_clear',121,[[1,950000],[6,-950000]]);
post(4,27,'purchase_return',624,[[4,1000000],[1,-50000],[2,-100000],[5,-850000]]);
post(5,27,'purchase_return',625,[[4,1000000],[1,-50000],[6,-950000]]);
post(6,27,'pos',1,[[2,100000],[6,-100000]]);
post(17552,27,'balance_adjust',49,[[1,-3150000],[6,3150000]]);
post(17632,27,'recon_deposit',821,[[2,-2500000],[1,-100000],[3,2600000]],'reversed');
post(17633,28,'recon_deposit',821,[[2,2500000],[1,100000],[3,-2600000]],'posted',17632);
post(17636,27,'recon_deposit',821,[[2,-2500000],[1,-100000],[3,2600000]]);
post(17637,28,'test',1,[[7,400000],[8,-400000]],'posted',null,37);
post(17638,28,'test',2,[[1,800000],[6,-800000]],'draft');

const [moves,unbalanced,returns] = sql('audit_shop_36_reconciliation')
  .replaceAll('shikdbqxy_db.','').split(';').filter(s=>s.trim()).map(s=>db.prepare(s));
function balances(day) {
  const sums = {};
  for (const r of moves.all()) if (r.date <= '2026-12-'+day)
    sums[r.code] = (sums[r.code] ?? 0) + r.movement;
  return sums;
}
test('legacy rows survive additive columns',()=>{
  db.exec(sql('add_daily_collection_breakdown'));
  db.exec(sql('add_cheque_bank_refunds'));
  assert.equal(db.prepare('SELECT collection_breakdown FROM daily_shop_reconciliations WHERE id=506').get().collection_breakdown,null);
  assert.equal(db.prepare('SELECT cheque_bank_refunded FROM purchase_item_returns WHERE id=624').get().cheque_bank_refunded,0);
});
test('reversal on following date, no draft or other store leakage',()=>{
  assert.equal(balances(24)['11101'],600000);
  assert.equal(balances(27)['11101'],-200000);
  assert.deepEqual(balances(28),{'11101':-100000,'11102':0,'11111':3550000});
  assert.equal(moves.all().some(r=>r.id===17637 || r.id===17638),false);
});
test('recorded payment balances the full return without deducting from a bank',()=>{
  assert.equal(returns.get().return_debit,1000000);
  assert.deepEqual(unbalanced.all(),[]);
  assert.equal(moves.all().some(r=>r.id===4 && r.code==='11111'),false);
});
test('detect and rollback an intentionally incomplete voucher',()=>{
  db.exec('BEGIN');
  try {
    post(19000,28,'test',3,[[1,-100000]]);
    assert.deepEqual(unbalanced.all().map(r=>r.id),[19000]);
  } finally { db.exec('ROLLBACK'); }
  assert.equal(unbalanced.all().length,0);
  assert.equal(balances(28)['11101'],-100000);
});
test('recording revisions preserves both counts without posting money',()=>{
  // SQLite equivalent of the MySQL auto-increment and index syntax.
  db.exec(sql('add_daily_shop_balance_checks')
    .replace('BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY','INTEGER PRIMARY KEY')
    .replace(/,\s*INDEX balance_checks_day[\s\S]+$/,');'));
  const before=balances(28);
  const save=db.prepare("INSERT INTO daily_shop_balance_checks(atelier_id,date,user_id,actor,balances,difference_count,notes,created_at) VALUES(36,'2026-12-28',1,'test',?,?,?,CURRENT_TIMESTAMP)");
  save.run(JSON.stringify(before),2,'first count');
  save.run(JSON.stringify(before),1,'recount');
  assert.deepEqual(db.prepare('SELECT difference_count FROM daily_shop_balance_checks ORDER BY id DESC').all().map(r=>r.difference_count),[1,2]);
  assert.deepEqual(balances(28),before);
});
