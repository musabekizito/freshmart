<?php
namespace FreshMart\Controllers;
use FreshMart\Database;
final class PurchaseOrderController {
  public function show(int $id, ?int $branchId = null): array {
    $pdo = Database::pdo();
    $sql = 'SELECT id,branch_id,supplier_id,status FROM purchase_orders WHERE id=?';
    $params = [$id];
    if ($branchId !== null) { $sql .= ' AND branch_id=?'; $params[] = $branchId; }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $order = $st->fetch();
    if (!$order) { throw new \OutOfBoundsException('Purchase order not found'); }
    $items = $pdo->prepare('SELECT poi.product_id,p.name,poi.quantity,poi.unit_cost FROM purchase_order_items poi
      JOIN products p ON p.id=poi.product_id WHERE poi.purchase_order_id=? ORDER BY poi.id');
    $items->execute([$id]);
    $order['items'] = $items->fetchAll();
    return $order;
  }
  public function create(array $d): array {
    [$branchId, $supplierId, $items] = $this->validatedOrder($d);
    $pdo = Database::pdo(); $pdo->beginTransaction();
    try {
      $st = $pdo->prepare("INSERT INTO purchase_orders (branch_id,supplier_id,status) VALUES (?,?,'ordered') RETURNING id");
      $st->execute([$branchId, $supplierId]); $id = (int)$st->fetchColumn();
      $this->saveItems($pdo, $id, $items);
      $pdo->commit(); return ['purchase_order_id' => $id, 'status' => 'ordered'];
    } catch (\PDOException $e) {
      $pdo->rollBack();
      if ($e->getCode() === '23503') { throw new \DomainException('Select a valid branch, supplier, and product'); }
      throw $e;
    } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
  }
  public function update(int $id, array $d, ?int $branchId = null): array {
    [$orderBranchId, $supplierId, $items] = $this->validatedOrder($d);
    $requestedStatus = $d['status'] ?? null;
    if ($requestedStatus !== null && !in_array($requestedStatus, ['pending', 'ordered', 'cancelled'], true)) {
      throw new \InvalidArgumentException('Status must be pending, ordered, or cancelled; use receive to mark an order received');
    }
    $pdo = Database::pdo(); $pdo->beginTransaction();
    try {
      $sql = 'SELECT branch_id,status FROM purchase_orders WHERE id=? FOR UPDATE';
      $st = $pdo->prepare($sql);
      $st->execute([$id]);
      $order = $st->fetch();
      if (!$order || ($branchId !== null && (int)$order['branch_id'] !== $branchId)) {
        throw new \OutOfBoundsException('Purchase order not found');
      }
      $status = $order['status'];
      if (!in_array($status, ['pending', 'ordered'], true)) {
        throw new \DomainException('Only pending or ordered purchase orders can be edited');
      }
      $newStatus = $requestedStatus ?? $status;
      $pdo->prepare('UPDATE purchase_orders SET branch_id=?,supplier_id=?,status=? WHERE id=?')
        ->execute([$orderBranchId, $supplierId, $newStatus, $id]);
      $pdo->prepare('DELETE FROM purchase_order_items WHERE purchase_order_id=?')->execute([$id]);
      $this->saveItems($pdo, $id, $items);
      $pdo->commit();
      return ['id' => $id, 'status' => $newStatus];
    } catch (\PDOException $e) {
      $pdo->rollBack();
      if ($e->getCode() === '23503') { throw new \DomainException('Select a valid branch, supplier, and product'); }
      throw $e;
    } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
  }
  public function delete(int $id, ?int $branchId = null): array {
    $pdo = Database::pdo(); $pdo->beginTransaction();
    try {
      $st = $pdo->prepare('SELECT branch_id,status FROM purchase_orders WHERE id=? FOR UPDATE');
      $st->execute([$id]);
      $order = $st->fetch();
      if (!$order || ($branchId !== null && (int)$order['branch_id'] !== $branchId)) {
        throw new \OutOfBoundsException('Purchase order not found');
      }
      $status = $order['status'];
      if ($status === 'received') { throw new \DomainException('Received purchase orders cannot be deleted'); }
      $pdo->prepare('DELETE FROM purchase_orders WHERE id=?')->execute([$id]);
      $pdo->commit();
      return ['id' => $id];
    } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
  }
  public function receive(array $d, ?int $branchId = null): array {
    $pdo = Database::pdo(); $pdo->beginTransaction();
    try {
      $sql = "UPDATE purchase_orders SET status='received' WHERE id=? AND status='ordered'";
      $params = [(int)($d['id'] ?? 0)];
      if ($branchId !== null) { $sql .= ' AND branch_id=?'; $params[] = $branchId; }
      $sql .= ' RETURNING branch_id';
      $st = $pdo->prepare($sql);
      $st->execute($params); $branch = $st->fetchColumn();
      if (!$branch) { throw new \DomainException('Order not found or not in ordered state'); }
      $items = $pdo->prepare('SELECT product_id,quantity FROM purchase_order_items WHERE purchase_order_id=?');
      $items->execute([(int)$d['id']]);
      foreach ($items->fetchAll() as $it) {
        $pdo->prepare('INSERT INTO inventory (branch_id,product_id,quantity) VALUES (?,?,?)
          ON CONFLICT (branch_id,product_id) DO UPDATE SET quantity=inventory.quantity+EXCLUDED.quantity,updated_at=now()')
            ->execute([$branch, $it['product_id'], $it['quantity']]);
        $pdo->prepare("INSERT INTO stock_movements (branch_id,product_id,change_qty,reason,reference_id) VALUES (?,?,?,'purchase',?)")
            ->execute([$branch, $it['product_id'], $it['quantity'], $d['id']]);
      }
      $pdo->commit(); return ['status' => 'received'];
    } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
  }
  private function validatedOrder(array $d): array {
    $branchId = filter_var($d['branch_id'] ?? null, FILTER_VALIDATE_INT);
    $supplierId = filter_var($d['supplier_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$branchId || $branchId < 1 || !$supplierId || $supplierId < 1) {
      throw new \InvalidArgumentException('A valid branch and supplier are required');
    }
    if (!isset($d['items']) || !is_array($d['items']) || $d['items'] === []) {
      throw new \InvalidArgumentException('Add at least one product to the order');
    }
    $items = [];
    foreach ($d['items'] as $item) {
      if (!is_array($item)) { throw new \InvalidArgumentException('Each order item must be valid'); }
      $productId = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT);
      $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
      $unitCost = $item['unit_cost'] ?? null;
      if (!$productId || $productId < 1 || !$quantity || $quantity < 1 || !is_numeric($unitCost) || (float)$unitCost < 0) {
        throw new \InvalidArgumentException('Each item needs a valid product, positive quantity, and non-negative unit cost');
      }
      $items[] = ['product_id' => $productId, 'quantity' => $quantity, 'unit_cost' => (float)$unitCost];
    }
    return [(int)$branchId, (int)$supplierId, $items];
  }
  private function saveItems(\PDO $pdo, int $orderId, array $items): void {
    $st = $pdo->prepare('INSERT INTO purchase_order_items (purchase_order_id,product_id,quantity,unit_cost) VALUES (?,?,?,?)');
    foreach ($items as $item) {
      $st->execute([$orderId, $item['product_id'], $item['quantity'], $item['unit_cost']]);
    }
  }
}
