<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Model;

enum AudioDirection: string
{
    case Capture = 'capture';
    case Render = 'render';
    case Loopback = 'loopback';
    case Duplex = 'duplex';
    case Virtual = 'virtual';
    case Network = 'network';
}
