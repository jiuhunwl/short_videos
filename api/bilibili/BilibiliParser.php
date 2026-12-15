<?php
/**
 * @Author: JH-Ahua
 * @CreateTime: 2026/2/12 下午9:57
 * @email: admin@bugpk.com
 * @blog: www.jiuhunwl.cn
 * @Api: api.bugpk.com
 * @tip: bilibili作品视频&作品视频合集解析-新版
 */

use ShortVideo\ShareUrl;
require_once __DIR__ . '/../ShareUrl.php';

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

        $id = ShareUrl::bilibiliId($url);
        if (!$id) {
            return $this->jsonResponse(['code' => -1, 'msg' => "视频链接好像不太对！"]);
        }

        $viewApiUrl = 'https://api.bilibili.com/x/web-interface/view?' . (str_starts_with($id, 'BV') ? 'bvid=' : 'aid=') . $id;
        $jsonView = $this->request($viewApiUrl);
        $viewData = json_decode($jsonView, true);

        if (($viewData['code'] ?? -1) == '0') {
            $bvid = $viewData['data']['bvid'] ?? $id;
            if (!str_starts_with($bvid, 'BV')) {
                return $this->jsonResponse(['code' => 0, 'msg' => "解析失败！"]);
            }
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

    private function request($url)
    {
        $ch = curl_init();
        $header = ['Content-type: application/json;charset=UTF-8'];
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
        curl_setopt($ch, CURLOPT_USERAGENT, $this->userAgent);
        curl_setopt($ch, CURLOPT_COOKIE, $this->cookie);
        curl_setopt($ch, CURLOPT_BINARYTRANSFER, true);
        $output = curl_exec($ch);
        curl_close($ch);
        return $output;
    }
}
