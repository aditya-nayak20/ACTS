<?php
declare(strict_types=1);

/* Exactly two HTTPS read endpoints. No signing, credentials, proxy override, or order method. */
function acts_coindcx_public_get(string $endpoint, array $query = []): array
{
    $paths = ['markets'=>'/exchange/v1/markets_details', 'candles'=>'/market_data/candles'];
    if (!isset($paths[$endpoint]) || !extension_loaded('curl')) {
        throw new RuntimeException('CoinDCX public client is unavailable.');
    }
    $url = 'https://api.coindcx.com' . $paths[$endpoint];
    if ($query !== []) {
        $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    $curl = curl_init($url);
    $body = '';
    curl_setopt_array($curl, [
        CURLOPT_HTTPGET=>true, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_CONNECTTIMEOUT_MS=>3000, CURLOPT_TIMEOUT_MS=>8000,
        CURLOPT_HTTPHEADER=>['Accept: application/json'],
        CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 4 * 1024 * 1024) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($ok === false || $status !== 200) {
        throw new RuntimeException('CoinDCX public market data is unavailable.');
    }
    $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($decoded) || !array_is_list($decoded)) {
        throw new RuntimeException('Unexpected CoinDCX response.');
    }
    return $decoded;
}
