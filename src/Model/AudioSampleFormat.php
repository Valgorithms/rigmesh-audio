<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Model;

use InvalidArgumentException;

enum AudioSampleFormat: string
{
    case S16le = 's16le';
    case F32le = 'f32le';
    case ImaAdpcm = 'ima_adpcm';
    case Opus = 'opus';

    public function packetCode(): int
    {
        return match ($this) {
            self::S16le => 0,
            self::F32le => 1,
            self::ImaAdpcm => 2,
            self::Opus => 3,
        };
    }

    public static function fromPacketCode(int $code): self
    {
        return match ($code) {
            0 => self::S16le,
            1 => self::F32le,
            2 => self::ImaAdpcm,
            3 => self::Opus,
            default => throw new InvalidArgumentException("Unsupported RMAD codec code: {$code}."),
        };
    }
}
