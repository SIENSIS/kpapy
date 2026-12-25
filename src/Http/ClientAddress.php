<?php

declare(strict_types=1);

namespace Kpapy\Http;

/**
 * Per qui compta una adreça IP als límits de peticions: ella mateixa o, en IPv6, la seva xarxa /64.
 * Una sola connexió IPv6 té milions d'adreces, i amb una de diferent a cada petició no arribaria mai
 * al límit.
 */
final class ClientAddress
{
    public static function key(string $ip): string
    {
        $raw = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($ip);

        if ($raw === false) {
            return md5($ip);
        }

        // Una adreça IPv4 escrita com a IPv6 (::ffff:192.0.2.1) és una de sola, la mateixa que sense el prefix
        if (str_starts_with($raw, str_repeat("\0", 10) . "\xff\xff")) {
            return md5((string) inet_ntop(substr($raw, 12)));
        }

        return md5(inet_ntop(substr($raw, 0, 8) . str_repeat("\0", 8)) . '/64');
    }
}
