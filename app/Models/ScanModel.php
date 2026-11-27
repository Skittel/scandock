<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * A scanned document received via FTP.
 */
class ScanModel extends Model
{
    protected $table         = 'scans';
    protected $returnType    = 'array';
    protected $useTimestamps  = true;
    protected $useSoftDeletes = true;
    protected $deletedField   = 'deleted_at';
    protected $updatedField  = '';
    protected $beforeInsert  = ['assignPublicId'];
    protected $allowedFields = ['public_id', 
        'tenant_id', 'ftp_account_id', 'original_name', 'stored_name', 'file_ext', 'encrypted', 'size', 'sha256',
        'has_thumbnail', 'received_at',
        'sp_status', 'sp_attempts', 'sp_next_attempt_at', 'sp_uploaded_at', 'sp_name', 'sp_web_url', 'sp_error',
    ];

    protected function assignPublicId(array $data): array
    {
        return \App\Libraries\PublicId::assign($data);
    }
}
