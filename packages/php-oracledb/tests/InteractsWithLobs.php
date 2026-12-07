<?php

declare(strict_types = 1);

namespace Rajska\Oracle\Database\Tests;

/**
 * The contents a LOB test writes and reads back: the large LOBs a test file
 * seeds, and a stream to bind.
 */
trait InteractsWithLobs
{
    /**
     * The large CLOB the LOB tests seed: 262,144 lines of 64 characters; line
     * n is the 8-digit n, a space, `ação café 日本`, a space, 41 `x` and LF
     * (71 bytes).
     */
    public function largeText(): string
    {
        $tail = " a\u{e7}\u{e3}o caf\u{e9} \u{65e5}\u{672c} " . str_repeat('x', 41) . "\n";
        $text = '';
        for ($line = 1; $line <= 262_144; ++$line) {
            $text .= \sprintf('%08d', $line) . $tail;
        }

        return $text;
    }

    /**
     * The large BLOB the LOB tests seed: the byte at offset k is k mod 256.
     */
    public function largeBinary(): string
    {
        return str_repeat(implode('', array_map(\chr(...), range(0, 255))), 65_536);
    }

    /**
     * An open stream at the start of $contents.
     *
     * @return resource
     */
    public function stream(string $contents): mixed
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }
}
