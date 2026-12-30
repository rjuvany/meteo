<?php

declare(strict_types=1);

namespace Meteo\Commands;

use Meteo\Weather\Ecowitt\EcowittException;
use Meteo\Weather\Ecowitt\EcowittParser;

/**
 * Verifies Ecowitt credentials and shows what the station reports,
 * without storing anything and without printing credentials.
 */
final class TestApiCommand extends Command
{
    public static function name(): string
    {
        return 'weather:test-api';
    }

    public static function description(): string
    {
        return 'Check Ecowitt credentials, list devices and show the sensor groups the station reports';
    }

    public static function options(): array
    {
        return [
            'history' => 'Also request the last hour of history (5min)',
            'raw' => 'Print the normalised real-time values',
        ];
    }

    protected function handle(): int
    {
        $config = $this->app->config();
        $missing = $config->missingEcowittSettings();
        if ($missing !== []) {
            $this->error('Missing configuration: ' . implode(', ', $missing));
            if ($config->isDemo()) {
                $this->line('DEMO_MODE is enabled; the Ecowitt API is not needed for demo data.');
            }

            return self::FAILURE;
        }

        $client = $this->app->ecowittClient();
        $parser = new EcowittParser();

        try {
            $this->line('Base URL: ' . $config->string('ecowitt.base_url'));
            $this->line('Device:   ' . ($config->string('ecowitt.mac') !== '' ? 'MAC ' . self::maskMac($config->string('ecowitt.mac')) : 'IMEI configured'));

            $devices = $client->deviceList();
            $this->info(sprintf('Device list: %d device(s)', count($devices)));
            foreach ($devices as $device) {
                $this->line(sprintf(
                    '  - %s  %s  type=%s',
                    (string) ($device['name'] ?? '?'),
                    isset($device['mac']) ? self::maskMac((string) $device['mac']) : (isset($device['imei']) ? 'IMEI' : ''),
                    (string) ($device['stationtype'] ?? $device['type'] ?? '?'),
                ));
            }

            $response = $client->realTime();
            if ($response['data'] === []) {
                $this->warn('Real-time: the API returned no data for this device.');

                return self::FAILURE;
            }
            $observation = $parser->parseRealTime($response['data'], $response['time'], false);
            $m = $observation->measurement;
            $this->info('Real-time OK — measured at ' . $m->measuredAt->setTimezone($config->timezone())->format('Y-m-d H:i:s'));

            $this->line('Groups and units reported:');
            foreach ($parser->describe($response['data']) as $group => $fields) {
                $parts = [];
                foreach ($fields as $field => $unit) {
                    $parts[] = $unit !== '' ? "{$field} [{$unit}]" : $field;
                }
                $this->line(sprintf('  %-24s %s', $group, implode(', ', $parts)));
            }

            if ($this->flag('raw')) {
                $this->line('Normalised values:');
                foreach ($m->values() as $column => $value) {
                    if ($value !== null) {
                        $this->line(sprintf('  %-22s %s', $column, (string) $value));
                    }
                }
                $this->line(sprintf('  (%d auxiliary sensor readings)', count($observation->sensorReadings)));
            }
            foreach ($observation->warnings as $warning) {
                $this->warn('  ' . $warning);
            }

            if ($this->flag('history')) {
                $end = new \DateTimeImmutable('now');
                $data = $client->history($end->modify('-1 hour'), $end, '5min');
                $rows = $parser->parseHistory($data, '5min');
                $this->info(sprintf('History (last hour, 5min): %d records', count($rows)));
            }

            $this->info(sprintf('Done: %d API calls.', $client->requestCount()));

            return self::SUCCESS;
        } catch (EcowittException $e) {
            $this->error($e->getMessage());
            if ($e->isCredentialError()) {
                $this->line('Check ECOWITT_APPLICATION_KEY, ECOWITT_API_KEY and ECOWITT_MAC / ECOWITT_DEVICE_ID.');
            }

            return self::FAILURE;
        }
    }

    private static function maskMac(string $mac): string
    {
        return strlen($mac) >= 8 ? substr($mac, 0, 8) . ':XX:XX:XX' : 'XX';
    }
}
