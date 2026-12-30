<?php

function s3_config(): array
{
    static $cfg;
    if ($cfg === null) {
        $cfg = require dirname(__DIR__) . '/config/s3.php';
    }
    return $cfg;
}

function s3_enabled(): bool
{
    $cfg = s3_config();
    return !empty($cfg['enabled']) && $cfg['key'] !== '' && $cfg['secret'] !== '';
}

function s3_public_url(string $objectKey): string
{
    $cfg = s3_config();
    return 'https://' . $cfg['bucket'] . '.s3.' . $cfg['region'] . '.amazonaws.com/' . ltrim($objectKey, '/');
}

function s3_host(): string
{
    $cfg = s3_config();
    return $cfg['bucket'] . '.s3.' . $cfg['region'] . '.amazonaws.com';
}

function s3_canonical_uri(string $objectKey): string
{
    $parts = explode('/', ltrim($objectKey, '/'));
    $encoded = array_map(static fn ($p) => rawurlencode($p), $parts);
    return '/' . implode('/', $encoded);
}

function s3_sign_headers(string $method, string $objectKey, string $payloadHash, array $extra = []): array
{
    $cfg = s3_config();
    $host = s3_host();
    $now = gmdate('Ymd\THis\Z');
    $date = gmdate('Ymd');
    $uri = s3_canonical_uri($objectKey);

    $headers = array_merge([
        'host' => $host,
        'x-amz-content-sha256' => $payloadHash,
        'x-amz-date' => $now,
    ], $extra);
    ksort($headers);

    $canonicalHeaders = '';
    $signedNames = [];
    foreach ($headers as $name => $value) {
        $canonicalHeaders .= strtolower($name) . ':' . trim((string) $value) . "\n";
        $signedNames[] = strtolower($name);
    }
    $signedHeaderList = implode(';', $signedNames);

    $canonicalRequest = $method . "\n" . $uri . "\n\n" . $canonicalHeaders . "\n" . $signedHeaderList . "\n" . $payloadHash;
    $scope = $date . '/' . $cfg['region'] . '/s3/aws4_request';
    $stringToSign = "AWS4-HMAC-SHA256\n" . $now . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);

    $kDate = hash_hmac('sha256', $date, 'AWS4' . $cfg['secret'], true);
    $kRegion = hash_hmac('sha256', $cfg['region'], $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);

    $headers['Authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $cfg['key'] . '/' . $scope
        . ', SignedHeaders=' . $signedHeaderList
        . ', Signature=' . $signature;

    return $headers;
}

function s3_request(string $method, string $objectKey, string $body = '', string $contentType = '', bool $fatal = true): bool
{
    if (!s3_enabled()) {
        if ($fatal) {
            json_error('S3 is not configured. Set AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY on the host (Hostinger env or .env)', 500);
        }
        return false;
    }

    $payloadHash = hash('sha256', $body);
    $extra = [];
    if ($contentType !== '') {
        $extra['content-type'] = $contentType;
    }
    $signed = s3_sign_headers($method, $objectKey, $payloadHash, $extra);

    $curlHeaders = [];
    foreach ($signed as $name => $value) {
        $curlHeaders[] = $name . ': ' . $value;
    }
    if ($body !== '') {
        $curlHeaders[] = 'Content-Length: ' . strlen($body);
    }

    $url = 'https://' . s3_host() . s3_canonical_uri($objectKey);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $curlHeaders,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 60,
    ]);
    if ($method === 'PUT') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        if ($fatal) {
            json_error('Could not reach S3: ' . $err, 500);
        }
        return false;
    }
    if ($code >= 300) {
        if (!$fatal) {
            return false;
        }
        $parts = explode("\r\n\r\n", (string) $raw, 2);
        $xml = $parts[1] ?? $raw;
        $msg = 'S3 upload failed';
        if (preg_match('/<Message>([^<]+)<\/Message>/', $xml, $m)) {
            $msg = 'S3: ' . html_entity_decode($m[1]);
        }
        json_error($msg, 500);
    }
    return true;
}

function s3_put_file(string $tmpPath, string $objectKey, string $contentType): string
{
    $body = file_get_contents($tmpPath);
    if ($body === false) {
        json_error('Could not read uploaded image', 500);
    }
    s3_request('PUT', $objectKey, $body, $contentType, true);
    return s3_public_url($objectKey);
}

function s3_delete_object(string $objectKey): void
{
    s3_request('DELETE', $objectKey, '', '', false);
}

function s3_key_from_url(string $url): ?string
{
    $cfg = s3_config();
    $host = $cfg['bucket'] . '.s3.' . $cfg['region'] . '.amazonaws.com';
    $path = parse_url($url, PHP_URL_PATH);
    $urlHost = parse_url($url, PHP_URL_HOST);
    if ($urlHost === $host && is_string($path) && $path !== '') {
        return ltrim(rawurldecode($path), '/');
    }
    return null;
}
