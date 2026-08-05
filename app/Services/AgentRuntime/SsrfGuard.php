<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime;

/**
 * SSRF hygiene for the open-web tools (ADR-0024 §39): refuse URLs that resolve
 * to private / reserved / link-local space (localhost, RFC-1918, the
 * 169.254.169.254 cloud-metadata endpoint, …). The resolver is injectable so
 * tests exercise the range logic with deterministic IPs instead of live DNS.
 */
final class SsrfGuard
{
    /** @var callable(string): list<string> */
    private $resolver;

    /** @param callable(string): list<string>|null $resolver */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? static fn (string $host): array => gethostbynamel($host) ?: [];
    }

    /**
     * The reason a URL is unsafe to fetch, or null when it's a public http(s)
     * URL. The string mirrors the VM's "Blocked: resolves to private" error
     * class so the two-strikes governance still applies.
     */
    public function blockReason(string $url): ?string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return 'Blocked: only http(s) URLs can be fetched.';
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return 'Blocked: the URL has no host.';
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return 'Blocked: resolves to private/localhost.';
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host);
        if ($ips === []) {
            return 'Blocked: host does not resolve (getaddrinfo ENOTFOUND).';
        }
        foreach ($ips as $ip) {
            if ($this->isPrivateOrReserved($ip)) {
                return 'Blocked: resolves to private/reserved address.';
            }
        }

        return null;
    }

    private function isPrivateOrReserved(string $ip): bool
    {
        // A public unicast IP survives both the private- and reserved-range
        // filters; anything that fails either (RFC-1918, loopback, link-local
        // incl. 169.254.169.254, etc.) is unsafe.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
