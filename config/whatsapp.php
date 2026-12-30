<?php

/**
 * WhatsApp bill delivery.
 *
 * Automatic send to the customer's number needs one of:
 * - Meta WhatsApp Cloud API (cloud_token + cloud_phone_number_id)
 * - Ultramsg (ultramsg_instance + ultramsg_token) — easiest for a local shop
 *
 * If those are empty, the shop still opens WhatsApp on the customer's phone
 * with the bill ready after they place an order.
 */
return [
    'enabled' => true,
    'country_code' => '91',
    'store_name' => "Viji's Shop",
    'store_phone' => '',
    'cloud_token' => '',
    'cloud_phone_number_id' => '',
    'ultramsg_instance' => '',
    'ultramsg_token' => '',
];
