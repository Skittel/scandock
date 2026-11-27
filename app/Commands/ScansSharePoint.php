<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Uploads due scans to SharePoint. Runs every 30 seconds via
 * scandock-sharepoint.timer.
 */
class ScansSharePoint extends BaseCommand
{
    protected $group       = 'ScanDock';
    protected $name        = 'scans:sharepoint';
    protected $description = 'Uploads queued scans to the SharePoint folders of their scan inboxes.';

    public function run(array $params)
    {
        $count = (new \App\Libraries\SharePointUploader())->uploadDue();
        if ($count > 0) {
            CLI::write($count . ' scan(s) uploaded to SharePoint.');
        }

        return EXIT_SUCCESS;
    }
}
