<?php
namespace FreshMart\Controllers;
use FreshMart\Database;
final class CustomerController {
  public function find(array $q): array {
    $st = Database::pdo()->prepare('SELECT id,full_name,phone,loyalty_points FROM customers WHERE phone=?');
    $st->execute([$q['phone'] ?? '']);
    return $st->fetch() ?: [];
  }
  public function show(int $id): array {
    $st = Database::pdo()->prepare('SELECT id,full_name,phone,email,loyalty_points FROM customers WHERE id=?');
    $st->execute([$id]);
    return $st->fetch() ?: throw new \OutOfBoundsException('Customer not found');
  }
  public function create(array $d): array {
    if (empty($d['full_name']) || empty($d['phone'])) { throw new \InvalidArgumentException('full_name and phone are required'); }
    [$name, $phone, $email] = $this->validatedDetails($d);
    try {
      $st = Database::pdo()->prepare('INSERT INTO customers (full_name,phone,email) VALUES (?,?,?) RETURNING id');
      $st->execute([$name, $phone, $email]);
      return ['id' => (int)$st->fetchColumn()];
    } catch (\PDOException $e) {
      if ($e->getCode() === '23505') { throw new \DomainException('That phone number or email is already in use'); }
      throw $e;
    }
  }
  public function update(int $id, array $d): array {
    [$name, $phone, $email] = $this->validatedDetails($d);
    try {
      $st = Database::pdo()->prepare('UPDATE customers SET full_name=?,phone=?,email=? WHERE id=? RETURNING id');
      $st->execute([$name, $phone, $email, $id]);
      return ['id' => (int)($st->fetchColumn() ?: throw new \OutOfBoundsException('Customer not found'))];
    } catch (\PDOException $e) {
      if ($e->getCode() === '23505') { throw new \DomainException('That phone number or email is already in use'); }
      throw $e;
    }
  }
  public function delete(int $id): array {
    try {
      $st = Database::pdo()->prepare('DELETE FROM customers WHERE id=? RETURNING id');
      $st->execute([$id]);
      return ['id' => (int)($st->fetchColumn() ?: throw new \OutOfBoundsException('Customer not found'))];
    } catch (\PDOException $e) {
      if ($e->getCode() === '23503') { throw new \DomainException('Customers with sales or loyalty history cannot be deleted'); }
      throw $e;
    }
  }
  private function validatedDetails(array $d): array {
    $name = trim((string)($d['full_name'] ?? ''));
    $phone = trim((string)($d['phone'] ?? ''));
    $email = trim((string)($d['email'] ?? ''));
    if ($name === '' || $phone === '') { throw new \InvalidArgumentException('full_name and phone are required'); }
    if (strlen($name) > 100 || strlen($phone) > 20 || strlen($email) > 120) {
      throw new \InvalidArgumentException('Customer details exceed the allowed length');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      throw new \InvalidArgumentException('Enter a valid email address');
    }
    return [$name, $phone, $email === '' ? null : $email];
  }
}
