<?php

namespace App\Libraries;

use App\Models\AuditLogModel;
use App\Models\UserModel;
use CodeIgniter\HTTP\IncomingRequest;

/**
 * Writes and describes entries of the admin journal.
 *
 * Logged: configuration changes, scan inbox (FTP account) changes, received/rejected/
 * deleted scans and operator actions. Not logged: sign-in, viewing and
 * downloading, personal preferences.
 */
class AuditLog
{
    /**
     * Action code => [category, German description with {placeholders}].
     */
    public const ACTIONS = [
        'settings.admin_group'   => ['settings', 'Admin-Gruppe geändert: {old} → {new}'],
        'settings.retention'     => ['settings', 'Aufbewahrung geändert: {old} → {new} Tage'],
        'settings.name'          => ['settings', 'Firmenname geändert: „{old}“ → „{new}“'],
        'settings.logo'          => ['settings', 'Logo hochgeladen'],
        'settings.logo_deleted'  => ['settings', 'Logo entfernt'],
        'settings.secret'        => ['settings', 'Clientschlüssel der Entra-App erneuert (läuft ab am {expires})'],
        'settings.sharepoint'    => ['settings', 'SharePoint-Upload (inkl. Teams) eingeschaltet, Berechtigung geprüft'],
        'settings.sharepoint_off'=> ['settings', 'SharePoint-Upload (inkl. Teams) ausgeschaltet, Uploads pausieren'],
        'ftp.created'            => ['ftp', 'Scan-Eingang „{account}“ angelegt ({visibility})'],
        'ftp.deleted'            => ['ftp', 'Scan-Eingang „{account}“ gelöscht, dabei {scans} Scan(s) gelöscht'],
        'ftp.password'           => ['ftp', 'Neues FTP-Passwort für Scan-Eingang „{account}“ erzeugt'],
        'ftp.activated'          => ['ftp', 'Scan-Eingang „{account}“ aktiviert'],
        'ftp.deactivated'        => ['ftp', 'Scan-Eingang „{account}“ gesperrt'],
        'ftp.visibility'         => ['ftp', 'Scan-Eingang „{account}“: Sichtbarkeit {old} → {new}'],
        'ftp.member_added'       => ['ftp', 'Scan-Eingang „{account}“: {type} „{member}“ hinzugefügt'],
        'ftp.member_removed'     => ['ftp', 'Scan-Eingang „{account}“: {type} „{member}“ entfernt'],
        'ftp.sharepoint'         => ['ftp', 'Scan-Eingang „{account}“: SharePoint-Upload nach „{target}“ eingeschaltet'],
        'ftp.sharepoint_off'     => ['ftp', 'Scan-Eingang „{account}“: SharePoint-Upload ausgeschaltet'],
        'ftp.sharepoint_delete'  => ['ftp', 'Scan-Eingang „{account}“: Löschen nach Upload zu SharePoint {old} → {new}'],
        'scan.received'          => ['scans', 'Scan „{file}“ eingegangen ({account}, {size})'],
        'scan.rejected'          => ['scans', 'Datei „{file}“ abgelehnt und gelöscht ({account}): {reason}'],
        'scan.deleted'           => ['scans', 'Scan „{file}“ gelöscht ({account})'],
        'scan.expired'           => ['scans', 'Scan „{file}“ nach Ablauf der Aufbewahrung gelöscht ({account})'],
        'scan.renamed'           => ['scans', 'Scan „{old}“ umbenannt in „{new}“ ({account}, neue Namensregeln)'],
        'scan.sharepoint_failed' => ['scans', 'Scan „{file}“ konnte nicht zu SharePoint hochgeladen werden ({account}): {reason} – wird automatisch wiederholt'],
        'scan.sharepoint_recovered' => ['scans', 'Scan „{file}“ nach Fehlversuchen zu SharePoint hochgeladen ({account})'],
        'scan.sharepoint_retry'  => ['scans', 'Erneuten Upload von „{file}“ zu SharePoint angestoßen ({account})'],
        'scan.expired_sharepoint'=> ['scans', 'Scan „{file}“ {days} Tage nach dem Upload zu SharePoint gelöscht ({account})'],
        'tenant.setup_completed' => ['system', 'Einrichtung abgeschlossen, Anmeldung über Entra aktiv'],
        'tenant.renamed'         => ['system', 'Firmenname geändert: „{old}“ → „{new}“'],
        'tenant.status'          => ['system', 'Zugang {status}'],
        'tenant.link'            => ['system', 'Neuer Start-Link erzeugt'],
        'system.receive_blocked' => ['system', 'Empfang von Scans gesperrt: nur noch {free} GB Speicherplatz frei, FTP-Server angehalten'],
        'system.receive_released'=> ['system', 'Empfang von Scans wieder freigegeben ({free} GB Speicherplatz frei)'],
    ];

    public const CATEGORIES = [
        'settings' => 'Einstellungen',
        'ftp'      => 'Scan-Eingänge',
        'scans'    => 'Scans',
        'system'   => 'System',
    ];

    /**
     * Records an action. Without an explicit actor the signed-in user of the
     * current web request is used, otherwise "System".
     */
    public function record(int $tenantId, string $action, array $details = [], ?string $actor = null): void
    {
        if (! isset(self::ACTIONS[$action])) {
            throw new \InvalidArgumentException('Unknown audit action ' . $action);
        }

        $userId  = null;
        $ip      = null;
        $request = service('request');
        if ($actor === null && $request instanceof IncomingRequest) {
            $user = session('user_id') ? model(UserModel::class)->find(session('user_id')) : null;
            if ($user !== null) {
                $userId = (int) $user['id'];
                $actor  = $user['name'] . ' (' . $user['upn'] . ')';
            }
            $ip = $request->getIPAddress();
        }

        model(AuditLogModel::class)->insert([
            'tenant_id' => $tenantId,
            'user_id'   => $userId,
            'actor'     => mb_substr($actor ?? 'System', 0, 190),
            'category'  => self::ACTIONS[$action][0],
            'action'    => $action,
            'details'   => json_encode($details, JSON_UNESCAPED_UNICODE),
            'ip'        => $ip,
        ]);
    }

    /**
     * German one-line description of an entry.
     */
    public static function describe(array $entry): string
    {
        $template = self::ACTIONS[$entry['action']][1] ?? $entry['action'];
        $details  = json_decode($entry['details'] ?? '{}', true) ?: [];

        return preg_replace_callback('/\{(\w+)\}/', static function ($m) use ($details) {
            $value = $details[$m[1]] ?? '–';

            return is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
        }, $template);
    }
}
