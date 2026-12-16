<?php
use FreshMart\Auth;
use PHPUnit\Framework\TestCase;

final class RoleAccessTest extends TestCase {
  public function testCashiersCanSellButCannotManageInventoryOrViewReports(): void {
    $this->assertTrue(Auth::canAccess('cashier', '/api/sales', 'POST'));
    $this->assertTrue(Auth::canAccess('cashier', '/api/customers/all', 'GET'));
    $this->assertFalse(Auth::canAccess('cashier', '/api/sales', 'GET'));
    $this->assertFalse(Auth::canAccess('cashier', '/api/products', 'POST'));
    $this->assertFalse(Auth::canAccess('cashier', '/api/reports/daily', 'GET'));
  }

  public function testStorekeepersCanManagePurchaseOrdersButNotUserAccounts(): void {
    $this->assertTrue(Auth::canAccess('storekeeper', '/api/purchase-orders', 'POST'));
    $this->assertTrue(Auth::canAccess('storekeeper', '/api/purchase-orders/12', 'PUT'));
    $this->assertFalse(Auth::canAccess('storekeeper', '/api/users', 'GET'));
    $this->assertFalse(Auth::canAccess('storekeeper', '/api/sales', 'POST'));
  }

  public function testOnlyAdminsCanManageUsers(): void {
    $this->assertTrue(Auth::canAccess('admin', '/api/users', 'POST'));
    $this->assertFalse(Auth::canAccess('manager', '/api/users', 'GET'));
  }
}
