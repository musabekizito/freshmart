<?php
require __DIR__ . '/../vendor/autoload.php';
use FreshMart\Database;
use FreshMart\Auth;
use FreshMart\SystemLog;
use FreshMart\Controllers\{ProductController, SaleController, ReportController, CustomerController, PurchaseOrderController, ManagementController};
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === false) { $path = '/'; }
$basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
if ($basePath !== '' && str_starts_with($path, $basePath . '/')) { $path = substr($path, strlen($basePath)); }
if ($path === $basePath) { $path = '/'; }
if ($path === '/' || $path === '/pos.html') { header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/app.html'); exit; }
header('Content-Type: application/json');
$method = $_SERVER['REQUEST_METHOD'];
Auth::startSession();
$body = json_decode(file_get_contents('php://input'), true) ?? [];
if (!is_array($body)) { $body = []; }
$m = new ManagementController;
$products = new ProductController;
$productId = preg_match('#^/api/products/(\d+)$#', $path, $mm) ? (int)$mm[1] : null;
$customerId = preg_match('#^/api/customers/(\d+)$#', $path, $mm) ? (int)$mm[1] : null;
$purchaseOrderId = preg_match('#^/api/purchase-orders/(\d+)$#', $path, $mm) ? (int)$mm[1] : null;
$branchId = preg_match('#^/api/branches/(\d+)$#', $path, $mm) ? (int)$mm[1] : null;
$supplierId = preg_match('#^/api/suppliers/(\d+)$#', $path, $mm) ? (int)$mm[1] : null;
$userId = preg_match('#^/api/users/(\d+)$#', $path, $mm) ? (int)$mm[1] : null;
$passwordResetUserId = preg_match('#^/api/users/(\d+)/reset-password$#', $path, $mm) ? (int)$mm[1] : null;
try {
  if ($path === '/api/auth/session' && $method === 'GET') {
    if (Auth::localDevelopmentMode()) {
      echo json_encode(['authenticated' => true, 'user' => ['id' => 0, 'full_name' => 'Local Docker', 'role' => 'admin', 'branch_id' => null]]);
      exit;
    }
    $user = Auth::currentUser();
    echo json_encode(['authenticated' => $user !== null, 'user' => $user]);
    exit;
  }
  if ($path === '/api/auth/setup-status' && $method === 'GET') {
    echo json_encode([
      'available' => Auth::registrationAvailable(
        $_SERVER['REMOTE_ADDR'] ?? '',
        $_SERVER['SERVER_ADDR'] ?? ''
      ),
    ]);
    exit;
  }
  if ($path === '/api/auth/login' && $method === 'POST') {
    $email = $body['email'] ?? '';
    $password = $body['password'] ?? '';
    if (!is_string($email) || !is_string($password) || $email === '' || $password === '') {
      http_response_code(422);
      echo json_encode(['error' => 'Email and password are required']);
      exit;
    }
    $user = Auth::login($email, $password);
    if ($user === null) {
      http_response_code(401);
      echo json_encode(['error' => 'Invalid email or password']);
      exit;
    }
    echo json_encode(['authenticated' => true, 'user' => $user]);
    exit;
  }
  if ($path === '/api/auth/register-admin' && $method === 'POST') {
    $remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';
    $serverAddress = $_SERVER['SERVER_ADDR'] ?? '';
    if (!Auth::isLocalAddress($remoteAddress, $serverAddress)) {
      http_response_code(403);
      echo json_encode(['error' => 'Docker setup: from the project folder run docker compose exec app php bin/create-admin.php, then sign in here.']);
      exit;
    }
    if (!Auth::registrationAvailable($remoteAddress, $serverAddress)) {
      http_response_code(403);
      echo json_encode(['error' => 'An admin account already exists. Please sign in.']);
      exit;
    }
    $fields = ['full_name', 'email', 'password'];
    foreach ($fields as $field) {
      if (!isset($body[$field]) || !is_string($body[$field])) {
        http_response_code(422);
        echo json_encode(['error' => 'All account fields are required']);
        exit;
      }
    }
    $user = Auth::registerFirstAdmin(
      $body['full_name'],
      $body['email'],
      $body['password'],
      $remoteAddress,
      $serverAddress
    );
    if ($user === null) {
      http_response_code(403);
      echo json_encode(['error' => 'First-admin registration is closed']);
      exit;
    }
    http_response_code(201);
    echo json_encode(['authenticated' => true, 'user' => $user]);
    exit;
  }
  if ($path === '/api/auth/logout' && $method === 'POST') {
    Auth::logout();
    echo json_encode(['logged_out' => true]);
    exit;
  }
  $localDevelopment = Auth::localDevelopmentMode();
  $user = $localDevelopment
    ? ['id' => 0, 'full_name' => 'Local Docker', 'email' => '', 'role' => 'admin', 'branch_id' => null]
    : ($path === '/health' ? null : Auth::currentUser());
  if (!$localDevelopment && $path !== '/health') {
    if ($user === null) {
      http_response_code(401);
      echo json_encode(['error' => 'Authentication required']);
      exit;
    }
    if (!Auth::canAccess($user['role'], $path, $method)) {
      http_response_code(403);
      echo json_encode(['error' => 'Your account does not have permission to access this feature']);
      exit;
    }
  }
  if ($userId !== null && $method === 'PUT' && !is_bool($body['is_active'] ?? null)) {
    throw new \InvalidArgumentException('is_active must be a boolean');
  }
  if ($path === '/api/auth/change-password' && $method === 'POST') {
    foreach (['current_password', 'new_password'] as $field) {
      if (!isset($body[$field]) || !is_string($body[$field])) {
        throw new \InvalidArgumentException('Current and new passwords are required');
      }
    }
  }
  $scopeBranchId = $user !== null && $user['role'] !== 'admin' ? (int)$user['branch_id'] : null;
  if ($scopeBranchId !== null) {
    if (in_array($path, ['/api/products', '/api/inventory/low-stock', '/api/reports/daily', '/api/reports/top-products', '/api/sales/recent'], true)) {
      $_GET['branch_id'] = $scopeBranchId;
    }
    if ($path === '/api/sales' && $method === 'POST') {
      $body['branch_id'] = $scopeBranchId;
    }
    if ($path === '/api/purchase-orders' && in_array($method, ['POST', 'PUT'], true)) {
      $body['branch_id'] = $scopeBranchId;
    }
  }
  if ($path === '/api/sales' && $method === 'POST') {
    $body['cashier_id'] = $user !== null && $user['id'] > 0 ? $user['id'] : null;
  }
  $out = match (true) {
    $path === '/health' => ['status' => 'ok'],
    $path === '/api/db-check' => [
      'database' => Database::pdo()->query('SELECT current_database()')->fetchColumn(),
      'tables'   => (int)Database::pdo()->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='public'")->fetchColumn(),
      'products' => (int)Database::pdo()->query('SELECT COUNT(*) FROM products')->fetchColumn(),
      'sales'    => (int)Database::pdo()->query('SELECT COUNT(*) FROM sales')->fetchColumn(),
      'customers'=> (int)Database::pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn(),
    ],
    $path === '/api/branches' && $method === 'GET' => $m->branches($scopeBranchId),
    $path === '/api/branches' && $method === 'POST' => $m->createBranch($body, isset($user['id']) && $user['id'] > 0 ? (int)$user['id'] : null),
    $branchId !== null && $method === 'PUT' => $m->updateBranch($branchId, $body, isset($user['id']) && $user['id'] > 0 ? (int)$user['id'] : null),
    $branchId !== null && $method === 'DELETE' => $m->deleteBranch($branchId, isset($user['id']) && $user['id'] > 0 ? (int)$user['id'] : null),
    $path === '/api/suppliers' && $method === 'GET' => $m->suppliers($user['role'] === 'admin'),
    $path === '/api/suppliers' && $method === 'POST' => $m->createSupplier($body, isset($user['id']) && $user['id'] > 0 ? (int)$user['id'] : null),
    $supplierId !== null && $method === 'PUT' => $m->updateSupplier($supplierId, $body, isset($user['id']) && $user['id'] > 0 ? (int)$user['id'] : null),
    $supplierId !== null && $method === 'DELETE' => $m->deleteSupplier($supplierId, isset($user['id']) && $user['id'] > 0 ? (int)$user['id'] : null),
    $path === '/api/logs' && $method === 'GET' => SystemLog::recent(),
    $path === '/api/auth/change-password' && $method === 'POST' => Auth::changePassword(
      (int)$user['id'],
      $body['current_password'],
      $body['new_password']
    ),
    $path === '/api/categories' => $m->categories(),
    $path === '/api/users' && $method === 'GET' => Auth::users(),
    $path === '/api/users' && $method === 'POST' => Auth::createUser(
      is_string($body['full_name'] ?? null) ? $body['full_name'] : '',
      is_string($body['email'] ?? null) ? $body['email'] : '',
      is_string($body['password'] ?? null) ? $body['password'] : '',
      is_string($body['role'] ?? null) ? $body['role'] : '',
      $body['branch_id'] ?? null
    ),
    $userId !== null && $method === 'PUT' => Auth::updateUser(
      $userId,
      is_string($body['full_name'] ?? null) ? $body['full_name'] : '',
      is_string($body['email'] ?? null) ? $body['email'] : '',
      is_string($body['role'] ?? null) ? $body['role'] : '',
      $body['branch_id'] ?? null,
      $body['is_active'],
      (int)$user['id']
    ),
    $userId !== null && $method === 'DELETE' => Auth::deactivateUser($userId, (int)$user['id']),
    $passwordResetUserId !== null && $method === 'POST' => Auth::resetUserPassword(
      $passwordResetUserId,
      is_string($body['password'] ?? null) ? $body['password'] : ''
    ),
    $path === '/api/products' && $method === 'GET' => $products->index($_GET),
    $path === '/api/products' && $method === 'POST' => $m->createProduct($body),
    $productId !== null && $method === 'GET' => $products->show($productId),
    $productId !== null && $method === 'PUT' => $products->update($productId, $body),
    $productId !== null && $method === 'DELETE' => $products->archive($productId),
    $path === '/api/inventory/low-stock' && $method === 'GET' => $products->lowStock($_GET),
    $path === '/api/sales' && $method === 'POST' => (new SaleController)->create($body),
    $path === '/api/sales/recent' => $m->recentSales($_GET),
    $path === '/api/reports/daily' && $method === 'GET' => (new ReportController)->daily($_GET),
    $path === '/api/reports/top-products' => $m->topProducts($_GET),
    $path === '/api/customers/all' => $m->customers(),
    $path === '/api/customers' && $method === 'GET' => (new CustomerController)->find($_GET),
    $path === '/api/customers' && $method === 'POST' => (new CustomerController)->create($body),
    $customerId !== null && $method === 'GET' => (new CustomerController)->show($customerId),
    $customerId !== null && $method === 'PUT' => (new CustomerController)->update($customerId, $body),
    $customerId !== null && $method === 'DELETE' => (new CustomerController)->delete($customerId),
    $path === '/api/purchase-orders' && $method === 'GET' => $m->purchaseOrders($scopeBranchId),
    $path === '/api/purchase-orders' && $method === 'POST' => (new PurchaseOrderController)->create($body),
    $purchaseOrderId !== null && $method === 'GET' => (new PurchaseOrderController)->show($purchaseOrderId, $scopeBranchId),
    $purchaseOrderId !== null && $method === 'PUT' => (new PurchaseOrderController)->update($purchaseOrderId, $body, $scopeBranchId),
    $purchaseOrderId !== null && $method === 'DELETE' => (new PurchaseOrderController)->delete($purchaseOrderId, $scopeBranchId),
    $path === '/api/purchase-orders/receive' && $method === 'POST' => (new PurchaseOrderController)->receive($body, $scopeBranchId),
    default => throw new \OutOfBoundsException('Not found'),
  };
  if (in_array($path, ['/api/users', '/api/branches', '/api/suppliers'], true) && $method === 'POST') { http_response_code(201); }
  echo json_encode($out);
} catch (\OutOfBoundsException $e) { http_response_code(404); echo json_encode(['error' => $e->getMessage()]);
} catch (\InvalidArgumentException|\DomainException $e) { http_response_code(422); echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
  error_log($e); http_response_code(500);
  try {
    $actorId = isset($user['id']) && (int)$user['id'] > 0 ? (int)$user['id'] : null;
    SystemLog::record('error', 'application.exception', get_class($e) . ': ' . $e->getMessage(), $actorId);
  } catch (\Throwable $loggingError) {
    error_log('Unable to persist application log: ' . $loggingError->getMessage());
  }
  echo json_encode(['error' => 'Server error', 'detail' => getenv('APP_DEBUG') === '1' ? $e->getMessage() : null]);
}