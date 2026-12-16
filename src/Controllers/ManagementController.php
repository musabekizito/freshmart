<?php
namespace FreshMart\Controllers;
use FreshMart\Database;
final class ManagementController {
  private function all(string $sql, array $p = []): array { $s = Database::pdo()->prepare($sql); $s->execute($p); return $s->fetchAll(); }
  public function branches(?int $branchId = null): array {
    return $branchId === null
      ? $this->all('SELECT id,name FROM branches ORDER BY id')
      : $this->all('SELECT id,name FROM branches WHERE id=? ORDER BY id', [$branchId]);
  }
  public function categories(): array { return $this->all('SELECT id,name FROM categories ORDER BY name'); }
  public function suppliers(): array { return $this->all('SELECT id,name,phone FROM suppliers ORDER BY name'); }
  public function customers(): array { return $this->all('SELECT id,full_name,phone,email,loyalty_points FROM customers ORDER BY loyalty_points DESC, id DESC LIMIT 100'); }
  public function purchaseOrders(?int $branchId = null): array {
    $sql = 'SELECT po.id,b.name AS branch,s.name AS supplier,po.status,po.created_at::date AS date,
      COALESCE(SUM(i.quantity*i.unit_cost),0) AS total FROM purchase_orders po
      JOIN branches b ON b.id=po.branch_id JOIN suppliers s ON s.id=po.supplier_id
      LEFT JOIN purchase_order_items i ON i.purchase_order_id=po.id';
    if ($branchId !== null) { $sql .= ' WHERE po.branch_id=?'; }
    $sql .= ' GROUP BY po.id,b.name,s.name ORDER BY po.id ASC LIMIT 50';
    return $this->all($sql, $branchId === null ? [] : [$branchId]);
  }
  public function topProducts(array $q): array {
    return $this->all('SELECT p.name,SUM(si.quantity) AS units,SUM(si.quantity*si.unit_price) AS revenue FROM sale_items si
      JOIN sales s ON s.id=si.sale_id JOIN products p ON p.id=si.product_id
      WHERE s.created_at::date=:d AND (:b=0 OR s.branch_id=:b) GROUP BY p.name ORDER BY units DESC LIMIT 5',
      ['d' => $q['date'] ?? date('Y-m-d'), 'b' => (int)($q['branch_id'] ?? 0)]);
  }
  public function recentSales(array $q): array {
    return $this->all('SELECT s.id,to_char(s.created_at,\'HH24:MI\') AS time,s.total_amount,COALESCE(c.full_name,\'Walk-in\') AS customer
      FROM sales s LEFT JOIN customers c ON c.id=s.customer_id WHERE (:b=0 OR s.branch_id=:b) ORDER BY s.id DESC LIMIT 10',
      ['b' => (int)($q['branch_id'] ?? 0)]);
  }
  public function createProduct(array $d): array {
    $sku = trim((string)($d['sku'] ?? ''));
    $name = trim((string)($d['name'] ?? ''));
    if ($sku === '' || $name === '' || !isset($d['unit_price']) || $d['unit_price'] === '') {
      throw new \InvalidArgumentException('sku, name, and unit_price are required');
    }
    if (strlen($sku) > 40 || strlen($name) > 150) {
      throw new \InvalidArgumentException('SKU or product name exceeds the allowed length');
    }
    $unitPrice = $this->nonNegativeAmount($d['unit_price'], 'unit_price');
    $costPrice = $this->nonNegativeAmount($d['cost_price'] ?? 0, 'cost_price');
    $categoryId = $this->optionalId($d['category_id'] ?? null, 'category_id');
    $supplierId = $this->optionalId($d['supplier_id'] ?? null, 'supplier_id');
    $branchId = $this->optionalId($d['branch_id'] ?? null, 'branch_id');
    $quantity = filter_var($d['quantity'] ?? 0, FILTER_VALIDATE_INT);
    if ($quantity === false || $quantity < 0) {
      throw new \InvalidArgumentException('quantity must be a non-negative whole number');
    }
    if ($quantity > 0 && $branchId === null) {
      throw new \InvalidArgumentException('Select a branch for opening stock');
    }

    $pdo = Database::pdo(); $pdo->beginTransaction();
    try {
      $st = $pdo->prepare('INSERT INTO products (category_id,supplier_id,sku,name,unit_price,cost_price) VALUES (?,?,?,?,?,?) RETURNING id');
      $st->execute([$categoryId, $supplierId, $sku, $name, $unitPrice, $costPrice]);
      $id = (int)$st->fetchColumn();
      $inventory = $pdo->prepare('INSERT INTO inventory (branch_id,product_id,quantity) SELECT id,?,0 FROM branches');
      $inventory->execute([$id]);
      if ($inventory->rowCount() === 0) {
        throw new \DomainException('Create at least one branch before adding products');
      }
      if ($branchId !== null) {
        $stock = $pdo->prepare('UPDATE inventory SET quantity=? WHERE branch_id=? AND product_id=?');
        $stock->execute([$quantity, $branchId, $id]);
        if ($stock->rowCount() !== 1) {
          throw new \InvalidArgumentException('Select a valid branch for opening stock');
        }
        if ($quantity > 0) {
          $movement = $pdo->prepare("INSERT INTO stock_movements (branch_id,product_id,change_qty,reason) VALUES (?,?,?,'adjustment')");
          $movement->execute([$branchId, $id, $quantity]);
        }
      }
      $pdo->commit(); return ['id' => $id];
    } catch (\PDOException $e) {
      $pdo->rollBack();
      if ($e->getCode() === '23505') { throw new \DomainException('That SKU is already in use'); }
      if ($e->getCode() === '23503') { throw new \DomainException('Select an existing category, supplier, and branch'); }
      if ($e->getCode() === '23514') { throw new \DomainException('Price or quantity violates a database constraint'); }
      throw $e;
    } catch (\Throwable $e) {
      $pdo->rollBack();
      throw $e;
    }
  }
  private function optionalId(mixed $value, string $field): ?int {
    if ($value === null || $value === '') { return null; }
    $id = filter_var($value, FILTER_VALIDATE_INT);
    if ($id === false || $id < 1) { throw new \InvalidArgumentException("$field must be a valid ID"); }
    return $id;
  }
  private function nonNegativeAmount(mixed $value, string $field): float {
    if (!is_numeric($value) || (float)$value < 0 || (float)$value > 9999999999.99) {
      throw new \InvalidArgumentException("$field must be a valid non-negative amount");
    }
    return (float)$value;
  }
}
