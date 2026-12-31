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
use Meteo\Support\Translator;
use Meteo\Weather\OpenMeteo\OpenMeteoClient;
use Meteo\Weather\OpenMeteo\OpenMeteoException;
use Meteo\Weather\OpenMeteo\OpenMeteoParser;
use Meteo\Weather\OpenMeteo\WmoCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class OpenMeteoTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $history = [];
    /** @var list<float> */
    private array $sleeps = [];

    private static function json(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/Fixtures/open_meteo_daily.json');
    }

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        return json_decode(self::json(), true, 32, JSON_THROW_ON_ERROR);
    }

    /** @param list<Response|\Throwable> $responses */
    private function client(array $responses): OpenMeteoClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new OpenMeteoClient(
            Config::fromArray(ConfigTest::validEnv(), sys_get_temp_dir()),
            new NullLogger(),
            new Client(['handler' => $stack, 'base_uri' => 'https://api.open-meteo.com/v1/', 'http_errors' => false]),
            function (float $s): void {
                $this->sleeps[] = $s;
            },
        );
    }

    public function testRequestParameters(): void
    {
        $this->client([new Response(200, [], self::json())])->daily();

        $uri = $this->history[0]['request']->getUri();
        parse_str($uri->getQuery(), $query);
        self::assertSame('/v1/forecast', $uri->getPath());
        self::assertSame('41.61', $query['latitude'], 'the exact site is not disclosed');
        self::assertSame('2.66', $query['longitude']);
        self::assertSame('10', $query['elevation']);
        self::assertSame('Europe/Madrid', $query['timezone']);
        self::assertSame('4', $query['forecast_days']);
        self::assertSame('kmh', $query['wind_speed_unit']);
        self::assertSame(array_keys(OpenMeteoParser::VARIABLES), explode(',', $query['daily']));
    }

    public function testRetriesTransientErrorsAndHonoursRetryAfter(): void
    {
        $client = $this->client([
            new ConnectException('down', new Request('GET', 'forecast')),
            new Response(429, ['Retry-After' => '30']),
            new Response(200, [], self::json()),
        ]);

        self::assertArrayHasKey('daily', $client->daily());
        self::assertSame(3, $client->requestCount());
        self::assertSame(30.0, $this->sleeps[1]);
    }

    public function testGivesUpAfterThreeAttempts(): void
    {
        $client = $this->client(array_fill(0, 5, new Response(503)));
        try {
            $client->daily();
            self::fail('Expected an exception.');
        } catch (OpenMeteoException $e) {
            self::assertSame(503, $e->httpStatus);
            self::assertSame(3, $client->requestCount());
        }
    }

    public function testBadRequestIsNotRetried(): void
    {
        $client = $this->client([new Response(400, [], '{"error":true,"reason":"Bad variable"}')]);
        try {
            $client->daily();
            self::fail('Expected an exception.');
        } catch (OpenMeteoException $e) {
            self::assertStringContainsString('Bad variable', $e->getMessage());
            self::assertSame(1, $client->requestCount());
        }
    }

    public function testParserKeepsZeroAndNullApart(): void
    {
        $rows = OpenMeteoParser::parse(self::fixture());

        self::assertCount(4, $rows);
        self::assertSame('2026-12-31', $rows[0]['forecast_date']);
        self::assertSame(0.0, $rows[0]['precipitation_sum']);
        self::assertSame(7.1, $rows[0]['temperature_min']);
        self::assertSame(14.2, $rows[0]['temperature_max']);
        self::assertSame(350, $rows[0]['wind_direction']);
        self::assertNull($rows[2]['precipitation_sum']);
        self::assertNull($rows[2]['precipitation_probability']);
        self::assertNull($rows[3]['weather_code']);
    }

    /** @return iterable<string, array{\Closure(array<string, mixed>): array<string, mixed>}> */
    public static function invalidResponses(): iterable
    {
        yield 'empty' => [static fn (array $r): array => []];
        yield 'other unit' => [static fn (array $r): array => array_replace_recursive($r, ['daily_units' => ['wind_speed_10m_max' => 'm/s']])];
        yield 'bad date' => [static fn (array $r): array => array_replace_recursive($r, ['daily' => ['time' => ['2026-13-40']]])];
        yield 'short series' => [static function (array $r): array {
            array_pop($r['daily']['precipitation_sum']);

            return $r;
        }];
    }

    #[DataProvider('invalidResponses')]
    public function testParserRejectsInvalidResponses(\Closure $change): void
    {
        $this->expectException(OpenMeteoException::class);
        OpenMeteoParser::parse($change(self::fixture()));
    }

    public function testEveryWmoCodeHasALabelAndAnIcon(): void
    {
        $root = dirname(__DIR__, 2);
        $t = Translator::fromFile($root . '/resources/lang/ca.php');
        $sprite = (string) file_get_contents($root . '/public/assets/icons/sprite.svg');

        foreach ([...WmoCode::codes(), null, 42] as $code) {
            self::assertTrue($t->has('forecast_condition.' . WmoCode::condition($code)), "label for {$code}");
            self::assertStringContainsString('id="i-' . WmoCode::icon($code) . '"', $sprite);
        }
        self::assertSame('clear', WmoCode::condition(0));
        self::assertSame('unknown', WmoCode::condition(null));
        self::assertSame('unknown', WmoCode::condition(42));
    }
}
