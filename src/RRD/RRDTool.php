<?php

// lib/RRD/RRDTool.php
namespace LibreNMS\Plugins\WeathermapNG\RRD;

use Symfony\Component\Process\Process;
use Illuminate\Support\Facades\Log;

class RRDTool
{
    private $rrdtoolPath;

    public function __construct()
    {
        $this->rrdtoolPath = config('weathermapng.rrdtool_path', '/usr/bin/rrdtool');

        if (!file_exists($this->rrdtoolPath)) {
            $commonPaths = [
                '/usr/bin/rrdtool',
                '/usr/local/bin/rrdtool',
                '/opt/rrdtool/bin/rrdtool',
                'rrdtool'
            ];

            foreach ($commonPaths as $path) {
                if (file_exists($path) || $this->commandExists($path)) {
                    $this->rrdtoolPath = $path;
                    break;
                }
            }
        }
    }

    private function commandExists($command)
    {
        $process = new Process(['which', $command]);
        $process->run();

        return $process->isSuccessful();
    }

    public function fetch($rrdPath, $metric, $period = '1h')
    {
        if (!file_exists($rrdPath)) {
            return [];
        }

        $end = time();
        $start = $this->periodStart($period, $end);

        $command = [
            $this->rrdtoolPath,
            'fetch',
            $rrdPath,
            'AVERAGE',
            '-s',
            (string)$start,
            '-e',
            (string)$end,
        ];

        $process = $this->fetchProcess($command);
        $process->run();

        if (!$process->isSuccessful()) {
            return [];
        }

        $output = $process->getOutput();
        return $this->parseRRDOutput($output, $metric);
    }

    private function parseRRDOutput($output, $metric)
    {
        $lines = explode("\n", trim($output));
        $data = [];
        $headerParsed = false;
        $metricIndex = 0;

        foreach ($lines as $line) {
            $line = trim($line);

            if (empty($line)) {
                continue;
            }

            if (preg_match('/^error(?:\s|:|$)/i', $line) || stripos($line, 'rrdtool') === 0) {
                continue;
            }

            if (!$headerParsed && strpos($line, ':') === false) {
                $headers = preg_split('/\s+/', $line);

                if (isset($headers[0]) && in_array(strtolower($headers[0]), ['timestamp', 'time'], true)) {
                    array_shift($headers);
                }

                $metricIndex = $this->getMetricIndex($metric, $headers);
                $headerParsed = true;
                continue;
            }

            if (strpos($line, ':') !== false) {
                $parts = explode(':', $line, 2);
                if (count($parts) !== 2) {
                    continue;
                }

                list($timestamp, $values) = $parts;
                $timestamp = trim($timestamp);
                $values = trim($values);

                if (!is_numeric($timestamp)) {
                    continue;
                }

                $valueArray = preg_split('/\s+/', $values);
                $value = isset($valueArray[$metricIndex]) ? str_replace(',', '.', trim($valueArray[$metricIndex])) : null;

                if (
                    $value !== null &&
                    $value !== 'nan' &&
                    $value !== 'NAN' &&
                    $value !== 'U' &&
                    $value !== '-nan' &&
                    is_numeric($value)
                ) {
                    $data[] = [
                        'timestamp' => (int)$timestamp,
                        'value' => (float)$value
                    ];
                }
            }
        }

        return $data;
    }

    private function getMetricIndex($metric, $headers)
    {
        $metricMap = [
            'traffic_in' => ['traffic_in', 'INOCTETS'],
            'traffic_out' => ['traffic_out', 'OUTOCTETS'],
            'packets_in' => ['packets_in', 'INPKTS'],
            'packets_out' => ['packets_out', 'OUTPKTS'],
            'errors_in' => ['errors_in', 'INERRORS'],
            'errors_out' => ['errors_out', 'OUTERRORS'],
        ];

        $possibleNames = $metricMap[$metric] ?? [$metric];

        foreach ($possibleNames as $name) {
            $index = array_search($name, $headers);
            if ($index !== false) {
                return $index;
            }
        }

        return 0;
    }

    public function getLastValue($rrdPath, $metric)
    {
        $data = $this->fetch($rrdPath, $metric, '5m');

        if (empty($data)) {
            return null;
        }

        $lastEntry = end($data);
        return $lastEntry['value'];
    }

    /**
     * Fetch the last row of every column from an RRD file in a single rrdtool invocation.
     *
     * Returns an associative array mapping canonical metric names (traffic_in,
     * traffic_out, …) to their last numeric value, or null when unavailable.
     *
     * @return array<string, float|null>
     */
    public function getLastValues($rrdPath): array
    {
        $row = $this->fetchLastRow($rrdPath, '10m');

        if (empty($row)) {
            return [];
        }

        $result = [];
        foreach ($this->allKnownMetrics() as $canonical => $aliases) {
            foreach ($aliases as $alias) {
                if (array_key_exists($alias, $row) && $this->isValidValue($row[$alias])) {
                    $result[$canonical] = (float) $row[$alias];
                    continue 2;
                }
            }
        }

        return $result;
    }

    /**
     * Run rrdtool fetch once and return the last data row keyed by column header.
     *
     * @return array<string, string|null>
     */
    private function fetchLastRow($rrdPath, $period = '1h')
    {
        if (!file_exists($rrdPath)) {
            return [];
        }

        $end = time();
        $start = $this->periodStart($period, $end);

        $command = [
            $this->rrdtoolPath,
            'fetch',
            $rrdPath,
            'AVERAGE',
            '-s',
            (string)$start,
            '-e',
            (string)$end,
        ];

        $process = $this->fetchProcess($command);
        $process->run();

        if (!$process->isSuccessful()) {
            Log::warning('WeathermapNG: rrdtool fetch failed', [
                'path' => $rrdPath,
                'error' => $process->getErrorOutput(),
            ]);
            return [];
        }

        return $this->parseLastRow($process->getOutput());
    }

    private function fetchProcess(array $command): Process
    {
        $daemon = config('weathermapng.rrdcached.socket');
        if (!$daemon && class_exists(\App\Facades\LibrenmsConfig::class)) {
            $daemon = \App\Facades\LibrenmsConfig::get('rrdcached');
        }
        $environment = [];
        if ($daemon) {
            $command[] = '--daemon';
            $command[] = $daemon;
            if (!str_starts_with($daemon, '/') && !str_starts_with($daemon, 'unix:')) {
                $base = (string) config('weathermapng.rrd_base', '/opt/librenms/rrd');
                $environment['RRDCACHED_STRIPPATH'] = rtrim($base, '/') . '/';
            }
        }

        return new Process($command, null, $environment);
    }

    private function periodStart(string $period, int $end): int
    {
        if (preg_match('/^\s*(\d+)\s*([smhdw])\s*$/i', $period, $matches)) {
            $units = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800];
            $multiplier = $units[strtolower($matches[2])];
            $amount = filter_var(ltrim($matches[1], '0') ?: '0', FILTER_VALIDATE_INT);
            if ($amount === false || $amount > intdiv(PHP_INT_MAX, $multiplier)) {
                throw new \InvalidArgumentException("Invalid RRD period: {$period}");
            }
            $seconds = $amount * $multiplier;
            $start = $end - $seconds;
        } else {
            $start = strtotime('-' . trim($period), $end);
        }

        if ($start === false || $start >= $end) {
            throw new \InvalidArgumentException("Invalid RRD period: {$period}");
        }

        return $start;
    }

    /**
     * Parse rrdtool fetch output and return the latest valid value per header.
     *
     * @return array<string, string|null>
     */
    private function parseLastRow($output): array
    {
        $lines = explode("\n", trim($output));
        $headers = [];
        $headerParsed = false;
        $lastRow = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if (empty($line)) {
                continue;
            }

            if (preg_match('/^error(?:\s|:|$)/i', $line) || stripos($line, 'rrdtool') === 0) {
                continue;
            }

            if (!$headerParsed && strpos($line, ':') === false) {
                $headers = preg_split('/\s+/', $line);

                if (isset($headers[0]) && in_array(strtolower($headers[0]), ['timestamp', 'time'], true)) {
                    array_shift($headers);
                }

                $headerParsed = true;
                continue;
            }

            if (strpos($line, ':') !== false) {
                $parts = explode(':', $line, 2);
                if (count($parts) !== 2) {
                    continue;
                }

                [$timestamp, $values] = $parts;
                $timestamp = trim($timestamp);
                $values = trim($values);

                if (!is_numeric($timestamp)) {
                    continue;
                }

                $valueArray = preg_split('/\s+/', $values);
                foreach ($headers as $i => $name) {
                    $value = isset($valueArray[$i]) ? str_replace(',', '.', trim($valueArray[$i])) : null;
                    if ($this->isValidValue($value)) {
                        $lastRow[$name] = $value;
                    }
                }
            }
        }

        return $lastRow;
    }

    /**
     * @return array<string, array<string>>
     */
    private function allKnownMetrics(): array
    {
        return [
            'traffic_in' => ['traffic_in', 'INOCTETS'],
            'traffic_out' => ['traffic_out', 'OUTOCTETS'],
            'packets_in' => ['packets_in', 'INPKTS'],
            'packets_out' => ['packets_out', 'OUTPKTS'],
            'errors_in' => ['errors_in', 'INERRORS'],
            'errors_out' => ['errors_out', 'OUTERRORS'],
        ];
    }

    private function isValidValue($value): bool
    {
        return $value !== null
            && $value !== 'nan'
            && $value !== 'NAN'
            && $value !== 'U'
            && $value !== '-nan'
            && is_numeric($value);
    }

    public function getAverageValue($rrdPath, $metric, $period = '1h')
    {
        $data = $this->fetch($rrdPath, $metric, $period);

        if (empty($data)) {
            return null;
        }

        $sum = 0;
        $count = 0;

        foreach ($data as $entry) {
            if ($entry['value'] > 0) {
                $sum += $entry['value'];
                $count++;
            }
        }

        return $count > 0 ? $sum / $count : null;
    }
}
