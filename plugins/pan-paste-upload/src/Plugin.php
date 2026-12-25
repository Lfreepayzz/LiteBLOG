<?php
declare(strict_types=1);

final class PanPasteUploadPlugin implements LiteBBSPlugin
{
    public function boot(PluginContext $context): void
    {
        $context->assets()->css('assets/paste-upload.css', ['topic.create', 'topic.view', 'post.edit']);
        $context->assets()->js('assets/paste-upload.js', ['topic.create', 'topic.view', 'post.edit']);
        $context->assets()->css('assets/admin.css', ['admin']);
        // Keep the route public and reject anonymous callers with JSON inside
        // the handler so fetch() gets a readable error instead of a login redirect.
        $context->routes()->front('POST', '~^/pan-paste/upload$~', static function (\LiteBBS\Framework\Request $request) use ($context): \LiteBBS\Framework\Response {
            return pan_paste_upload_handle($request, $context);
        }, ['auth' => 'public']);
        $context->admin()->page('settings', 'Pan 图片粘贴上传', static function (\LiteBBS\Framework\Request $request) use ($context): array {
            return pan_paste_upload_admin_page($request, $context);
        }, ['default' => true, 'navigation' => 'Pan 图片粘贴上传']);
    }
}

const PAN_PASTE_UPLOAD_DEFAULT_API_URL = 'https://imge.de.cool/';
const PAN_PASTE_UPLOAD_MAX_BYTES = 20971520;

function pan_paste_upload_settings(array $raw): array
{
    $normalized = pan_paste_upload_normalize_api_url((string)($raw['api_url'] ?? ''));
    if ($normalized === null || $normalized === '') $normalized = rtrim(PAN_PASTE_UPLOAD_DEFAULT_API_URL, '/') . '/api.php';
    return [
        'api_url' => $normalized,
        'api_key' => trim((string)($raw['api_key'] ?? '')),
        'show_on_home' => !empty($raw['show_on_home']) ? 1 : 0,
    ];
}

function pan_paste_upload_normalize_api_url(string $url): ?string
{
    $url = trim($url);
    if ($url === '') return '';
    if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) return null;
    $parts = parse_url($url);
    if (!is_array($parts)) return null;
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return null;
    $normalized = $scheme . '://' . $parts['host'];
    if (isset($parts['port'])) $normalized .= ':' . (int)$parts['port'];
    $path = rtrim((string)($parts['path'] ?? ''), '/');
    if ($path === '') $path = '/api.php';
    elseif (!preg_match('~/api\.php$~i', $path)) $path .= '/api.php';
    return $normalized . $path;
}

function pan_paste_upload_handle(\LiteBBS\Framework\Request $request, PluginContext $context): \LiteBBS\Framework\Response
{
    $json = static function (array $payload, int $status): \LiteBBS\Framework\Response {
        return (new \LiteBBS\Framework\Response('', $status))->json($payload)
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    };
    if (!current_user()) return $json(['error' => '登录状态已过期，请刷新页面并重新登录后再粘贴图片。'], 401);

    $settings = pan_paste_upload_settings($context->settings()->get());
    if ($settings['api_key'] === '') return $json(['error' => '图片粘贴上传尚未配置：请在后台「插件管理 → Pan 图片粘贴上传」填写 API 密钥。'], 503);
    if (!preg_match('/^pan_[a-f0-9]{64}$/i', $settings['api_key'])) return $json(['error' => 'API 密钥格式无效，请在后台「插件管理 → Pan 图片粘贴上传」重新填写。'], 503);

    $file = $request->files['file'] ?? null;
    if (!is_array($file) || !is_int($file['error'] ?? null)) return $json(['error' => '没有收到图片文件。'], 400);
    $errorCode = $file['error'];
    if ($errorCode !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => '图片超过服务器允许的上传大小限制。',
            UPLOAD_ERR_FORM_SIZE => '图片超过允许的上传大小限制。',
            UPLOAD_ERR_PARTIAL => '图片只上传了一部分，请重试。',
            UPLOAD_ERR_NO_FILE => '没有收到图片文件。',
        ];
        $status = in_array($errorCode, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 413 : 400;
        return $json(['error' => $messages[$errorCode] ?? '图片上传失败（错误码 ' . $errorCode . '）。'], $status);
    }
    $tmp = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
    $size = is_int($file['size'] ?? null) ? $file['size'] : 0;
    if ($tmp === '' || !is_uploaded_file($tmp)) return $json(['error' => '图片上传无效，请重试。'], 400);
    if ($size < 1) return $json(['error' => '图片文件为空。'], 400);
    if ($size > PAN_PASTE_UPLOAD_MAX_BYTES) return $json(['error' => '图片不能超过 20 MiB。'], 413);

    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif'];
    $mime = (string)((new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '');
    if (!isset($extensions[$mime])) {
        $info = @getimagesize($tmp);
        $fallback = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_GIF => 'image/gif', IMAGETYPE_WEBP => 'image/webp'];
        $mime = is_array($info) ? (string)($fallback[(int)($info[2] ?? 0)] ?? '') : '';
    }
    if (!isset($extensions[$mime])) return $json(['error' => '仅支持 JPG、PNG、GIF、WebP、AVIF 图片。'], 415);

    $candidate = $request->post['filename'] ?? '';
    $name = pan_paste_upload_file_name(is_string($candidate) ? $candidate : '', $extensions[$mime]);
    $bytes = @file_get_contents($tmp);
    if (!is_string($bytes) || $bytes === '') return $json(['error' => '读取上传图片失败，请重试。'], 500);

    $result = pan_paste_upload_send($settings['api_url'], $settings['api_key'], $name, $mime, $bytes, $settings['show_on_home'] === 1);
    if (isset($result['error'])) return $json(['error' => $result['error']], (int)($result['status'] ?? 502));
    return $json(['url' => $result['url'], 'name' => $result['name'], 'id' => $result['id']], 200);
}

function pan_paste_upload_file_name(string $candidate, string $extension): string
{
    $candidate = basename(str_replace('\\', '/', trim($candidate)));
    $candidate = (string)preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $candidate);
    $candidate = (string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $candidate);
    if (strlen($candidate) > 80) $candidate = substr($candidate, 0, 80);
    $candidate = trim($candidate, '.-');
    if ($candidate === '') $candidate = 'pan-paste-' . gmdate('Ymd-His');
    return $candidate . '.' . $extension;
}

function pan_paste_upload_send(string $endpoint, string $apiKey, string $fileName, string $mime, string $bytes, bool $showOnHome): array
{
    if (!filter_var((string)ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        return ['error' => '服务器未开启 allow_url_fopen，无法请求图床接口。', 'status' => 503];
    }
    $boundary = '----PanPasteUpload' . bin2hex(random_bytes(12));
    $body = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"format\"\r\n\r\njson\r\n"
        . '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"show\"\r\n\r\n" . ($showOnHome ? '1' : '0') . "\r\n"
        . '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"file\"; filename=\"" . $fileName . "\"\r\nContent-Type: " . $mime . "\r\n\r\n"
        . $bytes . "\r\n"
        . '--' . $boundary . "--\r\n";

    $headers = [
        'Authorization: Bearer ' . $apiKey,
        'X-API-Key: ' . $apiKey,
        'Accept: application/json',
        'Content-Type: multipart/form-data; boundary=' . $boundary,
        'Connection: close',
    ];
    $referer = rtrim(trim((string)(load_config()['url'] ?? '')), '/');
    if ($referer !== '') $headers[] = 'Referer: ' . $referer . '/';

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'timeout' => 30,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'user_agent' => 'LiteBBS-PanPasteUpload/1.0',
            'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $body,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);
    $http_response_header = null;
    $response = @file_get_contents($endpoint, false, $context);
    $responseHeaders = is_array($http_response_header) ? $http_response_header : [];
    if ($response === false || !$responseHeaders) return ['error' => '无法连接图床接口，请检查 API 地址或稍后重试。', 'status' => 502];

    $httpStatus = 0;
    foreach ($responseHeaders as $line) {
        if (preg_match('~^HTTP/\S+\s+([0-9]{3})~i', (string)$line, $match)) { $httpStatus = (int)$match[1]; break; }
    }
    $data = json_decode((string)$response, true);
    if ($httpStatus >= 400) {
        $message = is_array($data) && isset($data['msg']) && is_string($data['msg']) && $data['msg'] !== '' ? $data['msg'] : '图床接口返回错误（HTTP ' . $httpStatus . '）。';
        return ['error' => $message, 'status' => 502];
    }
    if (!is_array($data)) return ['error' => '图床接口返回了无法解析的内容。', 'status' => 502];
    if (!isset($data['code']) || (int)$data['code'] !== 0) {
        $message = isset($data['msg']) && is_string($data['msg']) && $data['msg'] !== '' ? $data['msg'] : '图床返回失败，请检查 API 密钥与上传权限。';
        return ['error' => $message, 'status' => 422];
    }

    $url = '';
    foreach (['viewurl', 'downurl'] as $key) {
        if (!empty($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') { $url = trim($data[$key]); break; }
    }
    $parts = parse_url($url);
    if ($url === '' || !is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
        return ['error' => '图床响应缺少可用的图片地址。', 'status' => 502];
    }
    return ['url' => $url, 'id' => $data['id'] ?? null, 'name' => isset($data['name']) && is_string($data['name']) ? $data['name'] : $fileName];
}

function pan_paste_upload_admin_page(\LiteBBS\Framework\Request $request, PluginContext $context): array
{
    $current = pan_paste_upload_settings($context->settings()->get());
    $displayUrl = static fn(string $apiUrl): string => (string)preg_replace('~/api\.php$~i', '/', $apiUrl);
    $values = ['api_url' => $displayUrl($current['api_url']), 'api_key' => $current['api_key'], 'show_on_home' => $current['show_on_home']];
    $notice = '';
    $error = '';
    $activeKey = $current['api_key'];

    if ($request->method === 'POST') {
        $rawUrl = $request->post['api_url'] ?? '';
        $rawKey = $request->post['api_key'] ?? '';
        $normalized = pan_paste_upload_normalize_api_url(is_string($rawUrl) ? $rawUrl : '');
        $key = trim(is_string($rawKey) ? $rawKey : '');
        $showOnHome = !empty($request->post['show_on_home']) ? 1 : 0;
        if ($normalized === null) {
            $error = 'API 地址格式不正确，请填写 http:// 或 https:// 开头的完整地址，例如 https://imge.de.cool/。';
        } elseif ($key !== '' && !preg_match('/^pan_[a-f0-9]{64}$/i', $key)) {
            $error = 'API 密钥格式不正确，应为 pan_ 开头、后面跟 64 位十六进制字符。';
        }
        if ($error !== '') {
            $values = ['api_url' => is_string($rawUrl) ? $rawUrl : '', 'api_key' => $key, 'show_on_home' => $showOnHome];
        }
        if ($error === '') {
            $saved = [
                'api_url' => $normalized === '' ? rtrim(PAN_PASTE_UPLOAD_DEFAULT_API_URL, '/') . '/api.php' : $normalized,
                'api_key' => $key,
                'show_on_home' => $showOnHome,
            ];
            $context->settings()->save($saved);
            $activeKey = $saved['api_key'];
            $values = ['api_url' => $displayUrl($saved['api_url']), 'api_key' => $saved['api_key'], 'show_on_home' => $saved['show_on_home']];
            $notice = '设置已保存。' . ($saved['api_key'] === '' ? '填写 API 密钥后即可在 Markdown 编辑器中粘贴上传图片。' : '现在可以在发帖、回复或编辑帖子的 Markdown 编辑器中粘贴图片了。');
        }
    }

    $configured = $activeKey !== '' && preg_match('/^pan_[a-f0-9]{64}$/i', $activeKey) === 1;
    $body = '';
    if ($notice !== '') $body .= '<p class="pan-paste-notice is-ok" role="status">' . e($notice) . '</p>';
    if ($error !== '') $body .= '<p class="pan-paste-notice is-error" role="alert">' . e($error) . '</p>';
    $body .= '<form class="form pan-paste-form" method="post">'
        . '<input type="hidden" name="csrf" value="' . e(csrf()) . '">'
        . '<input type="hidden" name="action" value="save">'
        . '<label>API 地址<input type="url" name="api_url" maxlength="2048" value="' . e($values['api_url']) . '" placeholder="https://imge.de.cool/" autocomplete="off" spellcheck="false" required><small>填写网盘站点地址即可，保存后会自动请求 <code>/api.php</code>；也可以直接填写完整的 <code>https://imge.de.cool/api.php</code>。</small></label>'
        . '<label>API 密钥<input type="password" name="api_key" maxlength="128" value="' . e($values['api_key']) . '" placeholder="pan_xxxxxxxx…" autocomplete="off" spellcheck="false"><small>在网盘个人中心「上传 API 密钥」里创建，格式为 <code>pan_</code> 开头的 64 位十六进制字符串；留空保存会清除密钥并停用上传。</small></label>'
        . '<label class="pan-paste-check"><input type="checkbox" name="show_on_home" value="1"' . ($values['show_on_home'] ? ' checked' : '') . '> 上传的图片同时在网盘首页文件列表显示</label>'
        . '<button class="primary" type="submit">保存设置</button>'
        . '</form>';
    $body .= '<section class="pan-paste-guide">'
        . '<header><div><p class="pan-paste-eyebrow">PAN PASTE UPLOAD</p><h2>Markdown 粘贴上传图片</h2><p>在发帖、回复或编辑帖子的 Markdown 编辑器里粘贴截图、复制的图片，或点击工具栏「图」按钮在弹窗中上传本地图片或填写外部图片地址，自动插入 Markdown 图片语法。</p></div><span class="pan-paste-state' . ($configured ? ' is-ready' : '') . '">' . ($configured ? '已配置' : '待填写密钥') . '</span></header>'
        . '<ol class="pan-paste-steps">'
        . '<li><strong>开启上传 API</strong><span>在网盘后台开启「上传 API」，并在网盘个人中心「上传 API 密钥」里创建密钥，复制 <code>pan_</code> 开头的密钥填到上面的「API 密钥」。</span></li>'
        . '<li><strong>填写 API 地址</strong><span>填网盘站点地址（默认 <code>https://imge.de.cool/</code>），插件会请求其 <code>/api.php</code>；也可以直接填写完整接口地址。</span></li>'
        . '<li><strong>配置来源白名单</strong><span>如果网盘「上传 API 设置」填写了来源域名白名单，请把本站域名也加进去；插件会以「站点设置」中的站点地址作为 Referer。</span></li>'
        . '<li><strong>粘贴或点击上传</strong><span>在 Markdown 编辑器中按 Ctrl+V / Cmd+V 粘贴截图或复制的图片，或点击工具栏的「图」按钮打开插入图片弹窗：可多选本地图片上传，也可直接填写外部图片地址，插入后在光标处生成 <code>![](图片地址)</code>。</span></li>'
        . '<li><strong>多图与容错</strong><span>一次粘贴多张图片会按顺序逐张上传并依次插入；某张上传失败时不会改动正文，并在右下角显示失败原因。</span></li>'
        . '<li><strong>启用条件</strong><span>需要启用「Markdown 渲染」插件；粘贴上传只在 Markdown 编辑器中生效，普通文本框保持原有粘贴行为。</span></li>'
        . '</ol></section>';
    return ['title' => 'Pan 图片粘贴上传', 'body' => $body];
}
