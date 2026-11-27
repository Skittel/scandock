<?php
/**
 * SharePoint upload state of one scan ($scan, $account, $isAdmin).
 * Nothing is shown for inboxes that never uploaded to SharePoint.
 */
$status = $scan['sp_status'] ?? null;
if ($status === null && empty($account['sp_enabled'])) {
    return;
}
?>
<span class="sp-status sp-<?= esc($status ?? 'none', 'attr') ?>">
<?php if ($status === 'done'): ?>
    <?php if (! empty($scan['sp_web_url'])): ?>
        <a href="<?= esc($scan['sp_web_url'], 'attr') ?>" target="_blank" rel="noopener" title="<?= esc('Hochgeladen am ' . date('d.m.Y H:i', strtotime($scan['sp_uploaded_at'])) . ' als ' . $scan['sp_name'], 'attr') ?>">In SharePoint ✓</a>
    <?php else: ?>
        In SharePoint ✓
    <?php endif ?>
<?php elseif ($status === 'pending'): ?>
    SharePoint: ausstehend
<?php elseif ($status === 'failed'): ?>
    <span title="<?= esc((string) $scan['sp_error'], 'attr') ?>">SharePoint: fehlgeschlagen, wird wiederholt</span>
    <?php if ($isAdmin): ?>
        <?= form_open('admin/scans/' . $scan['public_id'] . '/sharepoint-retry', ['class' => 'inline']) ?><button class="link-button">Jetzt erneut versuchen</button><?= form_close() ?>
    <?php endif ?>
<?php else: ?>
    SharePoint: vor dem Einschalten empfangen, nicht hochgeladen
<?php endif ?>
</span>
