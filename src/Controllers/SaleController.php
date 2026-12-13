<?php
namespace FreshMart\Controllers;
use FreshMart\{Database, Loyalty};
final class SaleController {
  public function create(array $d): array {
    $items = $d['items'] ?? [];
    if (!$items || empty($d['branch_id'])) { throw new \InvalidArgumentException('branch_id and items are required'); }
    $pdo = Database::pdo(); $pdo->beginTransaction();
    try {
      $pdo->prepare('INSERT INTO sales (branch_id,cashier_id,customer_id) VALUES (?,?,?)')
          ->execute([(int)$d['branch_id'], $d['cashier_id'] ?? null, $d['customer_id'] ?? null]);
      $saleId = (int)$pdo->lastInsertId('sales_id_seq'); $total = 0.0;
      foreach ($items as $it) {
        $qty = (int)$it['quantity']; if ($qty < 1) { throw new \InvalidArgumentException('Invalid quantity'); }
        $st = $pdo->prepare('SELECT p.unit_price,i.quantity FROM products p JOIN inventory i ON i.product_id=p.id
          WHERE p.id=? AND i.branch_id=? FOR UPDATE');
        $st->execute([(int)$it['product_id'], (int)$d['branch_id']]); $row = $st->fetch();
        if (!$row || $row['quantity'] < $qty) { throw new \DomainException('Insufficient stock for product ' . (int)$it['product_id']); }
        $pdo->prepare('UPDATE inventory SET quantity=quantity-?,updated_at=now() WHERE branch_id=? AND product_id=?')
            ->execute([$qty, $d['branch_id'], $it['product_id']]);
        $pdo->prepare('INSERT INTO sale_items (sale_id,product_id,quantity,unit_price) VALUES (?,?,?,?)')
            ->execute([$saleId, $it['product_id'], $qty, $row['unit_price']]);
        $pdo->prepare("INSERT INTO stock_movements (branch_id,product_id,change_qty,reason,reference_id) VALUES (?,?,?,'sale',?)")
            ->execute([$d['branch_id'], $it['product_id'], -$qty, $saleId]);
        $total += $row['unit_price'] * $qty;
      }
      $pdo->prepare('UPDATE sales SET total_amount=? WHERE id=?')->execute([$total, $saleId]);
      $pdo->prepare('INSERT INTO payments (sale_id,method,amount) VALUES (?,?,?)')
          ->execute([$saleId, $d['payment_method'] ?? 'cash', $total]);
      $pts = 0;
      if (!empty($d['customer_id'])) {
        $pts = Loyalty::points($total);
        $pdo->prepare('UPDATE customers SET loyalty_points=loyalty_points+? WHERE id=?')->execute([$pts, $d['customer_id']]);
        $pdo->prepare('INSERT INTO loyalty_transactions (customer_id,sale_id,points) VALUES (?,?,?)')->execute([$d['customer_id'], $saleId, $pts]);
      }
      $pdo->commit();
      return ['sale_id' => $saleId, 'total' => $total, 'points_earned' => $pts];
    } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
  }
}
