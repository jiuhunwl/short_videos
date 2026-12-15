<?php
namespace ShortVideo;

require_once __DIR__ . '/ShareHttp.php';

/**
 * 聚合入口只匹配域名，单平台入口独立校验并按需展开短链。
 */
final class ShareUrl
{
    // 只登记分享页和作品页，不匹配任意子域或媒体 CDN。
    private const HOSTS = [
        'douyin' => ['douyin.com', 'www.douyin.com', 'm.douyin.com', 'iesdouyin.com', 'www.iesdouyin.com'],
        'kuaishou' => ['kuaishou.com', 'www.kuaishou.com', 'm.kuaishou.com', 'v.m.chenzhongtech.com'],
        'xiaohongshu' => ['xiaohongshu.com', 'www.xiaohongshu.com', 'm.xiaohongshu.com'],
        'bilibili' => ['bilibili.com', 'www.bilibili.com', 'm.bilibili.com'],
        'weibo' => ['weibo.com', 'www.weibo.com', 'video.weibo.com', 'm.weibo.cn', 'weibo.cn'],
        'toutiao' => ['toutiao.com', 'www.toutiao.com', 'm.toutiao.com'],
        'pipixia' => ['pipix.com', 'www.pipix.com', 'h5.pipix.com'],
        'pipigx' => ['h5.ippzone.com', 'share.ippzone.com', 'h5.pipigx.com', 'www.pipigx.com', 'pipigx.com'],
        'zuiyou' => ['izuiyou.com', 'www.izuiyou.com', 'share.izuiyou.com', 'share.xiaochuankeji.cn'],
    ];

    private const SHORT_HOSTS = [
        'douyin' => ['v.douyin.com'],
        'kuaishou' => ['v.kuaishou.com'],
        'xiaohongshu' => ['xhslink.com', 'xhslink.cn', 'xhs.com'],
        'bilibili' => ['b23.tv', 'bili2233.cn'],
        'weibo' => ['t.cn'],
        'toutiao' => ['adshare.toutiao.com'],
        'zuiyou' => ['s.izuiyou.com'],
    ];

    // 聚合与抖音入口均接受整段分享文本，只取第一个链接。
    public static function extract($text)
    {
        if (preg_match('/https?:\/\/[^\s"\'<>，。；！？、（）]+/iu', $text, $matches)) {
            return rtrim($matches[0], ',.;!)]}');
        }
        return null;
    }

    public static function platform($url)
    {
        return self::parse($url)['platform'] ?? null;
    }

    public static function parse($url)
    {
        if (!is_string($url) || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || !preg_match('~^https?://[a-z0-9.-]+(?::[0-9]+)?(?:[/?#]|$)~i', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (empty($parts['host'])) {
            return null;
        }
        $port = strtolower($parts['scheme']) === 'https' ? 443 : 80;
        if (isset($parts['port']) && $parts['port'] !== $port) {
            return null;
        }

        $host = strtolower($parts['host']);
        $path = $parts['path'] ?? '/';
        // 快手移动分享页有轮换子域，只将作品路径映射到固定站点，不访问输入的子域。
        if (preg_match('/^[a-z0-9-]+\.m\.chenzhongtech\.com$/D', $host)
            && preg_match('~^/fw/photo/[\w-]+/?$~D', $path)) {
            $host = 'v.m.chenzhongtech.com';
        }
        foreach (self::HOSTS as $platform => $hosts) {
            if (in_array($host, $hosts, true) || in_array($host, self::SHORT_HOSTS[$platform] ?? [], true)) {
                return compact('platform', 'host', 'path') + ['query' => $parts['query'] ?? null];
            }
        }
        return null;
    }

    // 部分平台的短链与作品共用域名，只允许特定路径进入展开流程。
    private static function isShort($platform, $host, $path)
    {
        if (in_array($host, self::SHORT_HOSTS[$platform] ?? [], true)) {
            return true;
        }
        return match ($platform) {
            'kuaishou' => str_starts_with($path, '/f/'),
            'toutiao' => str_starts_with($path, '/is/'),
            'pipixia', 'zuiyou' => str_starts_with($path, '/s/'),
            default => false,
        };
    }

    public static function resolve($url, $platform, $userAgent = 'Mozilla/5.0')
    {
        $deadline = hrtime(true) + 5_000_000_000;
        $seen = [];
        while (($parts = self::parse($url)) && $parts['platform'] === $platform) {
            $host = $parts['host'];
            $path = $parts['path'];
            if ($host === 'xhs.com') {
                $host = 'xhslink.com';
            }
            // 旧 HTTP 分享地址统一升级为 HTTPS；保留作品参数，丢弃片段。
            $url = 'https://' . $host . $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
            if (!self::isShort($platform, $host, $path)) {
                return $url;
            }
            if (isset($seen[$url]) || count($seen) >= 3 || !preg_match('~^/[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*/?$~D', $path)) {
                return null;
            }
            $seen[$url] = true;
            $url = ShareHttp::redirect($url, $userAgent, $deadline);
            if (!$url || hrtime(true) >= $deadline) {
                return null;
            }
        }
        return null;
    }

    // 标准视频页返回 BV 号或数字 aid；番剧、动态等不交给普通视频接口。
    public static function bilibiliId($url)
    {
        $url = self::resolve($url, 'bilibili');
        $path = $url ? parse_url($url, PHP_URL_PATH) : '';
        if (preg_match('~^/video/(BV[a-z0-9]{10}|av[1-9][0-9]{0,19})/?$~iD', $path, $m)) {
            return strtolower(substr($m[1], 0, 2)) === 'av' ? substr($m[1], 2) : 'BV' . substr($m[1], 2);
        }
        return null;
    }
}
