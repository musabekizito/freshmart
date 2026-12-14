<?php
use FreshMart\Database;
use FreshMart\Controllers\{ProductController, ManagementController};
use PHPUnit\Framework\TestCase;

final class ProductManagementTest extends TestCase {
  private int $id;
  private ProductController $products;

  protected function setUp(): void {
    try { Database::pdo(); }
    catch (\Throwable $e) { $this->markTestSkipped('Database unavailable: ' . $e->getMessage()); }
    $this->products = new ProductController;
    $this->id = (new ManagementController)->createProduct(
      ['sku' => 'T-' . uniqid(), 'name' => 'Temp product', 'unit_price' => 100, 'cost_price' => 50]
    )['id'];
  }

  protected function tearDown(): void {
    if (isset($this->id)) {
      Database::pdo()->prepare('DELETE FROM inventory WHERE product_id=?')->execute([$this->id]);
      Database::pdo()->prepare('DELETE FROM products WHERE id=?')->execute([$this->id]);
    }
  }

  public function testUpdateChangesFields(): void {
    $sku = 'T-' . uniqid();
    $this->products->update($this->id, ['sku' => $sku, 'name' => 'Renamed', 'unit_price' => '1500.5', 'cost_price' => 900]);
    $p = $this->products->show($this->id);
    $this->assertSame('Renamed', $p['name']);
    $this->assertSame($sku, $p['sku']);
    $this->assertEquals(1500.50, $p['unit_price']);
  }

  public function testDuplicateSkuIsRejected(): void {
    $this->expectException(\DomainException::class);
    $this->products->update($this->id, ['sku' => 'TOM-001', 'name' => 'X', 'unit_price' => 1, 'cost_price' => 1]);
  }

  public function testNegativePriceIsRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->products->update($this->id, ['sku' => 'T-x', 'name' => 'X', 'unit_price' => -5, 'cost_price' => 1]);
  }

  public function testTooLongSkuIsRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->products->update($this->id, ['sku' => str_repeat('A', 41), 'name' => 'X', 'unit_price' => 1, 'cost_price' => 1]);
  }

  public function testArchiveHidesProduct(): void {
    $this->products->archive($this->id);
    $ids = array_column($this->products->index(['branch_id' => 1]), 'id');
    $this->assertNotContains($this->id, $ids);
    $this->expectException(\OutOfBoundsException::class);
    $this->products->show($this->id);
  }

  public function testUnknownProductReturnsNotFound(): void {
    $this->expectException(\OutOfBoundsException::class);
    $this->products->archive(999999);
  }
}