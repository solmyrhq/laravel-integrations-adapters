<?php

declare(strict_types=1);

namespace Integrations\Adapters\Http;

use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\UriInterface;
use RuntimeException;

use function Safe\inet_ntop;
use function Safe\inet_pton;
use function Safe\preg_match;

/**
 * Parses an http or https URL into the form that PublicUrlFetcher checks, pins
 * and requests. It refuses any host that libcurl would read differently from
 * Guzzle's Uri: a percent-encoded name, a numeric form such as 2130706433 or
 * 0x7f.1 for 127.0.0.1, or an IPv6 address with a zone ID.
 */
class CanonicalUrl
{
    private const string LABELS = '/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/';

    private const string NUMERIC_LABEL = '/^([0-9]+|0x[0-9a-f]*)$/';

    public static function parse(string $url): UriInterface
    {
        $uri = new Uri($url);

        if (! in_array($uri->getScheme(), ['http', 'https'], true)) {
            throw new RuntimeException("Refusing to fetch a URL with the scheme '{$uri->getScheme()}'.");
        }

        if ($uri->getUserInfo() !== '') {
            throw new RuntimeException('Refusing to fetch a URL with a user name or password in it.');
        }

        if ($uri->getHost() === '') {
            throw new RuntimeException('Cannot parse host from URL.');
        }

        return $uri->withHost(self::host($uri->getHost()));
    }

    private static function host(string $host): string
    {
        if (str_starts_with($host, '[')) {
            $canonical = self::ipv6($host);
        } else {
            $canonical = self::name($host);
        }

        if ($canonical === null) {
            throw new RuntimeException("Refusing to fetch a URL whose host is not a hostname or an IP address: {$host}");
        }

        return $canonical;
    }

    private static function ipv6(string $host): ?string
    {
        if (! str_ends_with($host, ']')) {
            return null;
        }

        $ip = mb_substr($host, 1, -1);

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }

        return '['.inet_ntop(inet_pton($ip)).']';
    }

    private static function name(string $host): ?string
    {
        $name = $host;
        if (str_ends_with($host, '.')) {
            $name = mb_substr($host, 0, -1);
        }

        if ($name === '') {
            return null;
        }

        $ascii = idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ, INTL_IDNA_VARIANT_UTS46);

        if ($ascii === false || mb_strlen($ascii) > 253 || preg_match(self::LABELS, $ascii) !== 1) {
            return null;
        }

        $labels = explode('.', $ascii);
        $endsInNumber = preg_match(self::NUMERIC_LABEL, array_pop($labels)) === 1;

        if ($endsInNumber && filter_var($ascii, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        return $ascii;
    }
}
