<?php

declare(strict_types=1);

namespace Meteo\Services;

use Meteo\Database\Database;
use Meteo\Http\ApiException;
use Meteo\Repositories\MeasurementRepository;
use Meteo\Support\Config;
use Meteo\Weather\Metrics;

/**
 * Streams raw measurements as CSV or JSON using a server-side cursor, so
 * memory use is constant regardless of the export size.
 */
final class ExportService
{
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {
    }

    /**
     * Number of rows an export would produce (checked against the limit
     * before streaming starts).
     */
    public function count(int $stationId, DateRange $range): int
    {
        return (int) $this->db->fetchValue(
            'SELECT count(*) FROM weather_measurements
              WHERE station_id = :s AND measured_at >= CAST(:f AS timestamptz) AND measured_at < CAST(:t AS timestamptz)',
            ['s' => $stationId, 'f' => MeasurementRepository::ts($range->from), 't' => MeasurementRepository::ts($range->to)],
        );
    }

    /**
     * @param list<string> $metrics
     * @param callable(string): void $write receives output chunks
     */
    public function stream(int $stationId, array $metrics, DateRange $range, string $format, callable $write): int
    {
        $rows = $this->count($stationId, $range);
        $max = $this->config->int('api.export_max_rows');
        if ($rows > $max) {
            throw new ApiException(413, 'export_too_large', sprintf('The export has %d rows; the maximum is %d. Narrow the range.', $rows, $max));
        }

        $tz = $this->config->timezone();
        $columns = implode(', ', array_map(static fn (string $m): string => Metrics::column($m) . " AS {$m}", $metrics));
        $cursor = $this->db->cursor(
            "SELECT measured_at, {$columns}, quality_flags
               FROM weather_measurements
              WHERE station_id = :s AND measured_at >= CAST(:f AS timestamptz) AND measured_at < CAST(:t AS timestamptz)
              ORDER BY measured_at",
            ['s' => $stationId, 'f' => MeasurementRepository::ts($range->from), 't' => MeasurementRepository::ts($range->to)],
        );

        $written = 0;
        if ($format === 'csv') {
            $write("\u{FEFF}"); // UTF-8 BOM for spreadsheet applications
            $header = array_merge(['measured_at_local', 'measured_at_utc'], array_map(
                static fn (string $m): string => $m . (Metrics::get($m)['unit'] !== '' ? ' (' . Metrics::get($m)['unit'] . ')' : ''),
                $metrics,
            ), ['quality_flags']);
            $write(self::csvLine($header));

            $buffer = '';
            foreach ($cursor as $row) {
                $at = new \DateTimeImmutable((string) $row['measured_at']);
                $line = [$at->setTimezone($tz)->format('Y-m-d H:i:s'), $at->format('Y-m-d\TH:i:s\Z')];
                foreach ($metrics as $metric) {
                    $line[] = $row[$metric] === null ? '' : (string) round((float) $row[$metric], Metrics::get($metric)['decimals'] + 1);
                }
                $flags = (string) $row['quality_flags'];
                $line[] = $flags === '{}' ? '' : $flags;
                $buffer .= self::csvLine($line);
                $written++;
                if (strlen($buffer) > 65536) {
                    $write($buffer);
                    $buffer = '';
                }
            }
            $write($buffer);

            return $written;
        }

        // JSON: an object with metadata and a streamed "data" array.
        $meta = [
            'station' => $this->config->string('station.name'),
            'demo' => $this->config->isDemo(),
            'from' => $range->from->setTimezone($tz)->format(DATE_ATOM),
            'to' => $range->to->setTimezone($tz)->format(DATE_ATOM),
            'units' => array_combine($metrics, array_map(static fn (string $m): string => Metrics::get($m)['unit'], $metrics)),
        ];
        $write(substr((string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, -1) . ',"data":[');
        $buffer = '';
        foreach ($cursor as $row) {
            $item = ['t' => (new \DateTimeImmutable((string) $row['measured_at']))->setTimezone($tz)->format(DATE_ATOM)];
            foreach ($metrics as $metric) {
                $item[$metric] = $row[$metric] === null ? null : round((float) $row[$metric], Metrics::get($metric)['decimals'] + 1);
            }
            $flags = json_decode((string) $row['quality_flags'], true);
            if (is_array($flags) && $flags !== []) {
                $item['flags'] = $flags;
            }
            $buffer .= ($written > 0 ? ',' : '') . json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $written++;
            if (strlen($buffer) > 65536) {
                $write($buffer);
                $buffer = '';
            }
        }
        $write($buffer . ']}');

        return $written;
    }

    /**
     * One CSV line (RFC 4180) with formula-injection protection: text cells
     * starting with =, +, -, @, tab or CR are prefixed with a quote unless
     * they are plain numbers.
     *
     * @param list<string> $cells
     */
    public static function csvLine(array $cells): string
    {
        $out = [];
        foreach ($cells as $cell) {
            $cell = (string) $cell;
            if ($cell !== '' && preg_match('/^[=+\-@\t\r]/', $cell) && !is_numeric($cell)) {
                $cell = "'" . $cell;
            }
            if (preg_match('/[",\r\n;]/', $cell)) {
                $cell = '"' . str_replace('"', '""', $cell) . '"';
            }
            $out[] = $cell;
        }

        return implode(',', $out) . "\r\n";
    }
}
