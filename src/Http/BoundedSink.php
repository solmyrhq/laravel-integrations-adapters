<?php

declare(strict_types=1);

namespace Integrations\Adapters\Http;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A response body that throws DownloadTooLarge once more than $maxBytes are
 * written to it.
 */
class BoundedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    private int $written = 0;

    public function __construct(private readonly int $maxBytes, private readonly string $url)
    {
        $this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));
    }

    #[\Override]
    public function write(string $string): int
    {
        $this->written += mb_strlen($string, '8bit');

        if ($this->written > $this->maxBytes) {
            throw new DownloadTooLarge("Response from {$this->url} is larger than the download limit of {$this->maxBytes} bytes.");
        }

        return $this->stream->write($string);
    }
}
