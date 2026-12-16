<?php
use FreshMart\Database;
use FreshMart\SystemLog;
use FreshMart\Controllers\ManagementController;
use PHPUnit\Framework\TestCase;

final class SupplierManagementTest extends TestCase {
  private PDO $pdo;
  private ManagementController $management;

  protected function setUp(): void {
    try { $this->pdo = Database::pdo(); }
    catch (\Throwable) { $this->markTestSkipped('Database unavailable'); }
    $this->management = new ManagementController();
  }

  public function testSupplierCanBeCreatedUpdatedAndDeletedAndChangesAreLogged(): void {
    $suffix = bin2hex(random_bytes(6));
    $supplierId = null;

    try {
      $created = $this->management->createSupplier([
        'name' => "Test supplier {$suffix}",
        'contact_person' => 'Test contact',
        'phone' => '0780000000',
        'email' => 'supplier@example.test',
        'address' => 'Test address',
      ], null);
      $supplierId = $created['id'];
      $this->assertSame('Test contact', $created['contact_person']);

      $updated = $this->management->updateSupplier($supplierId, [
        'name' => "Updated supplier {$suffix}",
        'contact_person' => '',
        'phone' => '',
        'email' => '',
        'address' => '',
      ], null);
      $this->assertSame("Updated supplier {$suffix}", $updated['name']);
      $this->assertNull($updated['contact_person']);

      $logs = SystemLog::recent();
      $supplierLogs = array_values(array_filter(
        $logs,
        static fn(array $log): bool => str_contains($log['message'], "(ID {$supplierId})")
      ));
      $this->assertSame(['supplier.updated', 'supplier.created'], array_column($supplierLogs, 'event'));

      $deleted = $this->management->deleteSupplier($supplierId, null);
      $supplierId = null;
      $this->assertTrue($deleted['deleted']);
    } finally {
      if ($supplierId !== null) {
        $this->management->deleteSupplier($supplierId, null);
      }
    }
  }

  public function testSupplierAssignedToProductCannotBeDeleted(): void {
    $supplier = $this->management->createSupplier([
      'name' => 'Referenced supplier ' . bin2hex(random_bytes(6)),
    ], null);
    $supplierId = $supplier['id'];
    $productId = null;

    try {
      $product = $this->pdo->prepare(
        'INSERT INTO products (supplier_id, sku, name, unit_price, cost_price)
         VALUES (?, ?, ?, 1, 1) RETURNING id'
      );
      $product->execute([$supplierId, 'SUP-' . bin2hex(random_bytes(6)), 'Supplier test product']);
      $productId = (int)$product->fetchColumn();

      $this->expectException(\DomainException::class);
      $this->management->deleteSupplier($supplierId, null);
    } finally {
      if ($productId !== null) {
        $this->pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
      }
      $this->management->deleteSupplier($supplierId, null);
    }
  }
}
