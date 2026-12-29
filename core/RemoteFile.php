<?php
/**
 * RemoteFile — downloads a file that ChatGPT hands to an MCP tool.
 *
 * ChatGPT passes a temporary link to the file instead of the file itself. Only
 * OpenAI's own hosts are accepted: a tool that fetched any address could be
 * talked into probing the local network, or into carrying private text out in
 * the address, by something written on a card.
 */

class RemoteFile
{
    private const HOSTS = '~^(?:[a-z0-9-]+\.)*(?:oaiusercontent\.com|openai\.com|chatgpt\.com)$~D';
    private const MAX_REDIRECTS = 3;

    /**
     * Saves the file to a temporary path; the caller moves or deletes it.
     *
     * @return array{path:string,name:?string} name from the response, if given
     * @throws RuntimeException with a message the assistant can pass on
     */
    public static function download(string $url, int $maxSize, int $timeoutSec): array
    {
        $path = tempnam(sys_get_temp_dir(), 'bc_');
        if ($path === false) throw new RuntimeException('The server could not store the file');
        try {
            for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
                [$next, $name] = self::request(self::checked($url), $path, $maxSize, $timeoutSec);
                if ($next === null) return ['path' => $path, 'name' => $name];
                $url = $next;
            }
            throw new RuntimeException('The file link redirects too many times');
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }
    }

    private static function checked(string $url): string
    {
        $p = parse_url($url);
        $host = strtolower($p['host'] ?? '');
        if (strtolower($p['scheme'] ?? '') !== 'https' || isset($p['user']) || (isset($p['port']) && $p['port'] !== 443)
            || !preg_match(self::HOSTS, $host)) {
            // The rest of the address is a key to the file, so it isn't logged.
            error_log('RemoteFile refused host: ' . substr($host, 0, 200));
            throw new RuntimeException('Files can only be fetched from ChatGPT\'s own storage');
        }
        return $url;
    }

    /** @return array{0:?string,1:?string} [redirect target, file name] */
    private static function request(string $url, string $path, int $maxSize, int $timeoutSec): array
    {
        $out = fopen($path, 'wb');
        if (!$out) throw new RuntimeException('The server could not store the file');
        $size = 0;
        $tooBig = false;
        $name = null;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => max(1, $timeoutSec),
            CURLOPT_USERAGENT      => 'BravoCollab',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$name): int {
                if (stripos($line, 'content-disposition:') === 0) $name = self::dispositionName($line);
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use ($out, &$size, &$tooBig, $maxSize): int {
                $size += strlen($chunk);
                if ($size > $maxSize) {
                    $tooBig = true;
                    return 0; // makes curl stop
                }
                return (int) fwrite($out, $chunk);
            },
        ]);
        $ok     = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $next   = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $error  = curl_error($ch);
        curl_close($ch);
        fclose($out);

        if ($tooBig) throw new RuntimeException('File exceeds maximum size of ' . round($maxSize / 1048576) . ' MB');
        if ($ok === false) {
            error_log('RemoteFile download failed: ' . $error);
            throw new RuntimeException('The file could not be downloaded from ChatGPT');
        }
        if ($status >= 300 && $status < 400 && $next) return [$next, null];
        if ($status !== 200) throw new RuntimeException("ChatGPT's link to the file no longer works (HTTP {$status})");
        if ($size === 0) throw new RuntimeException('The file is empty');
        return [null, $name];
    }

    private static function dispositionName(string $header): ?string
    {
        if (preg_match("~filename\*\s*=\s*UTF-8''([^;\s]+)~i", $header, $m)) return rawurldecode($m[1]);
        if (preg_match('~filename\s*=\s*"([^"]+)"~i', $header, $m)) return $m[1];
        return preg_match('~filename\s*=\s*([^;\s]+)~i', $header, $m) ? $m[1] : null;
    }
}
