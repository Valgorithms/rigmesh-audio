<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Driver;

use Valgorithms\Rigmesh\Protocol\Dto\AudioDeviceDescriptor;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

interface AudioDriverInterface
{
    public function driverName(): string;

    public function provenance(): Provenance;

    /**
     * @return list<AudioDeviceDescriptor>
     */
    public function listDevices(): array;

    public function readPcm(string $deviceId, int $frameCount, int $sampleRateHz = 48_000, int $channels = 2): string;

    public function writePcm(string $deviceId, string $pcm16Bytes, int $sampleRateHz = 48_000, int $channels = 2): bool;

    public function createVirtualDevice(string $name, string $direction = 'duplex', int $channels = 2): AudioDeviceDescriptor;

    public function close(): void;
}
