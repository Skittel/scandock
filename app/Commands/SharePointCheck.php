<?php

namespace App\Commands;

use App\Models\TenantModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Checks the SharePoint upload of a tenant: application permissions of the
 * Entra app and, if an address is given, whether the folder can be resolved
 * and written to.
 */
class SharePointCheck extends BaseCommand
{
    protected $group       = 'ScanDock';
    protected $name        = 'sharepoint:check';
    protected $description = 'Checks SharePoint permissions of a tenant and optionally a target folder.';
    protected $usage       = 'sharepoint:check <slug> [folder address] [--write]';
    protected $options     = ['--write' => 'Also test writing (creates and deletes a small file).'];

    public function run(array $params)
    {
        $tenant = model(TenantModel::class)->findBySlug((string) ($params[0] ?? ''));
        if ($tenant === null) {
            CLI::error('Unknown tenant.');

            return EXIT_ERROR;
        }
        $client = service('sharePoint');

        $check = $client->checkPermission($tenant);
        CLI::write('Application permissions: ' . ($check['roles'] === [] ? '(none)' : implode(', ', $check['roles'])));
        if (! $check['ok']) {
            CLI::error($check['message']);

            return EXIT_ERROR;
        }
        CLI::write('Permission check: OK', 'green');

        $url = (string) ($params[1] ?? '');
        if ($url === '') {
            return EXIT_SUCCESS;
        }
        $folder = $client->resolveFolder($tenant, $url);
        if (! $folder['ok']) {
            CLI::error($folder['reason'] . ': ' . $folder['message']);
            if ($folder['reason'] === 'not_granted') {
                $grant = $client::grantCommands($tenant, $folder['host'], $folder['site_path']);
                CLI::write('GET  ' . $grant['get']);
                CLI::write('POST ' . $grant['post']);
                CLI::write($grant['body']);
            }

            return EXIT_ERROR;
        }
        CLI::write('Folder: ' . $folder['label'], 'green');
        CLI::write('site ' . $folder['site_id'] . "\ndrive " . $folder['drive_id'] . "\nitem " . $folder['item_id']);

        if (CLI::getOption('write')) {
            $error = $client->testWrite($tenant, $folder['drive_id'], $folder['item_id']);
            $error === null ? CLI::write('Write test: OK', 'green') : CLI::error('Write test: ' . $error);

            return $error === null ? EXIT_SUCCESS : EXIT_ERROR;
        }

        return EXIT_SUCCESS;
    }
}
