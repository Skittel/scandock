<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Optional upload of scans to a SharePoint (or Teams) folder of the customer:
 * - tenants.sp_enabled: feature switched on after a successful permission check
 * - ftp_accounts.sp_*: target folder per scan inbox (stored by ID, so renaming
 *   or moving the folder in SharePoint does not break the upload) and the
 *   number of days after a successful upload until the scan is deleted here
 * - scans.sp_*: upload state per scan (NULL = not intended for SharePoint)
 */
class AddSharePointUpload extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('tenants', [
            'sp_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'retention_days'],
        ]);
        $this->forge->addColumn('ftp_accounts', [
            'sp_enabled'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'active'],
            'sp_url'         => ['type' => 'VARCHAR', 'constraint' => 2048, 'null' => true, 'after' => 'sp_enabled'],
            'sp_site_id'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'after' => 'sp_url'],
            'sp_drive_id'    => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'after' => 'sp_site_id'],
            'sp_item_id'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'after' => 'sp_drive_id'],
            'sp_label'       => ['type' => 'VARCHAR', 'constraint' => 1024, 'null' => true, 'after' => 'sp_item_id'],
            'sp_delete_days' => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true, 'after' => 'sp_label'],
        ]);
        $this->forge->addColumn('scans', [
            'sp_status'          => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true, 'after' => 'received_at'],
            'sp_attempts'        => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 0, 'after' => 'sp_status'],
            'sp_next_attempt_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'sp_attempts'],
            'sp_uploaded_at'     => ['type' => 'DATETIME', 'null' => true, 'after' => 'sp_next_attempt_at'],
            'sp_name'            => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'after' => 'sp_uploaded_at'],
            'sp_web_url'         => ['type' => 'VARCHAR', 'constraint' => 2048, 'null' => true, 'after' => 'sp_name'],
            'sp_error'           => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true, 'after' => 'sp_web_url'],
        ]);
        $this->db->query('CREATE INDEX scans_sp_status ON scans (sp_status, sp_next_attempt_at)');
    }

    public function down(): void
    {
        $this->db->query('DROP INDEX scans_sp_status ON scans');
        $this->forge->dropColumn('scans', ['sp_status', 'sp_attempts', 'sp_next_attempt_at', 'sp_uploaded_at', 'sp_name', 'sp_web_url', 'sp_error']);
        $this->forge->dropColumn('ftp_accounts', ['sp_enabled', 'sp_url', 'sp_site_id', 'sp_drive_id', 'sp_item_id', 'sp_label', 'sp_delete_days']);
        $this->forge->dropColumn('tenants', 'sp_enabled');
    }
}
