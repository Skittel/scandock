<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\FtpAccountModel;
use App\Models\ScanModel;
use App\Libraries\SharePointUploader;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Admin action on the SharePoint upload of a single scan.
 */
class ScanUploads extends BaseController
{
    /**
     * Queues a pending or failed upload for an immediate new attempt.
     */
    public function retry(string $id): ResponseInterface
    {
        $tenant = $this->tenant();
        $scan   = model(ScanModel::class)->where('tenant_id', $tenant['id'])->where('public_id', $id)->first();
        if ($scan === null || ! service('scanAccess')->canAccessScan($tenant, $this->currentUser(), $scan)) {
            throw PageNotFoundException::forPageNotFound();
        }
        if (in_array($scan['sp_status'], ['pending', 'failed'], true)) {
            (new SharePointUploader())->retryNow($scan);
            $account = model(FtpAccountModel::class)->find($scan['ftp_account_id']);
            service('audit')->record((int) $tenant['id'], 'scan.sharepoint_retry', ['file' => $scan['original_name'], 'account' => $account['label'] ?? '–']);
        }

        return redirect()->back()->with('notice', 'Der Upload zu SharePoint wird in den nächsten Sekunden erneut versucht.');
    }
}
