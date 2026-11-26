<?php

namespace LibreNMS\Plugins\WeathermapNG\Tests;

use LibreNMS\Plugins\WeathermapNG\RRD\RRDTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class RRDToolTest extends TestCase
{
    protected RRDTool $rrdTool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rrdTool = new RRDTool();
    }

    /** @test */
    public function rrdtool_can_be_instantiated()
    {
        $this->assertInstanceOf(RRDTool::class, $this->rrdTool);
    }

    /** @test */
    public function rrdtool_has_required_methods()
    {
        $this->assertTrue(method_exists($this->rrdTool, 'fetch'));
        $this->assertTrue(method_exists($this->rrdTool, 'getLastValue'));
        $this->assertTrue(method_exists($this->rrdTool, 'getAverageValue'));
        $this->assertTrue(method_exists($this->rrdTool, 'getLastValues'));
    }

    /** @test */
    public function fetch_returns_empty_array_for_nonexistent_file()
    {
        $result = $this->rrdTool->fetch('/nonexistent/file.rrd', 'traffic_in');
        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    /** @test */
    public function getLastValue_returns_null_for_nonexistent_file()
    {
        $result = $this->rrdTool->getLastValue('/nonexistent/file.rrd', 'traffic_in');
        $this->assertNull($result);
    }

    /** @test */
    public function getAverageValue_returns_null_for_nonexistent_file()
    {
        $result = $this->rrdTool->getAverageValue('/nonexistent/file.rrd', 'traffic_in');
        $this->assertNull($result);
    }

    /** @test */
    public function getLastValues_returns_empty_array_for_nonexistent_file()
    {
        $result = $this->rrdTool->getLastValues('/nonexistent/file.rrd');
        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    /** @test */
    public function getLastValues_returns_both_traffic_metrics_from_single_invocation()
    {
        // Simulate rrdtool fetch output with both traffic_in and traffic_out columns.
        // Uses Reflection to test the private parseLastRow parser directly.
        $output = "traffic_in traffic_out\n" .
                  "1700000000: 1000 2000\n" .
                  "1700000300: 1500 2500\n";

        $ref = new \ReflectionMethod($this->rrdTool, 'parseLastRow');
        $row = $ref->invoke($this->rrdTool, $output);

        $this->assertIsArray($row);
        $this->assertEquals('1500', $row['traffic_in']);
        $this->assertEquals('2500', $row['traffic_out']);
    }

    private function parseOutput(string $output, string $metric): array
    {
        $method = (new \ReflectionClass($this->rrdTool))->getMethod('parseRRDOutput');

        return $method->invoke($this->rrdTool, $output, $metric);
    }

    /** @test */
    public function parses_values_when_header_includes_timestamp_column()
    {
        $output = <<<'RRD'
            timestamp traffic_in traffic_out
            1750000000: 1000 2000
            1750000060: 1500 2500
            RRD;

        $this->assertSame([
            ['timestamp' => 1750000000, 'value' => 1000.0],
            ['timestamp' => 1750000060, 'value' => 1500.0],
        ], $this->parseOutput($output, 'traffic_in'));
    }

    /** @test */
    public function skips_unknown_values_when_header_includes_timestamp_column()
    {
        $output = <<<'RRD'
            timestamp traffic_in
            1750000000: 1000
            1750000060: U
            1750000120: nan
            1750000180: 1700
            RRD;

        $values = $this->parseOutput($output, 'traffic_in');

        $this->assertCount(2, $values);
        $this->assertSame(1000.0, $values[0]['value']);
        $this->assertSame(1700.0, $values[1]['value']);
    }

    /** @test */
    public function last_row_parser_aligns_values_without_timestamp_column()
    {
        $output = <<<'RRD'
            timestamp traffic_in traffic_out
            1750000000: 1000 2000
            1750000060: 1500 2500
            RRD;

        $method = (new \ReflectionClass($this->rrdTool))->getMethod('parseLastRow');
        $row = $method->invoke($this->rrdTool, $output);

        $this->assertSame('1500', $row['traffic_in']);
        $this->assertSame('2500', $row['traffic_out']);
    }

    public function test_last_row_parser_skips_unknown_samples_per_direction(): void
    {
        $output = "INOCTETS OUTOCTETS\n" .
            "1750000000: 125 250\n" .
            "1750000300: 0 nan\n" .
            "1750000600: -nan U\n";
        $method = new \ReflectionMethod($this->rrdTool, 'parseLastRow');

        $this->assertSame(['INOCTETS' => '0', 'OUTOCTETS' => '250'], $method->invoke($this->rrdTool, $output));
        $this->assertSame([], $method->invoke($this->rrdTool, "INOCTETS OUTOCTETS\n1750000600: nan U\n"));
    }

    public function test_headers_containing_error_counters_are_not_treated_as_error_messages(): void
    {
        $output = "INOCTETS OUTOCTETS INERRORS OUTERRORS\n" .
            "1750000000: 1.5e+02 2.5e+02 0 0\n" .
            "1750000300: -nan -nan -nan -nan\n";
        $method = new \ReflectionMethod($this->rrdTool, 'parseLastRow');

        $this->assertSame([
            'INOCTETS' => '1.5e+02',
            'OUTOCTETS' => '2.5e+02',
            'INERRORS' => '0',
            'OUTERRORS' => '0',
        ], $method->invoke($this->rrdTool, $output));
        $this->assertSame([['timestamp' => 1750000000, 'value' => 250.0]], $this->parseOutput($output, 'traffic_out'));
    }

    public function test_parses_locale_decimal_separator(): void
    {
        $output = "INOCTETS OUTOCTETS\n1750000000: 1,25e+02 2,50e+02\n";
        $method = new \ReflectionMethod($this->rrdTool, 'parseLastRow');

        $this->assertSame(['INOCTETS' => '1.25e+02', 'OUTOCTETS' => '2.50e+02'], $method->invoke($this->rrdTool, $output));
        $this->assertSame([['timestamp' => 1750000000, 'value' => 125.0]], $this->parseOutput($output, 'traffic_in'));
    }

    public function test_rrdcached_socket_and_remote_path_prefix_are_passed_to_fetch_process(): void
    {
        $method = new \ReflectionMethod($this->rrdTool, 'fetchProcess');
        $previous = config('weathermapng.rrdcached.socket');
        $previousBase = config('weathermapng.rrd_base');
        config(['weathermapng.rrdcached.socket' => 'unix:/run/rrdcached.sock']);
        try {
            $process = $method->invoke($this->rrdTool, ['rrdtool', 'fetch']);
            $this->assertStringContainsString('--daemon', $process->getCommandLine());
            $this->assertStringContainsString('unix:/run/rrdcached.sock', $process->getCommandLine());
            $this->assertArrayNotHasKey('RRDCACHED_STRIPPATH', $process->getEnv());

            config(['weathermapng.rrdcached.socket' => 'tcp:127.0.0.1:42217', 'weathermapng.rrd_base' => '/opt/librenms/rrd/']);
            $process = $method->invoke($this->rrdTool, ['rrdtool', 'fetch']);
            $this->assertStringContainsString('tcp:127.0.0.1:42217', $process->getCommandLine());
            $this->assertSame('/opt/librenms/rrd/', $process->getEnv()['RRDCACHED_STRIPPATH']);

            $process = $method->invoke($this->rrdTool, [PHP_BINARY, '-r', 'echo getenv("RRDCACHED_STRIPPATH");', '--']);
            $process->mustRun();
            $this->assertSame('/opt/librenms/rrd/', $process->getOutput());
        } finally {
            config(['weathermapng.rrdcached.socket' => $previous, 'weathermapng.rrd_base' => $previousBase]);
        }
    }

    public function test_short_periods_are_durations_instead_of_timezone_offsets(): void
    {
        $method = new \ReflectionMethod($this->rrdTool, 'periodStart');
        $end = 1700000000;
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Stockholm');
        try {
            $this->assertSame($end - 600, $method->invoke($this->rrdTool, '10m', $end));
            $this->assertSame($end - 300, $method->invoke($this->rrdTool, '5m', $end));
            $this->assertSame($end - 3600, $method->invoke($this->rrdTool, '1h', $end));
            $this->assertSame($end - 7200, $method->invoke($this->rrdTool, '2 hours', $end));
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function test_invalid_period_is_rejected(): void
    {
        $method = new \ReflectionMethod($this->rrdTool, 'periodStart');
        $this->expectException(\InvalidArgumentException::class);
        $method->invoke($this->rrdTool, '0m', 1700000000);
    }

    public function test_fetches_recent_values_from_a_real_rrd(): void
    {
        $binary = getenv('WEATHERMAPNG_TEST_RRDTOOL');
        if (!$binary || !is_file($binary)) {
            $this->markTestSkipped('Set WEATHERMAPNG_TEST_RRDTOOL to an rrdtool executable');
        }

        $path = tempnam(sys_get_temp_dir(), 'wmng_rrd_');
        $this->assertNotFalse($path);
        unlink($path);
        $previousPath = config('weathermapng.rrdtool_path');
        $previousSocket = config('weathermapng.rrdcached.socket');
        config(['weathermapng.rrdtool_path' => $binary, 'weathermapng.rrdcached.socket' => null]);

        try {
            $now = time();
            $create = new Process([
                $binary, 'create', $path, '--start', (string) ($now - 600), '--step', '60',
                'DS:INOCTETS:GAUGE:120:0:U', 'DS:OUTOCTETS:GAUGE:120:0:U', 'RRA:AVERAGE:0.5:1:20',
            ]);
            $create->mustRun();
            $update = new Process([
                $binary, 'update', $path,
                ($now - 240) . ':100:200', ($now - 180) . ':100:200',
                ($now - 120) . ':100:200', ($now - 60) . ':100:200',
            ]);
            $update->mustRun();

            $tool = new RRDTool();
            $values = $tool->getLastValues($path);
            $this->assertEqualsWithDelta(100, $values['traffic_in'], 0.01);
            $this->assertEqualsWithDelta(200, $values['traffic_out'], 0.01);
            $this->assertEqualsWithDelta(100, $tool->getLastValue($path, 'traffic_in'), 0.01);
            $this->assertNotEmpty($tool->fetch($path, 'traffic_in', '1h'));
        } finally {
            config(['weathermapng.rrdtool_path' => $previousPath, 'weathermapng.rrdcached.socket' => $previousSocket]);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
