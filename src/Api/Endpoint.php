<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\Notifuse\Api;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Sprawdzenie, czy pod adres serwera Notifuse wolno wysłać żądanie z kluczem API.
 *
 * Ten sam wzór, co `Quince\Cmp\Sync\Endpoint` i wysyłka w quince_events. Adres
 * wpisuje sprzedawca, a moduł wysyła tam żądania z serwera sklepu razem
 * z `Authorization: Bearer <klucz API>`. Bez sprawdzenia:
 *
 * - `http://` puszcza klucz otwartym tekstem;
 * - `https://127.0.0.1:8080/`, `https://10.0.0.5/` czy `https://169.254.169.254/`
 *   (usługa metadanych u dostawców chmurowych) robią z pola w panelu narzędzie
 *   do odpytywania sieci, w której stoi sklep. Odpowiedź wraca do panelu
 *   (lista list Notifuse), więc to pełny odczyt, nie ślepe żądanie.
 *
 * Sprawdzamy adres, pod który połączenie faktycznie pójdzie, a nie sam napis:
 * domena wskazująca na `127.0.0.1` wygląda niewinnie. Wynik rozwiązania nazwy
 * zwracamy wywołującemu, żeby przypiął go do połączenia.
 */
final class Endpoint
{
    /**
     * @return array{ok:bool,error:string,host:string,port:int,ip:string}
     */
    public static function sprawdz(string $adres): array
    {
        $zle = static fn (string $powod): array => [
            'ok' => false, 'error' => $powod, 'host' => '', 'port' => 0, 'ip' => '',
        ];

        if (filter_var($adres, FILTER_VALIDATE_URL) === false || !str_starts_with(strtolower($adres), 'https://')) {
            return $zle('The Notifuse address must be an absolute https:// address.');
        }

        $czesci = parse_url($adres);
        $host = (string) ($czesci['host'] ?? '');

        if ($host === '') {
            return $zle('The Notifuse address has no host name.');
        }

        $port = (int) ($czesci['port'] ?? 443);
        $adresy = self::rozwiaz($host);

        if ($adresy === []) {
            return $zle('The Notifuse host name does not resolve to any address.');
        }

        // Stały napis bez adresu IP: idzie do tłumaczenia w panelu.
        foreach ($adresy as $ip) {
            if (!self::publiczny($ip)) {
                return $zle('The Notifuse address points inside this server\'s own network.');
            }
        }

        return ['ok' => true, 'error' => '', 'host' => $host, 'port' => $port, 'ip' => $adresy[0]];
    }

    /**
     * Wpis do `CURLOPT_RESOLVE`: połączenie przypięte do sprawdzonego adresu.
     * Adres IPv6 musi tam stać w nawiasach kwadratowych.
     *
     * @param array{host:string,port:int,ip:string} $ocena
     */
    public static function resolveEntry(array $ocena): string
    {
        $ip = str_contains($ocena['ip'], ':') ? '[' . $ocena['ip'] . ']' : $ocena['ip'];

        return trim($ocena['host'], '[]') . ':' . $ocena['port'] . ':' . $ip;
    }

    /**
     * Adresy, pod które rozwiązuje się nazwa. Literał adresu zwracamy bez pytania DNS-u.
     *
     * @return array<int,string>
     */
    private static function rozwiaz(string $host): array
    {
        $goly = trim($host, '[]');

        if (filter_var($goly, FILTER_VALIDATE_IP) !== false) {
            return [$goly];
        }

        $out = [];

        // Przy błędzie obie funkcje zwracają false; `(array) false` dałoby jeden
        // pusty adres, więc sprawdzamy wynik, zamiast go rzutować.
        $v4 = @gethostbynamel($host);

        foreach (is_array($v4) ? $v4 : [] as $ip) {
            $out[] = (string) $ip;
        }

        $v6 = @dns_get_record($host, DNS_AAAA);

        foreach (is_array($v6) ? $v6 : [] as $wpis) {
            if (isset($wpis['ipv6'])) {
                $out[] = (string) $wpis['ipv6'];
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Czy adres leży poza sieciami, do których serwer nie powinien sięgać na cudze polecenie.
     *
     * `FILTER_FLAG_NO_PRIV_RANGE` odcina `10/8`, `172.16/12`, `192.168/16` i `fc00::/7`,
     * a `FILTER_FLAG_NO_RES_RANGE` pętlę zwrotną, `169.254/16` z usługą metadanych,
     * `0.0.0.0/8` oraz odpowiedniki w IPv6.
     */
    private static function publiczny(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}
