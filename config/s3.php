<?php

require_once dirname(__DIR__) . '/lib/env.php';

/**
 * Images use S3. Keys come from Hostinger env / .env — not this file.
 *
 * AWS_ACCESS_KEY_ID
 * AWS_SECRET_ACCESS_KEY
 * AWS_S3_BUCKET=online-sale-platfrom
 * AWS_S3_REGION=ap-southeast-2
 */
return [
    'enabled' => env('AWS_S3_ENABLED', '1') !== '0',
    'bucket' => env('AWS_S3_BUCKET', 'online-sale-platfrom'),
    'region' => env('AWS_S3_REGION', 'ap-southeast-2'),
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
];
