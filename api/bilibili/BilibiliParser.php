<?php
/**
 * @Author: JH-Ahua
 * @CreateTime: 2026/2/12 下午9:57
 * @email: admin@bugpk.com
 * @blog: www.jiuhunwl.cn
 * @Api: api.bugpk.com
 * @tip: bilibili作品视频&作品视频合集解析-新版
 */

class BilibiliParser
{
    private $cookie;
    private $userAgent;

    public function __construct($cookie)
    {
        // Cookie must be provided by the caller
        $this->cookie = $cookie;

        $this->userAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_14_6) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/94.0.4606.81 Safari/537.36';
    }

    /**
     * Main entry point to parse a URL
     * @param string $url
     * @return string JSON response
     */
    public function parse($url)
    {
        if (empty($url)) {
            return $this->jsonResponse(['code' => 201, 'msg' => '链接不能为空！']);
        }

        $url = $this->cleanUrlParameters($url);
        $bvid = $this->extractBvid($url);

        if (!$bvid) {
            return $this->jsonResponse(['code' => -1, 'msg' => "视频链接好像不太对！"], 480); // 480 was used in original code logic path for errors
        }

        if (strpos($bvid, '/video/') === false && strpos($bvid, 'BV') !== 0) {
            // Basic validation fallback, though extractBvid usually handles this
            // Original code logic: if (strpos($bvid, '/video/') === false) exit...
            // But my extractBvid might strip /video/. Let's trust extractBvid but ensure we have something.
            // If extractBvid returns clean string, check if it looks like a video ID?
            // Actually, original code checks for /video/ in the *path* before replacing it.
        }

        // Fetch View Info
        $viewApiUrl = 'https://api.bilibili.com/x/web-interface/view?bvid=' . $bvid;
        $jsonView = $this->request($viewApiUrl);
        $viewData = json_decode($jsonView, true);

        if (($viewData['code'] ?? -1) == '0') {
            $pages = $viewData['data']['pages'] ?? [];
            $bilijson = [];

            foreach ($pages as $index => $page) {
                $cid = $page['cid'];
                $playApiUrl = "https://api.bilibili.com/x/player/playurl?otype=json&fnver=0&fnval=3&player=3&qn=112&bvid=" . $bvid . "&cid=" . $cid . "&platform=html5&high_quality=1";

                $jsonPlay = $this->request($playApiUrl);
                $playData = json_decode($jsonPlay, true);

                $videoUrl = '';
                if (isset($playData['data']['durl'][0]['url'])) {
                    $rawUrl = $playData['data']['durl'][0]['url'];
                    $videoUrl = preg_replace('/^https?:\/\/[^\/]+\//', 'https://upos-sz-mirrorhw.bilivideo.com/', $rawUrl);
                }

                $bilijson[] = [
                    'title' => $page['part'],
                    'duration' => $page['duration'],
                    'durationFormat' => gmdate('H:i:s', $page['duration'] - 1),
                    'accept' => $playData['data']['accept_description'] ?? [],
                    'url' => $videoUrl,
                    'index' => $index + 1
                ];
            }

            $responseData = [
                'code' => 200,
                'msg' => '解析成功！',
                'data' => [
                    'title' => $viewData['data']['title'],
                    'cover' => $viewData['data']['pic'],
                    'auther' => $viewData['data']['owner']['name'],
                    'avatar' => $viewData['data']['owner']['face'],
                    'description' => $viewData['data']['desc'],
                    'url' => $bilijson[0]['url'] ?? '',
                    'user' => [
                        'name' => $viewData['data']['owner']['name'],
                        'user_img' => $viewData['data']['owner']['face']
                    ],
                    'videos' => $bilijson,
                    'totalVideos' => count($bilijson)
                ]
            ];

            return $this->jsonResponse($responseData);

        } else {
            return $this->jsonResponse(['code' => 0, 'msg' => "解析失败！"]);
        }
    }

    private function jsonResponse($data, $options = 480)
    {
        // 480 = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT (maybe)
        // Original code used 480.
        return json_encode($data, $options);
    }

    private function cleanUrlParameters($url)
    {
        // Step 1: 分解URL结构
        $parsed = parse_url($url);

        // Step 2: 构建基础组件（自动解码编码字符）
        $scheme = isset($parsed['scheme']) ? $parsed['scheme'] . '://' : '';
        $host = $parsed['host'] ?? '';
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        $path = isset($parsed['path']) ? rawurldecode($parsed['path']) : '';
        $fragment = isset($parsed['fragment']) ? '#' . rawurldecode($parsed['fragment']) : '';

        // Step 3: 处理国际化域名（Punycode转中文）
        if (function_exists('idn_to_utf8') && preg_match('/^xn--/', $host)) {
            $host = idn_to_utf8($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }

        // Step 4: 移除认证信息（如 user:pass@）
        $host = preg_replace('/^.*@/', '', $host);

        // 去掉路径末尾的斜杠
        $path = rtrim($path, '/');

        // Step 5: 拼接最终URL
        return $scheme . $host . $port . $path . $fragment;
    }

    private function extractBvid($url)
    {
        $array = parse_url($url);
        if (empty($array)) return null;

        $host = $array['host'] ?? '';
        $path = $array['path'] ?? '';
        $bvid = '';

        if (in_array($host, ['b23.tv', 'bili2233.cn', 'bili.im'], true)) {
            // bili2233.cn 对 HEAD 返回 -404，必须使用 GET 并跟随跳转取最终地址
            $resolved = $this->resolveShortUrl($url);
            $redirectUrl = $resolved['url'] !== '' ? $resolved['url'] : $url;
            $array = parse_url($redirectUrl);
            $bvid = rtrim($array['path'] ?? '', '/');
            if (strpos($bvid, '/video/') === false && $resolved['body'] !== ''
                && preg_match('/BV[0-9A-Za-z]{10}/', $resolved['body'], $bvMatch)) {
                $bvid = $bvMatch[0];
            }
        } elseif ($host == 'www.bilibili.com' || $host == 'm.bilibili.com') {
            $bvid = $path;
        } else {
            // Invalid host
            return null;
        }

        if (strpos($bvid, '/video/') === false && !preg_match('/^(?:BV[0-9A-Za-z]+|av\d+)$/i', $bvid)) {
            // 既不是 /video/ 路径，也不是纯 BV/av 号
            return null;
        }

        $bvid = str_replace("/video/", "", $bvid);
        return $bvid;
    }

    private function request($url)
    {
        $cookie = $this->ensureBuvidCookie($this->cookie);
        $response = $this->httpRequest($url, $cookie);
        // B站数据中心风控：带随机 buvid3 仍返回 412 或 -352 时，换 finger/spi 的真实 buvid 重试一次
        if ((int)$response['status'] === 412 || $this->isRiskResponse($response['body'])) {
            $realCookie = $this->realBuvidCookie($cookie);
            if ($realCookie !== '') {
                $response = $this->httpRequest($url, $realCookie);
            }
        }
        return $response['body'];
    }

    /**
     * @return array{status:int, body:string, url:string}
     */
    private function httpRequest($url, $cookie = '', $accept = 'application/json,text/plain,*/*')
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: ' . $accept,
            'Referer: https://www.bilibili.com/',
            'Origin: https://www.bilibili.com',
        ]);
        curl_setopt($ch, CURLOPT_USERAGENT, $this->userAgent);
        if ($cookie !== '') {
            curl_setopt($ch, CURLOPT_COOKIE, $cookie);
        }
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_ENCODING, '');
        $output = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effective = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        if (curl_errno($ch)) {
            $output = '';
        }
        curl_close($ch);
        return [
            'status' => $status,
            'body' => is_string($output) ? $output : '',
            'url' => $effective !== '' ? $effective : $url,
        ];
    }

    /**
     * 短链必须用 GET 跟随跳转；bili2233.cn 对 HEAD 会返回 -404
     *
     * @return array{status:int, body:string, url:string}
     */
    private function resolveShortUrl($url)
    {
        return $this->httpRequest($url, '', 'text/html,application/xhtml+xml,*/*;q=0.8');
    }

    private function randomBuvid3()
    {
        return sprintf(
            '%08X-%04X-%04X-%04X-%012Xinfoc',
            random_int(0, 0xFFFFFFFF),
            random_int(0, 0xFFFF),
            random_int(0, 0xFFFF),
            random_int(0, 0xFFFF),
            random_int(0, 0xFFFFFFFFFFFF)
        );
    }

    private function ensureBuvidCookie($cookie)
    {
        $cookie = trim((string)$cookie, " ;\t\n\r");
        if (preg_match('/(?:^|;)\s*buvid3=/i', $cookie)) {
            return $cookie;
        }
        return ($cookie !== '' ? $cookie . '; ' : '') . 'buvid3=' . $this->randomBuvid3();
    }

    private function isRiskResponse($body)
    {
        $payload = json_decode((string)$body, true);
        return is_array($payload) && in_array((int)($payload['code'] ?? 0), [-352, -412], true);
    }

    private function realBuvidCookie($baseCookie)
    {
        $response = $this->httpRequest(
            'https://api.bilibili.com/x/frontend/finger/spi',
            '',
            'application/json,text/plain,*/*'
        );
        $payload = json_decode($response['body'], true);
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $buvid3 = trim((string)($data['b_3'] ?? ''));
        $buvid4 = trim((string)($data['b_4'] ?? ''));
        if ($buvid3 === '') {
            return '';
        }
        $base = preg_replace('/(?:^|;)\s*buvid[34]=[^;]*/i', '', (string)$baseCookie);
        $base = trim((string)$base, " ;\t\n\r");
        return ($base !== '' ? $base . '; ' : '') . 'buvid3=' . $buvid3 . '; buvid4=' . $buvid4;
    }
}
