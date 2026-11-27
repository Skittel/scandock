<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<h1>Scan-Eingänge</h1>
<p class="hint">Jeder Kopierer (oder Standort) erhält einen eigenen Scan-Eingang mit FTP-Zugangsdaten. Darüber können nur Scans hochgeladen werden (PDF, JPG, PNG oder TIFF, höchstens 50 MB pro Datei). Optional werden die Scans zusätzlich zu SharePoint oder Teams hochgeladen.</p>

<?= form_open('admin/ftp', ['class' => 'form row']) ?>
    <input name="label" required maxlength="190" placeholder="Bezeichnung, z. B. Kopierer Empfang">
    <label class="check"><input type="radio" name="visibility" value="private" checked> privat</label>
    <label class="check"><input type="radio" name="visibility" value="public"> öffentlich</label>
    <button class="button">Scan-Eingang anlegen</button>
<?= form_close() ?>
<p class="hint"><strong>Öffentlich:</strong> alle Benutzer sehen die Scans. <strong>Privat:</strong> nur die eingetragenen Personen und Gruppen – auch Administratoren nur, wenn sie eingetragen sind.</p>

<?php if ($accounts === []): ?>
    <div class="card"><p>Noch keine Scan-Eingänge vorhanden.</p></div>
<?php else: ?>
<table class="table">
    <thead><tr><th>Bezeichnung</th><th>Sichtbarkeit</th><th>FTP-Benutzername</th><th>Status</th><th>SharePoint</th><th>Scans</th></tr></thead>
    <tbody>
    <?php foreach ($accounts as $account): ?>
        <tr>
            <td><a href="/admin/ftp/<?= esc($account['public_id']) ?>"><?= esc($account['label']) ?></a></td>
            <td><?= $account['visibility'] === 'public' ? 'öffentlich' : 'privat' ?></td>
            <td><code><?= esc($account['username']) ?></code></td>
            <td><?= $account['active'] ? 'aktiv' : '<span class="muted">gesperrt</span>' ?></td>
            <td><?= ! empty($account['sp_enabled']) ? esc($account['sp_label']) : '<span class="muted">–</span>' ?></td>
            <td><?= $counts[$account['id']] ?></td>
        </tr>
    <?php endforeach ?>
    </tbody>
</table>
<?php endif ?>
<?= $this->endSection() ?>
