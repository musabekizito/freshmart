<?php
use FreshMart\Database;
use FreshMart\Controllers\ManagementController;
use FreshMart\Controllers\ProductController;
use PHPUnit\Framework\TestCase;

final class ProductManagementTest extends TestCase {
  private PDO $pdo;

  protected function setUp(): void {
    try { $this->pdo = Database::pdo(); } catch (\Throwable) { $this->markTestSkipped('Database unavailable'); }
  }

  public function testProductCanBeUpdatedAndArchivedWithoutDeletingItsRecord(): void {
    $sku = 'TEST-' . strtoupper(bin2hex(random_bytes(5)));
    $insert = $this->pdo->prepare('INSERT INTO products (sku,name,unit_price,cost_price) VALUES (?,?,?,?) RETURNING id');
    $insert->execute([$sku, 'Test product', 100, 60]);
    $id = (int)$insert->fetchColumn();
    $products = new ProductController();

    try {
      $products->update($id, [
        'sku' => $sku,
        'name' => 'Updated test product',
        'unit_price' => 125,
        'cost_price' => 70,
        'category_id' => null,
        'supplier_id' => null,
      ]);
      $this->assertSame('Updated test product', $products->show($id)['name']);
      $this->assertSame($id, $products->archive($id)['id']);
      $archived = $this->pdo->prepare('SELECT is_active FROM products WHERE id=?');
      $archived->execute([$id]);
      $this->assertFalse((bool)$archived->fetchColumn());
      $this->assertNotContains($id, array_column($products->index(['branch_id' => 1]), 'id'));
      $this->expectException(\OutOfBoundsException::class);
      $products->show($id);
    } finally {
      $this->pdo->prepare('DELETE FROM products WHERE id=?')->execute([$id]);
    }
  }

  public function testProductCanBeCreatedWithoutOptionalCategoryOrSupplier(): void {
    $sku = 'TEST-' . strtoupper(bin2hex(random_bytes(5)));
    $created = (new ManagementController())->createProduct([
      'sku' => $sku,
      'name' => 'Uncategorized test product',
      'unit_price' => 100,
    ]);
    $id = (int)$created['id'];

    try {
      $product = (new ProductController())->show($id);
      $this->assertNull($product['category_id']);
      $this->assertNull($product['supplier_id']);
    } finally {
      $this->pdo->prepare('DELETE FROM inventory WHERE product_id=?')->execute([$id]);
      $this->pdo->prepare('DELETE FROM products WHERE id=?')->execute([$id]);
    }
  }

  public function testProductCreationStoresCatalogDetailsAndStockForEveryBranch(): void {
    $sku = 'TEST-' . strtoupper(bin2hex(random_bytes(5)));
    $created = (new ManagementController())->createProduct([
      'category_id' => 1,
      'supplier_id' => 1,
      'sku' => $sku,
      'name' => 'Branch stock test product',
      'unit_price' => 1200,
      'cost_price' => 800,
      'branch_id' => 2,
      'quantity' => 7,
    ]);
    $id = (int)$created['id'];

    try {
      $product = $this->pdo->prepare('SELECT category_id,supplier_id,unit_price,cost_price FROM products WHERE id=?');
      $product->execute([$id]);
      $details = $product->fetch();
      $this->assertSame(1, (int)$details['category_id']);
      $this->assertSame(1, (int)$details['supplier_id']);
      $this->assertSame('1200.00', $details['unit_price']);
      $this->assertSame('800.00', $details['cost_price']);

      $inventory = $this->pdo->prepare('SELECT branch_id,quantity FROM inventory WHERE product_id=? ORDER BY branch_id');
      $inventory->execute([$id]);
      $stock = array_map(
        static fn(array $row): array => [(int)$row['branch_id'], (int)$row['quantity']],
        $inventory->fetchAll()
      );
      $this->assertSame([[1, 0], [2, 7], [3, 0]], $stock);
      $movement = $this->pdo->prepare('SELECT change_qty,reason FROM stock_movements WHERE product_id=?');
      $movement->execute([$id]);
      $openingMovement = $movement->fetch();
      $this->assertSame(7, (int)$openingMovement['change_qty']);
      $this->assertSame('adjustment', $openingMovement['reason']);
    } finally {
      $this->pdo->prepare('DELETE FROM stock_movements WHERE product_id=?')->execute([$id]);
      $this->pdo->prepare('DELETE FROM inventory WHERE product_id=?')->execute([$id]);
      $this->pdo->prepare('DELETE FROM products WHERE id=?')->execute([$id]);
    }
  }

  public function testDuplicateSkuReturnsSpecificErrorAndRollsBack(): void {
    $sku = 'TEST-' . strtoupper(bin2hex(random_bytes(5)));
    $management = new ManagementController();
    $created = $management->createProduct(['sku' => $sku, 'name' => 'First product', 'unit_price' => 100]);
    $id = (int)$created['id'];

    try {
      try {
        $management->createProduct(['sku' => $sku, 'name' => 'Duplicate product', 'unit_price' => 100]);
        $this->fail('Expected duplicate SKU to be rejected');
      } catch (\DomainException $e) {
        $this->assertSame('That SKU is already in use', $e->getMessage());
      }
      $count = $this->pdo->prepare('SELECT COUNT(*) FROM products WHERE sku=?');
      $count->execute([$sku]);
      $this->assertSame(1, (int)$count->fetchColumn());
    } finally {
      $this->pdo->prepare('DELETE FROM inventory WHERE product_id=?')->execute([$id]);
      $this->pdo->prepare('DELETE FROM products WHERE id=?')->execute([$id]);
    }
  }
}
