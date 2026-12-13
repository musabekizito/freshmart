<?php
use FreshMart\Database;
use FreshMart\Controllers\ManagementController;
use FreshMart\Controllers\PurchaseOrderController;
use PHPUnit\Framework\TestCase;

final class PurchaseOrderManagementTest extends TestCase {
  private PDO $pdo;

  protected function setUp(): void {
    try { $this->pdo = Database::pdo(); } catch (\Throwable) { $this->markTestSkipped('Database unavailable'); }
  }

  public function testPurchaseOrderListIsAscendingById(): void {
    $insert = $this->pdo->prepare("INSERT INTO purchase_orders (branch_id,supplier_id,status) VALUES (1,1,'pending') RETURNING id");
    $insert->execute();
    $firstId = (int)$insert->fetchColumn();
    $insert->execute();
    $secondId = (int)$insert->fetchColumn();

    try {
      $rows = (new ManagementController())->purchaseOrders();
      $ids = array_map('intval', array_column($rows, 'id'));
      $sortedIds = $ids;
      sort($sortedIds, SORT_NUMERIC);
      $this->assertSame($sortedIds, $ids);
      $listedTestIds = array_values(array_filter($ids, static fn(int $id): bool => in_array($id, [$firstId, $secondId], true)));
      $this->assertSame([$firstId, $secondId], $listedTestIds);
    } finally {
      $this->pdo->prepare('DELETE FROM purchase_orders WHERE id IN (?,?)')->execute([$firstId, $secondId]);
    }
  }

  public function testUnreceivedOrderCanBeUpdatedAndDeleted(): void {
    $controller = new PurchaseOrderController();
    $created = $controller->create([
      'branch_id' => 1,
      'supplier_id' => 1,
      'items' => [['product_id' => 1, 'quantity' => 2, 'unit_cost' => 800]],
    ]);
    $id = $created['purchase_order_id'];

    try {
      $controller->update($id, [
        'branch_id' => 2,
        'supplier_id' => 1,
        'status' => 'cancelled',
        'items' => [['product_id' => 2, 'quantity' => 5, 'unit_cost' => 750]],
      ]);
      $order = $controller->show($id);
      $this->assertSame(2, (int)$order['branch_id']);
      $this->assertSame('cancelled', $order['status']);
      $this->assertSame(2, (int)$order['items'][0]['product_id']);
      $this->assertSame(5, (int)$order['items'][0]['quantity']);
      $this->assertSame($id, $controller->delete($id)['id']);
      $this->expectException(\OutOfBoundsException::class);
      $controller->show($id);
    } finally {
      $this->pdo->prepare('DELETE FROM purchase_orders WHERE id=?')->execute([$id]);
    }
  }

  public function testReceivedOrderCannotBeUpdatedOrDeleted(): void {
    $insert = $this->pdo->prepare("INSERT INTO purchase_orders (branch_id,supplier_id,status) VALUES (1,1,'received') RETURNING id");
    $insert->execute();
    $id = (int)$insert->fetchColumn();
    $controller = new PurchaseOrderController();

    try {
      try {
        $controller->update($id, [
          'branch_id' => 1,
          'supplier_id' => 1,
          'items' => [['product_id' => 1, 'quantity' => 1, 'unit_cost' => 800]],
        ]);
        $this->fail('Expected received orders to be protected from updates');
      } catch (\DomainException $e) {
        $this->assertStringContainsString('pending or ordered', $e->getMessage());
      }
      try {
        $controller->delete($id);
        $this->fail('Expected received orders to be protected from deletion');
      } catch (\DomainException $e) {
        $this->assertStringContainsString('cannot be deleted', $e->getMessage());
      }
    } finally {
      $this->pdo->prepare('DELETE FROM purchase_orders WHERE id=?')->execute([$id]);
    }
  }
}
