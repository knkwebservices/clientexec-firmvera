<?php
/**
 * FirmVera for Clientexec: keeps FirmVera up to date with Clientexec clients, invoices,
 * payments, refunds, packages and renewals through the FirmVera Workspace Billing API.
 *
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 * @link https://knkws.com K & K Web Services
 */
require_once 'modules/admin/models/SnapinPlugin.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'bridge.php';

class PluginFirmvera extends SnapinPlugin
{
    public $title = 'FirmVera';

    public function getVariables()
    {
        return [
            lang('Plugin Name') => ['type' => 'hidden', 'description' => '', 'value' => 'FirmVera'],
        ];
    }

    public function init()
    {
        $this->setDescription('Keeps FirmVera up to date with your clients, invoices, payments, refunds, packages and renewals.');
        $this->setPermissionLocation('billing');
        // Admin: Billing > FirmVera (kept first: the page address uses top menu entry 0)
        $this->addMappingForTopMenu('admin', 'billing', 'staff', 'FirmVera', 'Sync billing to FirmVera CRM');
    }

    /** Admin page (Billing > FirmVera) */
    public function staff()
    {
        $this->overrideTemplate = true;
        return FirmveraCe::adminPage($this->user ?? null);
    }

    /** Clientexec's plugin action route: not used, forms post to api.php */
    public function callAction(...$args)
    {
        FirmveraCe::redirect(FirmveraCe::pageUrl());
    }
}
