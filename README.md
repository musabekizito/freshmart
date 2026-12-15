# FreshMart

## Docker
Copy `.env.example` to `.env`, set the database credentials, and set `ADMIN_SETUP_KEY` to a private 64-character value generated with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. Run `docker compose up -d --build`, then use the login page's **Create the first admin account** link and enter that key. Registration closes as soon as the first admin is created; remove the key from `.env` afterward. `docker compose exec app php bin/create-admin.php` remains available for terminal-based creation or resetting.
App: http://localhost:8080/ | API: `/api/products`, `/api/products/{id}`, `/api/sales`, `/api/reports/daily` | Tests: `docker compose --profile test run --rm test`

Products can be edited with `PUT /api/products/{id}`. `DELETE /api/products/{id}` archives a product, keeping existing sales and stock history intact.

`POST /api/products` stores the product's SKU, name, prices, optional category, and optional supplier, then creates an inventory row for every branch. Any opening quantity is assigned to the selected branch and recorded as an `adjustment` stock movement. SKU duplicates and missing PostgreSQL permissions are reported separately.

Customers can be updated with `PUT /api/customers/{id}` and deleted with `DELETE /api/customers/{id}`. A customer with sales or loyalty history cannot be deleted.

Purchase orders can be viewed and updated with `GET` and `PUT /api/purchase-orders/{id}`. Updates can set `pending`, `ordered`, or `cancelled`; only the receive action can set `received`, so stock is never marked received without updating inventory and stock movements. Unreceived orders can be deleted with `DELETE /api/purchase-orders/{id}`; received orders are protected to preserve stock history.

## XAMPP
Run `composer install`, copy `.env.example` to `.env`, and set `DB_HOST=localhost` plus the database name, user, and password configured in PostgreSQL. Open `http://localhost/freshmart/public/`. The project reads `.env` for local Apache use; the root `.htaccess` blocks web access to that file.

After creating the database schema and seed data, set `ADMIN_SETUP_KEY` in `.env` to a private 64-character value generated with:

```powershell
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Use the login page's **Create the first admin account** link and enter that key. Registration closes after the first admin is created; remove the key from `.env` afterward. For terminal-based creation or resetting, run `php bin/create-admin.php`; its password prompt is hidden. Only active accounts with the `admin` role can sign in, and all application APIs require that administrator session.

If PostgreSQL reports `permission denied for table branches`, connect to `DB_NAME` as the table owner/admin (the current local owner is `postgres`) and grant the app role (the current local role is `freshmart`; replace it if `DB_USER` differs):

```sql
GRANT USAGE ON SCHEMA public TO freshmart;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO freshmart;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO freshmart;
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
  GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO freshmart;
ALTER DEFAULT PRIVILEGES FOR ROLE postgres IN SCHEMA public
  GRANT USAGE, SELECT ON SEQUENCES TO freshmart;
```
