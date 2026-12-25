<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BackupRun extends Model
{
    protected $fillable = ['trigger', 'status', 'filename', 'size_bytes', 'drive_file_id', 'error', 'created_by'];
}
