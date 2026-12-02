<?php

$proxies = array_values(array_filter(
    array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))),
    static fn (string $proxy): bool => $proxy !== '',
));

foreach ($proxies as $proxy) {
    if (in_array($proxy, ['*', '**', 'REMOTE_ADDR'], true)) {
        throw new InvalidArgumentException('TRUSTED_PROXIES must contain explicit proxy IP addresses or CIDR ranges.');
    }

    [$address, $prefix] = array_pad(explode('/', $proxy, 2), 2, null);
    $ipVersion = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        ? 4
        : (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 6 : null);
    $maximumPrefix = $ipVersion === 4 ? 32 : ($ipVersion === 6 ? 128 : null);

    if ($maximumPrefix === null
        || ($prefix !== null && (! ctype_digit($prefix) || (int) $prefix < 1 || (int) $prefix > $maximumPrefix))) {
        throw new InvalidArgumentException('TRUSTED_PROXIES must contain explicit proxy IP addresses or CIDR ranges.');
    }
}

return [
    'proxies' => $proxies,
];
