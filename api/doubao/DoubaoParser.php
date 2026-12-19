<?php
/**
 *@Author: JH-Ahua
 *@CreateTime: 2026/12/19
 *@email: admin@bugpk.com
 *@blog: www.jiuhunwl.cn
 *@Api: api.bugpk.com
 *@tip: 豆包解析统一核心（对话图片/视频 + 视频分享链接）
 *
 * 解析链路：
 * 1. 对话分享：按 share_id 前缀调用 alice / snapshot / im 三个分享接口获取 JSON，
 *    提取无水印原图、对话生成视频的 vid 以及分享数据自带的 fallback_api。
 * 2. 视频分享：直接取链接中的 video_id/vid；分享数据没有 fallback_api 时，
 *    才调用 get_video_model（需用户填写 Cookie 或 x-tt-token-supplement 二选一）获取 fallback_api。
 * 3. 无水印原画：只走 fplay 链路——强制 force_fids=original 等参数后请求 fplay，
 *    再按 key_seed 解密 qAAB 地址，不使用其他播放接口兜底。
 * 4. 输出统一 JSON 格式 3.0。
 */
class DoubaoParser
{
    private const BASE_URL = 'https://www.doubao.com';
    private const VIDEO_MODEL_URL = 'https://api-normal.doubao.com/alice/resource/get_video_model';
    private const QAAB_SALT_HEX = '4dd4c2e6b83162090e52b3c7a6733ba41cb2462b829ab58a196b39db57177524f49baf7f08e8d68d26a72e37c1a95a2f1f05a51892aef2949732b62a38aadd58';
    private const DEFAULT_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36';

    private $cookie;
    private $tokenSupplement;
    private $userAgent;
    private $ttwid = null;

    public function __construct($cookie = '', $userAgent = null, $tokenSupplement = '')
    {
        $this->cookie = is_string($cookie) ? trim($cookie) : '';
        $this->tokenSupplement = is_string($tokenSupplement) ? trim($tokenSupplement) : '';
        $this->userAgent = is_string($userAgent) && $userAgent !== '' ? $userAgent : self::DEFAULT_UA;
    }

    public function parse($input)
    {
        $input = trim((string)$input);
        if ($input === '') {
            return $this->fail(400, '请提供url参数');
        }

        $url = $this->extractFirstUrl($input);
        if ($url === null) {
            if (preg_match('/^[A-Za-z0-9_-]{6,}$/', $input)) {
                $url = self::BASE_URL . '/thread/' . $input;
            } else {
                return $this->fail(400, '未在文本中识别到有效链接');
            }
        }

        $url = $this->resolveShortUrl($url);
        $parsed = $this->parseShareUrl($url);
        $shareId = $parsed['share_id'];
        $videoId = $parsed['video_id'];
        $threadToken = $parsed['thread_token'];
        if ($threadToken !== '') {
            $shareId = $threadToken;
        }

        $ctx = [
            'share_info' => [],
            'creations' => [],
            'images' => [],
            'video_ids' => [],
            'fallback_apis' => [],
            'video_models' => [],
            'delivery_urls' => [],
            'file_block_uris' => [],
            'meta' => [
                'title' => '',
                'author' => ['name' => '', 'id' => '', 'avatar' => ''],
                'create_time' => 0,
                'share_id' => $shareId,
            ],
            'cover' => '',
            'duration' => null,
            'size' => 0,
        ];

        $shareData = null;
        $shouldFetchShare = $shareId !== '' && !($videoId !== '' && ctype_digit($shareId));
        if ($shouldFetchShare) {
            $shareResult = $this->fetchConversationShare($shareId, $url);
            if ($shareResult['ok']) {
                $shareData = $shareResult['data'];
            } elseif ($shareResult['expired']) {
                return $this->fail(404, '豆包分享链接已失效');
            }
        }

        if ($shareData === null && $threadToken !== '') {
            $shareData = $this->fetchThreadPageData($url);
        }

        if (is_array($shareData)) {
            $this->extractFromShareData($shareData, $url, $ctx);
        }

        if ($videoId === '' && !empty($ctx['video_ids'])) {
            $videoId = $ctx['video_ids'][0];
        }

        if ($videoId === '' && is_array($shareData)) {
            $recovered = $this->recoverVideoIdFromContext($ctx, $url);
            if ($recovered !== '') {
                $videoId = $recovered;
            }
        }
        if ($videoId === '' && is_array($shareData)) {
            $recovered = $this->recoverGenVideoFromShareData($shareData, $url);
            if ($recovered !== '') {
                $videoId = $recovered;
            }
        }
        if ($videoId === '' && is_array($shareData)) {
            $recovered = $this->recoverShareDataVideoId($shareData, $url);
            if ($recovered !== '') {
                $videoId = $recovered;
            }
        }
        if ($videoId === '' && $threadToken !== '') {
            $recovered = $this->recoverThreadVideoId($url);
            if ($recovered !== '') {
                $videoId = $recovered;
            }
        }

        if ($videoId !== '' && $shareData === null && $shareId !== '') {
            $shareInfoData = $this->getVideoShareInfo($shareId, $videoId, $url);
            if (is_array($shareInfoData) && (int)($shareInfoData['code'] ?? -1) === 0) {
                $this->applyVideoShareInfo(isset($shareInfoData['data']) && is_array($shareInfoData['data']) ? $shareInfoData['data'] : [], $ctx);
            }
        }

        if ($videoId !== '') {
            $video = $this->resolveVideo($videoId, $ctx, $url);
            if (is_array($video) && !empty($video['url'])) {
                $payload = $this->buildVideoPayload($video, $ctx, $shareId, $videoId);
                return $this->output(200, '解析成功', $payload);
            }
            if (!empty($ctx['images'])) {
                $payload = $this->buildImagePayload($ctx['images'], $ctx, $shareId);
                return $this->output(200, '解析成功', $payload);
            }
            return $this->fail(404, '获取视频url失败');
        }

        if (!empty($ctx['images'])) {
            $payload = $this->buildImagePayload($ctx['images'], $ctx, $shareId);
            return $this->output(200, '解析成功', $payload);
        }

        return $this->fail(404, '未找到可解析的豆包媒体');
    }

    // ==================== 输入与链接解析 ====================

    private function extractFirstUrl($text)
    {
        if (preg_match('/https?:\/\/[^\s"\'<>]+/i', $text, $m)) {
            return rtrim($m[0], '\'"，。；,.;');
        }
        return null;
    }

    private function resolveShortUrl($url)
    {
        $parsed = parse_url($url);
        if (!is_array($parsed) || empty($parsed['host'])) {
            return $url;
        }
        $host = strtolower($parsed['host']);
        if (strpos($host, 'doubao.com') === false) {
            return $url;
        }
        $path = $parsed['path'] ?? '';
        $query = $parsed['query'] ?? '';
        if (preg_match('#^/thread/#i', $path) || preg_match('/(?:^|&)(?:share_id|video_id|vid)=/i', $query)) {
            return $url;
        }

        $resp = $this->httpRequest($url, [
            'method' => 'HEAD',
            'follow' => true,
            'timeout' => 10,
        ]);
        if ($resp['ok'] && $resp['url'] !== '' && $resp['url'] !== $url && stripos($resp['url'], 'doubao.com') !== false) {
            return $resp['url'];
        }
        if (!$resp['ok'] || $resp['status'] === 405) {
            $resp2 = $this->httpRequest($url, [
                'method' => 'GET',
                'follow' => true,
                'timeout' => 10,
                'headers' => [
                    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                ],
            ]);
            if ($resp2['ok'] && $resp2['url'] !== '' && $resp2['url'] !== $url && stripos($resp2['url'], 'doubao.com') !== false) {
                return $resp2['url'];
            }
        }
        return $url;
    }

    private function parseShareUrl($url)
    {
        $parsed = parse_url($url);
        $path = is_array($parsed) && isset($parsed['path']) ? $parsed['path'] : '';
        $query = [];
        if (is_array($parsed) && !empty($parsed['query'])) {
            parse_str($parsed['query'], $query);
        }
        $shareId = isset($query['share_id']) ? (string)$query['share_id'] : '';
        $videoId = isset($query['video_id']) ? (string)$query['video_id'] : (isset($query['vid']) ? (string)$query['vid'] : '');
        $threadToken = '';
        if (preg_match('@^/thread/([^/?#]+)/?$@i', $path, $m)) {
            $threadToken = $m[1];
        } elseif (preg_match('@^/share/([^/?#]+)/?$@i', $path, $m)) {
            $threadToken = $m[1];
        }
        return ['share_id' => $shareId, 'video_id' => $videoId, 'thread_token' => $threadToken];
    }

    // ==================== 分享数据获取 ====================

    private function fetchConversationShare($shareId, $referer)
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $shareId)) {
            return ['ok' => false, 'expired' => false, 'error' => 'invalid share_id'];
        }
        $specs = $this->buildConversationShareSpecs($shareId);
        $expired = false;
        $lastError = '';
        foreach ($specs as $spec) {
            $headers = [
                'Content-Type: application/json',
                'Accept: application/json',
                'Origin: ' . self::BASE_URL,
                'Referer: ' . ($referer !== '' ? $referer : self::BASE_URL . '/thread/' . $shareId),
            ];
            $options = [
                'method' => $spec['method'],
                'headers' => $headers,
                'timeout' => 15,
            ];
            if ($spec['method'] !== 'GET') {
                $options['body'] = json_encode($spec['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $resp = $this->httpRequest($spec['url'], $options);
            if (!$resp['ok'] || $resp['body'] === '') {
                $lastError = $resp['error'] !== '' ? $resp['error'] : ('http ' . $resp['status']);
                continue;
            }
            $json = json_decode($resp['body'], true);
            if (!is_array($json)) {
                $lastError = 'invalid json';
                continue;
            }
            $code = isset($json['code']) ? (int)$json['code'] : (isset($json['status_code']) ? (int)$json['status_code'] : -1);
            if ($code === 0 && isset($json['data']) && is_array($json['data'])) {
                return ['ok' => true, 'expired' => false, 'data' => $json['data']];
            }
            if ($this->isExpiredShareResponse($json)) {
                $expired = true;
            }
            $lastError = isset($json['msg']) ? (string)$json['msg'] : ('code ' . $code);
        }
        return ['ok' => false, 'expired' => $expired, 'error' => $lastError];
    }

    private function buildConversationShareSpecs($shareId)
    {
        $first = strtolower(substr($shareId, 0, 1));
        $alice = [
            'url' => self::BASE_URL . '/alice/message/share/get',
            'method' => 'POST',
            'body' => ['share_id' => $shareId],
        ];
        $snapshot = [
            'url' => self::BASE_URL . '/samantha/thread/share/snapshot/get?share_id=' . rawurlencode($shareId) . '&need_bot=false',
            'method' => 'POST',
            'body' => new stdClass(),
        ];
        $im = [
            'url' => self::BASE_URL . '/im/message/share/get?samantha_web=1',
            'method' => 'POST',
            'body' => ['share_id' => $shareId, 'need_bot_info' => true],
        ];
        $collection = [
            'url' => self::BASE_URL . '/samantha/collection/thread/share?share_id=' . rawurlencode($shareId) . '&need_bot=false',
            'method' => 'GET',
            'body' => null,
        ];
        $bookmark = [
            'url' => self::BASE_URL . '/samantha/bookmark/dir/share/conversation/get?share_id=' . rawurlencode($shareId) . '&need_bot=false',
            'method' => 'POST',
            'body' => new stdClass(),
        ];

        $primary = $alice;
        if ($first === 'x') {
            $primary = $im;
        } elseif ($first === 'w') {
            $primary = $snapshot;
        } elseif ($first === 'c') {
            $primary = $collection;
        } elseif ($first === 'd') {
            $primary = $bookmark;
        }

        $list = [$primary, $alice, $snapshot, $im];
        if ($first === 'c') {
            $list[] = $collection;
        }
        if ($first === 'd') {
            $list[] = $bookmark;
        }

        $seen = [];
        $out = [];
        foreach ($list as $spec) {
            if (isset($seen[$spec['url']])) {
                continue;
            }
            $seen[$spec['url']] = true;
            $out[] = $spec;
        }
        return $out;
    }

    private function isExpiredShareResponse($json)
    {
        if (!is_array($json)) {
            return false;
        }
        $code = isset($json['code']) ? (int)$json['code'] : (isset($json['status_code']) ? (int)$json['status_code'] : 0);
        $message = (string)($json['msg'] ?? $json['message'] ?? $json['error'] ?? '');
        if (in_array($code, [621000008, 621000009, 621000010], true)) {
            return true;
        }
        if (preg_match('/(?:分享|链接).*(?:失效|过期|不存在|已删除)|(?:失效|过期).*(?:分享|链接)/u', $message)) {
            return true;
        }
        return false;
    }

    private function fetchThreadPageData($url)
    {
        $resp = $this->httpRequest($url, [
            'method' => 'GET',
            'timeout' => 15,
            'headers' => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language: zh-CN,zh;q=0.9',
            ],
        ]);
        if (!$resp['ok'] || $resp['body'] === '') {
            return null;
        }
        $rawFnArgs = $this->extractRawFnArgs($resp['body']);
        if ($rawFnArgs === '') {
            return null;
        }
        $decoded = html_entity_decode($rawFnArgs, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $parsedFnArgs = json_decode($decoded, true);
        if (!is_array($parsedFnArgs)) {
            return null;
        }
        return $this->extractDataFromFnArgs($parsedFnArgs);
    }

    private function extractRawFnArgs($html)
    {
        if (class_exists('DOMDocument')) {
            libxml_use_internal_errors(true);
            $dom = new DOMDocument();
            $dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            $scripts = $dom->getElementsByTagName('script');
            $fallback = '';
            foreach ($scripts as $script) {
                if (!($script instanceof DOMElement)) {
                    continue;
                }
                if (!$script->hasAttribute('data-fn-args')) {
                    continue;
                }
                $candidate = $script->getAttribute('data-fn-args');
                if ($candidate === '') {
                    continue;
                }
                if ($script->getAttribute('data-fn-name') === 'r'
                    && $script->getAttribute('data-script-src') === 'modern-run-router-data-fn') {
                    return $candidate;
                }
                if ($fallback === '') {
                    $fallback = $candidate;
                }
            }
            if ($fallback !== '') {
                return $fallback;
            }
        }

        $patterns = [
            '/<script\b(?=[^>]*data-fn-name=["\']r["\'])(?=[^>]*data-script-src=["\']modern-run-router-data-fn["\'])[^>]*data-fn-args=(?:"([^"]+)"|\'([^\']+)\')/is',
            '/data-fn-args=["\']([^"\']+)["\'][^>]*data-fn-name=["\']r["\'][^>]*data-script-src=["\']modern-run-router-data-fn["\']/is',
            '/data-fn-name=["\']r["\'][^>]*data-fn-args=["\']([^"\']+)["\']/is',
            '/data-fn-args=["\']([^"\']+)["\']/is',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $m)) {
                if (!empty($m[1])) {
                    return $m[1];
                }
                if (!empty($m[2])) {
                    return $m[2];
                }
            }
        }
        return '';
    }

    private function extractDataFromFnArgs($parsedFnArgs)
    {
        $data = null;
        if (is_array($parsedFnArgs) && isset($parsedFnArgs[1]) && is_array($parsedFnArgs[1])) {
            foreach ($parsedFnArgs[1] as $item) {
                if (is_array($item) && isset($item['routerDataFnArgs']) && is_array($item['routerDataFnArgs']) && !empty($item['routerDataFnArgs'])) {
                    $inner = $this->decodeJsonMaybe($item['routerDataFnArgs'][0]);
                    if (is_array($inner)) {
                        $data = $inner;
                        break;
                    }
                }
            }
        }
        if ($data === null && is_array($parsedFnArgs) && isset($parsedFnArgs[2])) {
            $data = $parsedFnArgs[2];
        }
        if ($data === null && is_array($parsedFnArgs) && isset($parsedFnArgs['data'])) {
            $data = $parsedFnArgs['data'];
        }
        if ($data === null) {
            $data = $parsedFnArgs;
        }
        if (is_array($data) && isset($data['data']) && is_array($data['data'])) {
            $data = $data['data'];
        }
        return is_array($data) ? $data : null;
    }

    // ==================== 分享数据解析 ====================

    private function extractFromShareData($data, $referer, &$ctx)
    {
        $this->extractShareMeta($data, $ctx);

        $messageList = $this->arrGet($data, ['message_snapshot', 'message_list'], null);
        if (!is_array($messageList)) {
            $messageList = $this->arrGet($data, ['message_list'], []);
        }
        $creations = [];
        if (is_array($messageList)) {
            foreach ($messageList as $msg) {
                $this->collectCreationsFromMessage($msg, $creations);
            }
        }
        if (empty($creations)) {
            $this->collectCreations($data, $creations);
        }
        $ctx['creations'] = $creations;

        $this->scanShareNode($data, $ctx, 0);

        $ctx['images'] = $this->extractImages($creations, $data, $referer);
    }

    private function extractShareMeta($data, &$ctx)
    {
        $shareInfo = isset($data['share_info']) && is_array($data['share_info']) ? $data['share_info'] : [];
        $ctx['share_info'] = $shareInfo;

        $title = '';
        if (!empty($shareInfo['share_name'])) {
            $title = (string)$shareInfo['share_name'];
        } elseif (!empty($shareInfo['title'])) {
            $title = (string)$shareInfo['title'];
        }
        $ctx['meta']['title'] = $title;

        $user = isset($shareInfo['user']) && is_array($shareInfo['user']) ? $shareInfo['user'] : [];
        $avatar = '';
        if (isset($user['image']) && is_array($user['image'])) {
            foreach (['origin_url', 'url', 'large_url', 'medium_url', 'tiny_url'] as $k) {
                if (!empty($user['image'][$k])) {
                    $avatar = (string)$user['image'][$k];
                    break;
                }
            }
        }
        if ($avatar === '') {
            foreach (['avatar_url', 'avatar'] as $k) {
                if (!empty($user[$k])) {
                    $avatar = (string)$user[$k];
                    break;
                }
            }
        }
        $name = '';
        foreach (['nick_name', 'nickname', 'user_name', 'name'] as $k) {
            if (!empty($user[$k])) {
                $name = (string)$user[$k];
                break;
            }
        }
        $uid = '';
        foreach (['user_id', 'uid', 'id', 'sec_uid'] as $k) {
            if (isset($user[$k]) && $user[$k] !== '') {
                $uid = (string)$user[$k];
                break;
            }
        }
        $ctx['meta']['author'] = ['name' => $name, 'id' => $uid, 'avatar' => $avatar];

        $createTime = 0;
        if (!empty($shareInfo['share_time'])) {
            $createTime = $this->normalizeUnixTime($shareInfo['share_time']);
        }
        if ($createTime === 0) {
            $messageList = $this->arrGet($data, ['message_snapshot', 'message_list'], []);
            if (is_array($messageList)) {
                foreach ($messageList as $msg) {
                    if (!is_array($msg)) {
                        continue;
                    }
                    foreach (['create_time', 'createTime', 'publish_time', 'publishTime', 'created_at'] as $k) {
                        if (!empty($msg[$k])) {
                            $createTime = $this->normalizeUnixTime($msg[$k]);
                            if ($createTime > 0) {
                                break 2;
                            }
                        }
                    }
                    if (isset($msg['ext']) && is_array($msg['ext']) && !empty($msg['ext']['create_time_ms'])) {
                        $createTime = $this->normalizeUnixTime($msg['ext']['create_time_ms']);
                        if ($createTime > 0) {
                            break;
                        }
                    }
                }
            }
        }
        $ctx['meta']['create_time'] = $createTime;
        if (!empty($shareInfo['share_id'])) {
            $ctx['meta']['share_id'] = (string)$shareInfo['share_id'];
        }
    }

    private function collectCreations($node, &$out)
    {
        if (!is_array($node)) {
            return;
        }
        if (isset($node['creation_block']) && is_array($node['creation_block'])
            && isset($node['creation_block']['creations']) && is_array($node['creation_block']['creations'])) {
            foreach ($node['creation_block']['creations'] as $c) {
                if (is_array($c)) {
                    $out[] = $c;
                }
            }
        }
        if (isset($node['rich_media_layout_block']) && is_array($node['rich_media_layout_block'])
            && isset($node['rich_media_layout_block']['media']) && is_array($node['rich_media_layout_block']['media'])) {
            foreach ($node['rich_media_layout_block']['media'] as $item) {
                if (is_array($item) && isset($item['creation']) && is_array($item['creation'])) {
                    $out[] = $item['creation'];
                }
            }
        }
        if (isset($node['gen_image_block']) && is_array($node['gen_image_block'])
            && isset($node['gen_image_block']['images']) && is_array($node['gen_image_block']['images'])) {
            foreach ($node['gen_image_block']['images'] as $item) {
                if (is_array($item)) {
                    $out[] = ['image' => $item];
                }
            }
        }
        if (isset($node['image_infos']) && is_array($node['image_infos'])) {
            foreach ($node['image_infos'] as $item) {
                if (is_array($item)) {
                    $out[] = ['image' => $item];
                }
            }
        }
        if (isset($node['creations']) && is_array($node['creations'])) {
            foreach ($node['creations'] as $c) {
                if (is_array($c)) {
                    $out[] = $c;
                }
            }
        }
        if (isset($node['image_list']) && is_array($node['image_list'])) {
            foreach ($node['image_list'] as $item) {
                if (is_array($item)) {
                    $out[] = ['image' => $item];
                }
            }
        }
        if (isset($node['video_list']) && is_array($node['video_list'])) {
            foreach ($node['video_list'] as $item) {
                if (is_array($item)) {
                    $out[] = ['video' => $item];
                }
            }
        }
        foreach ($node as $value) {
            if (is_array($value)) {
                $this->collectCreations($value, $out);
            }
        }
    }

    private function collectCreationsFromMessage($message, &$out)
    {
        if (!is_array($message)) {
            return;
        }
        $this->collectCreations($message, $out);

        foreach (['content', 'gen_content', 'gen_content_str'] as $field) {
            if (!empty($message[$field]) && is_string($message[$field])) {
                $decoded = $this->decodeJsonMaybe($message[$field]);
                if (is_array($decoded)) {
                    $this->collectCreations($decoded, $out);
                }
            }
        }

        if (isset($message['ext']) && is_array($message['ext'])) {
            foreach (['creation_full_content', 'creation_material_info', 'content_v2'] as $field) {
                if (!empty($message['ext'][$field]) && is_string($message['ext'][$field])) {
                    $decoded = $this->decodeJsonMaybe($message['ext'][$field]);
                    if (is_array($decoded)) {
                        $this->collectCreations($decoded, $out);
                    }
                }
            }
        }

        if (isset($message['content_block']) && is_array($message['content_block'])) {
            foreach ($message['content_block'] as $block) {
                if (!is_array($block)) {
                    continue;
                }
                $this->collectCreations($block, $out);
                foreach (['content', 'content_v2'] as $field) {
                    if (!empty($block[$field]) && is_string($block[$field])) {
                        $decoded = $this->decodeJsonMaybe($block[$field]);
                        if (is_array($decoded)) {
                            $this->collectCreations($decoded, $out);
                        }
                    }
                }
            }
        }
    }

    private function scanShareNode($node, &$ctx, $depth = 0)
    {
        if ($depth > 20) {
            return;
        }
        if (is_string($node)) {
            $trimmed = trim($node);
            if ($trimmed === '') {
                return;
            }
            if (($trimmed[0] === '{' || $trimmed[0] === '[') && strlen($trimmed) > 1) {
                $decoded = $this->decodeJsonMaybe($trimmed);
                if (is_array($decoded)) {
                    $this->scanShareNode($decoded, $ctx, $depth + 1);
                    return;
                }
            }
            if (preg_match_all('#https://aka\.doubaocdn\.com/s/[A-Za-z0-9_-]+#i', $node, $m)) {
                foreach ($m[0] as $u) {
                    $this->addUniqueValue($ctx['delivery_urls'], $u);
                }
            }
            if (preg_match_all('/"(?:vid|video_id)"\s*:\s*"(v[0-9a-z]{10,})"/i', $node, $m)) {
                foreach ($m[1] as $vid) {
                    $this->addUniqueValue($ctx['video_ids'], $vid);
                }
            }
            return;
        }
        if (!is_array($node)) {
            return;
        }

        $skipKeys = [];
        if (isset($node['video_model']) && is_string($node['video_model'])) {
            $vm = $this->parseVideoModelJson($node['video_model']);
            if (is_array($vm)) {
                $this->extractVideoModelInfo($vm, $ctx);
            }
            $skipKeys['video_model'] = true;
        }
        if (isset($node['video']) && is_array($node['video'])) {
            $this->extractVideoInfoFromVideo($node['video'], $ctx);
            $skipKeys['video'] = true;
        }
        if (isset($node['file_block']) && is_array($node['file_block'])) {
            $fb = $node['file_block'];
            if (isset($fb['type']) && strtolower((string)$fb['type']) === 'mp4') {
                if (!empty($fb['uri']) && is_string($fb['uri'])) {
                    $this->addUniqueValue($ctx['file_block_uris'], $fb['uri']);
                }
                if (!empty($fb['url']) && is_string($fb['url'])) {
                    $this->addUniqueValue($ctx['delivery_urls'], $fb['url']);
                }
            }
            $skipKeys['file_block'] = true;
        }
        if (isset($node['vid']) && is_string($node['vid']) && preg_match('/^v[0-9a-z]{10,}$/i', $node['vid'])) {
            $this->addUniqueValue($ctx['video_ids'], $node['vid']);
        }
        if (isset($node['video_id']) && is_string($node['video_id']) && preg_match('/^v[0-9a-z]{10,}$/i', $node['video_id'])) {
            $this->addUniqueValue($ctx['video_ids'], $node['video_id']);
        }
        if (isset($node['fallback_api']) && is_string($node['fallback_api']) && $node['fallback_api'] !== '') {
            $this->addFallbackApi($ctx, $node['fallback_api'], isset($node['key_seed']) ? (string)$node['key_seed'] : '');
        }
        if (isset($node['poster_url']) && is_string($node['poster_url']) && $node['poster_url'] !== '' && $ctx['cover'] === '') {
            $ctx['cover'] = $node['poster_url'];
        }
        if (isset($node['video_duration']) && is_numeric($node['video_duration']) && $ctx['duration'] === null) {
            $ctx['duration'] = (float)$node['video_duration'];
        }

        foreach ($node as $key => $value) {
            if (isset($skipKeys[$key])) {
                continue;
            }
            if (is_array($value) || is_string($value)) {
                $this->scanShareNode($value, $ctx, $depth + 1);
            }
        }
    }

    private function extractVideoModelInfo($vm, &$ctx)
    {
        if (!is_array($vm)) {
            return;
        }
        if (!empty($vm['video_id']) && is_string($vm['video_id']) && preg_match('/^v[0-9a-z]{10,}$/i', $vm['video_id'])) {
            $this->addUniqueValue($ctx['video_ids'], $vm['video_id']);
        }
        if (!empty($vm['fallback_api']) && is_string($vm['fallback_api'])) {
            $this->addFallbackApi($ctx, $vm['fallback_api'], isset($vm['key_seed']) ? (string)$vm['key_seed'] : '');
        }
        if (!empty($vm['poster_url']) && is_string($vm['poster_url']) && $ctx['cover'] === '') {
            $ctx['cover'] = $vm['poster_url'];
        }
        if (isset($vm['video_duration']) && is_numeric($vm['video_duration']) && $ctx['duration'] === null) {
            $ctx['duration'] = (float)$vm['video_duration'];
        }
        if (isset($vm['video_list']) && is_array($vm['video_list'])) {
            $this->extractVideoListMeta($vm['video_list'], $ctx);
        }
        $ctx['video_models'][] = $vm;
    }

    private function extractVideoListMeta($videoList, &$ctx)
    {
        $entries = $this->normalizeVideoListEntries($videoList);
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (isset($entry['size']) && is_numeric($entry['size'])) {
                $size = (int)$entry['size'];
                if ($size > $ctx['size']) {
                    $ctx['size'] = $size;
                }
            }
            if ($ctx['duration'] === null && isset($entry['duration']) && is_numeric($entry['duration'])) {
                $ctx['duration'] = (float)$entry['duration'];
            }
        }
    }

    private function extractVideoInfoFromVideo($video, &$ctx)
    {
        if (!is_array($video)) {
            return;
        }
        if (!empty($video['vid']) && is_string($video['vid']) && preg_match('/^v[0-9a-z]{10,}$/i', $video['vid'])) {
            $this->addUniqueValue($ctx['video_ids'], $video['vid']);
        }
        if (!empty($video['video_id']) && is_string($video['video_id']) && preg_match('/^v[0-9a-z]{10,}$/i', $video['video_id'])) {
            $this->addUniqueValue($ctx['video_ids'], $video['video_id']);
        }
        if (!empty($video['video_model']) && is_string($video['video_model'])) {
            $vm = $this->parseVideoModelJson($video['video_model']);
            if (is_array($vm)) {
                $this->extractVideoModelInfo($vm, $ctx);
            }
        }
        if (isset($video['duration']) && is_numeric($video['duration']) && $ctx['duration'] === null) {
            $ctx['duration'] = (float)$video['duration'];
        }
        if (isset($video['cover']) && is_array($video['cover']) && $ctx['cover'] === '') {
            $cover = $this->extractCoverUrl($video['cover']);
            if ($cover !== '') {
                $ctx['cover'] = $cover;
            }
        }
    }

    private function extractCoverUrl($cover)
    {
        if (!is_array($cover)) {
            return '';
        }
        foreach (['image_thumb', 'image_preview', 'image_ori', 'image_ori_raw'] as $k) {
            if (isset($cover[$k]) && is_array($cover[$k]) && !empty($cover[$k]['url'])) {
                return $this->cleanMediaUrl((string)$cover[$k]['url']);
            }
        }
        if (!empty($cover['url']) && is_string($cover['url'])) {
            return $this->cleanMediaUrl($cover['url']);
        }
        return '';
    }

    private function addFallbackApi(&$ctx, $url, $keySeed)
    {
        $url = trim((string)$url);
        if ($url === '' || stripos($url, 'http') !== 0) {
            return;
        }
        foreach ($ctx['fallback_apis'] as $item) {
            if ($item['fallback_api'] === $url) {
                return;
            }
        }
        $ctx['fallback_apis'][] = ['fallback_api' => $url, 'key_seed' => (string)$keySeed];
    }

    private function addUniqueValue(&$list, $value)
    {
        $value = trim((string)$value);
        if ($value === '') {
            return;
        }
        if (!in_array($value, $list, true)) {
            $list[] = $value;
        }
    }

    // ==================== 图片提取 ====================

    private function extractImages($creations, $data, $referer)
    {
        $directUrls = [];
        $uris = [];
        $state = [];
        foreach ($creations as $item) {
            if (!is_array($item) || !isset($item['image']) || !is_array($item['image'])) {
                continue;
            }
            $direct = $this->extractImageDirectUrl($item['image']);
            $uri = $this->extractImageUri($item['image']);
            if ($direct !== '') {
                $directUrls[] = $direct;
            }
            if ($uri !== '') {
                $uris[] = $uri;
            }
        }
        if (empty($directUrls)) {
            $this->collectImageCandidates($data, $directUrls, $uris, $state);
        }

        $signed = $this->requestSignedImageUrls($uris, $referer);
        $images = [];
        $state = [];
        foreach ($directUrls as $url) {
            $this->addPreferredImageUrl($url, $images, $state);
        }
        foreach ($uris as $uri) {
            if (isset($signed[$uri])) {
                $this->addPreferredImageUrl($signed[$uri], $images, $state);
            }
        }
        return $images;
    }

    private function extractImageDirectUrl($img)
    {
        if (!is_array($img)) {
            return '';
        }
        $paths = [
            ['image_ori_raw', 'url'],
            ['image_raw', 'url'],
            ['image_ori', 'url'],
            ['image_preview', 'url'],
            ['image_thumb', 'url'],
            ['preview_img', 'url'],
        ];
        foreach ($paths as $path) {
            $url = $this->arrGet($img, $path, '');
            if (is_string($url) && $url !== '') {
                $clean = $this->cleanMediaUrl($url);
                if ($clean !== '' && preg_match('#^https?://#i', $clean)) {
                    return $clean;
                }
            }
        }
        $directFields = ['full_size_url', 'main_site_url', 'thumb_url', 'uri', 'url'];
        foreach ($directFields as $field) {
            if (!isset($img[$field])) {
                continue;
            }
            $value = $img[$field];
            if (is_array($value) && !empty($value)) {
                $first = $this->cleanMediaUrl((string)$value[0]);
                if ($first !== '' && preg_match('#^https?://#i', $first)) {
                    return $first;
                }
            } elseif (is_string($value)) {
                $direct = $this->cleanMediaUrl($value);
                if ($direct !== '' && preg_match('#^https?://#i', $direct)) {
                    return $direct;
                }
            }
        }
        return '';
    }

    private function extractImageUri($img)
    {
        if (!is_array($img)) {
            return '';
        }
        foreach (['image_uri', 'uri'] as $key) {
            if (!empty($img[$key]) && is_string($img[$key])) {
                $uri = $this->extractRcGenImageUri($img[$key]);
                if ($uri !== '') {
                    return $uri;
                }
            }
        }
        foreach (['image_ori_raw', 'image_raw', 'image_ori', 'image_preview', 'image_thumb', 'preview_img'] as $key) {
            if (isset($img[$key]) && is_array($img[$key])) {
                $url = $img[$key]['url'] ?? ($img[$key]['url_v2'] ?? '');
                if (is_string($url) && $url !== '') {
                    $uri = $this->extractRcGenImageUri($url);
                    if ($uri !== '') {
                        return $uri;
                    }
                }
            }
        }
        return '';
    }

    private function extractRcGenImageUri($value)
    {
        $text = $this->cleanMediaUrl((string)$value);
        if ($text === '') {
            return '';
        }
        $path = $text;
        $parsed = parse_url($text);
        if (is_array($parsed) && isset($parsed['path'])) {
            $path = ltrim($parsed['path'], '/');
        } else {
            $path = ltrim($text, '/');
        }
        $tilde = strpos($path, '~');
        if ($tilde !== false) {
            $path = substr($path, 0, $tilde);
        }
        if (preg_match('@(?:^|/)((?:[^/?#"\'<]+/)?rc_gen_image/[^~?#"\'<]+)@i', $path, $m)) {
            return $m[1];
        }
        return '';
    }

    private function collectImageCandidates($node, &$directUrls, &$uris, &$state)
    {
        if (is_string($node)) {
            $text = $this->cleanMediaUrl($node);
            if ($text === '') {
                return;
            }
            if (preg_match_all('#https?://[^\s"\'<>\]]+#i', $text, $m)) {
                foreach ($m[0] as $url) {
                    $url = $this->cleanMediaUrl($url);
                    if ($this->isArtworkImageUrl($url)
                        && (strpos($url, 'rc_gen_image') !== false || strpos($url, 'flow-imagex-sign') !== false)) {
                        $this->addPreferredImageUrl($url, $directUrls, $state);
                    }
                    $uri = $this->extractRcGenImageUri($url);
                    if ($uri !== '') {
                        $this->addUniqueValue($uris, $uri);
                    }
                }
            }
            $ownUri = $this->extractRcGenImageUri($text);
            if ($ownUri !== '') {
                $this->addUniqueValue($uris, $ownUri);
            }
            return;
        }
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            if (is_string($value)) {
                $lowerKey = strtolower((string)$key);
                if (strpos($lowerKey, 'url') !== false || strpos($lowerKey, 'uri') !== false || strpos($value, 'rc_gen_image') !== false) {
                    $this->collectImageCandidates($value, $directUrls, $uris, $state);
                }
            } elseif (is_array($value)) {
                $this->collectImageCandidates($value, $directUrls, $uris, $state);
            }
        }
    }

    private function requestSignedImageUrls($uris, $referer)
    {
        $unique = [];
        foreach ($uris as $uri) {
            if ($uri !== '' && !in_array($uri, $unique, true)) {
                $unique[] = $uri;
            }
        }
        if (empty($unique)) {
            return [];
        }
        $cookies = $this->buildCookieCandidates();
        if (empty($cookies)) {
            return [];
        }
        $url = self::BASE_URL . '/alice/message/get_file_url?version_code=20800&language=zh&device_platform=web&aid=497858&real_aid=497858&samantha_web=1&web_platform=browser&use-olympus-account=1';
        $body = json_encode([
            'uris' => $unique,
            'type' => 'image',
            'format' => 'png',
            'expire_second' => 604800,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $json = null;
        foreach ($cookies as $cookie) {
            $resp = $this->httpRequest($url, [
                'method' => 'POST',
                'headers' => [
                    'Content-Type: application/json; charset=utf-8',
                    'Accept: application/json, text/plain, */*',
                    'Origin: ' . self::BASE_URL,
                    'Referer: ' . ($referer !== '' ? $referer : self::BASE_URL . '/'),
                ],
                'body' => $body,
                'cookie' => $cookie,
                'timeout' => 15,
            ]);
            if (!$resp['ok'] || $resp['body'] === '') {
                continue;
            }
            $decoded = json_decode($resp['body'], true);
            if (!is_array($decoded)) {
                continue;
            }
            $json = $decoded;
            if ((int)($decoded['code'] ?? -1) === 0) {
                break;
            }
        }
        if (!is_array($json) || (int)($json['code'] ?? -1) !== 0) {
            return [];
        }
        $fileUrls = $this->arrGet($json, ['data', 'file_urls'], []);
        if (!is_array($fileUrls)) {
            return [];
        }
        $out = [];
        foreach ($fileUrls as $item) {
            if (!is_array($item)) {
                continue;
            }
            $uri = isset($item['uri']) ? (string)$item['uri'] : '';
            $imageUrl = '';
            foreach (['main_url', 'url', 'back_url', 'backup_url'] as $k) {
                if (!empty($item[$k]) && is_string($item[$k])) {
                    $imageUrl = $this->cleanMediaUrl($item[$k]);
                    if ($imageUrl !== '') {
                        break;
                    }
                }
            }
            if ($uri !== '' && $imageUrl !== '') {
                $out[$uri] = $imageUrl;
            }
        }
        return $out;
    }

    private function addPreferredImageUrl($url, &$images, &$state)
    {
        $cleaned = $this->cleanMediaUrl($url);
        if (!$this->isArtworkImageUrl($cleaned)) {
            return false;
        }
        $identity = $this->imageUrlIdentity($cleaned);
        if ($identity === '') {
            $identity = $cleaned;
        }
        $score = $this->scoreImageUrl($cleaned);
        if (!isset($state[$identity])) {
            $state[$identity] = ['index' => count($images), 'score' => $score];
            $images[] = $cleaned;
        } elseif ($score > $state[$identity]['score']) {
            $state[$identity]['score'] = $score;
            $images[$state[$identity]['index']] = $cleaned;
        }
        return true;
    }

    private function isArtworkImageUrl($url)
    {
        $value = $this->cleanMediaUrl($url);
        if (!preg_match('#^https?://#i', $value)) {
            return false;
        }
        $lower = strtolower($value);
        $patterns = [
            'bytednsdoc.com',
            'lf-flow-web-cdn.doubao.com',
            'flow-web-cdn',
            '/obj/eden-cn/',
            '/user-avatar/',
            '/filebiztype.',
            '/favicon/',
            '/ai_website/',
        ];
        foreach ($patterns as $p) {
            if (strpos($lower, $p) !== false) {
                return false;
            }
        }
        return true;
    }

    private function imageUrlIdentity($url)
    {
        $pathname = '';
        $parsed = parse_url($url);
        if (is_array($parsed) && isset($parsed['path'])) {
            $pathname = rawurldecode($parsed['path']);
        } else {
            $parts = explode('?', $url);
            $pathname = $parts[0];
        }
        $tilde = strpos($pathname, '~');
        if ($tilde !== false) {
            $pathname = substr($pathname, 0, $tilde);
        }
        if (preg_match('#/tos-cn-[^/]+/#i', $pathname, $m, PREG_OFFSET_CAPTURE)) {
            $pathname = substr($pathname, $m[0][1] + 1);
        }
        $pathname = ltrim($pathname, '/');
        $pathname = preg_replace('/preview(\.[a-z0-9]+)$/i', '$1', $pathname);
        return strtolower($pathname);
    }

    private function scoreImageUrl($url)
    {
        $text = (string)$url;
        $tilde = strpos($text, '~');
        $tpl = $tilde === false ? '' : strtolower(explode('?', substr($text, $tilde + 1))[0]);
        if ($tpl === '' || strpos($tpl, 'noop') !== false) {
            $score = 100;
        } elseif (strpos($tpl, '_raw') !== false || strpos($tpl, 'image_raw') !== false) {
            $score = 100;
        } elseif (strpos($tpl, 'dld') !== false) {
            $score = 80;
        } elseif (strpos($tpl, 'image_pre') !== false) {
            $score = 65;
        } elseif (strpos($tpl, 'preview_resize') !== false) {
            $score = 55;
        } elseif (strpos($tpl, 'image') !== false) {
            $score = 70;
        } elseif (strpos($tpl, 'downsize') !== false) {
            $score = 35;
        } else {
            $score = 40;
        }
        if (strpos($tpl, 'watermark') !== false) {
            $score -= 15;
        }
        if (strpos($tpl, 'hcg') !== false) {
            $score -= 5;
        }
        return $score;
    }

    private function cleanMediaUrl($url)
    {
        if (!is_string($url) || $url === '') {
            return '';
        }
        $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $url = str_replace(['\\/', '\\u0026'], ['/', '&'], $url);
        $url = trim($url);
        $url = preg_replace('/[,;\])}"\']+$/', '', $url);
        return $url;
    }

    // ==================== 视频 vid 恢复 ====================

    private function recoverVideoIdFromStream($url, $referer = '')
    {
        if ($url === '') {
            return '';
        }
        $ranges = ['bytes=0-262143', 'bytes=-262144'];
        foreach ($ranges as $range) {
            $headers = [
                'Accept: video/mp4,*/*',
                'Range: ' . $range,
            ];
            if ($referer !== '') {
                $headers[] = 'Referer: ' . $referer;
            }
            $resp = $this->httpRequest($url, [
                'method' => 'GET',
                'headers' => $headers,
                'timeout' => 12,
                'follow' => true,
            ]);
            if (!$resp['ok'] || $resp['body'] === '') {
                continue;
            }
            if ($resp['status'] !== 200 && $resp['status'] !== 206) {
                continue;
            }
            if (preg_match('/vid:(v[0-9a-z]+)/i', $resp['body'], $m)) {
                return $m[1];
            }
            if (preg_match('/vid:([A-Za-z0-9]{16,})/', $resp['body'], $m)) {
                return $m[1];
            }
        }
        return '';
    }

    private function recoverVideoIdFromContext($ctx, $referer)
    {
        foreach ($ctx['delivery_urls'] as $deliveryUrl) {
            $vid = $this->recoverVideoIdFromStream($deliveryUrl, $referer !== '' ? $referer : self::BASE_URL . '/');
            if ($vid !== '') {
                return $vid;
            }
        }
        foreach ($ctx['file_block_uris'] as $uri) {
            $fileJson = $this->getDoubaoFileUrlForVideo([$uri], $referer);
            if (!is_array($fileJson) || (int)($fileJson['code'] ?? -1) !== 0) {
                continue;
            }
            $mainUrl = $this->arrGet($fileJson, ['data', 'file_urls', 0, 'main_url'], '');
            if (!is_string($mainUrl) || $mainUrl === '') {
                continue;
            }
            $vid = $this->recoverVideoIdFromStream($mainUrl, self::BASE_URL . '/');
            if ($vid !== '') {
                return $vid;
            }
        }
        return '';
    }

    private function recoverGenVideoFromShareData($data, $referer)
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || $json === '') {
            return '';
        }
        if (strpos($json, 'gen_video') === false && strpos($json, 'tos-cn-v-') === false && strpos($json, '"file_block"') === false) {
            return '';
        }
        $uri = '';
        if (preg_match_all('/"file_block"\s*:\s*\{.{0,600}?\}/s', $json, $matches)) {
            foreach ($matches[0] as $block) {
                if (preg_match('/"type"\s*:\s*"mp4"/', $block) && preg_match('/"uri"\s*:\s*"([^"]+)"/', $block, $m)) {
                    $uri = explode('?', $m[1])[0];
                    $uri = rtrim($uri, '/');
                    if ($uri !== '') {
                        break;
                    }
                }
            }
        }
        if ($uri === '' && preg_match('/tos-cn-v-[A-Za-z0-9_.\/-]+/', $json, $m)) {
            $uri = rtrim(explode('?', $m[0])[0], '/');
        }
        if ($uri === '') {
            return '';
        }
        $fileJson = $this->getDoubaoFileUrlForVideo([$uri], $referer);
        if (!is_array($fileJson) || (int)($fileJson['code'] ?? -1) !== 0) {
            return '';
        }
        $mainUrl = $this->arrGet($fileJson, ['data', 'file_urls', 0, 'main_url'], '');
        if (!is_string($mainUrl) || $mainUrl === '') {
            return '';
        }
        return $this->recoverVideoIdFromStream($mainUrl, self::BASE_URL . '/');
    }

    private function recoverShareDataVideoId($data, $referer)
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || $json === '') {
            return '';
        }
        $urls = $this->extractThreadDeliveryUrls($json);
        foreach ($urls as $url) {
            $vid = $this->recoverVideoIdFromStream($url, $referer !== '' ? $referer : self::BASE_URL . '/');
            if ($vid !== '') {
                return $vid;
            }
        }
        return '';
    }

    private function extractThreadDeliveryUrls($text)
    {
        $normalized = html_entity_decode((string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = str_replace(['\\u002f', '\\u002F', '\\u0026', '\\/'], ['/', '/', '&', '/'], $normalized);
        $matches = [];
        if (preg_match_all('#https://aka\.doubaocdn\.com/s/[A-Za-z0-9_-]+#i', $normalized, $m)) {
            foreach ($m[0] as $url) {
                if (!in_array($url, $matches, true)) {
                    $matches[] = $url;
                }
            }
        }
        return $matches;
    }

    private function recoverThreadVideoId($url)
    {
        $loaderUrl = $url . (strpos($url, '?') === false ? '?' : '&') . '__loader=' . rawurlencode('thread_(token)/page');
        $resp = $this->httpRequest($loaderUrl, [
            'method' => 'GET',
            'timeout' => 15,
            'headers' => [
                'Accept: application/json, text/plain, */*',
                'Referer: ' . $url,
            ],
        ]);
        $deliveryUrls = [];
        if ($resp['ok'] && $resp['body'] !== '') {
            $text = $resp['body'];
            foreach (preg_split('/\r?\n/', $text) as $line) {
                if (strpos($line, 'data:') === 0) {
                    $payload = $this->decodeJsonMaybe(substr($line, 5));
                    if (is_array($payload) && isset($payload['shareInfo']) && is_array($payload['shareInfo'])) {
                        $deliveryUrls = $this->extractThreadDeliveryUrls(json_encode($payload['shareInfo'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        if (!empty($deliveryUrls)) {
                            break;
                        }
                    }
                }
            }
            if (empty($deliveryUrls)) {
                $whole = $this->decodeJsonMaybe(trim($text));
                if (is_array($whole) && isset($whole['shareInfo']) && is_array($whole['shareInfo'])) {
                    $deliveryUrls = $this->extractThreadDeliveryUrls(json_encode($whole['shareInfo'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }
            }
        }
        if (empty($deliveryUrls)) {
            $pageResp = $this->httpRequest($url, [
                'method' => 'GET',
                'timeout' => 15,
                'headers' => [
                    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Referer: ' . $url,
                ],
            ]);
            if ($pageResp['ok'] && $pageResp['body'] !== '') {
                $deliveryUrls = $this->extractThreadDeliveryUrls($pageResp['body']);
            }
        }
        foreach ($deliveryUrls as $deliveryUrl) {
            $vid = $this->recoverVideoIdFromStream($deliveryUrl, $url);
            if ($vid !== '') {
                return $vid;
            }
        }
        return '';
    }

    private function getDoubaoTtwid()
    {
        if ($this->ttwid !== null) {
            return $this->ttwid;
        }
        $resp = $this->httpRequest(self::BASE_URL . '/chat/', [
            'method' => 'GET',
            'timeout' => 10,
            'headers' => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language: zh-CN,zh;q=0.9',
            ],
        ]);
        if ($resp['ok'] && $resp['body'] !== '' && preg_match('/"ttwid"\s*:\s*"([^"]+)"/', $resp['body'], $m)) {
            $this->ttwid = $m[1];
            return $this->ttwid;
        }
        $this->ttwid = '';
        return '';
    }

    private function buildCookieCandidates()
    {
        $cookies = [];
        if ($this->cookie !== '') {
            $cookies[] = $this->cookie;
        }
        $ttwid = $this->getDoubaoTtwid();
        if ($ttwid !== '') {
            $cookies[] = 'ttwid=' . $ttwid;
        }
        return $cookies;
    }

    private function getDoubaoFileUrlForVideo($uris, $referer)
    {
        $cookies = $this->buildCookieCandidates();
        if (empty($cookies)) {
            return null;
        }
        $url = self::BASE_URL . '/alice/message/get_file_url?version_code=20800&language=zh&device_platform=web&aid=497858&real_aid=497858&samantha_web=1&web_platform=browser&use-olympus-account=1';
        $body = json_encode(['uris' => array_values($uris), 'type' => 'file'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $last = null;
        foreach ($cookies as $cookie) {
            $resp = $this->httpRequest($url, [
                'method' => 'POST',
                'headers' => [
                    'Content-Type: application/json',
                    'Accept: application/json, text/plain, */*',
                    'Origin: ' . self::BASE_URL,
                    'Referer: ' . ($referer !== '' ? $referer : self::BASE_URL . '/'),
                ],
                'body' => $body,
                'cookie' => $cookie,
                'timeout' => 15,
            ]);
            if (!$resp['ok'] || $resp['body'] === '') {
                continue;
            }
            $json = json_decode($resp['body'], true);
            if (!is_array($json)) {
                continue;
            }
            $last = $json;
            if ((int)($json['code'] ?? -1) === 0) {
                return $json;
            }
        }
        return $last;
    }

    // ==================== 视频解析 ====================

    private function resolveVideo($videoId, $ctx, $referer)
    {
        $cover = isset($ctx['cover']) ? (string)$ctx['cover'] : '';
        $duration = isset($ctx['duration']) ? $ctx['duration'] : null;
        $size = isset($ctx['size']) ? (int)$ctx['size'] : 0;

        $candidates = [];
        foreach ($ctx['fallback_apis'] as $item) {
            $candidates[] = $item;
        }

        // 对话分享数据里已带 fallback_api 时直接使用，不再调用 get_video_model
        if (empty($candidates)) {
            $videoModel = $this->getVideoModel($videoId);
            if (is_array($videoModel)) {
                if (!empty($videoModel['fallback_api']) && is_string($videoModel['fallback_api'])) {
                    $candidates[] = [
                        'fallback_api' => $videoModel['fallback_api'],
                        'key_seed' => isset($videoModel['key_seed']) ? (string)$videoModel['key_seed'] : '',
                    ];
                }
                if ($cover === '' && !empty($videoModel['poster_url'])) {
                    $cover = (string)$videoModel['poster_url'];
                }
                if ($duration === null && isset($videoModel['video_duration']) && is_numeric($videoModel['video_duration'])) {
                    $duration = (float)$videoModel['video_duration'];
                }
                if ($size === 0 && isset($videoModel['video_list']) && is_array($videoModel['video_list'])) {
                    $entries = $this->normalizeVideoListEntries($videoModel['video_list']);
                    foreach ($entries as $entry) {
                        if (is_array($entry) && isset($entry['size']) && is_numeric($entry['size'])) {
                            $s = (int)$entry['size'];
                            if ($s > $size) {
                                $size = $s;
                            }
                        }
                    }
                }
            }
        }

        foreach ($candidates as $candidate) {
            $fallbackApi = isset($candidate['fallback_api']) ? (string)$candidate['fallback_api'] : '';
            $keySeed = isset($candidate['key_seed']) ? (string)$candidate['key_seed'] : '';
            if ($fallbackApi === '') {
                continue;
            }
            $modifiedUrl = $this->modifyFallbackApiParams($fallbackApi);
            $fplay = $this->fetchFplay($modifiedUrl);
            if (!is_array($fplay)) {
                continue;
            }
            $seed = $this->findKeySeedDeep($fplay);
            if ($seed === '') {
                $seed = $keySeed;
            }
            $data = $this->arrGet($fplay, ['video_info', 'data'], null);
            if (!is_array($data)) {
                $data = $this->arrGet($fplay, ['data'], null);
            }
            if (!is_array($data)) {
                $data = $this->arrGet($fplay, ['video_info'], null);
            }
            if (!is_array($data)) {
                $data = $fplay;
            }
            $best = $this->pickBestVideoEntry($data);
            if (!is_array($best)) {
                continue;
            }
            $quality = $best['quality'] !== '' ? $best['quality'] : (isset($best['definition']) ? $best['definition'] : '');
            $quality = $this->normalizeDoubaoQuality($quality);
            // 只接受原画档位，非 original 一律丢弃
            if ($quality !== 'original') {
                continue;
            }
            $url = $this->decodeMainUrl($best['token'], $seed);
            // 解密后再校验一次水印标记，带水印地址绝不下发
            if ($url === '' || $this->isWatermarkedVideoUrl($url)) {
                continue;
            }
            if ($cover === '' && !empty($data['poster_url'])) {
                $cover = (string)$data['poster_url'];
            }
            if ($duration === null && isset($data['video_duration']) && is_numeric($data['video_duration'])) {
                $duration = (float)$data['video_duration'];
            }
            if (isset($best['size']) && is_numeric($best['size']) && (int)$best['size'] > 0) {
                $size = (int)$best['size'];
            }
            return [
                'url' => $url,
                'quality' => $quality,
                'width' => isset($best['width']) ? (int)$best['width'] : 0,
                'height' => isset($best['height']) ? (int)$best['height'] : 0,
                'duration' => $duration,
                'cover' => $cover,
                'size' => $size,
            ];
        }

        // 原画地址只允许来自 fplay + 改参数 + qAAB 解密，不再走其他播放接口兜底
        return null;
    }

    private function getVideoModel($videoId)
    {
        // Cookie 与 x-tt-token-supplement 二选一，均未填写时无法调用
        if ($this->cookie === '' && $this->tokenSupplement === '') {
            return null;
        }
        $url = self::VIDEO_MODEL_URL . '?logo_type=unwatermarked';
        $body = json_encode([
            'params' => [
                [
                    'uri' => $videoId,
                    'resource_id' => null,
                    'logo_type' => 'unwatermarked',
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = [
            'User-Agent: Apifox/1.0.0 (https://apifox.com)',
            'Content-Type: application/json',
            'Accept: */*',
            'Host: api-normal.doubao.com',
            'Connection: keep-alive',
        ];
        if ($this->tokenSupplement !== '') {
            $headers[] = 'x-tt-token-supplement: ' . $this->tokenSupplement;
        }
        $options = [
            'method' => 'POST',
            'headers' => $headers,
            'body' => $body,
            'timeout' => 15,
        ];
        if ($this->cookie !== '') {
            $options['cookie'] = $this->cookie;
        }
        $resp = $this->httpRequest($url, $options);
        if (!$resp['ok'] || $resp['body'] === '') {
            return null;
        }
        $json = json_decode($resp['body'], true);
        if (!is_array($json) || (int)($json['code'] ?? -1) !== 0) {
            return null;
        }
        $videoModelJson = $this->arrGet($json, ['data', 'results', 0, 'video_model_result', 'video_model'], '');
        if (!is_string($videoModelJson) || $videoModelJson === '') {
            return null;
        }
        return $this->parseVideoModelJson($videoModelJson);
    }

    private function parseVideoModelJson($json)
    {
        if (!is_string($json) || $json === '') {
            return null;
        }
        $json = str_replace('`', '', $json);
        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $start = strpos($json, '{');
        $end = strrpos($json, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($json, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }

    private function modifyFallbackApiParams($url)
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $url;
        }
        $query = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        $query['force_fids'] = 'original';
        $query['logo_type'] = 'unwatermarked';
        $query['codec_type'] = '8';
        $query['channel'] = 'no';
        $newQuery = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $rebuilt = $parts['scheme'] . '://' . $parts['host'];
        if (isset($parts['port'])) {
            $rebuilt .= ':' . $parts['port'];
        }
        if (isset($parts['path'])) {
            $rebuilt .= $parts['path'];
        }
        if ($newQuery !== '') {
            $rebuilt .= '?' . $newQuery;
        }
        if (isset($parts['fragment'])) {
            $rebuilt .= '#' . $parts['fragment'];
        }
        return $rebuilt;
    }

    private function fetchFplay($url)
    {
        $resp = $this->httpRequest($url, [
            'method' => 'GET',
            'headers' => [
                'Accept: application/json,text/plain,*/*',
                'Referer: ' . self::BASE_URL . '/',
            ],
            'timeout' => 15,
        ]);
        if (!$resp['ok'] || $resp['body'] === '') {
            return null;
        }
        $json = json_decode($resp['body'], true);
        return is_array($json) ? $json : null;
    }

    private function findKeySeedDeep($value, $depth = 0)
    {
        if ($depth > 10 || $value === null) {
            return '';
        }
        if (is_string($value)) {
            if (preg_match('/(?:^|[?&])key_seed=([^&"\'<>\s]+)/i', $value, $m)) {
                return urldecode($m[1]);
            }
            if (preg_match('/["\']key_seed["\']\s*:\s*["\']([^"\']+)/i', $value, $m)) {
                return $m[1];
            }
            return '';
        }
        if (!is_array($value)) {
            return '';
        }
        if (isset($value['key_seed']) && is_string($value['key_seed']) && trim($value['key_seed']) !== '') {
            return trim($value['key_seed']);
        }
        foreach ($value as $v) {
            $hit = $this->findKeySeedDeep($v, $depth + 1);
            if ($hit !== '') {
                return $hit;
            }
        }
        return '';
    }

    private function pickBestVideoEntry($data)
    {
        if (!is_array($data)) {
            return null;
        }
        $videoList = $data['video_list'] ?? null;
        $entries = [];
        if (is_array($videoList)) {
            $entries = $this->normalizeVideoListEntries($videoList);
        } else {
            $entries = [$data];
        }
        $best = null;
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $token = '';
            foreach (['main_url', 'play_url'] as $k) {
                if (!empty($entry[$k]) && is_string($entry[$k])) {
                    $token = $entry[$k];
                    break;
                }
            }
            if ($token === '') {
                continue;
            }
            $candidate = [
                'token' => $token,
                'quality' => $this->normalizeDoubaoQuality($entry['quality'] ?? ''),
                'definition' => isset($entry['definition']) ? (string)$entry['definition'] : '',
                'width' => isset($entry['vwidth']) ? (int)$entry['vwidth'] : (isset($entry['width']) ? (int)$entry['width'] : 0),
                'height' => isset($entry['vheight']) ? (int)$entry['vheight'] : (isset($entry['height']) ? (int)$entry['height'] : 0),
                'bitrate' => isset($entry['bitrate']) ? (float)$entry['bitrate'] : (isset($entry['real_bitrate']) ? (float)$entry['real_bitrate'] : 0),
                'quality_type' => (isset($entry['quality_type']) && is_numeric($entry['quality_type'])) ? (int)$entry['quality_type'] : 99,
                'size' => isset($entry['size']) && is_numeric($entry['size']) ? (int)$entry['size'] : 0,
            ];
            if ($best === null || $this->isBetterVideoEntry($candidate, $best)) {
                $best = $candidate;
            }
        }
        return $best;
    }

    private function isBetterVideoEntry($a, $b)
    {
        $aOriginal = ($a['quality'] === 'original') ? 1 : 0;
        $bOriginal = ($b['quality'] === 'original') ? 1 : 0;
        if ($aOriginal !== $bOriginal) {
            return $aOriginal > $bOriginal;
        }
        if ($a['quality_type'] !== $b['quality_type']) {
            return $a['quality_type'] < $b['quality_type'];
        }
        return $a['bitrate'] > $b['bitrate'];
    }

    private function normalizeVideoListEntries($videoList)
    {
        if (!is_array($videoList)) {
            return [];
        }
        if (isset($videoList['main_url']) || isset($videoList['play_url'])) {
            return [$videoList];
        }
        $entries = [];
        foreach ($videoList as $v) {
            if (is_array($v)) {
                $entries[] = $v;
            }
        }
        return $entries;
    }

    private function normalizeDoubaoQuality($value)
    {
        $raw = trim((string)$value);
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^(original|origin|source)$/i', $raw) || strpos($raw, '原画') !== false) {
            return 'original';
        }
        return $raw;
    }

    private function isWatermarkedVideoUrl($url)
    {
        if (!is_string($url) || $url === '') {
            return true;
        }
        $lower = strtolower($url);
        $markers = [
            'video_gen_watermark',
            'watermark_dyn',
            'watermark_v_sec',
            'watermark_1_5',
            'watermark_1_6',
            'logo_type=video_gen_watermark',
            'lr=video_gen_watermark',
        ];
        foreach ($markers as $marker) {
            if (strpos($lower, $marker) !== false) {
                return true;
            }
        }
        if (preg_match_all('/[?&](?:lr|logo_type)=([^&]+)/i', $url, $matches)) {
            foreach ($matches[1] as $value) {
                $value = strtolower(urldecode($value));
                if ($value !== '' && $value !== 'unwatermarked' && strpos($value, 'watermark') !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    private function decodeMainUrl($token, $keySeed)
    {
        if (!is_string($token) || $token === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $token)) {
            return $token;
        }
        $bytes = $this->base64DecodeLoose($token);
        if ($bytes !== null) {
            $plain = $this->asciiUrlFromBytes($bytes);
            if (preg_match('#^https?://#i', $plain)) {
                return $plain;
            }
        }
        if (strpos($token, 'qAAB') === 0 && $keySeed !== '') {
            return $this->decodeQaabToken($token, $keySeed);
        }
        return '';
    }

    private function base64DecodeLoose($text)
    {
        $input = trim((string)$text);
        if ($input === '') {
            return null;
        }
        $variants = [
            $input,
            str_replace(['$', '@', '#'], ['_', '/', '.'], $input),
            str_replace(['$', '@', '#'], ['+', '/', '='], $input),
        ];
        $seen = [];
        foreach ($variants as $candidate) {
            if ($candidate === '' || isset($seen[$candidate])) {
                continue;
            }
            $seen[$candidate] = true;
            $normalized = str_replace(['-', '_'], ['+', '/'], $candidate);
            $pad = (4 - (strlen($normalized) % 4)) % 4;
            if ($pad > 0) {
                $normalized .= str_repeat('=', $pad);
            }
            $decoded = base64_decode($normalized, true);
            if ($decoded === false) {
                $decoded = base64_decode($normalized, false);
            }
            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }
        return null;
    }

    private function decodeQaabToken($token, $keySeed)
    {
        $data = $this->base64DecodeLoose($token);
        $seed = $this->base64DecodeLoose($keySeed);
        if ($data === null || $seed === null || $data === '' || $seed === '') {
            return '';
        }
        $salt = hex2bin(self::QAAB_SALT_HEX);
        if ($salt === false) {
            return '';
        }
        $d1 = hash('sha512', substr($seed, 0, 32), true);
        $d2 = hash('sha512', $d1 . $salt, true);
        $key = substr($d2, 0, 16);
        $iv = substr($d2, 16, 16);

        $attempts = [];
        if (strlen($data) >= 4 && substr($data, 0, 4) === "\xA8\x00\x01\x00") {
            $attempts[] = [substr($data, 4), $key, $iv];
            $attempts[] = [substr($data, 4), $iv, $key];
            if (strlen($data) > 36) {
                $attempts[] = [substr($data, 36), $key, substr($data, 20, 16)];
                $attempts[] = [substr($data, 36), $key, $iv];
            }
        } else {
            $attempts[] = [$data, $key, $iv];
        }
        foreach ($attempts as $attempt) {
            $url = $this->decryptAesCbcUrl($attempt[0], $attempt[1], $attempt[2]);
            if ($url !== '') {
                return $url;
            }
        }
        return '';
    }

    private function decryptAesCbcUrl($payload, $key, $iv)
    {
        if (!is_string($payload) || $payload === '' || strlen($payload) % 16 !== 0) {
            return '';
        }
        $plain = openssl_decrypt($payload, 'AES-128-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($plain === false) {
            return '';
        }
        $direct = $this->asciiUrlFromBytes($plain);
        if (preg_match('#^https?://#i', $direct)) {
            return $direct;
        }
        $stripped = $this->stripPkcs7($plain);
        $url = $this->asciiUrlFromBytes($stripped);
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        return '';
    }

    private function asciiUrlFromBytes($bytes)
    {
        if (!is_string($bytes) || $bytes === '') {
            return '';
        }
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $b = ord($bytes[$i]);
            if ($b !== 9 && $b !== 10 && $b !== 13 && ($b < 32 || $b > 126)) {
                return '';
            }
        }
        return $bytes;
    }

    private function stripPkcs7($bytes)
    {
        if (!is_string($bytes) || $bytes === '') {
            return $bytes;
        }
        $len = strlen($bytes);
        $pad = ord($bytes[$len - 1]);
        if ($pad < 1 || $pad > 16 || $pad > $len) {
            return $bytes;
        }
        for ($i = $len - $pad; $i < $len; $i++) {
            if (ord($bytes[$i]) !== $pad) {
                return $bytes;
            }
        }
        return substr($bytes, 0, $len - $pad);
    }

    // 仅用于补充标题/作者/封面等元数据，不参与视频地址解析
    private function getVideoShareInfo($shareId, $videoId, $referer)
    {
        $url = self::BASE_URL . '/creativity/share/get_video_share_info?version_code=20800&language=zh-CN&device_platform=web&aid=497858&real_aid=497858&pkg_type=release_version&samantha_web=1&use-olympus-account=1';
        $body = json_encode([
            'share_id' => $shareId,
            'vid' => $videoId,
            'creation_id' => '',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $resp = $this->httpRequest($url, [
            'method' => 'POST',
            'headers' => [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json, text/plain, */*',
                'Origin: ' . self::BASE_URL,
                'Referer: ' . ($referer !== '' ? $referer : self::BASE_URL . '/'),
            ],
            'body' => $body,
            'timeout' => 15,
        ]);
        if (!$resp['ok'] || $resp['body'] === '') {
            return null;
        }
        $json = json_decode($resp['body'], true);
        return is_array($json) ? $json : null;
    }

    private function applyVideoShareInfo($data, &$ctx)
    {
        if (!is_array($data)) {
            return;
        }
        $playInfo = isset($data['play_info']) && is_array($data['play_info']) ? $data['play_info'] : [];
        $userInfo = isset($data['user_info']) && is_array($data['user_info']) ? $data['user_info'] : [];
        if ($ctx['meta']['title'] === '') {
            $title = '';
            if (!empty($data['prompt'])) {
                $title = (string)$data['prompt'];
            } elseif (!empty($playInfo['title'])) {
                $title = (string)$playInfo['title'];
            }
            $ctx['meta']['title'] = $title;
        }
        if ($ctx['meta']['author']['name'] === '' && !empty($userInfo['nickname'])) {
            $ctx['meta']['author']['name'] = (string)$userInfo['nickname'];
        }
        if ($ctx['meta']['author']['id'] === '' && !empty($userInfo['user_id'])) {
            $ctx['meta']['author']['id'] = (string)$userInfo['user_id'];
        }
        if ($ctx['meta']['author']['avatar'] === '' && !empty($userInfo['avatar_url'])) {
            $ctx['meta']['author']['avatar'] = (string)$userInfo['avatar_url'];
        }
        if ($ctx['cover'] === '' && !empty($playInfo['poster_url'])) {
            $ctx['cover'] = (string)$playInfo['poster_url'];
        }
        if ($ctx['duration'] === null && isset($playInfo['duration']) && is_numeric($playInfo['duration'])) {
            $ctx['duration'] = (float)$playInfo['duration'];
        }
    }

    // ==================== 输出构建 ====================

    private function buildVideoPayload($video, $ctx, $shareId, $videoId)
    {
        $meta = $ctx['meta'];
        $title = isset($meta['title']) ? (string)$meta['title'] : '';
        $author = isset($meta['author']) && is_array($meta['author']) ? $meta['author'] : [];
        $author = [
            'name' => isset($author['name']) ? (string)$author['name'] : '',
            'id' => isset($author['id']) ? (string)$author['id'] : '',
            'avatar' => isset($author['avatar']) ? (string)$author['avatar'] : '',
        ];
        $createTime = isset($meta['create_time']) ? (int)$meta['create_time'] : 0;
        $size = isset($video['size']) ? (int)$video['size'] : 0;
        $cover = isset($video['cover']) && $video['cover'] !== '' ? (string)$video['cover'] : (isset($ctx['cover']) ? (string)$ctx['cover'] : '');
        $extraShareId = isset($meta['share_id']) && $meta['share_id'] !== '' ? (string)$meta['share_id'] : $shareId;
        $duration = null;
        if (isset($video['duration']) && $video['duration'] !== null && (float)$video['duration'] > 0) {
            $duration = (float)$video['duration'];
        }
        return [
            'type' => 'video',
            'title' => $title,
            'desc' => $title,
            'author' => $author,
            'cover' => $cover,
            'url' => (string)$video['url'],
            'quality' => isset($video['quality']) ? (string)$video['quality'] : '',
            'duration' => $duration,
            'size' => $size,
            'size_label' => $this->formatSizeLabel($size),
            'create_time' => $createTime,
            'publish_time' => $this->formatCreateTime($createTime),
            'images' => [],
            'live_photo' => [],
            'music' => new stdClass(),
            'extra' => [
                'share_id' => $extraShareId,
                'video_id' => $videoId,
            ],
        ];
    }

    private function buildImagePayload($images, $ctx, $shareId)
    {
        $meta = $ctx['meta'];
        $title = isset($meta['title']) ? (string)$meta['title'] : '';
        $author = isset($meta['author']) && is_array($meta['author']) ? $meta['author'] : [];
        $author = [
            'name' => isset($author['name']) ? (string)$author['name'] : '',
            'id' => isset($author['id']) ? (string)$author['id'] : '',
            'avatar' => isset($author['avatar']) ? (string)$author['avatar'] : '',
        ];
        $createTime = isset($meta['create_time']) ? (int)$meta['create_time'] : 0;
        $images = array_values($images);
        $extraShareId = isset($meta['share_id']) && $meta['share_id'] !== '' ? (string)$meta['share_id'] : $shareId;
        return [
            'type' => 'image',
            'title' => $title,
            'desc' => $title,
            'author' => $author,
            'cover' => !empty($images) ? $images[0] : '',
            'url' => null,
            'quality' => '',
            'duration' => null,
            'size' => 0,
            'size_label' => '',
            'create_time' => $createTime,
            'publish_time' => $this->formatCreateTime($createTime),
            'images' => $images,
            'live_photo' => [],
            'music' => new stdClass(),
            'extra' => [
                'share_id' => $extraShareId,
            ],
        ];
    }

    private function normalizeUnixTime($value)
    {
        if (!is_numeric($value)) {
            return 0;
        }
        $n = (float)$value;
        if ($n <= 0) {
            return 0;
        }
        if ($n > 1000000000000) {
            $n = $n / 1000;
        }
        if ($n > 1000000000) {
            return (int)$n;
        }
        return 0;
    }

    private function formatCreateTime($ts)
    {
        $ts = (int)$ts;
        if ($ts <= 0) {
            return '';
        }
        return gmdate('Y-m-d H:i:s', $ts + 8 * 3600);
    }

    private function formatSizeLabel($bytes)
    {
        $n = (float)$bytes;
        if (!is_finite($n) || $n <= 0) {
            return '';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $val = $n;
        $i = 0;
        while ($val >= 1024 && $i < count($units) - 1) {
            $val /= 1024;
            $i++;
        }
        if ($i === 0) {
            return ((int)$n) . 'B';
        }
        $formatted = rtrim(rtrim(number_format($val, 2, '.', ''), '0'), '.');
        return $formatted . $units[$i];
    }

    private function output($code, $msg, $data = [])
    {
        return json_encode([
            'code' => (int)$code,
            'msg' => (string)$msg,
            'data' => $data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function fail($code, $msg)
    {
        return $this->output($code, $msg, []);
    }

    // ==================== HTTP 与工具 ====================

    private function httpRequest($url, $options = [])
    {
        $method = strtoupper($options['method'] ?? 'GET');
        $headers = isset($options['headers']) && is_array($options['headers']) ? $options['headers'] : [];
        $timeout = isset($options['timeout']) ? (int)$options['timeout'] : 15;
        $follow = array_key_exists('follow', $options) ? (bool)$options['follow'] : true;
        $nobody = !empty($options['nobody']);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $follow);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(10, $timeout));
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_ENCODING, '');

        $hasUserAgent = false;
        foreach ($headers as $h) {
            if (stripos($h, 'User-Agent:') === 0) {
                $hasUserAgent = true;
                break;
            }
        }
        if (!$hasUserAgent) {
            curl_setopt($ch, CURLOPT_USERAGENT, $this->userAgent);
        }
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        $cookie = array_key_exists('cookie', $options) ? (string)$options['cookie'] : $this->cookie;
        if ($cookie !== '') {
            curl_setopt($ch, CURLOPT_COOKIE, $cookie);
        }
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            $body = $options['body'] ?? '';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        } elseif ($method === 'HEAD' || $nobody) {
            curl_setopt($ch, CURLOPT_NOBODY, true);
        }
        if (!empty($options['range'])) {
            curl_setopt($ch, CURLOPT_RANGE, $options['range']);
        }

        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return [
                'ok' => false,
                'status' => $status,
                'body' => '',
                'error' => $error !== '' ? $error : 'curl error',
                'url' => $effectiveUrl,
            ];
        }
        return [
            'ok' => $status >= 200 && $status < 400,
            'status' => $status,
            'body' => (string)$body,
            'error' => '',
            'url' => $effectiveUrl,
        ];
    }

    private function decodeJsonMaybe($value)
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function arrGet($arr, $path, $default = null)
    {
        $cur = $arr;
        foreach ($path as $key) {
            if (!is_array($cur) || !array_key_exists($key, $cur)) {
                return $default;
            }
            $cur = $cur[$key];
        }
        return $cur;
    }
}
