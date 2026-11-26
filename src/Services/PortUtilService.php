<?php

namespace LibreNMS\Plugins\WeathermapNG\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PortUtilService
{
    private RrdDataService $rrdService;

    public function __construct(RrdDataService $rrdService)
    {
        $this->rrdService = $rrdService;
    }

    /**
     * Prime the RrdDataService request-local caches for port and device info
     so getPortData() doesn't fire per-port queries during bulk link traffic
     reads. Delegates to the same RrdDataService instance used by getPortData.
     */
    public function preloadForPorts(array $portIds, array $deviceIds): void
    {
        $this->rrdService->preloadPortInfo($portIds);
        $this->rrdService->preloadDeviceInfo($deviceIds);
    }

    public function linkUtilBits(array $link): array
    {
        $portA = $link['port_id_a'] ?? null;
        $portB = $link['port_id_b'] ?? null;
        $bandwidth = $link['bandwidth_bps'] ?? null;

        if (!$portA && !$portB) {
            return [
                'in_bps' => null,
                'out_bps' => null,
                'pct' => null,
                'err' => 'No ports configured',
            ];
        }

        if (!$bandwidth || $bandwidth <= 0) {
            $speeds = array_filter([
                $portA ? $this->rrdService->getPortSpeed((int) $portA) : null,
                $portB ? $this->rrdService->getPortSpeed((int) $portB) : null,
            ]);
            $bandwidth = $speeds ? min($speeds) : null;
        }

        $dataA = $portA ? $this->getPortData((int) $portA) : null;
        $dataB = $portB ? $this->getPortData((int) $portB) : null;

        $inValues = array_filter([$dataA['in'] ?? null, $dataB['out'] ?? null], fn ($value) => $value !== null);
        $outValues = array_filter([$dataA['out'] ?? null, $dataB['in'] ?? null], fn ($value) => $value !== null);
        $inBps = $inValues ? max($inValues) : null;
        $outBps = $outValues ? max($outValues) : null;

        $utilization = null;
        $trafficValues = array_filter([$inBps, $outBps], fn ($value) => $value !== null);
        if ($bandwidth && $trafficValues) {
            // Use max for full-duplex links (both directions can saturate independently)
            $utilization = round(max($trafficValues) / $bandwidth * 100, 2);
        }

        $result = [
            'in_bps' => $inBps,
            'out_bps' => $outBps,
            'pct' => $utilization,
            'bandwidth' => $bandwidth,
            'err' => $trafficValues ? null : 'No RRD data available',
        ];

        // Debug-gated server log only (never the live/SSE payload): the four
        // raw per-endpoint counters behind max(A.in, B.out) / max(A.out, B.in).
        // Lets an operator trace an inflated in_bps/out_bps back to one
        // counter — e.g. a mismatched endpoint or a wrong RRD unit — without
        // exposing raw port IDs/counters to every embed/SSE consumer.
        if (config('weathermapng.debug', false)) {
            Log::debug('WeathermapNG linkUtilBits', [
                'port_a' => $portA,
                'port_b' => $portB,
                'a_in' => $dataA['in'] ?? null,
                'a_out' => $dataA['out'] ?? null,
                'b_in' => $dataB['in'] ?? null,
                'b_out' => $dataB['out'] ?? null,
                'in_bps' => $inBps,
                'out_bps' => $outBps,
            ]);
        }

        return $result;
    }

    public function getPortData(int $portId): ?array
    {
        // Avoid reusing cached values from the previous octets/s implementation.
        $cacheKey = "weathermapng.port.traffic.v2.{$portId}";
        $cacheTtl = config('weathermapng.cache_ttl', 300);

        if (!class_exists(Cache::class)) {
            return $this->fetchPortData($portId);
        }

        $unavailableKey = "{$cacheKey}.unavailable";
        if (Cache::get($unavailableKey)) {
            return null;
        }

        return Cache::remember($cacheKey, $cacheTtl, function () use ($portId, $unavailableKey) {
            $traffic = $this->fetchPortData($portId);
            if ($traffic === null) {
                Cache::put($unavailableKey, true, 10);
            }
            return $traffic;
        });
    }

    public function deviceAggregateBits(int $deviceId): array
    {
        $cacheKey = "weathermapng.device.{$deviceId}.aggregate.v2";
        $cacheTtl = config('weathermapng.cache_ttl', 300);

        if (!class_exists(Cache::class)) {
            return $this->fetchDeviceAggregate($deviceId);
        }

        return Cache::remember($cacheKey, $cacheTtl, function () use ($deviceId) {
            return $this->fetchDeviceAggregate($deviceId);
        });
    }

    private function fetchPortData(int $portId): ?array
    {
        // RRD is the single source of truth
        $rrdData = $this->rrdService->getPortTraffic($portId);

        if ($rrdData !== null) {
            return $rrdData;
        }

        Log::warning("WeathermapNG: No RRD data for port {$portId}");
        return null;
    }

    private function fetchDeviceAggregate(int $deviceId): array
    {
        // Sum traffic from all ports on the device
        $portIds = \Illuminate\Support\Facades\DB::table('ports')
            ->where('device_id', $deviceId)
            ->where('ignore', 0)
            ->where('disabled', 0)
            ->pluck('port_id')
            ->all();

        $in = 0;
        $out = 0;
        foreach ($portIds as $portId) {
            $traffic = $this->getPortData((int) $portId);
            if ($traffic !== null) {
                $in += (int) ($traffic['in'] ?? 0);
                $out += (int) ($traffic['out'] ?? 0);
            }
        }

        return ['in' => $in, 'out' => $out];
    }
}
