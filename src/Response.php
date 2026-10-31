<?php
namespace App;

class Response
{
    public static function json($data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }

    public static function ok($data = []): void
    {
        self::json(array_merge(['ok' => true], is_array($data) ? $data : ['data' => $data]));
    }

    public static function error(string $message, int $status = 400): void
    {
        self::json(['ok' => false, 'error' => $message], $status);
    }
}
