<?php
/**
 * FirmVera for Clientexec: the "FirmVera Sync" automation service. Looks for changes and
 * sends them to FirmVera in batches on Clientexec's cron.
 *
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 * @link https://knkws.com K & K Web Services
 */
require_once 'modules/admin/models/ServicePlugin.php';

class PluginFirmverasync extends ServicePlugin
{
    public $hasPendingItems = false;

    public function getVariables()
    {
        return [
            lang('Plugin Name') => ['type' => 'hidden', 'description' => '', 'value' => 'FirmVera Sync'],
            lang('Enabled') => ['type' => 'yesno', 'description' => lang('Sends changes to FirmVera in batches. Leave it set to run every 2 minutes.'), 'value' => '1'],
            lang('Run schedule - Minute') => ['type' => 'text', 'description' => lang('Enter number, range, list or steps'), 'value' => '*/2', 'helpid' => '8'],
            lang('Run schedule - Hour') => ['type' => 'text', 'description' => lang('Enter number, range, list or steps'), 'value' => '*'],
            lang('Run schedule - Day') => ['type' => 'text', 'description' => lang('Enter number, range, list or steps'), 'value' => '*'],
            lang('Run schedule - Month') => ['type' => 'text', 'description' => lang('Enter number, range, list or steps'), 'value' => '*'],
            lang('Run schedule - Day of the week') => ['type' => 'text', 'description' => lang('Enter number in range 0-6 (0 is Sunday) or a 3 letter shortcut (e.g. sun)'), 'value' => '*'],
        ];
    }

    public function execute()
    {
        $bridge = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'snapin' . DIRECTORY_SEPARATOR . 'firmvera'
            . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'bridge.php';
        if (!is_file($bridge)) {
            return ['FirmVera is not installed (plugins/snapin/firmvera is missing).'];
        }
        require_once $bridge;
        return FirmveraCe::serviceRun();
    }

    public function pendingItems()
    {
        return [];
    }

    public function output()
    {
        return '';
    }

    public function dashboard()
    {
        return '';
    }
}
