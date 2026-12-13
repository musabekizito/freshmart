<?php
require __DIR__ . '/../vendor/autoload.php';
use FreshMart\Database;
use FreshMart\Controllers\{ProductController, SaleController, ReportController, CustomerController, PurchaseOrderController, ManagementController};
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
$basePath = basename($scriptName) === 'index.php' ? rtrim(dirname($scriptName), '/.') : '';
if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
  $path = substr($path, strlen($basePath)) ?: '/';
}
if ($path === '/' || $path === '/pos.html') { header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/app.html'); exit; }
header('Content-Type: application/json');
$method = $_SERVER['REQUEST_METHOD'];
$body = json_decode(file_get_contents('php://input'), true) ?? [];
$productId = preg_match('~^/api/products/([1-9][0-9]*)$~', $path, $productMatch) === 1 ? (int)$productMatch[1] : null;
$customerId = preg_match('~^/api/customers/([1-9][0-9]*)$~', $path, $customerMatch) === 1 ? (int)$customerMatch[1] : null;
$purchaseOrderId = preg_match('~^/api/purchase-orders/([1-9][0-9]*)$~', $path, $purchaseOrderMatch) === 1 ? (int)$purchaseOrderMatch[1] : null;
$m = new ManagementController;
try {
  $out = match (true) {
    $path === '/health' => ['status' => 'ok'],
    $path === '/api/db-check' => [
      'database' => Database::pdo()->query('SELECT current_database()')->fetchColumn(),
      'tables'   => (int)Database::pdo()->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='public'")->fetchColumn(),
      'products' => (int)Database::pdo()->query('SELECT COUNT(*) FROM products')->fetchColumn(),
      'sales'    => (int)Database::pdo()->query('SELECT COUNT(*) FROM sales')->fetchColumn(),
      'customers'=> (int)Database::pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn(),
    ],
    $path === '/api/branches' => $m->branches(),
    $path === '/api/categories' => $m->categories(),
    $path === '/api/suppliers' => $m->suppliers(),
    $path === '/api/products' && $method === 'GET' => (new ProductController)->index($_GET),
    $path === '/api/products' && $method === 'POST' => $m->createProduct($body),
    $productId !== null && $method === 'GET' => (new ProductController)->show($productId),
    $productId !== null && $method === 'PUT' => (new ProductController)->update($productId, $body),
    $productId !== null && $method === 'DELETE' => (new ProductController)->archive($productId),
    $path === '/api/inventory/low-stock' && $method === 'GET' => (new ProductController)->lowStock($_GET),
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
    $path === '/api/purchase-orders' && $method === 'GET' => $m->purchaseOrders(),
    $path === '/api/purchase-orders' && $method === 'POST' => (new PurchaseOrderController)->create($body),
    $purchaseOrderId !== null && $method === 'GET' => (new PurchaseOrderController)->show($purchaseOrderId),
    $purchaseOrderId !== null && $method === 'PUT' => (new PurchaseOrderController)->update($purchaseOrderId, $body),
    $purchaseOrderId !== null && $method === 'DELETE' => (new PurchaseOrderController)->delete($purchaseOrderId),
    $path === '/api/purchase-orders/receive' && $method === 'POST' => (new PurchaseOrderController)->receive($body),
    default => throw new \OutOfBoundsException('Not found'),
  };
  echo json_encode($out);
} catch (\OutOfBoundsException $e) { http_response_code(404); echo json_encode(['error' => $e->getMessage()]);
} catch (\InvalidArgumentException|\DomainException $e) { http_response_code(422); echo json_encode(['error' => $e->getMessage()]);
} catch (\Throwable $e) {
  error_log($e); http_response_code(500);
  echo json_encode(['error' => 'Server error', 'detail' => getenv('APP_DEBUG') === '1' ? $e->getMessage() : null]);
}