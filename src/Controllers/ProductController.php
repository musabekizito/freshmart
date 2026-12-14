<?php
namespace FreshMart\Controllers;
use FreshMart\Database;

final class ProductController {
  public function index(array $q): array {
    $st = Database::pdo()->prepare('SELECT p.id,p.sku,p.name,p.unit_price,COALESCE(i.quantity,0) AS stock,COALESCE(i.reorder_level,10) AS reorder_level
      FROM products p LEFT JOIN inventory i ON i.product_id=p.id AND i.branch_id=:b WHERE p.is_active ORDER BY p.name');
    $st->execute(['b' => (int)($q['branch_id'] ?? 1)]);
    return $st->fetchAll();
  }

  public function show(int $id): array {
    $st = Database::pdo()->prepare('SELECT id,sku,name,unit_price,cost_price,category_id,supplier_id FROM products WHERE id=? AND is_active');
    $st->execute([$id]);
    return $st->fetch() ?: throw new \OutOfBoundsException('Product not found');
  }

  /** Full replace of the editable fields (PUT semantics). */
  public function update(int $id, array $data): array {
    $sku        = $this->text($data, 'sku', 40);
    $name       = $this->text($data, 'name', 150);
    $unitPrice  = $this->money($data, 'unit_price');
    $costPrice  = $this->money($data, 'cost_price');
    $categoryId = $this->optionalId($data['category_id'] ?? null, 'category_id');
    $supplierId = $this->optionalId($data['supplier_id'] ?? null, 'supplier_id');

    $st = Database::pdo()->prepare('UPDATE products SET sku=?,name=?,unit_price=?,cost_price=?,category_id=?,supplier_id=? WHERE id=? AND is_active RETURNING id');
    try {
      $st->execute([$sku, $name, $unitPrice, $costPrice, $categoryId, $supplierId, $id]);
    } catch (\PDOException $e) {
      if ($e->getCode() === '23505') { throw new \DomainException('That SKU is already in use'); }
      if ($e->getCode() === '23503') { throw new \DomainException('Select a valid category and supplier'); }
      throw $e;
    }
    return ['id' => (int)($st->fetchColumn() ?: throw new \OutOfBoundsException('Product not found'))];
  }

  /** Soft delete: the product disappears from lists but its sales history stays intact. */
  public function archive(int $id): array {
    $st = Database::pdo()->prepare('UPDATE products SET is_active=FALSE WHERE id=? AND is_active RETURNING id');
    $st->execute([$id]);
    return ['id' => (int)($st->fetchColumn() ?: throw new \OutOfBoundsException('Product not found'))];
  }

  public function lowStock(array $q): array {
    $st = Database::pdo()->prepare('SELECT p.name,i.quantity,i.reorder_level FROM inventory i
      JOIN products p ON p.id=i.product_id WHERE i.branch_id=:b AND i.quantity<=i.reorder_level AND p.is_active');
    $st->execute(['b' => (int)($q['branch_id'] ?? 1)]);
    return $st->fetchAll();
  }

  private function text(array $d, string $field, int $max): string {
    $v = $d[$field] ?? null;
    if (!is_scalar($v) || trim((string)$v) === '' || mb_strlen(trim((string)$v)) > $max) {
      throw new \InvalidArgumentException("$field is required (max $max characters)");
    }
    return trim((string)$v);
  }

  private function money(array $d, string $field): string {
    $v = $d[$field] ?? null;
    if (!is_numeric($v) || (float)$v < 0 || (float)$v > 9999999999) {
      throw new \InvalidArgumentException("$field must be a non-negative number");
    }
    return number_format((float)$v, 2, '.', '');
  }

  private function optionalId(mixed $value, string $field): ?int {
    if ($value === null || $value === '') { return null; }
    if (!filter_var($value, FILTER_VALIDATE_INT) || (int)$value < 1) {
      throw new \InvalidArgumentException("$field must be a valid ID");
    }
    return (int)$value;
  }
}