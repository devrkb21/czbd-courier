<?php

namespace Czbd\CourierChecker;

use Czbd\CourierChecker\Contracts\CourierServiceInterface;
use Illuminate\Support\Facades\Log;

/**
 * Class CourierCheckerManager
 *
 * Core manager class responsible for aggregating delivery statistics
 * from multiple courier services (Steadfast, Pathao, RedX).
 *
 * @package Czbd\CourierChecker
 */
class CourierCheckerManager
{
    /**
     * CourierCheckerManager constructor.
     *
     * Initializes the manager with the required courier service instances.
     *
     * @param CourierServiceInterface $steadfastService Instance of SteadfastService.
     * @param CourierServiceInterface $pathaoService    Instance of PathaoService.
     * @param CourierServiceInterface $redxService      Instance of RedxService.
     */
    public function __construct(
        protected CourierServiceInterface $steadfastService,
        protected CourierServiceInterface $pathaoService,
        protected CourierServiceInterface $redxService,
        protected CourierServiceInterface $paperflyService,
        protected CourierServiceInterface $carrybeeService,
    ) {}

    /**
     * Fetch delivery statistics across all configured couriers and aggregate the results.
     *
     * Couriers are queried one at a time. A concurrent version was tried
     * (see git history) but Guzzle/Laravel's async promise machinery drives
     * chained, multi-step requests (login -> fetch, account failover) via a
     * sequential wait loop under the hood - it only gives real parallelism
     * for flat, single-step requests, not the kind of session-based flows
     * every courier here uses. In testing it was no faster on average and
     * occasionally slower than running sequentially, so it wasn't worth the
     * added complexity and risk. Each service still caches its own
     * session/token internally, which is where the real speedup comes from.
     *
     * @param string $phoneNumber The Bangladeshi mobile number to check.
     * @return array Returns an associative array containing stats for each courier
     *               as well as an overall aggregated summary.
     */
    public function check(string $phoneNumber): array
    {
        $payload = [
            'steadfast' => null,
            'pathao' => null,
            'redx' => null,
            'paperfly' => null,
            'carrybee' => null,
            'aggregate' => [
                'total_success' => 0,
                'total_cancel' => 0,
                'total_deliveries' => 0,
                'success_ratio' => 0,
                'cancel_ratio' => 0,
            ]
        ];

        $services = [
            'steadfast' => $this->steadfastService,
            'pathao' => $this->pathaoService,
            'redx' => $this->redxService,
            'paperfly' => $this->paperflyService,
            'carrybee' => $this->carrybeeService,
        ];

        $totalSuccessCount = 0;
        $totalCancelCount = 0;

        foreach ($services as $key => $service) {
            try {
                $stats = $service->getDeliveryStats($phoneNumber);
                $payload[$key] = $stats;

                if (isset($stats['success'], $stats['cancel']) && is_numeric($stats['success']) && is_numeric($stats['cancel'])) {
                    $totalSuccessCount += (int)$stats['success'];
                    $totalCancelCount += (int)$stats['cancel'];
                }
            } catch (\Exception $e) {
                // Exception messages can carry request URLs or phone numbers,
                // so the log gets a masked copy and the payload never sees it.
                Log::error("CourierChecker: {$key} service failed.", [
                    'exception' => get_class($e),
                    'courier' => $key,
                    'message' => self::maskMessage($e->getMessage()),
                    'phone' => self::maskPhone($phoneNumber),
                    'trace' => self::traceWithoutArguments($e),
                ]);

                $payload[$key] = [
                    'error' => 'Service unavailable or failed to process',
                    'message' => ucfirst($key) . ': service failed',
                ];
            }
        }

        $overallTotal = $totalSuccessCount + $totalCancelCount;

        $payload['aggregate']['total_success'] = $totalSuccessCount;
        $payload['aggregate']['total_cancel'] = $totalCancelCount;
        $payload['aggregate']['total_deliveries'] = $overallTotal;

        if ($overallTotal > 0) {
            $payload['aggregate']['success_ratio'] = round(($totalSuccessCount / $overallTotal) * 100, 2);
            $payload['aggregate']['cancel_ratio'] = round(($totalCancelCount / $overallTotal) * 100, 2);
        }

        return $payload;
    }

    /**
     * Keep only the last two digits so logs can still tell numbers apart
     * without storing the customer's phone number.
     */
    private static function maskPhone(string $phoneNumber): string
    {
        $length = strlen($phoneNumber);
        if ($length <= 2) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', $length - 2) . substr($phoneNumber, -2);
    }

    /**
     * Strip PII from an exception message before logging it: URLs become
     * "[url]" and any run of six or more digits, optionally separated by
     * single spaces, hyphens or dots (e.g. "017 1234 5678"), keeps only its
     * last two digits. Separators are kept so the shape stays readable.
     */
    private static function maskMessage(string $message): string
    {
        $message = preg_replace('~\b[a-z][a-z0-9+.-]*://\S+~i', '[url]', $message) ?? '[unprintable message]';

        return preg_replace_callback(
            '/\d(?:[ .-]?\d){5,}/',
            static fn (array $match): string => self::maskDigits($match[0]),
            $message
        ) ?? '[unprintable message]';
    }

    /**
     * Replace every digit except the last two with "*", leaving any
     * separators in place.
     */
    private static function maskDigits(string $value): string
    {
        $keep = 2;
        $masked = '';
        for ($i = strlen($value) - 1; $i >= 0; $i--) {
            $char = $value[$i];
            if (ctype_digit($char)) {
                $masked = ($keep-- > 0 ? $char : '*') . $masked;
            } else {
                $masked = $char . $masked;
            }
        }

        return $masked;
    }

    /**
     * Render a stack trace like getTraceAsString() but without call
     * arguments, which would otherwise include the phone number whenever
     * zend.exception_ignore_args is off.
     */
    private static function traceWithoutArguments(\Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $i => $frame) {
            $location = isset($frame['file'])
                ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')'
                : '[internal function]';
            $call = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '') . '()';
            $lines[] = "#{$i} {$location}: {$call}";
        }
        $lines[] = '#' . count($lines) . ' {main}';

        return implode("\n", $lines);
    }
}
