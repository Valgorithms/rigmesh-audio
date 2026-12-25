<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Audio\Model;

final readonly class AudioFrame
{
    public const int FLAG_SILENCE = 0x01;
    public const int FLAG_DISCONTINUITY = 0x02;
    public const int FLAG_AEAD_AUTH = 0x04;

    public function __construct(
        public int $streamId,
        public int $seq,
        public AudioSampleFormat $codec,
        public int $sampleRateHz,
        public int $channels,
        public int $frameCount,
        public int $ptsUs,
        public int $flags,
        public string $payload,
    ) {
    }

    public function isSilent(): bool
    {
        return ($this->flags & self::FLAG_SILENCE) !== 0;
    }

    public function isDiscontinuity(): bool
    {
        return ($this->flags & self::FLAG_DISCONTINUITY) !== 0;
    }

    public function isAeadAuthenticated(): bool
    {
        return ($this->flags & self::FLAG_AEAD_AUTH) !== 0;
    }
}
