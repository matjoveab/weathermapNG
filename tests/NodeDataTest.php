<?php

use PHPUnit\Framework\TestCase;
use LibreNMS\Plugins\WeathermapNG\Models\Link;
use LibreNMS\Plugins\WeathermapNG\Models\Map;
use LibreNMS\Plugins\WeathermapNG\Models\Node;
use LibreNMS\Plugins\WeathermapNG\Services\AlertService;
use LibreNMS\Plugins\WeathermapNG\Services\DeviceDataService;
use LibreNMS\Plugins\WeathermapNG\Services\DeviceMetricsService;
use LibreNMS\Plugins\WeathermapNG\Services\LinkDataService;
use LibreNMS\Plugins\WeathermapNG\Services\NodeDataService;
use LibreNMS\Plugins\WeathermapNG\Services\PortUtilService;

class NodeDataTest extends TestCase
{
    public function test_node_model_attributes()
    {
        // Skip test if Laravel Eloquent is not available (plugin runs within LibreNMS)
        if (!class_exists('Illuminate\Database\Eloquent\Model')) {
            $this->markTestSkipped('Laravel Eloquent not available in test environment');
        }

        $node = new Node([
            'map_id' => 1,
            'label' => 'Test Node',
            'x' => 100,
            'y' => 200,
            'device_id' => null,
            'meta' => ['key' => 'value']
        ]);

        $this->assertNull($node->id);
        $this->assertEquals('Test Node', $node->label);
        $this->assertEquals(100, $node->x);
        $this->assertEquals(200, $node->y);
        $this->assertNull($node->device_id);
        $this->assertEquals(['key' => 'value'], $node->meta);
    }

    public function test_node_status_without_device()
    {
        // Skip test if Laravel Eloquent is not available (plugin runs within LibreNMS)
        if (!class_exists('Illuminate\Database\Eloquent\Model')) {
            $this->markTestSkipped('Laravel Eloquent not available in test environment');
        }

        $node = new Node(['device_id' => null]);
        $this->assertEquals('unknown', $node->status);
    }

    public function test_live_node_status_uses_same_boolean_status_as_node_model(): void
    {
        $node = $this->getMockBuilder(Node::class)->onlyMethods(['resolveDevice'])->getMock();
        $node->device_id = 10;
        $node->method('resolveDevice')->willReturnOnConsecutiveCalls(
            ['status' => true],
            ['status' => false],
            ['status' => null]
        );
        $service = new DeviceDataService(
            $this->createMock(PortUtilService::class),
            $this->createMock(DeviceMetricsService::class)
        );

        $this->assertSame('up', $service->getNodeStatus($node));
        $this->assertSame('down', $service->getNodeStatus($node));
        $this->assertSame('unknown', $service->getNodeStatus($node));
    }

    public function test_mapped_ports_do_not_trigger_device_wide_reads_for_missing_or_zero_traffic(): void
    {
        $portUtil = $this->createMock(PortUtilService::class);
        $portUtil->expects($this->exactly(2))->method('getPortData')
            ->willReturnCallback(fn (int $id) => $id === 101 ? null : ['in' => 0, 'out' => 0]);
        $deviceData = $this->createMock(DeviceDataService::class);
        $deviceData->expects($this->never())->method('getDeviceTraffic');
        $deviceData->method('getNodeStatus')->willReturn('up');
        $service = new NodeDataService($portUtil, $deviceData, $this->createMock(AlertService::class), $this->createMock(LinkDataService::class));

        $nodeA = (new Node())->forceFill(['id' => 1, 'device_id' => 10]);
        $nodeB = (new Node())->forceFill(['id' => 2, 'device_id' => 20]);
        $link = new Link(['src_node_id' => 1, 'dst_node_id' => 2, 'port_id_a' => 101, 'port_id_b' => 102]);
        $map = new Map();
        $map->setRelation('nodes', collect([$nodeA, $nodeB]));
        $map->setRelation('links', collect([$link]));
        $previous = config('weathermapng.show_node_metrics');
        config(['weathermapng.show_node_metrics' => false]);
        try {
            $data = $service->buildNodeData($map);
            $this->assertSame('none', $data[1]['traffic']['source']);
            $this->assertSame('none', $data[2]['traffic']['source']);
        } finally {
            config(['weathermapng.show_node_metrics' => $previous]);
        }
    }

    public function test_node_without_mapped_ports_still_uses_device_aggregate(): void
    {
        $portUtil = $this->createMock(PortUtilService::class);
        $portUtil->expects($this->never())->method('getPortData');
        $deviceData = $this->createMock(DeviceDataService::class);
        $deviceData->method('getNodeStatus')->willReturn('up');
        $deviceData->expects($this->once())->method('getDeviceTraffic')->with(10)
            ->willReturn(['in_bps' => 100, 'out_bps' => 200, 'sum_bps' => 300, 'source' => 'device']);
        $service = new NodeDataService($portUtil, $deviceData, $this->createMock(AlertService::class), $this->createMock(LinkDataService::class));
        $node = (new Node())->forceFill(['id' => 1, 'device_id' => 10]);
        $map = new Map();
        $map->setRelation('nodes', collect([$node]));
        $map->setRelation('links', collect([]));
        $previous = config('weathermapng.show_node_metrics');
        config(['weathermapng.show_node_metrics' => false]);
        try {
            $this->assertSame(300, $service->buildNodeData($map)[1]['traffic']['sum_bps']);
        } finally {
            config(['weathermapng.show_node_metrics' => $previous]);
        }
    }
}
