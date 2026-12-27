<?php

declare(strict_types=1);

namespace Integrations\Adapters\Tests\Unit\Http;

use Integrations\Adapters\Http\CanonicalUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CanonicalUrlTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function canonicalForms(): array
    {
        return [
            'already canonical' => ['https://files.example/a?b=c', 'https://files.example/a?b=c'],
            'upper-case scheme and host' => ['HTTPS://Files.EXAMPLE/a', 'https://files.example/a'],
            'trailing dot' => ['https://files.example./a', 'https://files.example/a'],
            'internationalized' => ['https://bücher.example/a', 'https://xn--bcher-kva.example/a'],
            'underscore' => ['https://a_b.files.example/a', 'https://a_b.files.example/a'],
            'IPv4 literal' => ['http://93.184.215.14:8080/a', 'http://93.184.215.14:8080/a'],
            'IPv6 literal' => ['http://[2606:2800:220:1::]/a', 'http://[2606:2800:220:1::]/a'],
            'IPv6 literal in full' => ['http://[2606:2800:0220:0001:0000:0000:0000:0000]/a', 'http://[2606:2800:220:1::]/a'],
            'default port' => ['https://files.example:443/a', 'https://files.example/a'],
            'IPv4 literal with a trailing dot' => ['http://93.184.215.14./a', 'http://93.184.215.14/a'],
            'numeric label that is not the last' => ['http://123.example/a', 'http://123.example/a'],
        ];
    }

    #[DataProvider('canonicalForms')]
    public function test_it_returns_the_canonical_form(string $url, string $canonical): void
    {
        $this->assertSame($canonical, (string) CanonicalUrl::parse($url));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostsThatAreNotHostnames(): array
    {
        return [
            'percent-encoding' => ['http://foo%2ebar.example/a'],
            'two trailing dots' => ['http://files.example../a'],
            'only a dot' => ['http://./a'],
            'empty label' => ['http://files..example/a'],
            'name longer than 253 characters' => ['http://'.str_repeat('a.', 127).'example/a'],
            'label longer than 63 characters' => ['http://'.str_repeat('a', 64).'.example/a'],
            'numeric last label' => ['http://files.123/a'],
            'IPv4 with five parts' => ['http://1.2.3.4.5/a'],
            'IPv6 zone ID' => ['http://[fe80::1%25eth0]/a'],
            'disallowed code point' => ["http://\u{FFFD}.example/a"],
            'empty IPv6 literal' => ['http://[]/a'],
            'IPv4 literal in IPv6 brackets' => ['http://[93.184.215.14]/a'],
            'hexadecimal prefix without digits' => ['http://0x/a'],
            'IPv4 with a part over 255' => ['http://93.184.215.256/a'],
        ];
    }

    #[DataProvider('hostsThatAreNotHostnames')]
    public function test_it_refuses_a_host_that_is_not_a_hostname_or_an_ip_address(string $url): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to fetch a URL whose host is not a hostname or an IP address: ');

        CanonicalUrl::parse($url);
    }

    public function test_it_refuses_a_password(): void
    {
        $this->expectExceptionMessage('Refusing to fetch a URL with a user name or password in it.');

        CanonicalUrl::parse('https://:secret@files.example/a');
    }

    public function test_it_refuses_a_url_without_a_host(): void
    {
        $this->expectExceptionMessage('Cannot parse host from URL.');

        CanonicalUrl::parse('https:a');
    }
}
