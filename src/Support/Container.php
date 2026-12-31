<?php

declare(strict_types=1);

namespace Meteo\Support;

use Meteo\Database\ConnectionFactory;
use Meteo\Database\Database;
use Meteo\Repositories\ForecastRepository;
use Meteo\Repositories\HistoryRepository;
use Meteo\Repositories\MeasurementRepository;
use Meteo\Repositories\SensorRepository;
use Meteo\Repositories\StationRepository;
use Meteo\Repositories\SummaryRepository;
use Meteo\Repositories\SyncLogRepository;
use Meteo\Services\AggregationService;
use Meteo\Services\CurrentWeatherService;
use Meteo\Services\ExportService;
use Meteo\Services\ForecastService;
use Meteo\Services\HistoryService;
use Meteo\Services\IngestionService;
use Meteo\Services\RainfallService;
use Meteo\Services\StationContext;
use Meteo\Services\SyncService;
use Meteo\Weather\Astronomy;
use Meteo\Weather\DerivedValues;
use Meteo\Weather\Ecowitt\EcowittClient;
use Meteo\Weather\Ecowitt\EcowittParser;
use Meteo\Weather\OpenMeteo\OpenMeteoClient;
use Meteo\Weather\QualityControl;
use Meteo\Weather\RainfallCalculator;
use Psr\Log\LoggerInterface;

/**
 * Composition root: builds and memoises application services.
 * Explicit factories keep wiring readable without a DI library.
 */
final class Container
{
    /** @var array<string, object> */
    private array $instances = [];

    public function __construct(private readonly Config $config)
    {
    }

    public static function boot(string $basePath): self
    {
        $config = Config::load($basePath);
        date_default_timezone_set('UTC');

        return new self($config);
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function logger(): LoggerInterface
    {
        return $this->once(LoggerInterface::class, fn (): Logger => new Logger(
            $this->config->string('log.path'),
            $this->config->string('log.level'),
            $this->config->secrets(),
            PHP_SAPI === 'cli' && getenv('LOG_STDERR') === '1' ? STDERR : null,
        ));
    }

    public function translator(): Translator
    {
        return $this->once(Translator::class, fn (): Translator => Translator::fromFile(
            $this->config->string('base_path') . '/resources/lang/ca.php',
        ));
    }

    public function db(): Database
    {
        return $this->once(Database::class, fn (): Database => (new ConnectionFactory($this->config))->runtime());
    }

    public function migrationDb(): Database
    {
        return $this->once('db.migration', fn (): Database => (new ConnectionFactory($this->config))->migration());
    }

    public function cache(): Cache
    {
        return $this->once(Cache::class, fn (): Cache => new Cache(
            $this->config->string('cache.path'),
            $this->config->string('cache.driver') === 'file',
        ));
    }

    public function stations(): StationRepository
    {
        return $this->once(StationRepository::class, fn (): StationRepository => new StationRepository($this->db()));
    }

    public function measurements(): MeasurementRepository
    {
        return $this->once(MeasurementRepository::class, fn (): MeasurementRepository => new MeasurementRepository($this->db()));
    }

    public function sensors(): SensorRepository
    {
        return $this->once(SensorRepository::class, fn (): SensorRepository => new SensorRepository($this->db()));
    }

    public function syncLogs(): SyncLogRepository
    {
        return $this->once(SyncLogRepository::class, fn (): SyncLogRepository => new SyncLogRepository($this->db()));
    }

    public function history(): HistoryRepository
    {
        return $this->once(HistoryRepository::class, fn (): HistoryRepository => new HistoryRepository(
            $this->db(),
            $this->config->timezone(),
            $this->config->float('weather.calm_threshold'),
        ));
    }

    public function summaries(): SummaryRepository
    {
        return $this->once(SummaryRepository::class, fn (): SummaryRepository => new SummaryRepository($this->db()));
    }

    public function aggregation(): AggregationService
    {
        return $this->once(AggregationService::class, fn (): AggregationService => new AggregationService(
            $this->db(),
            $this->config->timezone(),
            $this->config->int('weather.sync_interval'),
            $this->config->float('weather.calm_threshold'),
        ));
    }

    public function rainfall(): RainfallService
    {
        return $this->once(RainfallService::class, fn (): RainfallService => new RainfallService(
            $this->measurements(),
            new RainfallCalculator($this->config->timezone(), max(1800, $this->config->int('weather.sync_interval') * 3)),
        ));
    }

    public function ecowittClient(): EcowittClient
    {
        return $this->once(EcowittClient::class, fn (): EcowittClient => new EcowittClient($this->config, $this->logger()));
    }

    public function sync(): SyncService
    {
        return $this->once(SyncService::class, fn (): SyncService => new SyncService(
            $this->config,
            $this->stations(),
            $this->measurements(),
            $this->sensors(),
            $this->syncLogs(),
            new IngestionService($this->measurements(), $this->sensors(), new DerivedValues(), new QualityControl()),
            $this->rainfall(),
            $this->aggregation(),
            new EcowittParser(),
            $this->logger(),
            $this->ecowittClient(),
        ));
    }

    public function astronomy(): Astronomy
    {
        return $this->once(Astronomy::class, fn (): Astronomy => new Astronomy(
            $this->config->float('station.latitude'),
            $this->config->float('station.longitude'),
            $this->config->timezone(),
        ));
    }

    public function stationContext(): StationContext
    {
        return $this->once(StationContext::class, fn (): StationContext => new StationContext($this->config, $this->stations()));
    }

    public function currentWeather(): CurrentWeatherService
    {
        return $this->once(CurrentWeatherService::class, fn (): CurrentWeatherService => new CurrentWeatherService(
            $this->config,
            $this->measurements(),
            $this->summaries(),
            $this->history(),
            $this->syncLogs(),
            $this->astronomy(),
        ));
    }

    public function forecasts(): ForecastRepository
    {
        return $this->once(ForecastRepository::class, fn (): ForecastRepository => new ForecastRepository($this->db()));
    }

    public function forecast(): ForecastService
    {
        return $this->once(ForecastService::class, fn (): ForecastService => new ForecastService(
            $this->config,
            new OpenMeteoClient($this->config, $this->logger()),
            $this->forecasts(),
            $this->stations(),
            $this->syncLogs(),
        ));
    }

    public function historyService(): HistoryService
    {
        return $this->once(HistoryService::class, fn (): HistoryService => new HistoryService(
            $this->config,
            $this->history(),
            $this->summaries(),
            $this->measurements(),
        ));
    }

    public function export(): ExportService
    {
        return $this->once(ExportService::class, fn (): ExportService => new ExportService($this->db(), $this->config));
    }

    /**
     * @template T of object
     * @param \Closure(): T $factory
     * @return T
     */
    private function once(string $id, \Closure $factory): object
    {
        return $this->instances[$id] ??= $factory();
    }
}
