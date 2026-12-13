<?php
use FreshMart\{Database}; use FreshMart\Controllers\SaleController; use PHPUnit\Framework\TestCase;
final class SaleFlowTest extends TestCase {
  protected function setUp(): void {
    try { Database::pdo(); } catch (\Throwable) { $this->markTestSkipped('Database unavailable'); }
  }
  public function testSaleReducesStockAndAwardsPoints(): void {
    $before = Database::pdo()->query('SELECT quantity FROM inventory WHERE branch_id=1 AND product_id=1')->fetchColumn();
    $r = (new SaleController)->create(['branch_id'=>1,'customer_id'=>1,'items'=>[['product_id'=>1,'quantity'=>2]]]);
    $after = Database::pdo()->query('SELECT quantity FROM inventory WHERE branch_id=1 AND product_id=1')->fetchColumn();
    $this->assertSame($before - 2, $after);
    $this->assertSame(24, $r['points_earned']);
  }
  public function testOverSellingIsRejected(): void {
    $this->expectException(\DomainException::class);
    (new SaleController)->create(['branch_id'=>1,'items'=>[['product_id'=>1,'quantity'=>99999]]]);
  }
}
