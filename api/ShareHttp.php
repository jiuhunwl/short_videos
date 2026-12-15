<?php
namespace ShortVideo;

/**
 * 分享链接的单跳请求。保持 URL 中的主机名用于 TLS 校验，固定实际连接地址。
 */
final class ShareHttp
{
    private static function isPublic($ip)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // PHP 8.0 的 NO_PRIV_RANGE / NO_RES_RANGE 未覆盖所有特殊用途网段。
        $bytes = inet_pton($ip);
        if (strlen($bytes) === 4) {
            [$a, $b, $c] = array_values(unpack('C*', $bytes));
            return $a < 224 && $a !== 0 && $a !== 127
                && !($a === 100 && $b >= 64 && $b <= 127)
                && !($a === 192 && $b === 0 && in_array($c, [0, 2], true))
                && !($a === 192 && $b === 88 && $c === 99)
                && !($a === 198 && ($b === 18 || $b === 19 || ($b === 51 && $c === 100)))
                && !($a === 203 && $b === 0 && $c === 113);
        }
        // 仅接受 2000::/3 全局单播，排除协议分配、文档及过渡地址。
        $prefix = bin2hex(substr($bytes, 0, 4));
        return preg_match('/^[23]/', $prefix) && !preg_match('/^(20010[01]|20010db8|2002|3fff0)/', $prefix);
    }

    // 仅供已校验的分享链接及快手、小红书作品页使用。每跳新建句柄，不继承代理或凭据。
    public static function open($url, $deadline)
    {
        $parts = ShareUrl::parse($url);
        if (!$parts || !str_starts_with($url, 'https://') || hrtime(true) >= $deadline) {
            return false;
        }
        $host = $parts['host'];
        if ($host !== parse_url($url, PHP_URL_HOST)) {
            return false;
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $address = null;
        foreach ($records ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($ip === null) {
                continue; // CNAME
            }
            if (!self::isPublic($ip)) {
                return false;
            }
            if (!$address || isset($record['ip'])) {
                $address = isset($record['ip']) ? $ip : "[$ip]";
            }
        }
        $remaining = (int)(($deadline - hrtime(true)) / 1_000_000);
        if (!$address || $remaining <= 0) {
            return false;
        }
        $ch = curl_init($url);
        if (!$ch || !curl_setopt_array($ch, [
            CURLOPT_PROXY => '',
            CURLOPT_RESOLVE => ["$host:443:$address"],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => min(2000, $remaining),
            CURLOPT_TIMEOUT_MS => $remaining,
            CURLOPT_RETURNTRANSFER => true,
        ])) {
            return false;
        }
        return $ch;
    }

    public static function redirect($url, $userAgent, $deadline)
    {
        $ch = self::open($url, $deadline);
        if (!$ch) {
            return null;
        }
        $headerSize = $bodySize = $locations = 0;
        // 用 GET 兼容不支持 HEAD 的短链，不下载作品页或向客户端输出响应体。
        $ok = curl_setopt_array($ch, [
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headerSize, &$locations) {
                $headerSize += strlen($line);
                if (stripos($line, 'Location:') === 0) {
                    $locations++;
                }
                return $headerSize <= 32768 && $locations <= 1 ? strlen($line) : 0;
            },
            CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$bodySize) {
                $bodySize += strlen($data);
                return $bodySize <= 16384 ? strlen($data) : 0;
            },
        ]) && curl_exec($ch) !== false;
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // 由 libcurl 解析相对 Location，调用方在下一跳之前重新匹配平台。
        $next = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        return $ok && $locations === 1 && in_array($status, [301, 302, 303, 307, 308], true) ? $next : null;
    }
}
