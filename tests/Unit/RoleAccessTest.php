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
    $this->assertTrue(Auth::canAccess('admin', '/api/users/12', 'PUT'));
    $this->assertTrue(Auth::canAccess('admin', '/api/users/12/reset-password', 'POST'));
    $this->assertFalse(Auth::canAccess('manager', '/api/users', 'GET'));
    $this->assertFalse(Auth::canAccess('manager', '/api/users/12', 'PUT'));
    $this->assertFalse(Auth::canAccess('cashier', '/api/users/12/reset-password', 'POST'));
  }

  public function testOnlyAdminsCanManageBranchesOrViewSystemLogs(): void {
    $this->assertTrue(Auth::canAccess('admin', '/api/branches', 'POST'));
    $this->assertTrue(Auth::canAccess('admin', '/api/branches/12', 'DELETE'));
    $this->assertTrue(Auth::canAccess('admin', '/api/logs', 'GET'));
    $this->assertTrue(Auth::canAccess('manager', '/api/branches', 'GET'));
    $this->assertFalse(Auth::canAccess('manager', '/api/branches', 'POST'));
    $this->assertFalse(Auth::canAccess('manager', '/api/branches/12', 'DELETE'));
    $this->assertFalse(Auth::canAccess('manager', '/api/logs', 'GET'));
  }

  public function testOnlyAdminsCanManageSuppliersWhileStaffCanReadTheSupplierList(): void {
    $this->assertTrue(Auth::canAccess('admin', '/api/suppliers', 'GET'));
    $this->assertTrue(Auth::canAccess('admin', '/api/suppliers', 'POST'));
    $this->assertTrue(Auth::canAccess('admin', '/api/suppliers/12', 'PUT'));
    $this->assertTrue(Auth::canAccess('admin', '/api/suppliers/12', 'DELETE'));
    foreach (['manager', 'cashier', 'storekeeper'] as $role) {
      $this->assertTrue(Auth::canAccess($role, '/api/suppliers', 'GET'));
      $this->assertFalse(Auth::canAccess($role, '/api/suppliers', 'POST'));
      $this->assertFalse(Auth::canAccess($role, '/api/suppliers/12', 'PUT'));
      $this->assertFalse(Auth::canAccess($role, '/api/suppliers/12', 'DELETE'));
    }
  }

  public function testEveryAuthenticatedRoleCanChangeItsOwnPassword(): void {
    foreach (['admin', 'manager', 'cashier', 'storekeeper'] as $role) {
      $this->assertTrue(Auth::canAccess($role, '/api/auth/change-password', 'POST'));
    }
    $this->assertFalse(Auth::canAccess('cashier', '/api/auth/change-password', 'GET'));
  }
}
