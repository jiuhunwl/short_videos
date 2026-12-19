# 豆包解析链路说明

本目录只保留一个入口和一个实现：

| 文件 | 作用 |
| --- | --- |
| `api.php` | 唯一入口：接收参数、配置凭证、输出 JSON |
| `DoubaoParser.php` | 解析核心：分享数据、图片、vid、fplay、qAAB 解密 |

> 原画地址只允许来自 **fplay + 参数改写 + qAAB 解密** 这一条链路；不再使用 `get_play_info`、`get_video_share_info` 等其他播放接口兜底原画。

---

## 1. 调用方式

```text
GET  /api/doubao/api.php?url=<分享链接或分享文本>
POST /api/doubao/api.php        Content-Type: application/json
     {"url":"https://www.doubao.com/thread/xxx"}

POST /api/doubao/api.php        Content-Type: application/json
     {"share_id":"a27174e7c9908"}
```

也支持直接传纯 `share_id`：

```text
GET /api/doubao/api.php?url=a27174e7c9908
```

### 凭证配置（二选一）

> **必须填写场景**：解析直接视频分享链接（如 `/video-sharing?share_id=xxx&video_id=xxx`），或分享数据中没有 `fallback_api` 时，必须调用 `get_video_model` 获取无水印原画，此时必须在 `api.php` 中**二选一**提供凭证，否则无法解析视频（返回 404）。
>
> 对话分享数据自带 `fallback_api` 时无需任何凭证，可留空。

```php
// 方式一：豆包登录 Cookie
$doubaoCookie = 'sessionid=xxx; ttwid=xxx; passport_csrf_token=xxx;';

// 方式二：x-tt-token-supplement 请求头值（与 Cookie 等价）
$doubaoTokenSupplement = 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';
```

- 两项都留空时，`get_video_model` 不会发起请求，直接返回 404。
- 对话分享数据自带 `fallback_api` 时，直接使用，不调用 `get_video_model`。
- `get_file_url` 在未填 Cookie 时自动获取 `ttwid` 作为游客凭证。
- 拿不到无水印原画时返回 404，不会用带水印地址冒充原画。

---

## 2. 整体链路图

```mermaid
flowchart TD
    A[输入 url / share_id] --> B[提取链接或分享文本]
    B --> C[解析 share_id / video_id / thread_token]
    C --> D{是否对话分享?}

    D -- 是 --> E[按 share_id 前缀选择分享接口]
    E --> E1[alice/message/share/get]
    E --> E2[samantha/thread/share/snapshot/get]
    E --> E3[im/message/share/get?samantha_web=1]
    E1 --> F[得到分享 JSON]
    E2 --> F
    E3 --> F

    D -- 否 --> G{链接是否带 video_id?}
    G -- 是 --> H[直接使用 video_id]
    G -- 否 --> E

    F --> I[递归解析 message_snapshot / content_block]
    I --> J[提取原图 candidates]
    I --> K[提取 vid 和 fallback_api]

    K --> L{是否找到 vid?}
    L -- 否 --> M[file_block / aka 短链 / 线程页恢复 vid]
    M --> L
    L -- 是 --> N{分享数据是否有 fallback_api?}

    N -- 有 --> O[直接使用分享数据 fallback_api]
    N -- 无 --> P[get_video_model 获取 fallback_api]
    P --> O

    H --> N

    O --> Q[改写 fplay 参数]
    Q --> Q1[force_fids=original]
    Q --> Q2[logo_type=unwatermarked]
    Q --> Q3[codec_type=8]
    Q --> Q4[channel=no]

    Q1 --> R[请求 fplay 回调]
    Q2 --> R
    Q3 --> R
    Q4 --> R

    R --> S[读取 video_list]
    S --> T[择优: original > quality_type > bitrate]
    T --> U[取 main_url + key_seed]
    U --> V{main_url 类型}

    V -- 普通 URL --> W0{URL 是否带水印?}
    V -- qAAB Token --> X[SHA512 seed 前32字节 + 固定盐]
    X --> Y[派生 AES-128-CBC key/iv]
    Y --> Z[解密并去 PKCS7]
    Z --> W0
    W0 -- 是 --> Z2[丢弃并返回 404]
    W0 -- 否 --> W[直接使用]

    J --> AA[原图去重/评分/择优]
    W --> AB[组装统一 JSON 3.0]
    AA --> AB
    AB --> AC[输出 code / msg / data]
```

---

## 3. 分步说明

### 3.1 输入解析

| 输入 | 处理 |
| --- | --- |
| `/thread/<token>` | `token` 作为 `share_id` |
| `?share_id=xxx&video_id=yyy` | 直接取 `share_id`、`video_id` |
| `?vid=xxx` | 作为 `video_id` |
| 纯 `share_id` | 拼接为 `/thread/<share_id>` 后继续 |
| 短链 | HEAD/GET 跟随跳转后再解析 |

### 3.2 对话分享接口

按 `share_id` 首字符选择主接口，失败后轮询其余接口：

| 首字符 | 主接口 | 请求 |
| --- | --- | --- |
| `x` | `POST /im/message/share/get?samantha_web=1` | `{"share_id":"...","need_bot_info":true}` |
| `w` | `POST /samantha/thread/share/snapshot/get?share_id=...&need_bot=false` | `{}` |
| `c` | `GET /samantha/collection/thread/share?share_id=...&need_bot=false` | 无 |
| `d` | `POST /samantha/bookmark/dir/share/conversation/get?share_id=...&need_bot=false` | `{}` |
| 其他 | `POST /alice/message/share/get` | `{"share_id":"..."}` |

兜底顺序：主接口 → alice → snapshot → im。

### 3.3 分享 JSON 解析

递归扫描以下结构：

- `share_info`：标题、作者、头像、分享时间
- `message_snapshot.message_list[].content`
- `message_snapshot.message_list[].content_block[]`
- `message_snapshot.message_list[].ext.creation_full_content`
- `message_snapshot.message_list[].ext.creation_material_info`
- `creation_block.creations[]`
- `rich_media_layout_block.media[].creation`
- `gen_image_block.images[]`
- `image_infos[]` / `image_list[]` / `video_list[]`

从中提取：

- 原图候选：`image_ori_raw.url`、`image_raw.url`、`image_ori.url`、`image_preview.url`、`image_thumb.url`、`preview_img.url`、`full_size_url[]`、`main_site_url` 等
- 视频 `vid`：`video.vid`、`video.video_id`、`video_model.video_id`、`result.video.vid`
- `fallback_api` 和 `key_seed`：来自分享 JSON 里的 `video_model`
- `file_block`（type=mp4）的 `uri` / `url`，用于恢复 vid

### 3.4 图片原图择优

同一张图会以多种模板重复出现，按模板评分，分数高者替换低分者：

| 模板特征 | 分数 |
| --- | --- |
| 无模板 / `noop` / `_raw` / `image_raw` | 100 |
| `dld` | 80 |
| `image` | 70 |
| `image_pre` | 65 |
| `preview_resize` | 55 |
| `downsize` | 35 |
| 其他 | 40 |
| 含 `watermark` | -15 |
| 含 `hcg` | -5 |

同时过滤头像、图标、`bytednsdoc.com`、`flow-web-cdn` 等 UI 资源。

### 3.5 vid 恢复（分享数据没有 vid 时）

1. 分享数据里的 `aka.doubaocdn.com/s/...` 短链：Range 请求视频流，从 MP4 元数据里匹配 `vid:v...`
2. `file_block`（type=mp4）的 `uri`：调用 `/alice/message/get_file_url` 换临时直链，再从视频流恢复 vid
3. `/thread/<token>?__loader=thread_(token)/page` 或线程页 HTML：提取 `aka` 短链后恢复 vid

### 3.6 fallback_api 获取规则

```text
分享数据里有 fallback_api?
  ├─ 有 → 直接使用（对话分享通常走这里）
  └─ 无 → get_video_model（需用户填写 Cookie 或 x-tt-token-supplement 二选一）
```

`get_video_model` 请求：

```http
POST https://api-normal.doubao.com/alice/resource/get_video_model?logo_type=unwatermarked
Content-Type: application/json
Cookie: <用户填写>                    # 方式一
x-tt-token-supplement: <用户填写>    # 方式二

{"params":[{"uri":"<vid>","resource_id":null,"logo_type":"unwatermarked"}]}
```

从响应 `data.results[0].video_model_result.video_model` 中解析 `fallback_api` 和 `key_seed`。

### 3.7 fplay 参数改写

原始 `fallback_api` 可能带 `force_fids=...`、`logo_type=video_gen_watermark...`，统一改写为：

| 参数 | 值 |
| --- | --- |
| `force_fids` | `original` |
| `logo_type` | `unwatermarked` |
| `codec_type` | `8` |
| `channel` | `no` |

然后 GET 请求 fplay，响应结构通常为：

```text
video_info.data.video_list.video_1
  ├─ definition
  ├─ quality        （原画为 original）
  ├─ quality_type
  ├─ bitrate
  ├─ size
  └─ main_url       （qAAB 加密 Token）
```

### 3.8 qAAB 解密

```text
data = base64Loose(main_url)
seed = base64Loose(key_seed)
salt = 固定盐（QAAB_SALT_HEX）

d1 = SHA512(seed[0:32])
d2 = SHA512(d1 + salt)
key = d2[0:16]
iv  = d2[16:32]

若 data 以 A8 00 01 00 开头：
  尝试 data[4:] + key/iv
  尝试 data[4:] + iv/key
  尝试 data[36:] + key + data[20:36]
  尝试 data[36:] + key/iv
否则：
  尝试 data + key/iv

AES-128-CBC 解密 → 去 PKCS7 → 校验 http(s) URL
```

### 3.9 输出

视频：

```json
{
  "code": 200,
  "msg": "解析成功",
  "data": {
    "type": "video",
    "title": "生成小猫会动视频",
    "author": {"name": "", "id": "", "avatar": ""},
    "cover": "https://...",
    "url": "https://...",
    "quality": "original",
    "duration": 10.08,
    "size": 4762760,
    "size_label": "4.54MB",
    "create_time": 1779174653,
    "publish_time": "2026-05-19 15:10:53",
    "images": [],
    "live_photo": [],
    "music": {},
    "extra": {"share_id": "...", "video_id": "..."}
  }
}
```

图集：

```json
{
  "code": 200,
  "msg": "解析成功",
  "data": {
    "type": "image",
    "url": null,
    "images": ["https://...原始图..."],
    "cover": "https://...",
    "extra": {"share_id": "..."}
  }
}
```

失败：

```json
{"code": 404, "msg": "获取视频url失败", "data": []}
```

---

## 4. 关键约束

1. **原画只走 fplay**：`get_play_info`、`get_video_share_info` 不再参与视频地址兜底。
2. 只接受 `quality=original` 的 fplay 档位；非 `original` 一律丢弃。
3. 解密后再次校验 URL 水印标记（`video_gen_watermark`、`watermark_dyn`、非 `unwatermarked` 的 `lr/logo_type` 等），带水印地址绝不下发。
4. `get_video_share_info` 仅用于直接视频分享链接的标题、作者、封面等元数据，不读取播放地址。
5. 对话分享数据已有 `fallback_api` 时，不调用 `get_video_model`，减少一次请求。
6. `get_video_model` 需要用户在 `api.php` 中二选一填写 Cookie 或 `x-tt-token-supplement`，代码不内置任何凭证。
7. 拿不到无水印原画时明确返回 404，不返回带水印地址冒充原画。
8. 所有请求只依赖 PHP `curl` + `openssl`，无第三方依赖。

---

## 5. 本地测试示例

```bash
# 对话分享（alice）
curl 'http://127.0.0.1:8000/api/doubao/api.php?url=a27174e7c9908'

# 对话分享（snapshot）
curl 'http://127.0.0.1:8000/api/doubao/api.php?url=wb45c07feb112ee4e'

# 对话分享（im，图集）
curl 'http://127.0.0.1:8000/api/doubao/api.php?url=https%3A%2F%2Fwww.doubao.com%2Fthread%2FxfWrXeAkpf70HCdZq'

# 直接视频分享（需在 api.php 填写 Cookie 或 x-tt-token-supplement）
curl 'http://127.0.0.1:8000/api/doubao/api.php?url=https%3A%2F%2Fwww.doubao.com%2Fvideo-sharing%3Fshare_id%3D57216634472798210%26video_id%3Dv0269cg10004d81f0ealjht1q4b4sacg'
```
