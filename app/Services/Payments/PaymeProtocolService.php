<?php

namespace App\Services\Payments;

use Illuminate\Support\Facades\Log;
use Throwable;

class PaymeProtocolService
{
    public function __construct(private readonly PaymeTopUpService $payments) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{jsonrpc: string, id: mixed, result: mixed, error: ?array<string, mixed>}
     */
    public function handle(array $payload, bool $authorized): array
    {
        $requestId = $payload['id'] ?? null;

        if (! $authorized) {
            return $this->response(
                $requestId,
                null,
                (new PaymeProtocolException(-32504, 'Insufficient privilege to perform this method.'))->toArray(),
            );
        }

        if (
            ! array_key_exists('id', $payload)
            || (! is_int($payload['id']) && ! is_string($payload['id']))
            || ! is_string($payload['method'] ?? null)
            || (isset($payload['jsonrpc']) && $payload['jsonrpc'] !== '2.0')
            || (isset($payload['params']) && ! is_array($payload['params']))
        ) {
            return $this->response(
                $requestId,
                null,
                (new PaymeProtocolException(-32600, 'Invalid JSON-RPC object.'))->toArray(),
            );
        }

        $method = $payload['method'];
        $params = $payload['params'] ?? [];

        try {
            $result = match ($method) {
                'CheckPerformTransaction' => $this->checkPerformTransaction($params),
                'CreateTransaction' => $this->payments->createTransaction($this->createParams($params)),
                'PerformTransaction' => $this->payments->performTransaction($this->requiredString($params, 'id')),
                'CancelTransaction' => $this->payments->cancelTransaction(
                    $this->requiredString($params, 'id'),
                    $this->cancelReason($params),
                ),
                'CheckTransaction' => $this->payments->checkTransaction($this->requiredString($params, 'id')),
                'GetStatement' => $this->payments->statement(
                    $this->requiredInteger($params, 'from'),
                    $this->requiredInteger($params, 'to'),
                ),
                default => throw new PaymeProtocolException(-32601, 'Method not found.', $method),
            };

            return $this->response($requestId, $result, null);
        } catch (PaymeProtocolException $exception) {
            return $this->response($requestId, null, $exception->toArray());
        } catch (Throwable $exception) {
            Log::error('Payme Merchant API request failed.', [
                'method' => $method,
                'request_id' => $requestId,
                'exception' => $exception::class,
            ]);

            return $this->response(
                $requestId,
                null,
                (new PaymeProtocolException(-32400, 'Internal system error.'))->toArray(),
            );
        }
    }

    /** @param array<string, mixed> $params
     * @return array{allow: bool}
     */
    private function checkPerformTransaction(array $params): array
    {
        $account = $params['account'] ?? null;

        if (! is_array($account)) {
            throw new PaymeProtocolException(-31050, 'Invalid account.', 'account');
        }

        $this->payments->checkOrder(
            $this->accountOrderId($account),
            $this->requiredInteger($params, 'amount'),
        );

        return ['allow' => true];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{id: string, time: int, amount: int, account: array{order_id: string}}
     */
    private function createParams(array $params): array
    {
        $account = $params['account'] ?? null;

        if (! is_array($account)) {
            throw new PaymeProtocolException(-31050, 'Invalid account.', 'account');
        }

        $id = $this->requiredString($params, 'id');

        if (mb_strlen($id) > 24) {
            throw new PaymeProtocolException(-32602, 'Invalid transaction id.', 'id');
        }

        $time = $this->requiredInteger($params, 'time');
        $amount = $this->requiredInteger($params, 'amount');

        if ($time <= 0 || strlen((string) $time) !== 13) {
            throw new PaymeProtocolException(-32602, 'Invalid transaction time.', 'time');
        }

        if ($amount <= 0) {
            throw new PaymeProtocolException(-31001, 'Invalid payment amount.', 'amount');
        }

        return [
            'id' => $id,
            'time' => $time,
            'amount' => $amount,
            'account' => [
                'order_id' => $this->accountOrderId($account),
            ],
        ];
    }

    /** @param array<string, mixed> $account */
    private function accountOrderId(array $account): string
    {
        $orderId = $account['order_id'] ?? null;

        if (! is_string($orderId) || trim($orderId) === '') {
            throw new PaymeProtocolException(
                -31050,
                [
                    'ru' => 'Неверный номер заказа.',
                    'uz' => 'Buyurtma raqami noto‘g‘ri.',
                    'en' => 'Invalid order reference.',
                ],
                'order_id',
            );
        }

        return trim($orderId);
    }

    /** @param array<string, mixed> $params */
    private function requiredString(array $params, string $key): string
    {
        $value = $params[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new PaymeProtocolException(-32602, "Missing or invalid {$key} parameter.", $key);
        }

        return trim($value);
    }

    /** @param array<string, mixed> $params */
    private function requiredInteger(array $params, string $key): int
    {
        $value = $params[$key] ?? null;

        if ((! is_int($value) && ! (is_string($value) && ctype_digit($value))) || (string) $value === '') {
            throw new PaymeProtocolException(-32602, "Missing or invalid {$key} parameter.", $key);
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT);

        if (! is_int($integer)) {
            throw new PaymeProtocolException(-32602, "Missing or invalid {$key} parameter.", $key);
        }

        return $integer;
    }

    /** @param array<string, mixed> $params */
    private function cancelReason(array $params): int
    {
        $reason = $this->requiredInteger($params, 'reason');

        if (! in_array($reason, [1, 2, 3, 4, 5, 10], true)) {
            throw new PaymeProtocolException(-32602, 'Invalid cancellation reason.', 'reason');
        }

        return $reason;
    }

    /** @return array{jsonrpc: string, id: mixed, result: mixed, error: ?array<string, mixed>} */
    private function response(mixed $id, mixed $result, ?array $error): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
            'error' => $error,
        ];
    }
}
