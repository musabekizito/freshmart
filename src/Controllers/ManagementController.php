<?php
namespace FreshMart\Controllers;
use FreshMart\Database;
use FreshMart\SystemLog;
final class ManagementController {
  private function all(string $sql, array $p = []): array { $s = Database::pdo()->prepare($sql); $s->execute($p); return $s->fetchAll(); }
  public function branches(?int $branchId = null): array {
    return $branchId === null
      ? $this->all('SELECT id,name,location,phone FROM branches ORDER BY id')
      : $this->all('SELECT id,name,location,phone FROM branches WHERE id=? ORDER BY id', [$branchId]);
  }
  public function createBranch(array $data, ?int $actorId): array {
    [$name, $location, $phone] = $this->branchFields($data);
    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
      $pdo->exec('LOCK TABLE branches IN SHARE ROW EXCLUSIVE MODE');
      $this->assertUniqueBranchName($name);
      $statement = $pdo->prepare(
        'INSERT INTO branches (name, location, phone) VALUES (?, ?, ?) RETURNING id'
      );
      $statement->execute([$name, $location, $phone]);
      $id = (int)$statement->fetchColumn();
      SystemLog::record('info', 'branch.created', "Branch '{$name}' (ID {$id}) created", $actorId);
      $pdo->commit();
      return ['id' => $id, 'name' => $name, 'location' => $location, 'phone' => $phone];
    } catch (\PDOException $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      if ($e->getCode() === '23505') { throw new \DomainException('That branch name is already in use'); }
      throw $e;
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }
  }
  public function updateBranch(int $id, array $data, ?int $actorId): array {
    if ($id < 1) { throw new \InvalidArgumentException('Select a valid branch'); }
    [$name, $location, $phone] = $this->branchFields($data);
    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
      $pdo->exec('LOCK TABLE branches IN SHARE ROW EXCLUSIVE MODE');
      $branch = $pdo->prepare('SELECT id FROM branches WHERE id = ? FOR UPDATE');
      $branch->execute([$id]);
      if (!$branch->fetchColumn()) { throw new \OutOfBoundsException('Branch not found'); }
      $this->assertUniqueBranchName($name, $id);
      $statement = $pdo->prepare(
        'UPDATE branches SET name = ?, location = ?, phone = ? WHERE id = ? RETURNING id'
      );
      $statement->execute([$name, $location, $phone, $id]);
      SystemLog::record('info', 'branch.updated', "Branch '{$name}' (ID {$id}) updated", $actorId);
      $pdo->commit();
      return ['id' => $id, 'name' => $name, 'location' => $location, 'phone' => $phone];
    } catch (\PDOException $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      if ($e->getCode() === '23505') { throw new \DomainException('That branch name is already in use'); }
      throw $e;
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }
  }
  public function deleteBranch(int $id, ?int $actorId): array {
    if ($id < 1) { throw new \InvalidArgumentException('Select a valid branch'); }
    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
      $pdo->exec('LOCK TABLE branches IN SHARE ROW EXCLUSIVE MODE');
      $branch = $pdo->prepare('SELECT name FROM branches WHERE id = ? FOR UPDATE');
      $branch->execute([$id]);
      $name = $branch->fetchColumn();
      if ($name === false) { throw new \OutOfBoundsException('Branch not found'); }
      if ((int)$pdo->query('SELECT COUNT(*) FROM branches')->fetchColumn() <= 1) {
        throw new \DomainException('At least one branch must remain in the system');
      }

      $references = $pdo->prepare(
        'SELECT CASE WHEN
          EXISTS (SELECT 1 FROM users WHERE branch_id = ?) OR
          EXISTS (SELECT 1 FROM sales WHERE branch_id = ?) OR
          EXISTS (SELECT 1 FROM purchase_orders WHERE branch_id = ?) OR
          EXISTS (SELECT 1 FROM stock_movements WHERE branch_id = ?) OR
          EXISTS (SELECT 1 FROM inventory WHERE branch_id = ? AND quantity <> 0)
         THEN 1 ELSE 0 END'
      );
      $references->execute([$id, $id, $id, $id, $id]);
      if ($references->fetchColumn()) {
        throw new \DomainException('This branch has assigned users or operational history and cannot be deleted');
      }

      $pdo->prepare('DELETE FROM inventory WHERE branch_id = ?')->execute([$id]);
      $pdo->prepare('DELETE FROM branches WHERE id = ?')->execute([$id]);
      SystemLog::record('warning', 'branch.deleted', "Branch '{$name}' (ID {$id}) deleted", $actorId);
      $pdo->commit();
      return ['id' => $id, 'deleted' => true];
    } catch (\PDOException $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      if ($e->getCode() === '23503') {
        throw new \DomainException('This branch has operational history and cannot be deleted');
      }
      throw $e;
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }
  }
  private function branchFields(array $data): array {
    $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
    $location = is_string($data['location'] ?? null) ? trim($data['location']) : '';
    $phone = is_string($data['phone'] ?? null) ? trim($data['phone']) : '';
    if ($name === '' || strlen($name) > 100 || $location === '' || strlen($location) > 150 || strlen($phone) > 20) {
      throw new \InvalidArgumentException('Enter a branch name and location within the allowed lengths');
    }
    return [$name, $location, $phone === '' ? null : $phone];
  }
  private function assertUniqueBranchName(string $name, ?int $excludeId = null): void {
    $sql = 'SELECT 1 FROM branches WHERE LOWER(name) = LOWER(?)';
    $params = [$name];
    if ($excludeId !== null) { $sql .= ' AND id <> ?'; $params[] = $excludeId; }
    $statement = Database::pdo()->prepare($sql);
    $statement->execute($params);
    if ($statement->fetchColumn()) { throw new \DomainException('That branch name is already in use'); }
  }
  public function categories(): array { return $this->all('SELECT id,name FROM categories ORDER BY name'); }
  public function suppliers(bool $includeDetails = false): array {
    $columns = $includeDetails ? 'id,name,contact_person,phone,email,address' : 'id,name,phone';
    return $this->all("SELECT {$columns} FROM suppliers ORDER BY name");
  }
  public function createSupplier(array $data, ?int $actorId): array {
    [$name, $contact, $phone, $email, $address] = $this->supplierFields($data);
    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
      $pdo->exec('LOCK TABLE suppliers IN SHARE ROW EXCLUSIVE MODE');
      $this->assertUniqueSupplierName($name);
      $statement = $pdo->prepare(
        'INSERT INTO suppliers (name, contact_person, phone, email, address)
         VALUES (?, ?, ?, ?, ?) RETURNING id'
      );
      $statement->execute([$name, $contact, $phone, $email, $address]);
      $id = (int)$statement->fetchColumn();
      SystemLog::record('info', 'supplier.created', "Supplier '{$name}' (ID {$id}) created", $actorId);
      $pdo->commit();
      return ['id' => $id, 'name' => $name, 'contact_person' => $contact, 'phone' => $phone, 'email' => $email, 'address' => $address];
    } catch (\PDOException $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      if ($e->getCode() === '23505') { throw new \DomainException('That supplier name is already in use'); }
      throw $e;
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }
  }
  public function updateSupplier(int $id, array $data, ?int $actorId): array {
    if ($id < 1) { throw new \InvalidArgumentException('Select a valid supplier'); }
    [$name, $contact, $phone, $email, $address] = $this->supplierFields($data);
    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
      $pdo->exec('LOCK TABLE suppliers IN SHARE ROW EXCLUSIVE MODE');
      $supplier = $pdo->prepare('SELECT id FROM suppliers WHERE id = ? FOR UPDATE');
      $supplier->execute([$id]);
      if (!$supplier->fetchColumn()) { throw new \OutOfBoundsException('Supplier not found'); }
      $this->assertUniqueSupplierName($name, $id);
      $pdo->prepare(
        'UPDATE suppliers SET name = ?, contact_person = ?, phone = ?, email = ?, address = ? WHERE id = ?'
      )->execute([$name, $contact, $phone, $email, $address, $id]);
      SystemLog::record('info', 'supplier.updated', "Supplier '{$name}' (ID {$id}) updated", $actorId);
      $pdo->commit();
      return ['id' => $id, 'name' => $name, 'contact_person' => $contact, 'phone' => $phone, 'email' => $email, 'address' => $address];
    } catch (\PDOException $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      if ($e->getCode() === '23505') { throw new \DomainException('That supplier name is already in use'); }
      throw $e;
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }
  }
  public function deleteSupplier(int $id, ?int $actorId): array {
    if ($id < 1) { throw new \InvalidArgumentException('Select a valid supplier'); }
    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
      $supplier = $pdo->prepare('SELECT name FROM suppliers WHERE id = ? FOR UPDATE');
      $supplier->execute([$id]);
      $name = $supplier->fetchColumn();
      if ($name === false) { throw new \OutOfBoundsException('Supplier not found'); }

      $references = $pdo->prepare(
        'SELECT CASE WHEN
          EXISTS (SELECT 1 FROM products WHERE supplier_id = ?) OR
          EXISTS (SELECT 1 FROM purchase_orders WHERE supplier_id = ?)
         THEN 1 ELSE 0 END'
      );
      $references->execute([$id, $id]);
      if ($references->fetchColumn()) {
        throw new \DomainException('This supplier is assigned to products or purchase orders and cannot be deleted');
      }

      $pdo->prepare('DELETE FROM suppliers WHERE id = ?')->execute([$id]);
      SystemLog::record('warning', 'supplier.deleted', "Supplier '{$name}' (ID {$id}) deleted", $actorId);
      $pdo->commit();
      return ['id' => $id, 'deleted' => true];
    } catch (\PDOException $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      if ($e->getCode() === '23503') {
        throw new \DomainException('This supplier is referenced by products or purchase orders and cannot be deleted');
      }
      throw $e;
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }
  }
  private function supplierFields(array $data): array {
    foreach (['name', 'contact_person', 'phone', 'email', 'address'] as $field) {
      if (array_key_exists($field, $data) && !is_string($data[$field])) {
        throw new \InvalidArgumentException('Supplier details must be text');
      }
    }
    $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
    $contact = is_string($data['contact_person'] ?? null) ? trim($data['contact_person']) : '';
    $phone = is_string($data['phone'] ?? null) ? trim($data['phone']) : '';
    $email = is_string($data['email'] ?? null) ? trim($data['email']) : '';
    $address = is_string($data['address'] ?? null) ? trim($data['address']) : '';
    if ($name === '' || strlen($name) > 120 || strlen($contact) > 100 || strlen($phone) > 20
      || strlen($email) > 120 || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) || strlen($address) > 200) {
      throw new \InvalidArgumentException('Enter a valid supplier name and optional contact details within the allowed lengths');
    }
    return [$name, $contact === '' ? null : $contact, $phone === '' ? null : $phone, $email === '' ? null : $email, $address === '' ? null : $address];
  }
  private function assertUniqueSupplierName(string $name, ?int $excludeId = null): void {
    $sql = 'SELECT 1 FROM suppliers WHERE LOWER(name) = LOWER(?)';
    $params = [$name];
    if ($excludeId !== null) { $sql .= ' AND id <> ?'; $params[] = $excludeId; }
    $statement = Database::pdo()->prepare($sql);
    $statement->execute($params);
    if ($statement->fetchColumn()) { throw new \DomainException('That supplier name is already in use'); }
  }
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
