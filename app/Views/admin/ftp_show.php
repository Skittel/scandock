<?= $this->extend('layouts/main') ?>
<?= $this->section('content') ?>
<p><a href="/admin/ftp">← Scan-Eingänge</a></p>
<h1><?= esc($account['label']) ?> <?= $account['active'] ? '' : '<span class="badge">gesperrt</span>' ?></h1>

<section class="card">
    <h2>Zugangsdaten für den Kopierer</h2>
    <table class="kv">
        <tr><th>Server</th><td><code><?= esc($host) ?></code></td></tr>
        <tr><th>Port</th><td><code><?= $port ?></code> FTP oder FTPS (explizit, „AUTH TLS“) · <code><?= $tlsPort ?></code> FTPS implizit</td></tr>
        <tr><th>Benutzername</th><td><code><?= esc($account['username']) ?></code></td></tr>
        <tr><th>Passwort</th><td>
            <?php if ($password !== null): ?>
                <code><?= esc($password) ?></code>
                <span class="hint warn">Wird nur jetzt im Klartext angezeigt.</span>
            <?php else: ?>
                <span class="secret" data-url="<?= esc(site_url('admin/ftp/' . $account['public_id'] . '/password'), 'attr') ?>">
                    <code class="secret-value">••••••••</code>
                    <button type="button" class="icon-button secret-toggle" title="Passwort anzeigen" aria-label="Passwort anzeigen">
                        <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3" fill="none" stroke="currentColor" stroke-width="2"/><path class="eye-off" d="M3 3l18 18" stroke="currentColor" stroke-width="2" stroke-linecap="round" hidden/></svg>
                    </button>
                </span>
            <?php endif ?>
        </td></tr>
        <tr><th>Verzeichnis / Pfad</th><td><code>/</code> (leer lassen, falls möglich)</td></tr>
        <tr><th>Modus</th><td>Passiv (PASV)</td></tr>
    </table>
    <p class="hint">Wenn der Kopierer es unterstützt, FTPS verwenden. Unverschlüsseltes FTP überträgt Passwort und Dokumente im Klartext. Über diese Zugangsdaten können nur Scans hochgeladen werden (PDF, JPG, PNG oder TIFF, höchstens 50 MB), aber keine Dateien auflisten, lesen oder löschen.</p>
    <div class="row">
        <?= form_open('admin/ftp/' . $account['public_id'] . '/password', ['class' => 'inline', 'onsubmit' => "return confirm('Neues Passwort erzeugen? Das alte funktioniert dann nicht mehr.')"]) ?><button class="button small">Neues Passwort</button><?= form_close() ?>
        <?= form_open('admin/ftp/' . $account['public_id'] . '/toggle', ['class' => 'inline']) ?><button class="button small"><?= $account['active'] ? 'Sperren' : 'Aktivieren' ?></button><?= form_close() ?>
        <?= form_open('admin/ftp/' . $account['public_id'] . '/delete', ['class' => 'inline', 'onsubmit' => "return confirm('Scan-Eingang und ALLE zugehörigen Scans löschen?')"]) ?><button class="button small danger">Löschen</button><?= form_close() ?>
    </div>
</section>

<section class="card">
    <h2>Wer sieht die Scans?</h2>
    <?= form_open('admin/ftp/' . $account['public_id'] . '/visibility', ['class' => 'form']) ?>
        <label class="check"><input type="radio" name="visibility" value="public" <?= $account['visibility'] === 'public' ? 'checked' : '' ?> onchange="this.form.submit()">
            <span><strong>Öffentlich</strong> – alle Benutzer sehen die Scans</span></label>
        <label class="check"><input type="radio" name="visibility" value="private" <?= $account['visibility'] === 'private' ? 'checked' : '' ?> onchange="this.form.submit()">
            <span><strong>Privat</strong> – nur die unten eingetragenen Personen und Gruppen sehen die Scans</span></label>
        <noscript><button class="button small">Speichern</button></noscript>
    <?= form_close() ?>

    <?php if ($account['visibility'] === 'private'): ?>
        <p class="hint">Auch Administratoren sehen private Scans nur, wenn sie selbst oder eine ihrer Gruppen eingetragen sind.</p>

        <?php if ($members === []): ?>
            <p class="warn">Noch niemand eingetragen – die Scans dieses Scan-Eingangs sieht derzeit niemand.</p>
        <?php else: ?>
        <table class="table">
            <thead><tr><th>Typ</th><th>Name</th><th>Kennung</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($members as $member): ?>
                <tr>
                    <td><?= $member['member_type'] === 'group' ? 'Gruppe' : 'Person' ?></td>
                    <td><?= esc($member['label']) ?></td>
                    <td><code><?= esc($member['member_ref']) ?></code></td>
                    <td><?= form_open('admin/ftp/' . $account['public_id'] . '/members/' . $member['public_id'] . '/delete', ['class' => 'inline', 'onsubmit' => "return confirm('Berechtigung entfernen?')"]) ?><button class="button small danger">Entfernen</button><?= form_close() ?></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
        <?php endif ?>

        <h3>Person oder Gruppe hinzufügen</h3>
        <?= form_open('admin/ftp/' . $account['public_id'] . '/members', ['class' => 'form row member-picker', 'data-search-url' => site_url('admin/directory'), 'autocomplete' => 'off']) ?>
            <input type="hidden" name="member_type" value="">
            <input type="hidden" name="member_oid" value="">
            <input type="hidden" name="label" value="">
            <div class="picker">
                <input name="member_ref" required placeholder="Name, Anmeldename oder Gruppe suchen …" aria-autocomplete="list">
                <ul class="suggestions" hidden></ul>
            </div>
            <button class="button">Hinzufügen</button>
        <?= form_close() ?>
        <p class="hint picker-hint">Vorschläge kommen aus Ihrem Microsoft-Verzeichnis, sofern ScanDock die Anwendungsberechtigungen <em>User.Read.All</em> und <em>Group.ReadBasic.All</em> hat. Sonst werden Personen vorgeschlagen, die sich schon angemeldet haben. Sie können auch direkt einen Anmeldenamen (name@firma.de) oder die Objekt-ID einer Gruppe eingeben.</p>
    <?php else: ?>
        <p class="hint">Bei öffentlichen Scan-Eingängen ist keine Zuordnung nötig.<?= $members !== [] ? ' Die bisher eingetragenen ' . count($members) . ' Personen/Gruppen bleiben gespeichert und gelten wieder, wenn der Scan-Eingang privat wird.' : '' ?></p>
    <?php endif ?>
</section>
<section class="card" id="sharepoint">
    <h2>Upload zu SharePoint (inkl. Teams)</h2>
    <?php if (empty($tenant['sp_enabled'])): ?>
        <p class="hint">Der SharePoint-Upload ist für Ihre Firma nicht eingeschaltet. <?= ! empty($account['sp_enabled']) ? 'Die Einstellungen dieses Scan-Eingangs bleiben gespeichert, Uploads pausieren. ' : '' ?>Einschalten unter <a href="/admin/settings#sharepoint">Einstellungen</a>.</p>
    <?php else: ?>
        <?php $grant = session()->getFlashdata('sp_grant') ?>
        <?php $when = static fn (string $t) => date('d.m.Y', strtotime($t)) . ' um ' . date('H:i', strtotime($t)) . ' Uhr' ?>
        <?php if ($msg = session()->getFlashdata('sp_notice')): ?><div class="flash ok"><?= esc($msg) ?></div><?php endif ?>
        <?php if ($msg = session()->getFlashdata('sp_error')): ?><div class="flash err"><?= esc($msg) ?></div><?php endif ?>
        <?= form_open('admin/ftp/' . $account['public_id'] . '/sharepoint', ['class' => 'form']) ?>
            <label class="check"><input type="checkbox" name="sp_enabled" value="1" <?= old('sp_enabled', $account['sp_enabled'] ? '1' : '') === '1' ? 'checked' : '' ?>>
                <span>Neue Scans dieses Scan-Eingangs zusätzlich zu SharePoint hochladen</span></label>
            <ul class="sp-state">
                <li><?= $account['sp_enabled'] ? '<span class="state-ok">●</span> Upload eingeschaltet' . (! empty($account['sp_label']) ? ' nach <strong>' . esc($account['sp_label']) . '</strong>' : '') : '<span class="muted">○</span> Upload ausgeschaltet' ?></li>
                <?php if (! empty($account['sp_checked_at'])): ?>
                    <li>Zuletzt geprüft am <?= esc($when($account['sp_checked_at'])) ?>:
                        <?= empty($account['sp_check_error']) ? '<span class="state-ok">Zugriff OK, Schreibtest erfolgreich</span>' : '<span class="state-err">' . esc($account['sp_check_error']) . '</span>' ?></li>
                <?php endif ?>
                <?php if ($spLastDone !== null): ?>
                    <li>Letzter Upload am <?= esc($when($spLastDone['sp_uploaded_at'])) ?>: <span class="state-ok">OK</span> – <?= ! empty($spLastDone['sp_web_url']) ? '<a href="' . esc($spLastDone['sp_web_url'], 'attr') . '" target="_blank" rel="noopener">' . esc($spLastDone['sp_name']) . '</a>' : esc($spLastDone['sp_name']) ?></li>
                <?php endif ?>
                <?php if ($spLastFailed !== null && ($spLastDone === null || $spLastFailed['id'] > $spLastDone['id'])): ?>
                    <li><span class="state-err">Upload von „<?= esc($spLastFailed['original_name']) ?>“ fehlgeschlagen</span> (<?= (int) $spLastFailed['sp_attempts'] ?> Versuch<?= (int) $spLastFailed['sp_attempts'] === 1 ? '' : 'e' ?>): <?= esc((string) $spLastFailed['sp_error']) ?></li>
                <?php endif ?>
            </ul>
            <label>Adresse der Ziel-Bibliothek (oder eines Ordners darin)
                <input name="sp_url" maxlength="2048" value="<?= esc(old('sp_url', $account['sp_url'] ?? ''), 'attr') ?>" placeholder="https://firma.sharepoint.com/sites/…"></label>
            <p class="hint">Die Ziel-Bibliothek (oder einen Ordner darin) in SharePoint im Browser öffnen und die Adresse aus der Adressleiste kopieren. Empfohlen ist eine eigene Dokumentbibliothek pro Scan-Eingang; Details in der Hilfe.</p>
            <label>Scans hier löschen, Tage nach erfolgreichem Upload
                <input name="sp_delete_days" type="number" min="1" max="<?= (int) $tenant['retention_days'] ?>" value="<?= esc(old('sp_delete_days', $account['sp_delete_days'] ?? ''), 'attr') ?>" placeholder="leer = nach der allgemeinen Aufbewahrung (<?= (int) $tenant['retention_days'] ?> Tage)"></label>
            <p class="hint">Scans, deren Upload nicht geklappt hat, werden nicht vorzeitig gelöscht; für sie gilt die allgemeine Aufbewahrung von <?= (int) $tenant['retention_days'] ?> Tagen. Gleichnamige Dateien in SharePoint werden nicht überschrieben, der neue Scan erhält einen Zähler (z. B. <code>Rechnung_0001.pdf</code>). Löschen in ScanDock löscht nicht in SharePoint und umgekehrt.</p>
            <button class="button">Prüfen und speichern</button>
        <?= form_close() ?>
        <?php if (is_array($grant)): ?>
            <div class="flash warn">
                <p><strong>Die Site muss einmalig für ScanDock freigegeben werden.</strong> Die Berechtigung <em>Sites.Selected</em> erlaubt nur den Zugriff auf ausdrücklich freigegebene Sites. Private und freigegebene Teams-Kanäle haben jeweils eine eigene Site.</p>
                <ol>
                    <li><a href="https://developer.microsoft.com/graph/graph-explorer" target="_blank" rel="noopener">Graph Explorer</a> öffnen und als Administrator anmelden.</li>
                    <li><strong>GET</strong> mit dieser Adresse ausführen und aus der Antwort den Wert von <code>id</code> kopieren:<pre class="grant"><?= esc($grant['get']) ?></pre></li>
                    <li><strong>POST</strong> mit dieser Adresse<?= str_contains($grant['post'], '<id') ? ' (die kopierte ID einsetzen)' : '' ?> und diesem Inhalt (Request Body) ausführen:<pre class="grant"><?= esc($grant['post']) ?></pre><pre class="grant"><?= esc($grant['body']) ?></pre></li>
                    <li>Graph Explorer fragt dabei einmalig nach der Berechtigung <em>Sites.FullControl.All</em> für Ihr Konto. Diese Zustimmung können Sie danach in Entra unter <em>Unternehmensanwendungen → Graph Explorer</em> wieder entfernen.</li>
                    <li>Hier erneut „Prüfen und speichern“ klicken.</li>
                </ol>
            </div>
        <?php endif ?>
    <?php endif ?>
</section>
<script src="/js/secret-reveal.js?v=<?= esc(config('ScanDock')->version) ?>" defer></script>
<script src="/js/member-picker.js?v=<?= esc(config('ScanDock')->version) ?>" defer></script>
<?= $this->endSection() ?>
