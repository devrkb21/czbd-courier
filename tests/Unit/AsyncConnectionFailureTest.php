<?php

namespace Czbd\CourierChecker\Tests\Unit;

use Czbd\CourierChecker\Services\CarrybeeService;
use Czbd\CourierChecker\Services\PaperflyService;
use Czbd\CourierChecker\Services\PathaoService;
use Czbd\CourierChecker\Services\RedxService;
use Czbd\CourierChecker\Services\SteadfastService;
use Czbd\CourierChecker\Tests\TestCase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;

/**
 * Laravel resolves (not rejects) an async request promise with a
 * ConnectionException when the transport fails. Every courier must surface
 * that real error instead of crashing on ->body() / ->successful().
 */
class AsyncConnectionFailureTest extends TestCase
{
    private const CONN_ERROR = 'cURL error 7: Failed to connect to courier host';

    private function assertRealConnectionError(array $result): void
    {
        Assert::assertArrayHasKey('error', $result);
        Assert::assertArrayHasKey('message', $result, json_encode($result));
        Assert::assertSame(self::CONN_ERROR, $result['message']);
        Assert::assertStringNotContainsString('undefined method', $result['message']);
    }

    public function test_steadfast_login_page_connection_failure_returns_real_error(): void
    {
        Http::fake(['*' => Http::failedConnection(self::CONN_ERROR)]);

        $this->assertRealConnectionError((new SteadfastService())->getDeliveryStats('01711111111'));
    }

    public function test_pathao_login_connection_failure_returns_real_error(): void
    {
        Http::fake(['*' => Http::failedConnection(self::CONN_ERROR)]);

        $this->assertRealConnectionError((new PathaoService())->getDeliveryStats('01711111111'));
    }

    public function test_redx_login_connection_failure_returns_real_error(): void
    {
        Http::fake(['*' => Http::failedConnection(self::CONN_ERROR)]);

        $this->assertRealConnectionError((new RedxService())->getDeliveryStats('01711111111'));
    }

    public function test_paperfly_login_connection_failure_returns_real_error(): void
    {
        Config::set('courier-checker.paperfly.users', 'paperfly_user');
        Config::set('courier-checker.paperfly.passwords', 'paperfly_password');
        Http::fake(['*' => Http::failedConnection(self::CONN_ERROR)]);

        $this->assertRealConnectionError((new PaperflyService())->getDeliveryStats('01711111111'));
    }

    public function test_carrybee_csrf_connection_failure_returns_real_error(): void
    {
        Config::set('courier-checker.carrybee.phones', '01700000001');
        Config::set('courier-checker.carrybee.passwords', 'carrybee_pass');
        Http::fake(['*' => Http::failedConnection(self::CONN_ERROR)]);

        $this->assertRealConnectionError((new CarrybeeService())->getDeliveryStats('01711111111'));
    }

    public function test_paperfly_fetch_connection_failure_after_login_returns_real_error(): void
    {
        Config::set('courier-checker.paperfly.users', 'paperfly_user');
        Config::set('courier-checker.paperfly.passwords', 'paperfly_password');
        Http::fake([
            'https://go-app.paperfly.com.bd/merchant/api/react/authentication/login_using_password.php' => Http::response(['token' => 't'], 200),
            'https://go-app.paperfly.com.bd/merchant/api/react/smart-check/list.php' => Http::failedConnection(self::CONN_ERROR),
        ]);

        $this->assertRealConnectionError((new PaperflyService())->getDeliveryStats('01711111111'));
    }

    public function test_redx_fetch_connection_failure_after_login_returns_real_error(): void
    {
        Config::set('courier-checker.redx.phones', '01700000001');
        Config::set('courier-checker.redx.passwords', 'redx_pass');
        Http::fake([
            'https://api.redx.com.bd/v4/auth/login' => Http::response(['data' => ['accessToken' => 'tok']], 200),
            'https://redx.com.bd/*' => Http::failedConnection(self::CONN_ERROR),
        ]);

        $this->assertRealConnectionError((new RedxService())->getDeliveryStats('01711111111'));
    }

    public function test_paperfly_fails_over_to_next_account_on_connection_failure(): void
    {
        Config::set('courier-checker.paperfly.users', 'primary_user,backup_user');
        Config::set('courier-checker.paperfly.passwords', 'primary_pass,backup_pass');

        $calls = 0;
        Http::fake([
            'https://go-app.paperfly.com.bd/merchant/api/react/authentication/login_using_password.php' => function ($request) use (&$calls) {
                $calls++;
                if ($calls === 1) {
                    return Http::failedConnection(self::CONN_ERROR)($request);
                }

                return Http::response(['token' => 'backup-token'], 200);
            },
            'https://go-app.paperfly.com.bd/merchant/api/react/smart-check/list.php' => Http::response([
                'totalRecords' => 1,
                'records' => [['status' => 'Delivered']],
            ], 200),
        ]);

        $result = (new PaperflyService())->getDeliveryStats('01711111111');

        Assert::assertSame(2, $calls);
        Assert::assertSame(['success' => 1, 'cancel' => 0, 'total' => 1, 'success_ratio' => 100.0], $result);
    }
    private function carrybeeFake(array $overrides): void
    {
        Config::set('courier-checker.carrybee.phones', '01700000001');
        Config::set('courier-checker.carrybee.passwords', 'carrybee_pass');
        Http::fake($overrides + [
            'https://merchant.carrybee.com/api/auth/csrf' => Http::response(['csrfToken' => 'csrf'], 200),
            'https://merchant.carrybee.com/api/auth/callback/login' => Http::response([], 200),
            'https://merchant.carrybee.com/api/auth/session' => Http::response([
                'accessToken' => 'tok',
                'user' => ['selectedBusinessId' => '15834'],
            ], 200),
            'https://api-merchant.carrybee.com/*' => Http::response(['error' => false, 'data' => ['total_order' => 1]], 200),
        ]);
    }

    public function test_carrybee_login_connection_failure_returns_real_error(): void
    {
        $this->carrybeeFake(['https://merchant.carrybee.com/api/auth/callback/login' => Http::failedConnection(self::CONN_ERROR)]);

        $this->assertRealConnectionError((new CarrybeeService())->getDeliveryStats('01711111111'));
    }

    public function test_carrybee_session_connection_failure_returns_real_error(): void
    {
        $this->carrybeeFake(['https://merchant.carrybee.com/api/auth/session' => Http::failedConnection(self::CONN_ERROR)]);

        $this->assertRealConnectionError((new CarrybeeService())->getDeliveryStats('01711111111'));
    }

    public function test_carrybee_fetch_connection_failure_returns_real_error(): void
    {
        $this->carrybeeFake(['https://api-merchant.carrybee.com/*' => Http::failedConnection(self::CONN_ERROR)]);

        $this->assertRealConnectionError((new CarrybeeService())->getDeliveryStats('01711111111'));
    }

    public function test_pathao_fetch_connection_failure_after_login_returns_real_error(): void
    {
        Http::fake([
            'https://merchant.pathao.com/api/v1/login' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
            'https://merchant.pathao.com/api/v1/user/success' => Http::failedConnection(self::CONN_ERROR),
        ]);

        $this->assertRealConnectionError((new PathaoService())->getDeliveryStats('01711111111'));
    }

    private function steadfastFake(bool $failLoginPost, bool $failFetch): void
    {
        Http::fake([
            'https://steadfast.com.bd/login' => function ($request) use ($failLoginPost) {
                if ($request->method() === 'GET') {
                    return Http::response('<input type="hidden" name="_token" value="csrf">', 200);
                }

                return $failLoginPost ? Http::failedConnection(self::CONN_ERROR)($request) : Http::response('', 200);
            },
            'https://steadfast.com.bd/user/consignment/getbyphone/*' => $failFetch
                ? Http::failedConnection(self::CONN_ERROR)
                : Http::response(['total_delivered' => 1, 'total_cancelled' => 0], 200),
        ]);
    }

    public function test_steadfast_login_post_connection_failure_returns_real_error(): void
    {
        $this->steadfastFake(true, false);

        $this->assertRealConnectionError((new SteadfastService())->getDeliveryStats('01711111111'));
    }

    public function test_steadfast_fetch_connection_failure_after_login_returns_real_error(): void
    {
        $this->steadfastFake(false, true);

        $this->assertRealConnectionError((new SteadfastService())->getDeliveryStats('01711111111'));
    }
}
