<?php

namespace App\Libraries;

use App\Models\FtpAccountModel;
use App\Models\ScanModel;
use App\Models\TenantModel;

/**
 * Uploads queued scans (sp_status "pending" or "failed") to the SharePoint
 * folder of their scan inbox. Runs from the timer scandock-sharepoint.
 *
 * Failed uploads are retried with growing pauses for as long as the scan
 * exists; from the third failed attempt the scan is marked "failed", which
 * shows a banner for admins and is recorded once in the journal. Uploads of
 * inboxes or tenants with the feature switched off are paused, not dropped.
 */
class SharePointUploader
{
    /** Pause after the n-th failed attempt, in minutes (last value repeats). */
    private const RETRY_MINUTES = [1, 5, 15, 60, 180];

    private const FAILED_AFTER = 3;

    private const BATCH = 50;

    public function uploadDue(): int
    {
        $lock = fopen(WRITEPATH . 'sharepoint.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return 0; // another run is still uploading
        }

        try {
            return $this->uploadDueLocked();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Queues a scan for an immediate new attempt (button for admins).
     */
    public function retryNow(array $scan): void
    {
        model(ScanModel::class)->update($scan['id'], ['sp_next_attempt_at' => date('Y-m-d H:i:s')]);
    }

    private function uploadDueLocked(): int
    {
        $count = 0;
        $scans = model(ScanModel::class)
            ->select('scans.*')
            ->join('ftp_accounts a', 'a.id = scans.ftp_account_id')
            ->join('tenants t', 't.id = scans.tenant_id')
            ->whereIn('scans.sp_status', ['pending', 'failed'])
            ->where('scans.sp_next_attempt_at <=', date('Y-m-d H:i:s'))
            ->where('a.sp_enabled', 1)->where('a.sp_item_id IS NOT NULL')
            ->where('t.sp_enabled', 1)->where('t.status', 'active')
            ->orderBy('scans.sp_next_attempt_at')
            ->findAll(self::BATCH);

        foreach ($scans as $scan) {
            $account = model(FtpAccountModel::class)->find($scan['ftp_account_id']);
            $tenant  = model(TenantModel::class)->find($scan['tenant_id']);
            if ($account === null || $tenant === null) {
                continue;
            }
            if ($this->uploadOne($tenant, $account, $scan)) {
                $count++;
            }
        }

        return $count;
    }

    private function uploadOne(array $tenant, array $account, array $scan): bool
    {
        $store = service('scanStore');
        $file  = $store->originalFile($scan);
        $plain = null;

        try {
            $plain  = $store->plaintext($scan, $file['path']);
            $result = service('sharePoint')->upload($tenant, $account['sp_drive_id'], $account['sp_item_id'], $plain['path'], $scan['original_name']);
        } catch (\Throwable $e) {
            log_message('error', 'SharePoint upload of scan {id} failed: {msg}', ['id' => $scan['id'], 'msg' => $e->getMessage()]);
            $result = ['ok' => false, 'message' => 'Interner Fehler beim Hochladen.'];
        } finally {
            if (! empty($plain['cleanup'])) {
                FileCrypto::removeDirectory($plain['cleanup']);
            }
        }

        if ($result['ok']) {
            model(ScanModel::class)->update($scan['id'], [
                'sp_status'          => 'done',
                'sp_uploaded_at'     => date('Y-m-d H:i:s'),
                'sp_next_attempt_at' => null,
                'sp_name'            => mb_substr($result['name'], 0, 255),
                'sp_web_url'         => mb_substr($result['web_url'], 0, 2048),
                'sp_error'           => null,
            ]);
            if ($scan['sp_status'] === 'failed') {
                service('audit')->record((int) $scan['tenant_id'], 'scan.sharepoint_recovered', [
                    'file' => $scan['original_name'], 'account' => $account['label'],
                ], 'System');
            }

            return true;
        }

        $attempts = (int) $scan['sp_attempts'] + 1;
        $minutes  = self::RETRY_MINUTES[min($attempts, count(self::RETRY_MINUTES)) - 1];
        $seconds  = max($minutes * 60, (int) ($result['retry_after'] ?? 0));
        $status   = $attempts >= self::FAILED_AFTER ? 'failed' : 'pending';
        model(ScanModel::class)->update($scan['id'], [
            'sp_status'          => $status,
            'sp_attempts'        => $attempts,
            'sp_next_attempt_at' => date('Y-m-d H:i:s', time() + $seconds),
            'sp_error'           => mb_substr($result['message'] ?? 'Unbekannter Fehler.', 0, 500),
        ]);
        log_message('warning', 'SharePoint upload of scan {id} failed (attempt {n}): {msg}', ['id' => $scan['id'], 'n' => $attempts, 'msg' => $result['message'] ?? '']);
        if ($status === 'failed' && $scan['sp_status'] !== 'failed') {
            service('audit')->record((int) $scan['tenant_id'], 'scan.sharepoint_failed', [
                'file' => $scan['original_name'], 'account' => $account['label'], 'reason' => $result['message'] ?? '',
            ], 'System');
        }

        return false;
    }
}
