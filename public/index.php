<?php
/**
 * Front controller — every request hits this file (see .htaccess),
 * which loads env/config, sets CORS for the React dev server, and
 * hands off to the Router.
 */
// Locally (XAMPP), vendor/.env sit one level above public/. On hosts that
// only expose a single web root (no folder above it to place them in —
// e.g. InfinityFree), they sit right next to this file instead. Support
// both without needing two different codebases.
$root = file_exists(__DIR__ . '/../vendor/autoload.php') ? __DIR__ . '/..' : __DIR__;

require $root . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->load();

// Outside local dev, never let PHP echo errors/stack traces into the HTTP
// response — that leaks file paths and internals to anyone who triggers
// one. Errors still get logged server-side either way. Local dev keeps
// on-screen errors since that's genuinely useful while building.
if (($_ENV['APP_ENV'] ?? 'local') !== 'local') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);

    // Force HTTPS in production. Checks both the direct connection and the
    // X-Forwarded-Proto header, since most real hosts put this app behind
    // a reverse proxy/load balancer that terminates TLS before PHP ever
    // sees the request — $_SERVER['HTTPS'] alone would be wrong there.
    $isHttps = ($_SERVER['HTTPS'] ?? '') === 'on'
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    if (!$isHttps) {
        $host = $_SERVER['HTTP_HOST'] ?? '';
        header("Location: https://{$host}{$_SERVER['REQUEST_URI']}", true, 301);
        exit;
    }
}

use App\Router;
use App\Controllers\AuthController;
use App\Controllers\ProductController;
use App\Controllers\ContentController;
use App\Controllers\OrderController;
use App\Controllers\ReviewController;
use App\Controllers\UploadController;
use App\Controllers\SecurityController;
use App\Controllers\ReturnController;
use App\Controllers\ContactController;
use App\Controllers\AddressController;
use App\Middleware\Csrf;

$allowedOrigin = $_ENV['FRONTEND_URL'] ?? 'http://localhost:5173';
header("Access-Control-Allow-Origin: {$allowedOrigin}");
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');

// Baseline security headers on every response.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'none'");
if (($_ENV['APP_ENV'] ?? 'local') !== 'local') {
    // Only meaningful (and only sent) once this is actually served over
    // HTTPS — browsers ignore it on plain HTTP, which local dev always is.
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Every state-changing request must carry this session's CSRF token (see
// Middleware\Csrf) — checked once here instead of per-controller so no
// route can accidentally be left unprotected. The one deliberate
// exception is the Razorpay webhook: it's Razorpay's own servers calling
// us directly, not a browser, so there's no session or CSRF token to send
// in the first place — that endpoint verifies trust its own way, via the
// request's HMAC signature instead (see OrderController::webhook()).
$path = strtok($_SERVER['REQUEST_URI'], '?');
$isWebhook = str_ends_with($path, '/api/webhooks/razorpay');
if (!$isWebhook && in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
    Csrf::verify();
}

$router = new Router();

// Auth — one login/session for everyone; role ('user'/'admin') on the user decides access
$router->get('/api/auth/csrf-token', [AuthController::class, 'csrfToken']);
$router->post('/api/auth/signup', [AuthController::class, 'signup']);
$router->post('/api/auth/verify-email', [AuthController::class, 'verifyEmail']);
$router->post('/api/auth/resend-otp', [AuthController::class, 'resendOtp']);
$router->post('/api/auth/login', [AuthController::class, 'login']);
$router->post('/api/auth/logout', [AuthController::class, 'logout']);
$router->get('/api/auth/me', [AuthController::class, 'me']);

// Public catalog + homepage content
$router->get('/api/products', [ProductController::class, 'index']);
$router->get('/api/products/{id}', [ProductController::class, 'show']);
$router->get('/api/content/{section}', [ContentController::class, 'index']);
$router->get('/api/featured', [ContentController::class, 'featuredIndex']);
$router->get('/api/reviews', [ReviewController::class, 'index']);
$router->post('/api/reviews', [ReviewController::class, 'store']);
$router->post('/api/contact', [ContactController::class, 'store']);
$router->get('/api/promo/first100', [OrderController::class, 'promoStatus']);
$router->post('/api/shipping/quote', [OrderController::class, 'quoteShipping']);

// Razorpay webhook — server-to-server, verified via signature, not session/CSRF
$router->post('/api/webhooks/razorpay', [OrderController::class, 'webhook']);

// Customer orders
$router->post('/api/payments/razorpay/order', [OrderController::class, 'createRazorpayOrder']);
$router->post('/api/orders', [OrderController::class, 'store']);
$router->get('/api/orders', [OrderController::class, 'myOrders']);
$router->get('/api/orders/{id}', [OrderController::class, 'myOrder']);
$router->put('/api/orders/{id}/cancel', [OrderController::class, 'myCancel']);
$router->post('/api/orders/{code}/returns', [ReturnController::class, 'store']);
$router->get('/api/orders/{code}/returns', [ReturnController::class, 'myList']);
$router->get('/api/orders/{code}/delhivery-tracking', [OrderController::class, 'myTrackDelhivery']);
$router->post('/api/uploads/return-photo', [UploadController::class, 'customerStore']);
$router->get('/api/addresses', [AddressController::class, 'index']);
$router->post('/api/addresses', [AddressController::class, 'store']);
$router->put('/api/addresses/{id}', [AddressController::class, 'update']);
$router->delete('/api/addresses/{id}', [AddressController::class, 'destroy']);
$router->put('/api/addresses/{id}/default', [AddressController::class, 'makeDefault']);

// Admin: products
$router->get('/api/admin/products', [ProductController::class, 'adminIndex']);
$router->post('/api/admin/products', [ProductController::class, 'store']);
$router->put('/api/admin/products/{id}', [ProductController::class, 'update']);
$router->put('/api/admin/products/{id}/visibility', [ProductController::class, 'setVisibility']);
$router->delete('/api/admin/products/{id}', [ProductController::class, 'destroy']);

// Admin: image uploads (products / categories / gallery)
$router->post('/api/admin/upload', [UploadController::class, 'store']);

// Admin: homepage content (categories / gallery / testimonials)
$router->get('/api/admin/content/{section}', [ContentController::class, 'adminIndex']);
$router->post('/api/admin/content/{section}', [ContentController::class, 'store']);
$router->put('/api/admin/content/{section}/{id}', [ContentController::class, 'update']);
$router->delete('/api/admin/content/{section}/{id}', [ContentController::class, 'destroy']);
$router->put('/api/admin/featured', [ContentController::class, 'saveFeatured']);

// Admin: orders + sales
$router->get('/api/admin/orders', [OrderController::class, 'adminIndex']);
$router->get('/api/admin/orders/{id}', [OrderController::class, 'show']);
$router->put('/api/admin/orders/{id}/advance', [OrderController::class, 'advance']);
$router->put('/api/admin/orders/{id}/confirm-delivery', [OrderController::class, 'confirmDelivery']);
$router->put('/api/admin/orders/{id}/cancel', [OrderController::class, 'cancel']);
$router->put('/api/admin/orders/{id}/retry-refund', [OrderController::class, 'retryRefund']);
$router->put('/api/admin/orders/{id}/restore', [OrderController::class, 'restore']);
$router->put('/api/admin/orders/{id}/ship-delhivery', [OrderController::class, 'shipDelhivery']);
$router->get('/api/admin/orders/{id}/delhivery-tracking', [OrderController::class, 'trackDelhivery']);
$router->get('/api/admin/sales', [OrderController::class, 'salesStats']);

// Admin: security event log
$router->get('/api/admin/security-events', [SecurityController::class, 'index']);

// Admin: returns/exchanges
$router->get('/api/admin/returns', [ReturnController::class, 'adminIndex']);
$router->put('/api/admin/returns/{id}', [ReturnController::class, 'adminUpdate']);

// Admin: reviews
$router->get('/api/admin/reviews', [ReviewController::class, 'adminIndex']);
$router->post('/api/admin/reviews', [ReviewController::class, 'adminStore']);
$router->put('/api/admin/reviews/{id}', [ReviewController::class, 'update']);
$router->delete('/api/admin/reviews/{id}', [ReviewController::class, 'destroy']);

$router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
