<?php

namespace Czbd\CourierChecker\Tests\Unit;

use Czbd\CourierChecker\Tests\TestCase;
use Czbd\CourierChecker\CourierCheckerManager;
use Czbd\CourierChecker\Contracts\CourierServiceInterface;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Mockery;

class CourierCheckerManagerTest extends TestCase
{
    public function test_manager_aggregates_successful_stats()
    {
        $phone = '01711111111';

        $steadfastMock = Mockery::mock(CourierServiceInterface::class);
        $steadfastMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'success' => 5,
            'cancel' => 2,
            'total' => 7,
            'success_ratio' => 71.43,
        ]);

        $pathaoMock = Mockery::mock(CourierServiceInterface::class);
        $pathaoMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'success' => 10,
            'cancel' => 3,
            'total' => 13,
            'success_ratio' => 76.92,
        ]);

        $redxMock = Mockery::mock(CourierServiceInterface::class);
        $redxMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'success' => 20,
            'cancel' => 5,
            'total' => 25,
            'success_ratio' => 80.0,
        ]);

        $paperflyMock = Mockery::mock(CourierServiceInterface::class);
        $paperflyMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'success' => 0,
            'cancel' => 0,
            'total' => 1,
            'success_ratio' => 0.0,
        ]);

        $carrybeeMock = Mockery::mock(CourierServiceInterface::class);
        $carrybeeMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'success' => 10,
            'cancel' => 0,
            'total' => 10,
            'success_ratio' => 100.0,
        ]);

        $manager = new CourierCheckerManager($steadfastMock, $pathaoMock, $redxMock, $paperflyMock, $carrybeeMock);
        $result = $manager->check($phone);

        $this->assertEquals(45, $result['aggregate']['total_success']);
        $this->assertEquals(10, $result['aggregate']['total_cancel']);
        $this->assertEquals(55, $result['aggregate']['total_deliveries']);
        $this->assertEquals(81.82, $result['aggregate']['success_ratio']); // 45/55 * 100
        $this->assertEquals(18.18, $result['aggregate']['cancel_ratio']); // 10/55 * 100

        $this->assertEquals(7, $result['steadfast']['total']);
        $this->assertEquals(13, $result['pathao']['total']);
        $this->assertEquals(25, $result['redx']['total']);
        $this->assertEquals(1, $result['paperfly']['total']);
        $this->assertEquals(10, $result['carrybee']['total']);
    }

    public function test_manager_handles_exceptions_gracefully()
    {
        $phone = '01711111111';

        $steadfastMock = Mockery::mock(CourierServiceInterface::class);
        $steadfastMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andThrow(new \Exception('API Timeout'));

        $pathaoMock = Mockery::mock(CourierServiceInterface::class);
        $pathaoMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'success' => 10,
            'cancel' => 3,
            'total' => 13,
            'success_ratio' => 76.92,
        ]);

        $redxMock = Mockery::mock(CourierServiceInterface::class);
        $redxMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'error' => 'Login Failed',
        ]);

        $paperflyMock = Mockery::mock(CourierServiceInterface::class);
        $paperflyMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'success' => 0,
            'cancel' => 0,
            'total' => 1,
            'success_ratio' => 0.0,
        ]);

        $carrybeeMock = Mockery::mock(CourierServiceInterface::class);
        $carrybeeMock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn([
            'error' => 'API Error',
        ]);

        $manager = new CourierCheckerManager($steadfastMock, $pathaoMock, $redxMock, $paperflyMock, $carrybeeMock);
        $result = $manager->check($phone);

        $this->assertEquals(10, $result['aggregate']['total_success']);
        $this->assertEquals(3, $result['aggregate']['total_cancel']);
        $this->assertEquals(13, $result['aggregate']['total_deliveries']);
        $this->assertEquals('Service unavailable or failed to process', $result['steadfast']['error']);
        $this->assertSame('Steadfast: service failed', $result['steadfast']['message']);
    }

    public function test_manager_failure_log_masks_phone_and_omits_call_arguments()
    {
        $phone = '01712345678';
        $previousIgnoreArgs = ini_get('zend.exception_ignore_args');
        $previousParamLen = ini_get('zend.exception_string_param_max_len');
        // PHP's development defaults keep string arguments in traces; the log must stay clean anyway.
        ini_set('zend.exception_ignore_args', '0');
        ini_set('zend.exception_string_param_max_len', '15');

        $records = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$records) {
            $records[] = $event;
        });

        $throwing = Mockery::mock(CourierServiceInterface::class);
        $throwing->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturnUsing(function (string $number) {
            throw new \RuntimeException('Service blew up');
        });

        $ok = function () use ($phone) {
            $mock = Mockery::mock(CourierServiceInterface::class);
            $mock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn(['success' => 1, 'cancel' => 0]);
            return $mock;
        };

        try {
            $manager = new CourierCheckerManager($throwing, $ok(), $ok(), $ok(), $ok());
            $result = $manager->check($phone);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previousIgnoreArgs);
            ini_set('zend.exception_string_param_max_len', (string) $previousParamLen);
        }

        $this->assertSame('Steadfast: service failed', $result['steadfast']['message']);
        $this->assertCount(1, $records);
        $record = $records[0];
        $this->assertSame('error', $record->level);
        $this->assertSame('CourierChecker: steadfast service failed.', $record->message);
        $this->assertSame('Service blew up', $record->context['message']);
        $this->assertSame(\RuntimeException::class, $record->context['exception']);
        $this->assertSame('steadfast', $record->context['courier']);
        $this->assertSame('*********78', $record->context['phone']);
        $this->assertNotEmpty($record->context['trace']);
        $this->assertStringContainsString('getDeliveryStats', $record->context['trace']);

        $serialized = $record->message . ' ' . json_encode($record->context);
        $this->assertStringNotContainsString('1712345678', $serialized);
        $this->assertStringNotContainsString('12345678', $serialized);
    }

    /**
     * Run check() with Steadfast throwing $message and return the payload
     * plus the captured log records.
     */
    private function checkWithFailingSteadfast(string $phone, string $message): array
    {
        $records = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$records) {
            $records[] = $event;
        });

        $throwing = Mockery::mock(CourierServiceInterface::class);
        $throwing->shouldReceive('getDeliveryStats')->once()->with($phone)->andThrow(new \RuntimeException($message));

        $ok = function () use ($phone) {
            $mock = Mockery::mock(CourierServiceInterface::class);
            $mock->shouldReceive('getDeliveryStats')->once()->with($phone)->andReturn(['success' => 1, 'cancel' => 0]);
            return $mock;
        };

        $result = (new CourierCheckerManager($throwing, $ok(), $ok(), $ok(), $ok()))->check($phone);

        return [$result, $records];
    }

    public function test_manager_masks_phone_inside_service_exception_message()
    {
        [$result, $records] = $this->checkWithFailingSteadfast('01712345678', 'Lookup failed for 01712345678 (ref 4242, order 123456)');

        $this->assertSame('Service unavailable or failed to process', $result['steadfast']['error']);
        $this->assertSame('Steadfast: service failed', $result['steadfast']['message']);
        $this->assertStringNotContainsString('12345678', json_encode($result));

        $this->assertCount(1, $records);
        $context = $records[0]->context;
        $this->assertSame('Lookup failed for *********78 (ref 4242, order ****56)', $context['message']);
        $this->assertSame(\RuntimeException::class, $context['exception']);
        $this->assertSame('steadfast', $context['courier']);
        $this->assertStringNotContainsString('12345678', $records[0]->message . ' ' . json_encode($context));
    }

    public function test_manager_masks_url_inside_service_exception_message()
    {
        $url = 'https://steadfast.com.bd/user/consignment/getbyphone/01712345678?ref=abc';
        [$result, $records] = $this->checkWithFailingSteadfast('01712345678', "cURL error 28: Operation timed out for {$url}");

        $this->assertSame('Steadfast: service failed', $result['steadfast']['message']);
        $this->assertStringNotContainsString('steadfast.com.bd', json_encode($result));
        $this->assertStringNotContainsString('12345678', json_encode($result));

        $this->assertCount(1, $records);
        $context = $records[0]->context;
        $this->assertSame('cURL error 28: Operation timed out for [url]', $context['message']);
        $this->assertSame(\RuntimeException::class, $context['exception']);
        $this->assertSame('steadfast', $context['courier']);
        $serialized = $records[0]->message . ' ' . json_encode($context);
        $this->assertStringNotContainsString('steadfast.com.bd', $serialized);
        $this->assertStringNotContainsString('12345678', $serialized);
    }

    public function test_manager_masks_separated_digit_runs_inside_service_exception_message()
    {
        [$result, $records] = $this->checkWithFailingSteadfast(
            '01712345678',
            'Lookup failed for 01712-345678, 017 1234 5678, +880 1712-345678 and 01712.345.678 on 2026-12-27 (ref 12-34, batch 12-345)'
        );

        $this->assertSame('Steadfast: service failed', $result['steadfast']['message']);

        $this->assertCount(1, $records);
        $this->assertSame(
            'Lookup failed for *****-****78, *** **** **78, +*** ****-****78 and *****.***.*78 on ****-**-27 (ref 12-34, batch 12-345)',
            $records[0]->context['message']
        );
        $serialized = $records[0]->message . ' ' . json_encode($records[0]->context);
        foreach (['345678', '1234 5678', '1712', '0171', '2026'] as $fragment) {
            $this->assertStringNotContainsString($fragment, $serialized);
        }
    }

    public function test_manager_masks_short_phone_values_completely()
    {
        $records = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$records) {
            $records[] = $event;
        });

        $throwing = Mockery::mock(CourierServiceInterface::class);
        $throwing->shouldReceive('getDeliveryStats')->andThrow(new \RuntimeException('x'));

        (new CourierCheckerManager($throwing, $throwing, $throwing, $throwing, $throwing))->check('12');

        $this->assertCount(5, $records);
        foreach ($records as $record) {
            $this->assertSame('**', $record->context['phone']);
        }
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
