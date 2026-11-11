<?php
namespace App\Controllers;

use App\Response;
use App\Middleware\Auth;
use App\Middleware\RateLimiter;

/**
 * Handles image uploads — admin uploads for products/categories/gallery,
 * and customer uploads for return/exchange evidence photos. Files are
 * saved under the backend's own public/uploads — not the frontend's — so
 * this keeps working after a real deployment, where the frontend is a
 * one-time static build and can't receive new files at runtime. Apache
 * serves anything under public/ as a static file directly (see
 * .htaccess's `!-f` condition), so no extra routing is needed.
 */
class UploadController
{
    private const ALLOWED_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];
    private const MAX_BYTES = 5 * 1024 * 1024; // 5MB

    private function save(): void
    {
        if (empty($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            Response::error('Please choose an image to upload.');
        }

        $file = $_FILES['image'];
        if ($file['size'] > self::MAX_BYTES) {
            Response::error('Image is too large — please keep it under 5MB.');
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!isset(self::ALLOWED_MIME[$mime])) {
            Response::error('Please upload a JPG, PNG, WEBP or GIF image.');
        }

        $dir = __DIR__ . '/../../public/uploads';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $filename = bin2hex(random_bytes(12)) . '.' . self::ALLOWED_MIME[$mime];
        $destination = $dir . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            Response::error('Could not save the uploaded image. Please try again.', 500);
        }

        $baseUrl = rtrim($_ENV['APP_URL'] ?? '', '/');
        Response::ok(['url' => "{$baseUrl}/uploads/{$filename}"]);
    }

    /** POST /api/admin/upload — multipart form field "image" */
    public function store(): void
    {
        Auth::requireAdmin();
        $this->save();
    }

    /** POST /api/uploads/return-photo — any logged-in customer, for return/exchange evidence photos */
    public function customerStore(): void
    {
        Auth::requireUser();
        $rlKey = RateLimiter::clientKey('return-photo-upload');
        RateLimiter::check($rlKey, 20, 3600);
        RateLimiter::hit($rlKey);
        $this->save();
    }
}
