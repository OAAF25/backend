# ONE ABOVE ALL — Backend (PHP + MySQL)

## Setup (running under XAMPP, served from `htdocs/oaa-backend`)

1. In the XAMPP control panel, start **Apache** and **MySQL**.
2. Make sure `mod_rewrite` is enabled and `AllowOverride All` is set for `htdocs` in `httpd.conf` (default XAMPP install already has this) — otherwise `public/.htaccess` won't route API requests.
3. Install Composer dependencies from this folder: `composer install`
4. `cp .env.example .env` and fill in your DB credentials (and Razorpay/Brevo keys when ready)
5. Create the database in phpMyAdmin (http://localhost/phpmyadmin): `CREATE DATABASE oaa_db;`
6. Run migrations: `php database/migrate.php`
7. Seed starter data (admin account + categories + sample products): `php database/seed.php`
8. The API is now live at: **http://localhost/oaa-backend/public/api/...**

Default seeded admin login: `admin@oneaboveall.com` / `ChangeMe123!` — change this immediately after first login.

The frontend's `.env` must point `VITE_API_URL` at `http://localhost/oaa-backend/public/api` to match this location.

## Structure

- `database/migrations/` — one `.sql` file per table, run in order by `database/migrate.php`
- `database/seed.php` — starter data so the site isn't empty after a fresh migrate
- `src/Controllers/` — one controller per resource (Auth, Product, Content, Order, Review)
- `src/Middleware/Auth.php` — session-based auth; customer and admin sessions are kept separate, same as the static demo's `DemoData` module
- `src/Router.php` / `public/index.php` — all requests go through `public/index.php`, which routes to a controller method

`ContentController` deliberately handles categories, gallery items and testimonials through one shared class (a `section` route parameter picks the table) — mirroring the demo's own `CONTENT_KEY` + `renderGenericSection` pattern in `js/admin.js`, rather than three near-identical controllers.
