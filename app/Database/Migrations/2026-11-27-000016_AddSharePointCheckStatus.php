<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Result of the last SharePoint check, shown in the settings and on the scan
 * inbox page (when, and whether access worked).
 */
class AddSharePointCheckStatus extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('tenants', [
            'sp_checked_at'  => ['type' => 'DATETIME', 'null' => true, 'after' => 'sp_enabled'],
            'sp_check_error' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true, 'after' => 'sp_checked_at'],
        ]);
        $this->forge->addColumn('ftp_accounts', [
            'sp_checked_at'  => ['type' => 'DATETIME', 'null' => true, 'after' => 'sp_delete_days'],
            'sp_check_error' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true, 'after' => 'sp_checked_at'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('ftp_accounts', ['sp_checked_at', 'sp_check_error']);
        $this->forge->dropColumn('tenants', ['sp_checked_at', 'sp_check_error']);
    }
}
