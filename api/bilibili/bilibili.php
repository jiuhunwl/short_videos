<?php
/**
 * @Author: JH-Ahua
 * @CreateTime: 2025/12/29 下午6:52
 * @email: admin@bugpk.com
 * @blog: www.jiuhunwl.cn
 * @Api: api.bugpk.com
 * @tip: bilibili解析-旧版
 */

use ShortVideo\ShareUrl;
require_once __DIR__ . '/../ShareUrl.php';

//这里填写你的B站cookie(不填解析不到1080P以上) 格式为_uuid=XXXXX
$cookie = '';
$headers = ['Content-type: application/json;charset=UTF-8'];
$useragent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_14_6) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/94.0.4606.81 Safari/537.36';
header("Access-Control-Allow-Origin: *");
header('Content-Type: application/json');
$urls = isset($_GET['url']) ? $_GET['url'] : '';
if (empty($urls)) {
    exit(json_encode(['code' => 201, 'msg' => '链接不能为空！'], 480));
}
$id = ShareUrl::bilibiliId($urls);
if (!$id) {
    exit(json_encode(['code' => -1, 'msg' => "视频链接好像不太对！"], 480));
}

//获取解析需要的cid值和图片以及标题
$json1 = bilibili(
    'https://api.bilibili.com/x/web-interface/view?' . (str_starts_with($id, 'BV') ? 'bvid=' : 'aid=') . $id
    , $headers
    , $useragent
    , $cookie
);
$array = json_decode($json1, true);
if (!str_starts_with($id, 'BV') && empty($array['data']['bvid'])) {
    exit(json_encode(['code' => 404, 'msg' => "获取id失败"], 480));
}
if (($array['code'] ?? -1) == '0') {
    $bvid = $array['data']['bvid'] ?? $id;
    $title = $array['data']['title'];
    $cover = $array['data']['pic'];
    $desc = $array['data']['desc'];
    $owner = $array['data']['owner'];

    $videos = [];

    // 循环获取所有分P的视频信息
    foreach ($array['data']['pages'] as $index => $page) {
        // 请求视频直链API
        $apiUrl = "https://api.bilibili.com/x/player/playurl?otype=json&fnver=0&fnval=3&player=3&qn=112&bvid=" . $bvid . "&cid=" . $page['cid'] . "&platform=html5&high_quality=1";
        $jsonResponse = bilibili($apiUrl, $headers, $useragent, $cookie);

        // 解析API返回的JSON数据
        $videoInfo = json_decode($jsonResponse, true);

        // 检查API响应是否正常
        if (isset($videoInfo['data']['durl'][0]['url'])) {
            $videoUrl = $videoInfo['data']['durl'][0]['url'];

            // 提取真实视频地址（去除镜像前缀）
            $realVideoUrl = preg_replace('/^https?:\/\/[^\/]+\//', 'https://upos-sz-mirrorhw.bilivideo.com/', $videoUrl);

            $videos[] = [
                'title' => $page['part'],
                'duration' => $page['duration'],
                'durationFormat' => gmdate('H:i:s', $page['duration'] - 1),
                'url' => $realVideoUrl,
                'index' => $index + 1
            ];
        } else {
            // 记录获取失败的分P
            $videos[] = [
                'title' => $page['part'],
                'error' => '无法获取视频链接',
                'index' => $index + 1
            ];
        }
    }
    if ($index > 0) {
        // 构建最终返回的JSON数据
        $JSON = [
            'code' => 200,
            'msg' => '解析成功！',
            'data' => [
                'title' => $title,
                'cover' => $cover,
                'description' => $desc,
                'url' => $realVideoUrl ?? null,
                'user' => [
                    'name' => $owner['name'],
                    'avatar' => $owner['face']
                ],
                'videos' => $videos,
                'totalVideos' => count($videos)
            ]
        ];
    } else {
        $JSON = array(
            'code' => 200,
            'msg' => '解析成功！',
            'data' => array(
                'title' => $title,
                'cover' => $cover,
                'description' => $desc,
                'url' => $realVideoUrl ?? null,
                'user' => [
                    'name' => $owner['name'],
                    'avatar' => $owner['face']
                ])
        );
    }

} else {
    $JSON = ['code' => 0, 'msg' => "解析失败！"];
}
echo json_encode($JSON, 480);
function bilibili($url, $header, $user_agent, $cookie)
{
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
    curl_setopt($ch, CURLOPT_USERAGENT, $user_agent);
    curl_setopt($ch, CURLOPT_COOKIE, $cookie);
    curl_setopt($ch, CURLOPT_BINARYTRANSFER, true);
    $output = curl_exec($ch);
    curl_close($ch);
    return $output;
}
