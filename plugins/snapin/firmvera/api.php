<?php
/**
 * FirmVera for Clientexec: receives the admin page's form posts. Each post carries a signed,
 * expiring staff token, checked in FirmveraCe::api() before anything is changed.
 *
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 * @link https://knkws.com K & K Web Services
 */
require __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'bridge.php';
FirmveraCe::api();
