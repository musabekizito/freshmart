<?php
use FreshMart\Database;
use FreshMart\Controllers\CustomerController;
use PHPUnit\Framework\TestCase;

final class CustomerManagementTest extends TestCase {
  private PDO $pdo;

  protected function setUp(): void {
    try { $this->pdo = Database::pdo(); } catch (\Throwable) { $this->markTestSkipped('Database unavailable'); }
  }

  public function testCustomerCanBeUpdatedAndDeletedWithoutHistory(): void {
    $controller = new CustomerController();
    $phone = '078' . random_int(10000000, 99999999);
    $id = $controller->create(['full_name' => 'Test customer', 'phone' => $phone])['id'];

    try {
      $controller->update($id, ['full_name' => 'Updated customer', 'phone' => $phone, 'email' => 'updated@example.com']);
      $this->assertSame('Updated customer', $controller->show($id)['full_name']);
      $this->assertSame('updated@example.com', $controller->show($id)['email']);
      $this->assertSame($id, $controller->delete($id)['id']);
      $this->expectException(\OutOfBoundsException::class);
      $controller->show($id);
    } finally {
      $this->pdo->prepare('DELETE FROM customers WHERE id=?')->execute([$id]);
    }
  }

  public function testCustomerWithSalesHistoryCannotBeDeleted(): void {
    $controller = new CustomerController();
    $phone = '078' . random_int(10000000, 99999999);
    $id = $controller->create(['full_name' => 'History customer', 'phone' => $phone])['id'];
    $sale = $this->pdo->prepare('INSERT INTO sales (branch_id,customer_id) VALUES (1,?) RETURNING id');
    $sale->execute([$id]);
    $saleId = (int)$sale->fetchColumn();

    try {
      try {
        $controller->delete($id);
        $this->fail('Expected customers with sales history to be protected');
      } catch (\DomainException $e) {
        $this->assertStringContainsString('history cannot be deleted', $e->getMessage());
      }
    } finally {
      $this->pdo->prepare('DELETE FROM sales WHERE id=?')->execute([$saleId]);
      $this->pdo->prepare('DELETE FROM customers WHERE id=?')->execute([$id]);
    }
  }
}
