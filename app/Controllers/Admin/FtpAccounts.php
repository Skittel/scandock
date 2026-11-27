<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\FtpAccountMemberModel;
use App\Models\FtpAccountModel;
use App\Models\ScanModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Admin pages for scan inboxes (internally: FTP accounts): credentials,
 * visibility (public/private), the users/groups that may see the scans of
 * private inboxes and the optional upload to a SharePoint folder.
 */
class FtpAccounts extends BaseController
{
    private const GUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    public function index(): string
    {
        $tenant   = $this->tenant();
        $accounts = model(FtpAccountModel::class)->forTenant((int) $tenant['id']);
        $counts   = [];
        foreach ($accounts as $account) {
            $counts[$account['id']] = model(ScanModel::class)->where('ftp_account_id', $account['id'])->countAllResults();
        }

        return $this->render('admin/ftp_index', ['accounts' => $accounts, 'counts' => $counts]);
    }

    public function create(): ResponseInterface
    {
        $label = trim((string) $this->request->getPost('label'));
        if ($label === '' || mb_strlen($label) > 190) {
            return redirect()->back()->with('error', 'Bitte eine Bezeichnung (max. 190 Zeichen) angeben, z. B. den Standort des Kopierers.');
        }
        $visibility = $this->request->getPost('visibility') === 'public' ? 'public' : 'private';
        $account    = service('ftpAccountManager')->create($this->tenant(), $label, $visibility);
        service('audit')->record((int) $account['tenant_id'], 'ftp.created', ['account' => $label, 'visibility' => self::visibilityLabel($visibility)]);

        return redirect()->to('admin/ftp/' . $account['public_id'])
            ->with('notice', 'Der Scan-Eingang wurde angelegt.')
            ->with('reveal_password', $account['public_id']);
    }

    public function show(string $id): string
    {
        $account = $this->findAccount($id);
        $config  = config('ScanDock');

        return $this->render('admin/ftp_show', [
            'account'  => $account,
            // The password is shown in plain text only right after it was created.
            'password' => session()->getFlashdata('reveal_password') === $id ? FtpAccountModel::plainPassword($account) : null,
            'members'  => model(FtpAccountMemberModel::class)->forAccount((int) $account['id']),
            // Last successful and last failed SharePoint upload for the status lines.
            'spLastDone'   => model(ScanModel::class)->where('ftp_account_id', $account['id'])->where('sp_status', 'done')->orderBy('sp_uploaded_at', 'DESC')->first(),
            'spLastFailed' => model(ScanModel::class)->where('ftp_account_id', $account['id'])->whereIn('sp_status', ['pending', 'failed'])->where('sp_attempts >', 0)->orderBy('id', 'DESC')->first(),
            'host'     => $config->ftpHost,
            'port'     => $config->ftpPort,
            'tlsPort'  => $config->ftpImplicitTlsPort,
        ]);
    }

    public function regeneratePassword(string $id): ResponseInterface
    {
        $account = $this->findAccount($id);
        service('ftpAccountManager')->regeneratePassword($account);
        service('audit')->record((int) $account['tenant_id'], 'ftp.password', ['account' => $account['label']]);

        return redirect()->to('admin/ftp/' . $id)
            ->with('notice', 'Neues Passwort erzeugt. Bitte am Kopierer eintragen.')
            ->with('reveal_password', $id);
    }

    /**
     * Returns the plain password on request (eye icon on the account page).
     */
    public function revealPassword(string $id): ResponseInterface
    {
        $account = $this->findAccount($id);

        return $this->response
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON(['password' => FtpAccountModel::plainPassword($account)]);
    }

    public function toggle(string $id): ResponseInterface
    {
        $account = $this->findAccount($id);
        model(FtpAccountModel::class)->update($account['id'], ['active' => $account['active'] ? 0 : 1]);
        service('audit')->record((int) $account['tenant_id'], $account['active'] ? 'ftp.deactivated' : 'ftp.activated', ['account' => $account['label']]);

        return redirect()->to('admin/ftp/' . $id)->with('notice', $account['active'] ? 'Scan-Eingang gesperrt.' : 'Scan-Eingang aktiviert.');
    }

    public function visibility(string $id): ResponseInterface
    {
        $account    = $this->findAccount($id);
        $visibility = $this->request->getPost('visibility') === 'public' ? 'public' : 'private';
        model(FtpAccountModel::class)->update($account['id'], ['visibility' => $visibility]);
        if ($visibility !== $account['visibility']) {
            service('audit')->record((int) $account['tenant_id'], 'ftp.visibility', [
                'account' => $account['label'],
                'old'     => self::visibilityLabel($account['visibility']),
                'new'     => self::visibilityLabel($visibility),
            ]);
        }

        return redirect()->to('admin/ftp/' . $id)->with('notice', $visibility === 'public'
            ? 'Der Scan-Eingang ist jetzt öffentlich: Alle Benutzer sehen die Scans.'
            : 'Der Scan-Eingang ist jetzt privat: Nur die eingetragenen Personen und Gruppen sehen die Scans.');
    }

    public function delete(string $id): ResponseInterface
    {
        $account = $this->findAccount($id);
        $scans   = model(ScanModel::class)->where('ftp_account_id', $account['id'])->countAllResults();
        service('ftpAccountManager')->delete($account);
        service('audit')->record((int) $account['tenant_id'], 'ftp.deleted', ['account' => $account['label'], 'scans' => $scans]);

        return redirect()->to('admin/ftp')->with('notice', 'Der Scan-Eingang und seine Scans wurden gelöscht.');
    }

    public function addMember(string $id): ResponseInterface
    {
        $account = $this->findAccount($id);
        $type  = (string) $this->request->getPost('member_type');
        $ref   = strtolower(trim((string) $this->request->getPost('member_ref')));
        $label = trim((string) $this->request->getPost('label'));
        $oid   = strtolower(trim((string) $this->request->getPost('member_oid')));

        // Free text without a selection from the suggestions: infer the type.
        if ($type === '') {
            $type = preg_match(self::GUID, $ref) === 1 ? 'group' : 'user';
        }

        if ($type === 'user' && filter_var($ref, FILTER_VALIDATE_EMAIL) === false) {
            return redirect()->back()->with('error', 'Bitte eine Person oder Gruppe aus den Vorschlägen wählen oder den Anmeldenamen (z. B. name@firma.de) bzw. die Objekt-ID einer Gruppe eingeben.');
        }
        if ($type === 'group' && preg_match(self::GUID, $ref) !== 1) {
            return redirect()->back()->with('error', 'Bitte die Objekt-ID der Entra-Gruppe angeben.');
        }
        if (! in_array($type, ['user', 'group'], true)) {
            return redirect()->back();
        }

        $members = model(FtpAccountMemberModel::class);
        $exists  = $members->where(['ftp_account_id' => $account['id'], 'member_type' => $type, 'member_ref' => $ref])->countAllResults() > 0;
        if (! $exists) {
            // Persons are matched by their immutable Entra object ID: taken from
            // the directory suggestion, a known user, or bound at first sign-in.
            if ($type === 'user' && preg_match(self::GUID, $oid) !== 1) {
                $known = model(\App\Models\UserModel::class)->where('tenant_id', $account['tenant_id'])->where('upn', $ref)->first();
                $oid   = $known['entra_oid'] ?? '';
            }
            $members->insert([
                'ftp_account_id' => $account['id'],
                'member_type'    => $type,
                'member_ref'     => $ref,
                'member_oid'     => $type === 'user' && preg_match(self::GUID, $oid) === 1 ? $oid : null,
                'label'          => mb_substr($label !== '' ? $label : $ref, 0, 190),
            ]);
            service('audit')->record((int) $account['tenant_id'], 'ftp.member_added', [
                'account' => $account['label'],
                'type'    => $type === 'group' ? 'Gruppe' : 'Person',
                'member'  => $label !== '' && $label !== $ref ? $label . ' (' . $ref . ')' : $ref,
            ]);
        }

        return redirect()->to('admin/ftp/' . $id)->with('notice', 'Berechtigung hinzugefügt.');
    }

    public function removeMember(string $id, string $memberId): ResponseInterface
    {
        $account = $this->findAccount($id);
        $member  = model(FtpAccountMemberModel::class)->where('ftp_account_id', $account['id'])->where('public_id', $memberId)->first();
        if ($member !== null) {
            model(FtpAccountMemberModel::class)->delete($member['id']);
            service('audit')->record((int) $account['tenant_id'], 'ftp.member_removed', [
                'account' => $account['label'],
                'type'    => $member['member_type'] === 'group' ? 'Gruppe' : 'Person',
                'member'  => $member['label'] !== $member['member_ref'] ? $member['label'] . ' (' . $member['member_ref'] . ')' : $member['member_ref'],
            ]);
        }

        return redirect()->to('admin/ftp/' . $id)->with('notice', 'Berechtigung entfernt.');
    }

    /**
     * Saves the SharePoint upload of an inbox. The folder address is resolved
     * to IDs and writing is tested before the upload is switched on.
     */
    public function sharePoint(string $id): ResponseInterface
    {
        $account = $this->findAccount($id);
        $tenant  = $this->tenant();
        $back    = 'admin/ftp/' . $id . '#sharepoint';
        $enable  = $this->request->getPost('sp_enabled') === '1';
        $url     = trim((string) $this->request->getPost('sp_url'));
        $days    = trim((string) $this->request->getPost('sp_delete_days'));

        if ($days !== '' && (! ctype_digit($days) || (int) $days < 1 || (int) $days > (int) $tenant['retention_days'])) {
            return redirect()->to($back)->withInput()->with('sp_error', 'Die Tage bis zum Löschen nach dem Upload müssen zwischen 1 und ' . (int) $tenant['retention_days'] . ' liegen (allgemeine Aufbewahrung) oder leer bleiben.');
        }
        $data = ['sp_delete_days' => $days === '' ? null : (int) $days];

        if (! $enable) {
            // Keep a newly entered address, it is checked when the upload is switched on.
            $data['sp_enabled'] = 0;
            if ($url !== '' && $url !== (string) $account['sp_url']) {
                $data += ['sp_url' => mb_substr($url, 0, 2048), 'sp_site_id' => null, 'sp_drive_id' => null, 'sp_item_id' => null, 'sp_label' => null, 'sp_checked_at' => null, 'sp_check_error' => null];
            }
        } else {
            if (empty($tenant['sp_enabled'])) {
                return redirect()->to($back)->withInput()->with('sp_error', 'Bitte zuerst unter Einstellungen den SharePoint-Upload einschalten.');
            }
            if ($url === '') {
                return redirect()->to($back)->withInput()->with('sp_error', 'Bitte die Adresse der Ziel-Bibliothek eintragen.');
            }
            $client = service('sharePoint');
            $folder = $client->resolveFolder($tenant, $url);
            $error  = $folder['ok'] ? $client->testWrite($tenant, $folder['drive_id'], $folder['item_id']) : $folder['message'];
            if ($error !== null) {
                // Remember the failed check (shown as status), but do not switch on.
                model(FtpAccountModel::class)->update($account['id'], $data + [
                    'sp_url' => mb_substr($url, 0, 2048), 'sp_checked_at' => date('Y-m-d H:i:s'), 'sp_check_error' => mb_substr($error, 0, 500),
                ]);
                $redirect = redirect()->to($back)->withInput()->with('sp_error', 'Der SharePoint-Upload wurde nicht eingeschaltet: ' . $error);
                if (! empty($folder['host']) && ($folder['reason'] ?? 'not_granted') === 'not_granted') {
                    $redirect->with('sp_grant', $client::grantCommands($tenant, $folder['host'], $folder['site_path'], $folder['site_id'] ?? null));
                }

                return $redirect;
            }
            $data += [
                'sp_enabled'     => 1,
                'sp_url'         => mb_substr($url, 0, 2048),
                'sp_site_id'     => $folder['site_id'],
                'sp_drive_id'    => $folder['drive_id'],
                'sp_item_id'     => $folder['item_id'],
                'sp_label'       => mb_substr($folder['label'], 0, 1024),
                'sp_checked_at'  => date('Y-m-d H:i:s'),
                'sp_check_error' => null,
            ];
        }
        model(FtpAccountModel::class)->update($account['id'], $data);

        $audit = service('audit');
        if ($enable && (empty($account['sp_enabled']) || $account['sp_item_id'] !== $data['sp_item_id'])) {
            $audit->record((int) $account['tenant_id'], 'ftp.sharepoint', ['account' => $account['label'], 'target' => $data['sp_label']]);
        } elseif (! $enable && ! empty($account['sp_enabled'])) {
            $audit->record((int) $account['tenant_id'], 'ftp.sharepoint_off', ['account' => $account['label']]);
        }
        $oldDays = $account['sp_delete_days'] === null ? null : (int) $account['sp_delete_days'];
        if ($oldDays !== $data['sp_delete_days']) {
            $label = static fn (?int $d) => $d === null ? 'nie (allgemeine Aufbewahrung)' : $d . ' Tage';
            $audit->record((int) $account['tenant_id'], 'ftp.sharepoint_delete', ['account' => $account['label'], 'old' => $label($oldDays), 'new' => $label($data['sp_delete_days'])]);
        }

        return redirect()->to($back)->with('sp_notice', match (true) {
            $enable      => 'Zugriff geprüft, Schreibtest erfolgreich. Neue Scans werden nach „' . $data['sp_label'] . '“ hochgeladen.',
            $url !== ''  => 'Gespeichert, der Upload ist aber ausgeschaltet. Zum Einschalten das Häkchen setzen und erneut „Prüfen und speichern“ klicken.',
            default      => 'Gespeichert. Neue Scans dieses Scan-Eingangs werden nicht zu SharePoint hochgeladen.',
        });
    }

    private static function visibilityLabel(string $visibility): string
    {
        return $visibility === 'public' ? 'öffentlich' : 'privat';
    }

    private function findAccount(string $id): array
    {
        $account = model(FtpAccountModel::class)->findForTenant((int) $this->tenant()['id'], $id);
        if ($account === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $account;
    }
}
