<?php

function json_ok($data = [], int $code = 200): void
{
    http_response_code($code);
    echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function json_error(string $message, int $code = 400, $extra = null): void
{
    http_response_code($code);
    $out = ['success' => false, 'message' => $message];
    if ($extra !== null) {
        $out['errors'] = $extra;
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

function request_path(): string
{
    if (!empty($_GET['r'])) {
        return trim((string) $_GET['r'], '/');
    }

    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $uri = rawurldecode($uri);

    if (preg_match('#/api(?:/index\.php)?(?:/(.*))?$#', $uri, $m)) {
        return trim($m[1] ?? '', '/');
    }

    $pathInfo = $_SERVER['PATH_INFO'] ?? '';
    return trim($pathInfo, '/');
}

function request_json(): array
{
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function input(string $key, $default = null)
{
    static $json = null;
    if ($json === null) {
        $json = request_json();
    }
    if (array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }
    if (array_key_exists($key, $json)) {
        return $json[$key];
    }
    if (array_key_exists($key, $_GET)) {
        return $_GET[$key];
    }
    return $default;
}

function all_input(): array
{
    $json = request_json();
    return array_merge($json, $_GET, $_POST);
}

function slugify(string $text): string
{
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9]+/i', '-', $text);
    return trim($text, '-') ?: 'item';
}

function unique_slug(PDO $db, string $table, string $base, ?int $ignoreId = null): string
{
    $slug = slugify($base);
    $i = 1;
    $try = $slug;
    while (true) {
        $sql = "SELECT id FROM {$table} WHERE slug = ?";
        $params = [$try];
        if ($ignoreId) {
            $sql .= ' AND id <> ?';
            $params[] = $ignoreId;
        }
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        if (!$stmt->fetch()) {
            return $try;
        }
        $try = $slug . '-' . (++$i);
    }
}

function money($n): float
{
    return (float) number_format((float) $n, 2, '.', '');
}

function parse_colors($raw): array
{
    if (is_array($raw)) {
        return array_values($raw);
    }
    $raw = trim((string) $raw);
    if ($raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    $out = [];
    foreach (array_filter(array_map('trim', explode(',', $raw))) as $name) {
        $out[] = ['name' => $name, 'hex' => '#4A1622'];
    }
    return $out;
}

function parse_sizes($raw): array
{
    if (is_array($raw)) {
        return array_values(array_filter(array_map('trim', $raw)));
    }
    $raw = trim((string) $raw);
    if ($raw === '') {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode(',', $raw))));
}
