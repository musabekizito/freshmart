# FreshMart

## Docker
Copy `.env.example` to `.env`, set the database credentials, then run `docker compose up -d --build`. The local Docker Compose override keeps login enabled. Before the first sign-in, create the initial admin account with `docker compose exec app php bin/create-admin.php`; the command prompts for the admin details and hides the password entry. Then open `http://localhost:8080/` and sign in. Run the same command later to reset the admin password. Do not deploy using `docker-compose.override.yml`; use the production configuration.
App: http://localhost:8080/ | API: `/api/products`, `/api/products/{id}`, `/api/sales`, `/api/reports/daily` | Tests: `docker compose --profile test run --rm test`

Products can be edited with `PUT /api/products/{id}`. `DELETE /api/products/{id}` archives a product, keeping existing sales and stock history intact.

`POST /api/products` stores the product's SKU, name, prices, optional category, and optional supplier, then creates an inventory row for every branch. Any opening quantity is assigned to the selected branch and recorded as an `adjustment` stock movement. SKU duplicates and missing PostgreSQL permissions are reported separately.

Customers can be updated with `PUT /api/customers/{id}` and deleted with `DELETE /api/customers/{id}`. A customer with sales or loyalty history cannot be deleted.

Purchase orders can be viewed and updated with `GET` and `PUT /api/purchase-orders/{id}`. Updates can set `pending`, `ordered`, or `cancelled`; only the receive action can set `received`, so stock is never marked received without updating inventory and stock movements. Unreceived orders can be deleted with `DELETE /api/purchase-orders/{id}`; received orders are protected to preserve stock history.

## XAMPP
Run `composer install`, copy `.env.example` to `.env`, and set `DB_HOST=localhost` plus the database name, user, and password configured in PostgreSQL. Open `http://localhost/freshmart/public/`. The project reads `.env` for local Apache use; the root `.htaccess` blocks web access to that file.

After creating the database schema and seed data, open FreshMart from the server itself at `http://localhost/freshmart/public/` and use the login page's **Create the first admin account** link. This one-time setup is available only from the server computer and closes after an admin is created. If local setup is unavailable (for example, in Docker or Kubernetes), run `php bin/create-admin.php` directly on the app server; its password prompt is hidden.

Admins can create accounts from **User Accounts**, assign a role and branch, and set a password of at least 12 characters. Active admins have full access; managers have operational access for their assigned branch; cashiers can use point-of-sale and customer functions; and storekeepers can view inventory and manage purchase orders, including receiving stock, for their assigned branch. The API enforces these role and branch restrictions. Product catalogue and customer records are shared across branches in the current database schema.

Admins can add and edit branches from **Branches**. A branch can only be permanently deleted when it has no assigned staff, sales, orders, stock movements, or non-zero inventory; at least one branch must remain. Branch changes and unexpected application errors appear in the admin-only **System Logs** screen, which shows the latest 200 entries.

Admins can add, update, and delete suppliers from **Suppliers**. Suppliers already assigned to products or purchase orders are protected from deletion. Assign a supplier to a product using the **Supplier** field in the product form.

Fresh databases create the application log table automatically. For an existing database, apply `database/03_system_logs.sql` as the schema owner, then grant the app role access to the new table and sequence:

```sql
GRANT SELECT, INSERT ON system_logs TO freshmart;
GRANT USAGE, SELECT ON SEQUENCE system_logs_id_seq TO freshmart;
```

Replace `freshmart` with the configured `DB_USER` if it differs.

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
# Restart kubernet 
1. minikube start -p freshmart --driver=docker
2. minikube status -p freshmart
   kubectl config use-context freshmart
   kubectl get nodes
   kubectl get pods -n freshmart
3. docker exec jenkins sh -c "getent hosts freshmart"
   docker exec jenkins sh -c "curl --cacert /tmp/minikube-ca.crt -sS -o /dev/null -w 'Minikube API HTTP: %{http_code}\n' https://freshmart:8443/readyz"
   docker exec jenkins sh -c "KUBECONFIG=/tmp/jenkins-kubeconfig.yaml kubectl get nodes"
4. kubectl port-forward --address 0.0.0.0 -n freshmart svc/freshmart-app 8083:80 

# Credentials
=========Admin==========
Username: Admin
Email: admin@freshmart.rw
Password: FreshMart@2026Secure!

========Cashier=========
Username: Cashier
Email: cashier@gmail.com
Password: FreshMart@2026Secure!

========Storekeeper=========
Username: Storekeeper
Email: storekeeper@gmail.com
Password: FreshMart@2026Secure!

======Manager=======

Username: Manager
Email: manager@gmail.com
Password: FreshMart@2026Secure!
<!-- GitHub webhook test: December 23, 2026 -->
