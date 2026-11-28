<?php

namespace Modules\Reels\Support;

/**
 * Reads an MP4 file's structure without an external tool or package (D-144): the file must start with an "ftyp"
 * box, and the duration comes from the "mvhd" box inside "moov" (timescale and duration, versions 0 and 1).
 * Only the box headers and mvhd are read, so the file is never loaded into memory.
 */
final class Mp4Inspector
{
    private const MAX_BOXES = 10000;

    /** Duration in seconds (rounded up), or null when the file is not a readable MP4. */
    public static function durationSeconds(string $path): ?int
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            $size = (int) filesize($path);
            $first = self::header($handle, 0, $size);
            if ($first === null || $first['type'] !== 'ftyp') {
                return null;
            }

            $moov = self::find($handle, 0, $size, 'moov');
            if ($moov === null) {
                return null;
            }
            $mvhd = self::find($handle, $moov['body'], $moov['end'], 'mvhd');
            if ($mvhd === null) {
                return null;
            }

            return self::mvhdDuration($handle, $mvhd['body'], $mvhd['end']);
        } finally {
            fclose($handle);
        }
    }

    /**
     * The first box of the given type between two offsets, at this level only.
     *
     * @param  resource  $handle
     * @return array{type: string, body: int, end: int}|null
     */
    private static function find($handle, int $from, int $to, string $type): ?array
    {
        $offset = $from;
        for ($i = 0; $i < self::MAX_BOXES && $offset < $to; $i++) {
            $box = self::header($handle, $offset, $to);
            if ($box === null) {
                return null;
            }
            if ($box['type'] === $type) {
                return $box;
            }
            $offset = $box['end'];
        }

        return null;
    }

    /**
     * @param  resource  $handle
     * @return array{type: string, body: int, end: int}|null
     */
    private static function header($handle, int $offset, int $limit): ?array
    {
        if ($offset + 8 > $limit || fseek($handle, $offset) !== 0) {
            return null;
        }
        $raw = fread($handle, 8);
        if ($raw === false || strlen($raw) < 8) {
            return null;
        }
        $size = unpack('N', substr($raw, 0, 4))[1];
        $type = substr($raw, 4, 4);
        $body = $offset + 8;

        if ($size === 1) { // 64-bit size follows
            $large = fread($handle, 8);
            if ($large === false || strlen($large) < 8) {
                return null;
            }
            $size = unpack('J', $large)[1];
            $body += 8;
        } elseif ($size === 0) { // to the end of the enclosing space
            $size = $limit - $offset;
        }

        $end = $offset + $size;
        if ($size < $body - $offset || $end > $limit || ! preg_match('/^[\x20-\x7e]{4}$/', $type)) {
            return null;
        }

        return ['type' => $type, 'body' => $body, 'end' => $end];
    }

    /** @param  resource  $handle */
    private static function mvhdDuration($handle, int $body, int $end): ?int
    {
        if (fseek($handle, $body) !== 0) {
            return null;
        }
        $data = fread($handle, min(32, $end - $body));
        if ($data === false || strlen($data) < 20) {
            return null;
        }
        $version = ord($data[0]);
        if ($version === 1) {
            if (strlen($data) < 32) {
                return null;
            }
            $timescale = unpack('N', substr($data, 20, 4))[1];
            $duration = unpack('J', substr($data, 24, 8))[1];
        } else {
            $timescale = unpack('N', substr($data, 12, 4))[1];
            $duration = unpack('N', substr($data, 16, 4))[1];
        }
        if ($timescale <= 0 || $duration <= 0) {
            return null;
        }

        return (int) ceil($duration / $timescale);
    }
}
