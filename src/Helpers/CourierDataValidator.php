<?php

namespace Czbd\CourierChecker\Helpers;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * Class CourierDataValidator
 *
 * Provides helper methods for environment, configuration, and phone number validation.
 * Centralizes common checks used across different courier service classes.
 *
 * @package Czbd\CourierChecker\Helpers
 */
class CourierDataValidator
{
    /**
     * Validates whether the given string is a proper Bangladeshi mobile number.
     *
     * @param string $mobileNumber
     * @throws InvalidArgumentException
     */
    public static function checkBdMobile(string $mobileNumber): void
    {
        $validation = Validator::make(
            ['mobile' => $mobileNumber],
            [
                'mobile' => [
                    'required',
                    'regex:/^01[3-9][0-9]{8}$/'
                ]
            ],
            [
                'mobile.regex' => 'The provided phone number is invalid. Please format it locally (e.g., 01*********) without +88.'
            ]
        );

        if ($validation->fails()) {
            throw new InvalidArgumentException($validation->errors()->first('mobile'));
        }
    }

    /**
     * Parse comma or newline separated values into a clean array.
     *
     * @param mixed $value
     * @return array<int, string>
     */
    public static function parseList(mixed $value): array
    {
        if (is_array($value)) {
            $items = $value;
        } else {
            $raw = trim((string)($value ?? ''));
            if ($raw === '') {
                return [];
            }

            $items = preg_split('/[\r\n,]+/', $raw) ?: [];
        }

        $normalized = [];
        foreach ($items as $item) {
            $entry = trim((string)$item);
            if ($entry !== '') {
                $normalized[] = $entry;
            }
        }

        return $normalized;
    }

    /**
     * Build a credential pool from a single comma/newline-separated string
     * per field. The first entry in each list is the primary account; any
     * further entries are tried, in order, as failover accounts.
     *
     * @param string $courier
     * @param array<string, mixed> $listCredentials
     * @return array<int, array<string, string>>
     */
    public static function buildCredentialPool(string $courier, array $listCredentials): array
    {
        $fields = array_keys($listCredentials);

        if ($fields === []) {
            throw new InvalidArgumentException(sprintf('No credential fields defined for %s.', $courier));
        }

        $parsedLists = [];
        $listCount = 0;
        foreach ($fields as $field) {
            $parsedLists[$field] = self::parseList($listCredentials[$field] ?? '');
            $listCount = max($listCount, count($parsedLists[$field]));
        }

        if ($listCount === 0) {
            throw new InvalidArgumentException(sprintf(
                'No valid credentials configured for %s. Set at least one account.',
                $courier
            ));
        }

        foreach ($fields as $field) {
            $count = count($parsedLists[$field]);
            if ($count !== $listCount) {
                throw new InvalidArgumentException(sprintf(
                    '%s account lists are misaligned for field %s. Ensure each list has the same number of values.',
                    $courier,
                    $field
                ));
            }
        }

        $pool = [];
        for ($i = 0; $i < $listCount; $i++) {
            $row = [];
            foreach ($fields as $field) {
                $value = trim((string)$parsedLists[$field][$i]);
                if ($value === '') {
                    throw new InvalidArgumentException(sprintf(
                        '%s account list contains empty value at position %d for field %s.',
                        $courier,
                        $i + 1,
                        $field
                    ));
                }

                $row[$field] = $value;
            }

            $pool[] = $row;
        }

        // Dedup exact-duplicate rows while preserving order.
        $uniquePool = [];
        foreach ($pool as $credential) {
            $uniquePool[implode('|', $credential)] = $credential;
        }

        return array_values($uniquePool);
    }

    /**
     * Parse yes/no config flag. Empty behaves like no.
     */
    protected static function parseYesNoFlag(string $configKey): bool
    {
        $raw = strtolower(trim((string) config($configKey, 'no')));

        if ($raw === '' || $raw === 'no') {
            return false;
        }

        if ($raw === 'yes') {
            return true;
        }

        throw new InvalidArgumentException(sprintf(
            'Invalid value for %s. Allowed values are yes or no.',
            $configKey
        ));
    }

    /**
     * Resolve proxy for a courier using yes/no flags and shared address.
     */
    public static function resolveCourierProxy(string $courier): ?string
    {
        $address = trim((string) config('courier-checker.proxy.address', ''));
        if ($address === '') {
            return null;
        }

        $globalEnabled = self::parseYesNoFlag('courier-checker.proxy.all');
        $specificEnabled = self::parseYesNoFlag("courier-checker.proxy.{$courier}");

        if ($globalEnabled || $specificEnabled) {
            return $address;
        }

        return null;
    }

    /**
     * Return HTTP client proxy options for both HTTP and HTTPS.
     */
    public static function proxyOptions(?string $proxy): array
    {
        $value = trim((string)$proxy);
        if ($value === '') {
            return [];
        }

        return [
            'proxy' => [
                'http' => $value,
                'https' => $value,
            ],
        ];
    }

    /**
     * Human-readable kinds for the cURL error codes a courier call is
     * likely to hit. Unknown codes fall back to "connection error".
     *
     * @var array<int, string>
     */
    private const CURL_ERROR_KINDS = [
        5 => 'could not resolve proxy',
        6 => 'could not resolve host',
        7 => 'could not connect',
        28 => 'timed out',
        35 => 'TLS handshake failed',
        47 => 'too many redirects',
        52 => 'empty reply',
        55 => 'send failed',
        56 => 'receive failed',
        60 => 'TLS certificate problem',
    ];

    /**
     * Unwrap the value an async Laravel HTTP request promise resolved with.
     *
     * When the transport fails (DNS, refused connection, timeout), Laravel
     * resolves the async promise with the exception (ConnectionException;
     * Guzzle's ConnectException on Laravel 8) instead of rejecting it.
     * Rethrowing here turns that into a rejection, so the caller's
     * otherwise() reports the failure rather than calling Response methods
     * on an exception object.
     *
     * The raw message is never passed on: Guzzle appends the full request
     * URL to cURL errors, and several courier URLs carry the customer's
     * phone number. The rethrown message holds only the courier name, the
     * error kind and the cURL code; the original exception is kept as the
     * previous one. A non-transport Throwable is reported as
     * "<Courier>: unexpected client error" with the same exception class,
     * so otherwise() handlers and account failover behave the same.
     *
     * @param mixed  $result  Value the async request promise resolved with.
     * @param string $courier Courier name used in the error message.
     * @return Response
     * @throws ConnectionException When the promise resolved with an exception.
     */
    public static function ensureResponse(mixed $result, string $courier): Response
    {
        if ($result instanceof \Throwable) {
            $message = self::isTransportError($result)
                ? self::describeTransportError($courier, $result)
                : "{$courier}: unexpected client error";

            throw new ConnectionException($message, 0, $result);
        }

        if (!$result instanceof Response) {
            throw new \UnexpectedValueException('Unexpected async HTTP result: ' . get_debug_type($result));
        }

        return $result;
    }

    /**
     * Transport-level failures: Laravel's ConnectionException and any
     * Guzzle exception (ConnectException, TooManyRedirectsException, ...).
     * Anything else (a handler or middleware bug) is not a connection
     * problem and must not be reported as one.
     */
    private static function isTransportError(\Throwable $error): bool
    {
        return $error instanceof ConnectionException || $error instanceof GuzzleException;
    }

    /**
     * Build a PII-free description of a transport failure, e.g.
     * "Steadfast: timed out (cURL error 28)".
     */
    public static function describeTransportError(string $courier, \Throwable $error): string
    {
        $code = self::curlErrorCode($error);

        if ($code === null) {
            return "{$courier}: connection error";
        }

        $kind = self::CURL_ERROR_KINDS[$code] ?? 'connection error';

        return "{$courier}: {$kind} (cURL error {$code})";
    }

    /**
     * Find the cURL error code in the exception chain: Guzzle's handler
     * context errno first, then the "cURL error N:" message prefix.
     * Code 0 (CURLE_OK) is not an error code and is skipped.
     */
    private static function curlErrorCode(\Throwable $error): ?int
    {
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            if (method_exists($current, 'getHandlerContext')) {
                $errno = $current->getHandlerContext()['errno'] ?? null;
                // errno 0 means "no cURL error"; keep looking instead of reporting it.
                if (is_numeric($errno) && (int) $errno > 0) {
                    return (int) $errno;
                }
            }
        }

        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            if (preg_match('/\bcURL error ([1-9]\d*)\b/', $current->getMessage(), $match)) {
                return (int) $match[1];
            }
        }

        return null;
    }
}
