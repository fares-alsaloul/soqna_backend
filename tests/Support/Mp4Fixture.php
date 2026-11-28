<?php

namespace Tests\Support;

/** Builds a minimal MP4 (ftyp + moov/mvhd + mdat padding) for upload tests; no real video frames. */
final class Mp4Fixture
{
    public static function bytes(int $seconds, int $padBytes = 0, int $version = 0): string
    {
        $box = fn (string $type, string $body): string => pack('N', 8 + strlen($body)).$type.$body;
        $ftyp = $box('ftyp', 'isom'.pack('N', 512).'isomiso2avc1mp41');
        $timescale = 1000;
        $mvhd = $version === 1
            ? chr(1)."\0\0\0".pack('J', 0).pack('J', 0).pack('N', $timescale).pack('J', $seconds * $timescale).str_repeat("\0", 80)
            : chr(0)."\0\0\0".pack('N', 0).pack('N', 0).pack('N', $timescale).pack('N', $seconds * $timescale).str_repeat("\0", 80);
        $moov = $box('moov', $box('mvhd', $mvhd));

        return $ftyp.$box('free', '').$moov.$box('mdat', str_repeat("\0", $padBytes));
    }

    public static function file(int $seconds, int $padBytes = 0, int $version = 0): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mp4');
        file_put_contents($path, self::bytes($seconds, $padBytes, $version));

        return $path;
    }
}
