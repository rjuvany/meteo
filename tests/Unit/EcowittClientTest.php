<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Meteo\Support\Config;
use Meteo\Weather\Ecowitt\EcowittClient;
use Meteo\Weather\Ecowitt\EcowittException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class EcowittClientTest extends TestCase
{
    private const string API_KEY = 'test-api-key-0000';
    private const string APP_KEY = 'test-app-key-1111';

    /** @var list<array<string, mixed>> */
    private array $history = [];
    /** @var list<float> */
    private array $sleeps = [];
    /** @var list<string> */
    private array $logged = [];

    /** @param list<Response|\Throwable> $responses */
    private function client(array $responses, int $retries = 3): EcowittClient
    {
        $config = Config::fromArray(ConfigTest::validEnv() + [
            'ECOWITT_API_KEY' => self::API_KEY,
            'ECOWITT_APPLICATION_KEY' => self::APP_KEY,
            'ECOWITT_MAC' => 'aa:bb:cc:dd:ee:ff',
            'ECOWITT_MAX_RETRIES' => (string) $retries,
        ], sys_get_temp_dir());

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $http = new Client(['handler' => $stack, 'base_uri' => 'https://api.ecowitt.net/api/v3/', 'http_errors' => false]);

        $logged = &$this->logged;
        $logger = new class ($logged) extends AbstractLogger {
            /** @param list<string> $sink */
            public function __construct(private array &$sink)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->sink[] = $message . ' ' . json_encode($context);
            }
        };

        return new EcowittClient($config, $logger, $http, function (float $s): void {
            $this->sleeps[] = $s;
        });
    }

    private static function ok(array $data): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['code' => 0, 'msg' => 'success', 'time' => '1778500000', 'data' => $data]));
    }

    public function testRealTimeSendsDocumentedParameters(): void
    {
        $result = $this->client([self::ok(['outdoor' => ['temperature' => ['time' => '1', 'unit' => '℃', 'value' => '20']]])])->realTime();

        self::assertSame(1778500000, $result['time']);
        self::assertArrayHasKey('outdoor', $result['data']);

        /** @var Request $request */
        $request = $this->history[0]['request'];
        self::assertSame('/api/v3/device/real_time', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame('AA:BB:CC:DD:EE:FF', $query['mac']);
        self::assertSame('1', $query['temp_unitid']);
        self::assertSame('3', $query['pressure_unitid']);
        self::assertSame('7', $query['wind_speed_unitid']);
        self::assertSame('12', $query['rainfall_unitid']);
        self::assertSame('all', $query['call_back']);
    }

    public function testRetriesRetryableErrorsWithBackoff(): void
    {
        $client = $this->client([
            new Response(503),
            new Response(200, [], (string) json_encode(['code' => -1, 'msg' => 'System is busy'])),
            self::ok(['wind' => []]),
        ]);
        $client->realTime();

        self::assertCount(3, $this->history);
        self::assertSame(3, $client->requestCount());
        $backoffs = array_values(array_filter($this->sleeps, static fn (float $s): bool => $s > 0));
        self::assertNotEmpty($backoffs);
    }

    public function testDoesNotRetryPermanentErrors(): void
    {
        $client = $this->client([
            new Response(200, [], (string) json_encode(['code' => 40011, 'msg' => 'Illegal Api_Key parameter'])),
            self::ok([]),
        ]);
        try {
            $client->realTime();
            self::fail('expected an exception');
        } catch (EcowittException $e) {
            self::assertSame(40011, $e->apiCode);
        }
        self::assertCount(1, $this->history);
    }

    public function testGivesUpAfterMaxRetriesAndNeverLeaksSecrets(): void
    {
        $request = new Request('GET', 'https://api.ecowitt.net/api/v3/device/real_time?api_key=' . self::API_KEY . '&application_key=' . self::APP_KEY);
        $failure = new ConnectException('cURL error 6 for https://api.ecowitt.net/api/v3/device/real_time?api_key=' . self::API_KEY, $request);
        $client = $this->client([$failure, $failure], 2);

        try {
            $client->realTime();
            self::fail('expected an exception');
        } catch (EcowittException $e) {
            self::assertTrue($e->retryable);
            self::assertStringNotContainsString(self::API_KEY, $e->getMessage());
        }
        self::assertCount(2, $this->history);
        foreach ($this->logged as $line) {
            self::assertStringNotContainsString(self::API_KEY, $line);
            self::assertStringNotContainsString(self::APP_KEY, $line);
        }
    }

    public function testHistoryRejectsWindowsOverOneDay(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client([])->history(new \DateTimeImmutable('2026-05-01T00:00:00Z'), new \DateTimeImmutable('2026-05-02T00:00:01Z'));
    }

    public function testHistoryFormatsLocalDates(): void
    {
        $this->client([self::ok([])])->history(
            new \DateTimeImmutable('2026-05-01T22:00:00Z'),
            new \DateTimeImmutable('2026-05-02T04:00:00Z'),
            '5min',
            ['outdoor'],
        );
        parse_str($this->history[0]['request']->getUri()->getQuery(), $query);
        self::assertSame('2026-05-02 00:00:00', $query['start_date']);
        self::assertSame('2026-05-02 06:00:00', $query['end_date']);
        self::assertSame('5min', $query['cycle_type']);
        self::assertSame('outdoor', $query['call_back']);
    }

    public function testMissingCredentialsFailWithoutRequest(): void
    {
        $config = Config::fromArray(ConfigTest::validEnv(), sys_get_temp_dir());
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->push(Middleware::history($this->history));
        $client = new EcowittClient($config, new \Psr\Log\NullLogger(), new Client(['handler' => $stack]), static function (): void {
        });

        try {
            $client->realTime();
            self::fail('expected an exception');
        } catch (EcowittException $e) {
            self::assertStringContainsString('Missing Ecowitt configuration', $e->getMessage());
        }
        self::assertCount(0, $this->history);
    }
}
