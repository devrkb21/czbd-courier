<?php

namespace Czbd\CourierChecker\Tests\Unit;

use Czbd\CourierChecker\Helpers\CourierDataValidator;
use Czbd\CourierChecker\Tests\TestCase;
use Illuminate\Support\Facades\Config;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;

class CourierDataValidatorTest extends TestCase
{
    public function test_parse_list_supports_commas_and_newlines(): void
    {
        $input = "alpha@example.com, beta@example.com\n gamma@example.com\r\n";

        Assert::assertSame([
            'alpha@example.com',
            'beta@example.com',
            'gamma@example.com',
        ], CourierDataValidator::parseList($input));
    }

    public function test_build_credential_pool_parses_a_single_list_into_ordered_accounts(): void
    {
        $pool = CourierDataValidator::buildCredentialPool(
            'Pathao',
            [
                'user' => 'primary@example.com,secondary@example.com',
                'password' => 'primary-pass,secondary-pass',
            ]
        );

        Assert::assertSame([
            [
                'user' => 'primary@example.com',
                'password' => 'primary-pass',
            ],
            [
                'user' => 'secondary@example.com',
                'password' => 'secondary-pass',
            ],
        ], $pool);
    }

    public function test_build_credential_pool_throws_for_misaligned_lists(): void
    {
        try {
            CourierDataValidator::buildCredentialPool(
                'Pathao',
                [
                    'user' => 'first@example.com,second@example.com',
                    'password' => 'single-pass',
                ]
            );

            Assert::fail('Expected InvalidArgumentException for misaligned fallback lists.');
        } catch (InvalidArgumentException $exception) {
            Assert::assertStringContainsString('misaligned', $exception->getMessage());
        }
    }

    public function test_resolve_courier_proxy_supports_global_and_specific_flags(): void
    {
        Config::set('courier-checker.proxy.address', 'http://127.0.0.1:8080');
        Config::set('courier-checker.proxy.all', 'no');
        Config::set('courier-checker.proxy.pathao', 'yes');

        Assert::assertSame('http://127.0.0.1:8080', CourierDataValidator::resolveCourierProxy('pathao'));

        Config::set('courier-checker.proxy.pathao', 'no');
        Config::set('courier-checker.proxy.all', 'yes');

        Assert::assertSame('http://127.0.0.1:8080', CourierDataValidator::resolveCourierProxy('pathao'));

        Config::set('courier-checker.proxy.address', '');

        Assert::assertNull(CourierDataValidator::resolveCourierProxy('pathao'));
    }

    public function test_resolve_courier_proxy_rejects_invalid_yes_no_values(): void
    {
        Config::set('courier-checker.proxy.address', 'http://127.0.0.1:8080');
        Config::set('courier-checker.proxy.all', 'maybe');

        try {
            CourierDataValidator::resolveCourierProxy('pathao');
            Assert::fail('Expected InvalidArgumentException for invalid proxy flag value.');
        } catch (InvalidArgumentException $exception) {
            Assert::assertStringContainsString('Allowed values are yes or no', $exception->getMessage());
        }
    }

    public function test_ensure_response_returns_response_unchanged(): void
    {
        $response = new Response(new Psr7Response(200, [], 'ok'));

        Assert::assertSame($response, CourierDataValidator::ensureResponse($response, 'Redx'));
    }

    public function test_ensure_response_rethrows_transport_error_without_url_and_keeps_previous(): void
    {
        $url = 'https://user:secret@redx.com.bd:8443/api/redx_se/admin/parcel/customer-success-return-rate?phoneNumber=8801711111111';
        $original = new ConnectionException("cURL error 7: Failed to connect to redx.com.bd port 8443 (see https://curl.se/libcurl/c/libcurl-errors.html) for {$url}");

        try {
            CourierDataValidator::ensureResponse($original, 'Redx');
            Assert::fail('Expected a ConnectionException.');
        } catch (ConnectionException $caught) {
            Assert::assertSame('Redx: could not connect (cURL error 7)', $caught->getMessage());
            Assert::assertSame($original, $caught->getPrevious());
        }
    }

    public function test_ensure_response_handles_laravel8_guzzle_connect_exception(): void
    {
        $url = 'https://steadfast.com.bd/user/consignment/getbyphone/01711111111';
        $original = new ConnectException("cURL error 6: Could not resolve host: steadfast.com.bd for {$url}", new Psr7Request('GET', $url));

        try {
            CourierDataValidator::ensureResponse($original, 'Steadfast');
            Assert::fail('Expected a ConnectionException.');
        } catch (ConnectionException $caught) {
            Assert::assertSame('Steadfast: could not resolve host (cURL error 6)', $caught->getMessage());
            Assert::assertSame($original, $caught->getPrevious());
        }
    }

    public function test_ensure_response_prefers_handler_context_errno(): void
    {
        $url = 'https://redx.com.bd/x?phoneNumber=8801711111111';
        $original = new ConnectException("Connection refused for {$url}", new Psr7Request('GET', $url), null, ['errno' => 35]);

        try {
            CourierDataValidator::ensureResponse(new ConnectionException('wrapped', 0, $original), 'Redx');
            Assert::fail('Expected a ConnectionException.');
        } catch (ConnectionException $caught) {
            Assert::assertSame('Redx: TLS handshake failed (cURL error 35)', $caught->getMessage());
        }
    }

    public function test_ensure_response_without_curl_code_reports_generic_kind_only(): void
    {
        try {
            CourierDataValidator::ensureResponse(new ConnectionException('Connection refused for https://redx.com.bd/x?phoneNumber=8801711111111'), 'Redx');
            Assert::fail('Expected a ConnectionException.');
        } catch (ConnectionException $caught) {
            Assert::assertSame('Redx: connection error', $caught->getMessage());
        }
    }

    public function test_ensure_response_reports_non_transport_throwable_as_unexpected_client_error(): void
    {
        $original = new \RuntimeException('boom for https://redx.com.bd/x?phoneNumber=8801711111111');

        try {
            CourierDataValidator::ensureResponse($original, 'Redx');
            Assert::fail('Expected a ConnectionException.');
        } catch (ConnectionException $caught) {
            Assert::assertSame('Redx: unexpected client error', $caught->getMessage());
            Assert::assertSame($original, $caught->getPrevious());
        }
    }

    public function test_ensure_response_treats_guzzle_transfer_errors_as_transport(): void
    {
        $url = 'https://redx.com.bd/x?phoneNumber=8801711111111';
        $original = new TooManyRedirectsException("Will not follow more than 5 redirects for {$url}", new Psr7Request('GET', $url));

        try {
            CourierDataValidator::ensureResponse($original, 'Redx');
            Assert::fail('Expected a ConnectionException.');
        } catch (ConnectionException $caught) {
            Assert::assertSame('Redx: connection error', $caught->getMessage());
        }
    }

    public function test_ensure_response_unknown_curl_code_keeps_code(): void
    {
        try {
            CourierDataValidator::ensureResponse(new ConnectionException('cURL error 99: something odd'), 'Pathao');
            Assert::fail('Expected a ConnectionException.');
        } catch (ConnectionException $caught) {
            Assert::assertSame('Pathao: connection error (cURL error 99)', $caught->getMessage());
        }
    }

    public function test_ensure_response_ignores_curl_error_zero(): void
    {
        $url = 'https://steadfast.com.bd/user/consignment/getbyphone/01711111111';
        $original = new ConnectException("cURL error 0: for {$url}", new Psr7Request('GET', $url), null, ['errno' => 0]);

        try {
            CourierDataValidator::ensureResponse($original, 'Steadfast');
            Assert::fail('Expected a ConnectionException.');
        } catch (ConnectionException $caught) {
            Assert::assertSame('Steadfast: connection error', $caught->getMessage());
            Assert::assertStringNotContainsString('cURL error 0', $caught->getMessage());
        }
    }

    public function test_ensure_response_errno_zero_falls_back_to_message_code(): void
    {
        $url = 'https://redx.com.bd/x?phoneNumber=8801711111111';
        $original = new ConnectException("cURL error 28: Operation timed out for {$url}", new Psr7Request('GET', $url), null, ['errno' => 0]);

        try {
            CourierDataValidator::ensureResponse($original, 'Redx');
            Assert::fail('Expected a ConnectionException.');
        } catch (ConnectionException $caught) {
            Assert::assertSame('Redx: timed out (cURL error 28)', $caught->getMessage());
        }
    }

    public function test_ensure_response_rejects_unexpected_values(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Unexpected async HTTP result: null');

        CourierDataValidator::ensureResponse(null, 'Redx');
    }
}
