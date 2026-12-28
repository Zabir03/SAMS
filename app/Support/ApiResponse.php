<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Response;

/**
 * The one place the API response envelope is defined.
 *
 * Every endpoint returns the same shape, so a client never has to guess:
 *   { success, message, data, meta?, errors?, request_id }
 */
final class ApiResponse
{
    public static function success(mixed $data = null, string $message = 'OK',
                                   array $meta = [], int $status = 200): Response
    {
        $body = [
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ];

        if ($data instanceof Paginator) {
            $body['data'] = $data->items;
            $body['meta'] = $data->meta();
        } elseif ($meta !== []) {
            $body['meta'] = $meta;
        }

        return Response::json($body, $status);
    }

    public static function created(mixed $data, string $message = 'Created successfully'): Response
    {
        return self::success($data, $message, [], 201);
    }

    public static function noContent(): Response
    {
        return new Response('', 204);
    }

    /**
     * @param array<string,array<string>> $errors Field-keyed messages
     */
    public static function error(string $message, int $status = 400, array $errors = []): Response
    {
        return Response::json([
            'success' => false,
            'message' => $message,
            'data'    => null,
            'errors'  => (object) $errors,
        ], $status);
    }
}
