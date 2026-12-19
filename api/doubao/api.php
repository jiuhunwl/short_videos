<?php
/**
 *@Author: JH-Ahua
 *@CreateTime: 2026/12/19
 *@email: admin@bugpk.com
 *@blog: www.jiuhunwl.cn
 *@Api: api.bugpk.com
 *@tip: 豆包解析统一入口（对话图片/视频 + 视频分享链接）
 *
 * 支持传参：
 * - GET/POST：url=豆包分享链接或分享文本，也可直接传 share_id
 * - JSON：{"url":"https://www.doubao.com/thread/xxx"} 或 {"share_id":"xxx"}
 *
 * 凭证说明：
 * - 对话分享数据自带 fallback_api 时无需任何凭证；
 * - 直接视频分享链接（或分享数据没有 fallback_api）必须调用 get_video_model，
 *   此时必须在下方二选一填写 $doubaoCookie 或 $doubaoTokenSupplement，否则返回 404。
 */
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ==================== 配置区域 ====================
// 【必须填写场景】
//   解析直接视频分享链接（如 /video-sharing?share_id=xxx&video_id=xxx），
//   或分享数据中没有 fallback_api 时，必须调用 get_video_model 获取无水印原画，
//   此时必须在下面两项中【二选一】提供凭证，否则无法解析视频（返回 404）。
//   对话分享数据自带 fallback_api 时无需填写，可留空。
//
// 1) 豆包登录 Cookie
//    示例：$doubaoCookie = 'sessionid=xxx; ttwid=xxx; passport_csrf_token=xxx;';
$doubaoCookie = '';
// 2) x-tt-token-supplement 请求头值（与 Cookie 等价，二选一即可）
//    示例：$doubaoTokenSupplement = 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';
$doubaoTokenSupplement = '';
// ==================================================

require_once __DIR__ . '/DoubaoParser.php';

function doubao_output_error($code, $msg)
{
    echo json_encode([
        'code' => (int)$code,
        'msg' => (string)$msg,
        'data' => [],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$input = '';
$rawBody = file_get_contents('php://input');
$jsonBody = null;

if (is_string($rawBody) && trim($rawBody) !== '') {
    $trimmedBody = trim($rawBody);
    $decoded = json_decode($trimmedBody, true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    } elseif (preg_match('#https?://#i', $trimmedBody) || preg_match('/^[A-Za-z0-9_-]{6,}$/', $trimmedBody)) {
        $input = $trimmedBody;
    }
}

if ($input === '' && is_array($jsonBody)) {
    if (!empty($jsonBody['url']) && is_string($jsonBody['url'])) {
        $input = trim($jsonBody['url']);
    } elseif (!empty($jsonBody['share_id']) && is_string($jsonBody['share_id'])) {
        $input = trim($jsonBody['share_id']);
    }
}

if ($input === '' && isset($_POST['url']) && is_string($_POST['url']) && trim($_POST['url']) !== '') {
    $input = trim($_POST['url']);
}
if ($input === '' && isset($_POST['share_id']) && is_string($_POST['share_id']) && trim($_POST['share_id']) !== '') {
    $input = trim($_POST['share_id']);
}

if ($input === '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $queryString = $_SERVER['QUERY_STRING'] ?? '';
    $urlPos = strpos($queryString, 'url=');
    if ($urlPos !== false) {
        $input = trim(urldecode(substr($queryString, $urlPos + 4)));
    } elseif (isset($_GET['url']) && is_string($_GET['url']) && trim($_GET['url']) !== '') {
        $input = trim($_GET['url']);
    } elseif (isset($_GET['share_id']) && is_string($_GET['share_id']) && trim($_GET['share_id']) !== '') {
        $input = trim($_GET['share_id']);
    }
}

if ($input === '') {
    doubao_output_error(400, '请提供url参数');
}

$parser = new DoubaoParser($doubaoCookie, null, $doubaoTokenSupplement);
echo $parser->parse($input);
