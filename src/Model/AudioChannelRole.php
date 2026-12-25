<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Model;

enum AudioChannelRole: string
{
    case HardwareInput = 'hardware_input';
    case VirtualInput = 'virtual_input';
    case NetworkInput = 'network_input';
    case Soundboard = 'soundboard';
    case HardwareBus = 'hardware_bus';
    case VirtualBus = 'virtual_bus';
    case NetworkBus = 'network_bus';
}
