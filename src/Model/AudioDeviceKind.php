<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Model;

enum AudioDeviceKind: string
{
    case Speaker = 'speaker';
    case Microphone = 'microphone';
    case Headset = 'headset';
    case LineIn = 'line_in';
    case LineOut = 'line_out';
    case Loopback = 'loopback';
    case VirtualInput = 'virtual_input';
    case VirtualOutput = 'virtual_output';
    case AppLoopback = 'app_loopback';
    case Soundboard = 'soundboard';
    case NetworkStream = 'network_stream';
    case Misc = 'misc';
    case Unknown = 'unknown';
}
