<?php

namespace App\Core\Tenant;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TenantDatabase extends Model
{
    use HasUuids;

    protected $connection = 'control';

    protected $table = 'tenant_database_connections';

    protected $fillable = ['tenant_id', 'driver', 'host', 'port', 'database_name', 'username_encrypted', 'password_encrypted', 'ssl_mode'];

    protected $casts = ['username_encrypted' => 'encrypted', 'password_encrypted' => 'encrypted'];

    // Credentials must never reach a client or a log.
    protected $hidden = ['username_encrypted', 'password_encrypted'];

    public function connectionConfig(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'database' => $this->database_name,
            'username' => $this->username_encrypted,
            'password' => $this->password_encrypted,
            'sslmode' => $this->ssl_mode,
        ];
    }
}
